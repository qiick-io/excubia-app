<?php

declare(strict_types=1);

use App\Actions\SaveProjectLogoAction;
use App\Contracts\FileScannerContract;
use App\Enums\FileScanResultEnum;
use App\Enums\ProjectVisibilityEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

/**
 * The optional project logo (#287): uploaded with the project form, stored on the public disk
 * as a square, replaced and removed there, served only to people who may see the project, and
 * shown wherever the project's avatar is (list, sidebar, search).
 */
beforeEach(function () {
    $this->confirmOrdinarySensitiveRequests();
    $this->seed(PermissionSeeder::class);
    Storage::fake(SaveProjectLogoAction::DEFAULT_DISK);
});

it('confirms the project and logo draft before creating its first push token', function () {
    $this->confirmOrdinarySensitiveRequests(false);
    signInForConfirmation($this, logoActor());
    $url = route('projects.store');
    $draft = ['name' => 'Shop', 'logo' => UploadedFile::fake()->image('logo.png', 8, 8)];
    $json = ['Accept' => 'application/json'];

    $context = $this->post($url, $draft, $json)->assertStatus(423)->json('context');
    $this->assertDatabaseMissing('projects', ['slug' => 'shop']);
    $proof = identityProof($this, $context)['proof'];
    $headers = [RequireIdentityConfirmationMiddleware::PROOF => $proof];
    $changed = [...$draft, 'logo' => UploadedFile::fake()->image('logo.png', 16, 16)];
    $this->post($url, $changed, [...$json, ...$headers])->assertStatus(423);
    $this->assertDatabaseMissing('projects', ['slug' => 'shop']);

    $this->post($url, $draft, $headers)->assertRedirect(route('projects.index'))
        ->assertInertiaFlash('pushToken.project', 'Shop');
    expect(Project::query()->where('slug', 'shop')->sole()->push_token_hash)->not->toBeNull();
});

function logoActor(RoleEnum $role = RoleEnum::Admin): User
{
    return assignTestRole(User::factory()->create(), $role->value);
}

/** Updates a project through the form's request: a POST with `_method`, as for a file. */
function updateProjectLogo(User $actor, Project $project, array $payload): TestResponse
{
    return test()->actingAs($actor)->post(route('projects.update', $project), [
        '_method' => 'put',
        'name' => $project->name,
        'is_enabled' => true,
        ...$payload,
    ]);
}

it('creates a project with a logo stored as a transparent square PNG', function () {
    expect(app()->bound(FileScannerContract::class))->toBeFalse();

    $this->actingAs(logoActor())
        ->post(route('projects.store'), ['name' => 'Shop', 'logo' => UploadedFile::fake()->image('logo.jpg', 300, 150)])
        ->assertRedirect(route('projects.index'));

    $project = Project::query()->where('slug', 'shop')->sole();
    $stored = Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->get((string) $project->logo_path);
    $size = getimagesizefromstring((string) $stored);

    expect($project->logo_path)->toStartWith(SaveProjectLogoAction::DIRECTORY.'/')->toEndWith('.png')
        ->and($size[0] ?? null)->toBe(SaveProjectLogoAction::SIZE)
        ->and($size[1] ?? null)->toBe(SaveProjectLogoAction::SIZE)
        ->and($size['mime'] ?? null)->toBe('image/png');
});

it('requires a clean scan before creating a project with a logo', function (FileScanResultEnum $verdict, ?string $error) {
    $logo = UploadedFile::fake()->image('logo.png');
    // A clean logo is scanned before the confirmation is asked and again when the project is saved.
    $this->mock(FileScannerContract::class)->shouldReceive('scan')->times($error === null ? 2 : 1)->with($logo)->andReturn($verdict);

    $response = $this->actingAs(logoActor())
        ->post(route('projects.store'), ['name' => 'Scanned Project', 'logo' => $logo])
        ->assertRedirect();

    if ($error === null) {
        $response->assertSessionHasNoErrors();
        $project = Project::query()->where('slug', 'scanned-project')->sole();
        Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->assertExists((string) $project->logo_path);

        return;
    }

    $response->assertSessionHasErrors(['logo' => __($error)]);
    $this->assertDatabaseMissing('projects', ['slug' => 'scanned-project']);
    expect(Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->allFiles())->toBeEmpty();
})->with([
    'clean' => [FileScanResultEnum::Clean, null],
    'infected' => [FileScanResultEnum::Infected, 'validation.upload_malware_detected'],
    'unavailable' => [FileScanResultEnum::Unavailable, 'validation.upload_scan_unavailable'],
]);

it('preserves the previous project logo when the replacement fails scanning', function () {
    $admin = logoActor();
    $project = Project::factory()->create();
    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('original.png')])->assertSessionHasNoErrors();
    $originalPath = (string) $project->refresh()->logo_path;

    $this->mock(FileScannerContract::class)->shouldReceive('scan')->once()->andReturn(FileScanResultEnum::Infected);
    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('logo.png', 8, 8)])->assertSessionHasErrors('logo');

    expect($project->refresh()->logo_path)->toBe($originalPath)
        ->and(Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->allFiles())->toBe([$originalPath]);
});

it('replaces a logo and deletes the old file', function () {
    $admin = logoActor();
    $project = Project::factory()->create();

    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('first.png', 64, 64)])->assertRedirect();
    $firstPath = (string) $project->refresh()->logo_path;
    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('logo.png', 8, 8)])->assertRedirect();

    expect($project->refresh()->logo_path)->not->toBe($firstPath)->toEndWith('.png');
    Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->assertMissing($firstPath);
    Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->assertExists((string) $project->logo_path);
});

it('removes a logo, back to the initials avatar', function () {
    $admin = logoActor();
    $project = Project::factory()->create();
    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('logo.png', 64, 64)]);
    $path = (string) $project->refresh()->logo_path;

    updateProjectLogo($admin, $project, ['remove_logo' => true])->assertRedirect();

    expect($project->refresh()->logo_path)->toBeNull();
    Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->assertMissing($path);
});

it('keeps the logo when the form changes something else', function () {
    $admin = logoActor();
    $project = Project::factory()->create();
    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('logo.png', 64, 64)]);
    $path = $project->refresh()->logo_path;

    $this->actingAs($admin)->put(route('projects.update', $project), ['name' => 'Renamed', 'is_enabled' => true])->assertRedirect();

    expect($project->refresh()->logo_path)->toBe($path);
});

it('ignores a stored SVG logo and uses the initials fallback', function () {
    $path = SaveProjectLogoAction::DIRECTORY.'/legacy.svg';
    Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->put($path, '<svg xmlns="http://www.w3.org/2000/svg"/>');
    $project = Project::factory()->create(['logo_path' => $path]);

    expect($project->logoUrl())->toBeNull();
    $this->actingAs(logoActor())->get(route('projects.logo', $project->slug))->assertNotFound();
    Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->assertExists($path);
});

it('validates the logo type, size and extension', function (UploadedFile $upload) {
    $project = Project::factory()->create();

    updateProjectLogo(logoActor(), $project, ['logo' => $upload])->assertSessionHasErrors('logo');

    expect($project->refresh()->logo_path)->toBeNull();
})->with([
    'GIF' => fn () => UploadedFile::fake()->image('logo.gif', 32, 32),
    'PDF' => fn () => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf'),
    'over the maximum width' => fn () => UploadedFile::fake()->image('logo.png', 4097, 1),
    'over the maximum height' => fn () => UploadedFile::fake()->image('logo.png', 1, 4097),
    'over 256 KB' => fn () => UploadedFile::fake()->image('logo.png', 32, 32)->size(300),
    'SVG' => fn () => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
    'PNG with SVG extension' => fn () => UploadedFile::fake()->create('logo.svg', 1, 'image/png'),
    'HTML named .svg' => fn () => UploadedFile::fake()->createWithContent('logo.svg', '<html><body><script>alert(1)</script></body></html>'),
]);

it('lets only people who may edit the project change its logo', function () {
    $project = Project::factory()->create();

    updateProjectLogo(logoActor(RoleEnum::Reader), $project, ['logo' => UploadedFile::fake()->image('logo.png', 32, 32)])->assertForbidden();
    updateProjectLogo(logoActor(RoleEnum::Reader), $project, ['remove_logo' => true])->assertForbidden();
    $this->actingAs(logoActor(RoleEnum::Reader))
        ->post(route('projects.store'), ['name' => 'Shop', 'logo' => UploadedFile::fake()->image('logo.png', 32, 32)])
        ->assertForbidden();

    expect($project->refresh()->logo_path)->toBeNull();
    expect(Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->allFiles())->toBe([]);
});

it('serves the logo to people who may see the project, with restrictive raster response headers', function () {
    $admin = logoActor();
    $project = Project::factory()->create();
    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('logo.png', 8, 8)]);
    $project->refresh();

    $response = $this->actingAs(logoActor(RoleEnum::Reader))->get((string) $project->logoUrl())->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('image/png')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'", "object-src 'none'", "base-uri 'none'", 'sandbox');
});

it('hides the logo of a project the user may not see', function () {
    $admin = logoActor();
    $project = Project::factory()->create(['visibility' => ProjectVisibilityEnum::Admins]);
    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('logo.png', 32, 32)]);
    $url = (string) $project->refresh()->logoUrl();

    $this->actingAs(logoActor(RoleEnum::Reader))->get($url)->assertNotFound();
    $this->get($url)->assertNotFound();
    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));
});

it('answers 404 for a project without a logo', function () {
    $project = Project::factory()->create();

    $this->actingAs(logoActor())->get(route('projects.logo', $project->slug))->assertNotFound();
});

it('deletes the logo file with its project', function () {
    $admin = logoActor();
    $project = Project::factory()->create();
    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('logo.png', 32, 32)]);
    $path = (string) $project->refresh()->logo_path;

    $this->actingAs($admin)
        ->delete(route('projects.destroy', $project), ['confirmation' => $project->name])
        ->assertRedirect();

    Storage::disk(SaveProjectLogoAction::DEFAULT_DISK)->assertMissing($path);
});

it('sends the logo URL to the projects list, the sidebar and the search', function () {
    $admin = logoActor();
    $project = Project::factory()->create(['name' => 'Billing API', 'slug' => 'billing-api']);
    $plain = Project::factory()->create(['name' => 'Billing worker', 'slug' => 'billing-worker']);
    updateProjectLogo($admin, $project, ['logo' => UploadedFile::fake()->image('logo.png', 32, 32)]);
    $logoUrl = $project->refresh()->logoUrl();
    $admin->pinnedProjects()->attach([$project->id => ['position' => 1], $plain->id => ['position' => 2]]);

    $this->actingAs($admin)->get(route('projects.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('projects.data.0.logo_url', $logoUrl)
            ->where('projects.data.1.logo_url', null)
            ->where('sidebarProjects.pinned.0.logo_url', $logoUrl)
            ->where('sidebarProjects.pinned.1.logo_url', null));

    $projects = collect($this->actingAs($admin)->getJson(route('search', ['query' => 'billing']))->json('groups'))->firstWhere('type', 'projects');

    expect($projects['items'][0]['avatar'])->toBe(['slug' => 'billing-api', 'logoUrl' => $logoUrl])
        ->and($projects['items'][1]['avatar'])->toBe(['slug' => 'billing-worker', 'logoUrl' => null]);
});
