<?php

declare(strict_types=1);

use App\Actions\RegisterBrowserSessionAction;
use App\Enums\ActivityEventEnum;
use App\Enums\RoleEnum;
use App\Jobs\RevokeAllUsersMcpOAuthGrantsJob;
use App\Jobs\RevokeUserMcpOAuthGrantsJob;
use App\Models\ApiKey;
use App\Models\BrowserSession;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\Audit\Models\Activity;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
});

it('lets an administrator sign out a manageable account and records the scope', function () {
    $administrator = assignTestRole(User::factory()->create(), RoleEnum::Admin->value);
    $target = User::factory()->create();
    $unrelated = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $register = app(RegisterBrowserSessionAction::class);
    $targetSession = $register->execute($target->id, Date::now(), null, null, true);
    $unrelatedSession = $register->execute($unrelated->id, Date::now(), null, null, false);

    $this->actingAs($target)->post(route('users.revoke-browser-sessions', $target))->assertForbidden();
    $this->actingAs($administrator)->post(route('users.revoke-browser-sessions', $unrelated))->assertForbidden();
    $this->post(route('users.revoke-all-browser-sessions'))->assertForbidden();
    $this->post(route('users.revoke-browser-sessions', $target))->assertRedirect();

    expect(BrowserSession::query()->usable()->where('user_id', '!=', $administrator->id)->pluck('public_id')->all())->toBe([$unrelatedSession->public_id]);
    $this->assertDatabaseMissing('browser_sessions', ['public_id' => $targetSession->public_id, 'revoked_at' => null]);
    $auditEntry = Activity::query()->where('log_name', 'auth')->where('event', ActivityEventEnum::BrowserSessionsRevoked->value)->sole();
    expect((int) $auditEntry->causer_id)->toBe($administrator->id)
        ->and((int) $auditEntry->subject_id)->toBe($target->id)
        ->and($auditEntry->properties->get('scope'))->toBe('user')
        ->and($auditEntry->properties->get('revoked_count'))->toBe(1)
        ->and($auditEntry->properties->hasAny(['ip', 'user_agent']))->toBeFalse();
});

it('lets a super-admin end every browser session including their own', function () {
    Queue::fake();
    $administrator = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
    $target = User::factory()->create();
    $grant = ApiKey::factory()->for($target, 'owner')->create([
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
        'oauth_client_id' => (string) Str::uuid(),
    ]);
    $register = app(RegisterBrowserSessionAction::class);
    $administratorSession = $register->execute($administrator->id, Date::now(), null, null, false);
    $register->execute($target->id, Date::now(), null, null, true);

    signInForConfirmation($this, $administrator, $administratorSession);
    $this->post(route('users.revoke-all-browser-sessions'))->assertRedirect();

    expect(BrowserSession::query()->usable()->count())->toBe(0);
    Queue::pushed(RevokeAllUsersMcpOAuthGrantsJob::class)->sole()->handle();
    Queue::assertPushed(RevokeUserMcpOAuthGrantsJob::class, 2);
    $targetSweep = Queue::pushed(RevokeUserMcpOAuthGrantsJob::class, fn (RevokeUserMcpOAuthGrantsJob $job): bool => $job->userId === $target->id)->sole();
    app()->call([$targetSweep, 'handle']);
    expect($grant->fresh()->revoked_by)->toBe($administrator->id);
    $auditEntry = Activity::query()->where('event', ActivityEventEnum::BrowserSessionsRevoked->value)->sole();
    expect($auditEntry->properties->get('scope'))->toBe('all')
        ->and($auditEntry->properties->get('revoked_count'))->toBe(2);
});
