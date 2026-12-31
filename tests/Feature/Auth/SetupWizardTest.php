<?php

declare(strict_types=1);

use App\Actions\CreateFirstAdminAction;
use App\Actions\SyncPermissionsAction;
use App\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\SetupTokenService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SystemProjectSeeder;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Access\EffectivePermissionResolver;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * First-run wizard (#116): create the first admin through the one-time setup link.
 * Once any user exists, GET /setup always renders setup-closed; first projects belong
 * to the normal Projects flow, not under /setup.
 */
beforeEach(function () {
    $this->withoutVite();
});

function setupAdminInput(array $overrides = []): array
{
    return [
        'setup_token' => $overrides['setup_token'] ?? app(SetupTokenService::class)->issue(),
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
        ...$overrides,
    ];
}

it('links the login page to the wizard while no user exists', function () {
    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('needsSetup', true));

    User::factory()->create();

    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page->where('needsSetup', false));
});

it('shows the admin step on a fresh install, the token staying in the link fragment', function () {
    // The page reads the token from `#token=` in the browser: the GET never carries it, so it
    // never lands in the session's previous URL.
    $this->get(route('setup.show'))
        ->assertInertia(fn (Assert $page) => $page->component('auth/setup')->where('step', 'admin')->missing('setupToken')->has('passwordRules'));

    expect((string) session('_previous.url'))->not->toContain('token');
});

it('refuses the admin step without a valid setup token, so nobody can claim a fresh install', function (?string $token) {
    app(SetupTokenService::class)->issue();

    $this->post(route('setup.admin.store'), [...setupAdminInput(), 'setup_token' => $token])->assertForbidden();

    expect(User::query()->exists())->toBeFalse();
})->with([
    'no token' => [null],
    'a wrong token' => ['not-the-issued-token'],
]);

it('never keeps the setup token in the session after a failed submit', function () {
    $token = app(SetupTokenService::class)->issue();

    $this->post(route('setup.admin.store'), setupAdminInput(['setup_token' => $token, 'email' => 'not-an-email']))
        ->assertSessionHasErrors('email');

    expect(json_encode(session()->all()))->not->toContain($token);
});

it('checks the setup token again under the creation lock and uses it once', function () {
    $token = app(SetupTokenService::class)->issue();
    $createFirstAdmin = app(CreateFirstAdminAction::class);

    // A token replaced (or expired) after the request was authorized creates nobody.
    expect($createFirstAdmin->execute('Ada', null, 'ada@example.com', 'correct-horse-battery', 'replaced-token', 'First Studio'))->toBeNull()
        ->and(User::query()->exists())->toBeFalse();

    expect($createFirstAdmin->execute('Ada', null, 'ada@example.com', 'correct-horse-battery', $token, 'First Studio'))->not->toBeNull()
        ->and(app(SetupTokenService::class)->isValid($token))->toBeFalse();
});

it('leaves setup unchanged when a user appears as the authority transaction opens', function () {
    $token = app(SetupTokenService::class)->issue();
    $organisation = Organisation::query()->findOrFail(Organisation::DEFAULT_ID);
    $previousName = $organisation->name;
    $syncPermissions = app(SyncPermissionsAction::class);
    $lateUser = null;

    $this->mock(SyncPermissionsAction::class)->shouldReceive('execute')->once()->andReturnUsing(function () use ($syncPermissions, &$lateUser): void {
        $syncPermissions->execute();
        Event::listen(TransactionBeginning::class, static function () use (&$lateUser): void {
            if ($lateUser === null) {
                $lateUser = User::factory()->make();
                $lateUser->save();
            }
        });
    });

    $admin = app(CreateFirstAdminAction::class)->execute('Ada', null, 'ada@example.com', 'correct-horse-battery', $token, 'First Studio');

    expect($admin)->toBeNull()
        ->and($lateUser)->not->toBeNull()
        ->and(User::query()->sole()->id)->toBe($lateUser->id)
        ->and($organisation->refresh()->name)->toBe($previousName)
        ->and(app(SetupTokenService::class)->isValid($token))->toBeTrue();
    $this->assertDatabaseMissing('access_locks', ['name' => 'instance_super_admin_bootstrapped']);
});

it('issues a setup link only under the creation lock, so a new link cannot race the first admin', function () {
    $creation = Cache::lock('excubia:first-run-setup', 10);
    $creation->get();

    try {
        expect(fn () => $this->artisan('excubia:setup-link')->run())->toThrow(LockTimeoutException::class);
    } finally {
        $creation->release();
    }
});

it('prints a setup link with the command, only while no user exists', function () {
    $this->artisan('excubia:setup-link')
        ->expectsOutputToContain(url('/setup').'#token=')
        ->assertSuccessful();

    User::factory()->create();

    $this->artisan('excubia:setup-link')->assertFailed();
});

it('redeems the Artisan setup link over HTTP after a fresh deployment', function () {
    $this->seed([PermissionSeeder::class, SystemProjectSeeder::class]);
    config(['cache.default' => 'database']);

    expect(Artisan::call('excubia:setup-link'))->toBe(0);
    [$setupUrl, $token] = explode('#token=', strtok(Artisan::output(), "\n"), 2);

    $this->withHeader('Sec-Fetch-Site', 'none');
    $csrfToken = Str::random(40);
    $this->withSession(['_token' => $csrfToken])->get($setupUrl)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/setup')->where('step', 'admin'));

    $input = setupAdminInput(['setup_token' => $token, '_token' => $csrfToken]);
    $this->post(route('setup.admin.store'), [...$input, 'setup_token' => 'invalid'])->assertForbidden();

    $this->post(route('setup.admin.store'), $input)->assertRedirect(route('dashboard'));

    $user = User::query()->sole();
    $this->assertAuthenticatedAs($user);
    // The owner's session opens the app itself, not the closed setup page.
    $this->get(route('dashboard'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('dashboard'));
    expect(app(EffectivePermissionResolver::class)->roleNamesFor($user))->toBe([RoleEnum::SuperAdmin->value])
        ->and(app(SetupTokenService::class)->isValid($token))->toBeFalse();
    $this->assertDatabaseHas('activity_log', ['event' => 'role-sync', 'organisation_id' => Organisation::DEFAULT_ID]);
    $this->assertDatabaseHas('activity_log', [
        'event' => 'roles_synced',
        'subject_type' => $user->getMorphClass(),
        'subject_id' => $user->getKey(),
    ]);

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/setup-closed'));

    auth()->logout();
    $this->post(route('setup.admin.store'), [...$input, '_token' => session()->token()])->assertForbidden();
});

it('verifies a setup link without consuming it', function (): void {
    $token = app(SetupTokenService::class)->issue();

    $this->postJson(route('setup.validate'), ['setup_token' => 'invalid'])->assertForbidden();
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertNoContent();

    $this->travel(61)->minutes();
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertForbidden();
});

it('creates the first admin as super-admin, logs them in and shows setup-closed afterwards', function (array $organisationInput, string $expectedName): void {
    config(['app.name' => 'Instance Studio']);
    $this->post(route('setup.admin.store'), setupAdminInput($organisationInput))
        ->assertRedirect(route('dashboard'));

    $user = User::query()->sole();

    expect($user->email)->toBe('ada@example.com')
        ->and(app(EffectivePermissionResolver::class)->isSuperAdmin($user))->toBeTrue()
        ->and($user->groups()->where('is_instance', true)->exists())->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->is_active)->toBeTrue();
    $this->assertAuthenticatedAs($user);
    $this->assertDatabaseHas('organisations', ['id' => Organisation::DEFAULT_ID, 'name' => $expectedName]);
    $this->assertDatabaseCount('organisations', 1);

    $this->get(route('setup.show'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/setup-closed'));
})->with([
    'custom name' => [['organisation_name' => 'First Studio'], 'First Studio'],
    'blank name' => [['organisation_name' => ''], 'Instance Studio'],
    'whitespace name' => [['organisation_name' => '   '], 'Instance Studio'],
    'omitted name' => [[], 'Instance Studio'],
]);

it('validates the admin step', function () {
    $this->post(route('setup.admin.store'), setupAdminInput(['email' => 'not-an-email', 'password_confirmation' => 'other']))
        ->assertSessionHasErrors(['email', 'password']);

    expect(User::query()->exists())->toBeFalse();
});

it('rejects a context word in the first admin password', function () {
    $this->postJson(route('setup.admin.store'), setupAdminInput([
        'password' => 'Lovelace-2026-2027!',
        'password_confirmation' => 'Lovelace-2026-2027!',
    ]))->assertUnprocessable()
        ->assertJsonPath('errors.password.0', __('access::passwords.context_specific'));

    expect(User::query()->exists())->toBeFalse();
});

it('locks the admin step once a user exists', function () {
    User::factory()->create();

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/setup-closed'));
    $this->post(route('setup.admin.store'), setupAdminInput(['email' => 'mallory@example.com']))->assertForbidden();

    expect(User::query()->where('email', 'mallory@example.com')->exists())->toBeFalse();
});

it('shows setup-closed when a user exists even without a non-system project', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(SystemProjectSeeder::class);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    expect(Project::query()->where('is_system', false)->exists())->toBeFalse();

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/setup-closed'));
});

it('has no setup project store route; first projects use the normal Projects flow', function () {
    expect(fn (): string => route('setup.project.store'))
        ->toThrow(RouteNotFoundException::class);
});

it('uses the forwarded scheme only behind a trusted proxy', function () {
    $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'excubia.example.com'];

    $this->get(route('setup.show'), $headers)
        ->assertInertia(fn (Assert $page) => $page->where('step', 'admin'));
    expect(url('/'))->toStartWith('http://');

    config(['excubia.trusted_proxies' => '127.0.0.1']);
    (fn () => $this->configureTrustedProxies())->call(new AppServiceProvider(app()));

    try {
        $this->get(route('setup.show'), $headers);
        expect(url('/'))->toBe('https://excubia.example.com');
    } finally {
        TrustProxies::flushState();
    }
});
