<?php

declare(strict_types=1);

// Regression probes for PR #670 activity export and groups trash review findings.

use App\Enums\ActivityEventEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\Organisation;
use App\Models\ProjectGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->withoutVite();
    $this->seed(PermissionSeeder::class);
});

function p670Admin(): User
{
    return assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
}

function p670Group(string $name, array $roles = [], array $users = [], bool $isInstance = false): UserGroup
{
    $group = new UserGroup(['name' => $name]);

    if ($isInstance) {
        $group->forceFill(['organisation_id' => null, 'is_instance' => true]);
    }

    $group->save();
    mutateTestGroupAssignment($group->roles(), 'sync', Role::query()->whereIn('name', $roles)->pluck('id'));
    mutateTestGroupAssignment($group->users(), 'sync', collect($users)->pluck('id'));

    return $group;
}

it('A1: exports only the public properties the index shows (no reserved attribution keys)', function () {
    $admin = p670Admin();
    $logged = activity()->causedBy($admin)->withProperties([
        'ip' => '127.0.0.1', 'api_key_id' => 4242, 'api_key_prefix' => 'exc_secretpfx',
        'api_key_created_by' => 7, 'oauth_client_id' => 'client-9', 'actor_kind' => 'api_key',
    ])->log('attributed');
    // The audit package rewrites reserved keys on write; store them as an API-key-caused row would.
    DB::table('activity_log')->where('id', $logged->id)->update(['properties' => json_encode([
        'ip' => '127.0.0.1', 'api_key_id' => 4242, 'api_key_prefix' => 'exc_secretpfx',
        'api_key_created_by' => 7, 'oauth_client_id' => 'client-9', 'actor_kind' => 'api_key',
    ])]);

    signInForConfirmation($this, $admin);
    $index = collect($this->get(route('activity-logs.index'))->viewData('page')['props']['activityLogs']['data'])
        ->firstWhere('public_id', $logged->public_id);
    $row = collect(json_decode($this->getJson(route('activity-logs.export', ['format' => 'json']))->streamedContent(), true))
        ->firstWhere('public_id', $logged->public_id);

    expect($index['properties']['meta'])->not->toHaveKey('api_key_id')
        ->and($row['properties'])->not->toContain('api_key_id')
        ->and($row['properties'])->not->toContain('exc_secretpfx')
        ->and($row['properties'])->not->toContain('oauth_client_id');
});

it('A2: writes the export audit row before streaming (even if the body is never read)', function () {
    $admin = p670Admin();
    activity()->causedBy($admin)->log('source');

    signInForConfirmation($this, $admin);

    $this->getJson(route('activity-logs.export', ['format' => 'csv']))->assertOk();

    expect(Activity::query()->where('event', ActivityEventEnum::ActivityExported->value)->exists())->toBeTrue();
});

it('A3: refuses the export to a user without can-show-activity-logs', function () {
    $reader = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);

    $this->actingAs($reader)->getJson(route('activity-logs.export'))->assertForbidden();
    expect(Activity::query()->where('event', ActivityEventEnum::ActivityExported->value)->exists())->toBeFalse();
});

it('A4: neutralises formula prefixes in every CSV cell, including leading-space and pipe variants', function () {
    $admin = p670Admin();
    activity()->causedBy($admin)->event('login')->log(' =HYPERLINK("http://evil","x")');

    signInForConfirmation($this, $admin);
    $csv = $this->getJson(route('activity-logs.export', ['format' => 'csv']))->streamedContent();

    expect($csv)->not->toContain(',=HYPERLINK')->and($csv)->not->toMatch('/(^|,)"?\s+=HYPERLINK/m');
});

it('G1: needs can-edit-groups to restore and can-delete-groups to force-delete', function () {
    Role::create(['name' => 'group-viewer'])->givePermissionTo([PermissionEnum::CanShowGroups->value, PermissionEnum::CanShowProjects->value]);
    Role::create(['name' => 'group-editor'])->givePermissionTo([PermissionEnum::CanShowGroups->value, PermissionEnum::CanEditGroups->value, PermissionEnum::CanShowProjects->value]);
    $viewer = assignTestRole(User::factory()->create(), 'group-viewer');
    $editor = assignTestRole(User::factory()->create(), 'group-editor');
    $group = p670Group('trash-me');
    DB::table('user_groups')->where('id', $group->id)->update(['deleted_at' => now()]);

    $this->actingAs($viewer)->post(route('groups.restore', $group->public_id))->assertForbidden();
    $this->actingAs($editor)
        ->delete(route('groups.force-destroy', $group->public_id), ['confirmation' => $group->name])
        ->assertForbidden();

    expect(UserGroup::onlyTrashed()->whereKey($group->id)->exists())->toBeTrue();
});

it('G2: keeps another organisation\'s trashed group out of reach', function () {
    $admin = p670Admin();
    $foreign = (new Organisation)->forceFill(['name' => 'Foreign']);
    $foreign->save();
    $group = p670Group('foreign-group');
    DB::table('user_groups')->where('id', $group->id)->update(['organisation_id' => $foreign->id, 'deleted_at' => now()]);

    $restore = $this->actingAs($admin)->post(route('groups.restore', $group->public_id));
    $force = $this->actingAs($admin)
        ->delete(route('groups.force-destroy', $group->public_id), ['confirmation' => $group->name]);
    $forceWithoutConfirmation = $this->actingAs($admin)
        ->delete(route('groups.force-destroy', $group->public_id));

    $restore->assertNotFound();
    $force->assertNotFound();
    $forceWithoutConfirmation->assertNotFound();
    expect(UserGroup::onlyTrashed()->whereKey($group->id)->exists())->toBeTrue();
});

it('G3: lets a super-admin restore and force-delete a trashed instance group', function () {
    $super = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $restorable = p670Group('instance-a', isInstance: true);
    $removable = p670Group('instance-b', isInstance: true);
    DB::table('user_groups')->where('id', $restorable->id)->update(['deleted_at' => now()]);
    DB::table('user_groups')->where('id', $removable->id)->update(['deleted_at' => now()]);

    $this->actingAs($super)->post(route('groups.restore', $restorable->public_id))->assertRedirect();
    $this->actingAs($super)
        ->delete(route('groups.force-destroy', $removable->public_id), ['confirmation' => $removable->name])
        ->assertRedirect();

    expect(UserGroup::query()->whereKey($restorable->id)->exists())->toBeTrue()
        ->and(UserGroup::withTrashed()->whereKey($removable->id)->exists())->toBeFalse();
});

it('G4: force-delete leaves no memberships, role links or resource grants, and is audited', function () {
    $admin = p670Admin();
    $member = assignTestRole(User::factory()->create(), RoleEnum::Reader->value);
    $projectGroup = ProjectGroup::query()->create(['name' => 'Client A']);
    $this->actingAs($admin)->post(route('groups.store'), [
        'name' => 'scoped', 'roles' => [RoleEnum::Reader->value], 'users' => [$member->id], 'project_groups' => [$projectGroup->id],
    ])->assertSessionHasNoErrors();
    $group = UserGroup::query()->where('name', 'scoped')->sole();

    expect(DB::table('resource_grants')->where('user_group_id', $group->id)->count())->toBeGreaterThan(0);

    $this->actingAs($admin)->delete(route('groups.destroy', $group))->assertRedirect();
    $this->actingAs($admin)
        ->delete(route('groups.force-destroy', $group->public_id), ['confirmation' => $group->name])
        ->assertRedirect();

    expect(DB::table('user_group_user')->where('user_group_id', $group->id)->count())->toBe(0)
        ->and(DB::table('user_group_role')->where('user_group_id', $group->id)->count())->toBe(0)
        ->and(DB::table('resource_grants')->where('user_group_id', $group->id)->count())->toBe(0)
        ->and(Activity::query()->where('event', 'group-force-delete')->exists())->toBeTrue();
});

it('G5: never force-deletes a live group through the force route', function () {
    $admin = p670Admin();
    $group = p670Group('live');

    $this->actingAs($admin)
        ->delete(route('groups.force-destroy', $group->public_id), ['confirmation' => $group->name])
        ->assertNotFound();
    expect(UserGroup::query()->whereKey($group->id)->exists())->toBeTrue();
});

it('G6: does not let an admin restore a group whose roles they cannot grant', function () {
    $admin = p670Admin();
    $group = p670Group('supers', [RoleEnum::SuperAdmin->value], isInstance: true);
    DB::table('user_groups')->where('id', $group->id)->update(['deleted_at' => now()]);

    // Instance groups sit outside an admin's organisation perimeter: 404, not 403.
    $this->actingAs($admin)->post(route('groups.restore', $group->public_id))->assertNotFound();
    expect(UserGroup::onlyTrashed()->whereKey($group->id)->exists())->toBeTrue();
});
