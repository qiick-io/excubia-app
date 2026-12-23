<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

beforeEach(function (): void {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));
});

it('answers a list search that is not valid UTF-8', function (string $url): void {
    Project::factory()->create(['slug' => 'utf8-probe']);

    // An Inertia visit, as the list's own search box sends it.
    $this->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])
        ->assertOk();
})->with([
    '/users?search=%FF',
    '/groups?search=%FF',
    '/projects?search=%FF',
    '/project-groups?search=%FF',
    '/activity-logs?search=%FF',
    '/settings/api-keys?search=%FF',
    '/fleet?search=%FF',
    '/projects/utf8-probe/exceptions?search=%FF&environment=%FF',
]);

it('stores submitted text as valid UTF-8', function (): void {
    $this->post('/project-groups', ['name' => "Caf\xE9 group è"])->assertSessionHasNoErrors();

    expect(ProjectGroup::query()->sole()->name)->toBe('Caf? group è');
});
