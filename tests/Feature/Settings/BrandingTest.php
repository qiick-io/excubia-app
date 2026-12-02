<?php

declare(strict_types=1);

use App\Contracts\FileScannerContract;
use App\Enums\FileScanResultEnum;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Logo and favicon uploads (#96): stored on the local disk, served publicly, removable.
 */
beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    Storage::fake('local');
});

function brandingPayload(array $overrides = []): array
{
    return ['theme_preset' => 'genziana', 'default_appearance' => 'system', ...$overrides];
}

function brandingManager(): User
{
    return assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
}

it('uploads a logo and a favicon, shares their URLs and serves them publicly', function () {
    $manager = brandingManager();

    $this->actingAs($manager)
        ->put(route('appearance.update'), brandingPayload([
            'project_logo' => UploadedFile::fake()->image('logo.png', 64, 64),
            'public_favicon' => UploadedFile::fake()->image('favicon.png', 32, 32),
        ]))
        ->assertRedirect(route('appearance.edit'));

    $settings = app(SettingsRepositoryService::class);
    $logo = $settings->all()['project_logo'];

    Storage::disk('local')->assertExists($logo);
    expect($settings->brandingUrls()['logoUrl'])->toStartWith(route('branding.show', 'logo'))
        ->and($settings->brandingUrls()['logoDarkUrl'])->toBeNull();

    $this->actingAs($manager)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('projectAppearance.logoUrl', $settings->brandingUrls()['logoUrl'])
        ->where('projectAppearance.faviconUrl', $settings->brandingUrls()['faviconUrl']));

    auth()->logout();

    $this->get(route('branding.show', 'logo'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeaderContains('Content-Security-Policy', 'sandbox');
    $this->get(route('branding.show', 'logo-dark'))->assertNotFound();
    $this->get('/login')->assertSee($settings->brandingUrls()['faviconUrl'], false);
});

it('replaces and removes branding files, deleting the old ones', function () {
    $manager = brandingManager();

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload([
        'project_logo' => UploadedFile::fake()->image('first.png'),
    ]));
    $first = app(SettingsRepositoryService::class)->all()['project_logo'];

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload([
        'project_logo' => UploadedFile::fake()->image('second.png'),
    ]));
    $second = app(SettingsRepositoryService::class)->all()['project_logo'];

    Storage::disk('local')->assertMissing($first);
    Storage::disk('local')->assertExists($second);

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload(['remove_files' => ['project_logo']]));

    Storage::disk('local')->assertMissing($second);
    expect(app(SettingsRepositoryService::class)->brandingUrls()['logoUrl'])->toBeNull();
});

it('keeps the saved files when the form is saved without uploads', function () {
    $manager = brandingManager();

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload([
        'public_favicon' => UploadedFile::fake()->image('favicon.png'),
    ]));
    $favicon = app(SettingsRepositoryService::class)->all()['public_favicon'];

    $this->actingAs($manager)->put(route('appearance.update'), brandingPayload());

    expect(app(SettingsRepositoryService::class)->all()['public_favicon'])->toBe($favicon);
});

it('accepts only small images', function () {
    $this->mock(FileScannerContract::class)->shouldNotReceive('scan');

    $this->actingAs(brandingManager())
        ->put(route('appearance.update'), brandingPayload([
            'project_logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf'),
            'public_favicon' => UploadedFile::fake()->image('favicon.png')->size(2048),
            'remove_files' => ['users'],
        ]))
        ->assertSessionHasErrors(['project_logo', 'public_favicon', 'remove_files.0']);
});

it('checks all branding uploads before saving any of them', function (FileScanResultEnum $verdict, ?string $error) {
    Log::spy();
    $scanner = $this->mock(FileScannerContract::class);
    $logo = UploadedFile::fake()->image('logo.png');
    $darkLogo = UploadedFile::fake()->image('dark.png');
    $favicon = UploadedFile::fake()->image('favicon.png');
    $scanner->shouldReceive('scan')->once()->with($logo)->andReturn(FileScanResultEnum::Clean);
    $scanner->shouldReceive('scan')->once()->with($darkLogo)->andReturn(FileScanResultEnum::Clean);
    $scanner->shouldReceive('scan')->once()->with($favicon)->andReturn($verdict);

    $response = $this->actingAs(brandingManager())
        ->put(route('appearance.update'), brandingPayload([
            'project_logo' => $logo,
            'project_logo_dark' => $darkLogo,
            'public_favicon' => $favicon,
        ]))
        ->assertRedirect();

    if ($error === null) {
        $response->assertSessionHasNoErrors();
        expect(Storage::disk('local')->allFiles('branding'))->toHaveCount(3);

        return;
    }

    $response->assertSessionHasErrors(['public_favicon' => __($error)]);
    expect(Storage::disk('local')->allFiles('branding'))->toBeEmpty();

    if ($verdict === FileScanResultEnum::Unavailable) {
        Log::shouldHaveReceived('warning')->once()->with('Upload malware scanner unavailable.');
    }

    if ($verdict === FileScanResultEnum::Infected) {
        Log::shouldHaveReceived('warning')->once()->with('Upload blocked by malware scanner.', ['event' => 'upload.malware_detected']);
    }
})->with([
    'clean' => [FileScanResultEnum::Clean, null],
    'infected' => [FileScanResultEnum::Infected, 'validation.upload_malware_detected'],
    'unavailable' => [FileScanResultEnum::Unavailable, 'validation.upload_scan_unavailable'],
]);
