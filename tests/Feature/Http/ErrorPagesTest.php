<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;

/**
 * The qiick error pages (#423): browser requests get `errors/error-page` with the app shell's
 * shared props; JSON keeps Laravel's errors.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);

    Route::middleware('web')->get('/__error/{status}', fn (int $status) => abort($status, headers: $status === 503 ? ['Retry-After' => '60'] : []));
    Route::middleware('web')->post('/__error/{status}', fn (int $status) => abort($status));
});

it('renders the error page with the shared props for each status', function (int $status) {
    config(['app.debug' => false]);
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $this->get("/__error/{$status}")
        ->assertStatus($status)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', $status)
            ->has('auth.user'));
})->with([403, 404, 500, 503]);

it('renders a missing route-bound project inside the app shell', function () {
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $this->get('/projects/does-not-exist')
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error-page')->has('auth.user'));
});

it('renders the page without the app shell for guests', function () {
    $this->get('/__error/404')
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error-page')->where('auth.user', null));
});

it('localizes an unmatched URL from the preference cookie in the guest layout', function (string $locale, bool $isSignedIn) {
    if ($isSignedIn) {
        $this->actingAs(User::factory()->create(['locale' => $locale]));
    }

    $this->withUnencryptedCookie('locale', $locale)
        ->get('/round-three-unmatched')
        ->assertNotFound()
        ->assertSee('lang="'.$locale.'"', false)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('locale', $locale)
            ->missing('auth.user'));
})->with(['it', 'de'])->with([true, false]);

it('ignores an unsupported preference on an unmatched URL', function () {
    $this->withUnencryptedCookie('locale', 'unsupported')
        ->get('/round-three-unmatched')
        ->assertNotFound()
        ->assertSee('lang="en"', false)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('locale', 'en'));
});

it('sends guests on a signed-in route to the login before any 404', function () {
    $this->get('/projects/does-not-exist')->assertRedirect(route('login'));
});

it('keeps JSON errors for JSON requests', function () {
    $this->actingAs(User::factory()->create());

    $this->getJson('/__error/404')->assertNotFound()->assertJsonStructure(['message']);
});

it('keeps the debug page for a 500 in debug mode', function () {
    config(['app.debug' => true]);
    $this->actingAs(User::factory()->create());

    expect($this->get('/__error/500')->assertStatus(500)->headers->get('X-Inertia'))->toBeNull()
        ->and($this->get('/__error/500')->getContent())->not->toContain('errors/error-page');
});

it('sends an expired session back with a toast, never to a foreign page', function () {
    $this->actingAs(User::factory()->create());

    $this->from('/projects')->post('/__error/419')->assertStatus(303)->assertRedirect('/projects');
    $this->from('https://evil.example/phish')->post('/__error/419')->assertRedirect(route('dashboard'));
    $this->from(str_replace('://'.request()->getHost(), '://'.request()->getHost().':8080', url('/projects')))
        ->post('/__error/419')->assertRedirect(route('dashboard'));
});

it('sends a guest with an expired session straight to sign-in with the toast and a same-site intended page', function (string $referer, ?string $intended) {
    $referer = str_replace('{app}', rtrim(url('/'), '/'), $referer);

    $this->withHeaders(['Referer' => $referer])->post('/__error/419')
        ->assertStatus(303)
        ->assertRedirect(route('login'));
    expect(session('url.intended'))->toBe($intended === null ? null : str_replace('{app}', rtrim(url('/'), '/'), $intended));
    expect(session(SessionKey::FLASH_DATA.'.toast.message'))->toBe('Your session expired. Please try again.');
})->with([
    'foreign referer' => ['https://evil.example/phish', null],
    'other port' => ['{app}:8080/projects', null],
    'protected page' => ['{app}/projects', '{app}/projects'],
]);

it('sends a failed action back to its page instead of rendering the action URL', function () {
    config(['app.debug' => false]);
    $this->actingAs(User::factory()->create());

    $this->from('/projects')->post('/__error/500')->assertRedirect('/projects');
});

it('keeps the Retry-After header of a 503 and varies on X-Inertia', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/__error/503')->assertStatus(503)->assertHeader('Retry-After', '60')->assertHeader('Vary', 'X-Inertia');
});

it('names the html type of an unmatched URL, which is sent with nosniff', function () {
    $this->get('/no-such-page')
        ->assertNotFound()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8');
});

it('never leaks shared props of one request into the next request in the same process', function (string $firstUrl, int $firstStatus) {
    // Without a session the error page shares nothing, so it shows whatever the previous request left behind.
    Route::get('/__test/without-session', static fn () => abort(503));
    Route::middleware('web')->get('/__test/forbidden-page', static fn () => abort(403));
    $user = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);

    $this->actingAs($user)->get($firstUrl)->assertStatus($firstStatus)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.user.email', $user->email)->etc());

    expect(Inertia::getShared())->toBe([]);

    $this->get('/__test/without-session')->assertStatus(503)
        ->assertDontSee($user->email)
        ->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error-page')->missing('auth')->missing('flash'));
})->with([
    'after an error page' => ['/__test/forbidden-page', 403],
    'after a normal page' => ['/dashboard', 200],
]);

it('gives an Inertia request the error page for every error status, never the raw modal', function () {
    config(['app.debug' => false]);
    Route::middleware('web')->get('/__error-broken-shared-props', function (): never {
        // A shared prop that fails while the page renders, as when the database is down.
        Inertia::share('broken', fn () => throw new RuntimeException('database down'));
        abort(403);
    });
    $inertia = [
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
    ];
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $this->get('/__error/405', $inertia)
        ->assertStatus(405)
        ->assertJsonPath('component', 'errors/error-page')
        ->assertJsonPath('props.status', 404);
    $this->get('/__error/429', $inertia)
        ->assertTooManyRequests()
        ->assertJsonPath('component', 'errors/error-page')
        ->assertJsonPath('props.status', 503);
    $this->get('/__error-broken-shared-props', $inertia)
        ->assertForbidden()
        ->assertJsonPath('component', 'errors/error-page')
        ->assertJsonMissingPath('props.auth')
        ->assertJsonMissingPath('props.broken');
});

it('never carries or uses up session flash such as a new API key', function () {
    config(['app.debug' => false]);
    Route::middleware('web')->post('/__error-issue-key', function () {
        Inertia::flash(['plain_text_api_key' => 'exc_private_key_value']);

        return redirect('/__error/403');
    });
    Route::middleware('web')->get('/__error-broken-keys', function (): never {
        Inertia::share('broken', fn () => throw new RuntimeException('database down'));
        abort(503);
    });
    Route::middleware('web')->get('/__error-recovered', fn () => Inertia::render('errors/error-page', ['status' => 404]));
    Route::middleware('web')->post('/__error-invalid-form', fn () => back()->withErrors(['name' => 'Enter a name.']));
    $inertia = [
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
    ];
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $this->post('/__error-issue-key', [], $inertia)->assertRedirect('/__error/403');
    foreach (['/__error/403', '/__error-broken-keys'] as $url) {
        $this->get($url, $inertia)->assertJsonPath('component', 'errors/error-page')
            ->assertJsonMissingPath('flash.plain_text_api_key')->assertDontSee('exc_private_key_value');
    }
    // Shown once, on the page it was meant for.
    $this->get('/__error-recovered', $inertia)->assertJsonPath('flash.plain_text_api_key', 'exc_private_key_value');
    $this->get('/__error-recovered', $inertia)->assertJsonMissingPath('flash.plain_text_api_key');

    // Validation errors reach the error page once and are not renewed by it.
    $this->from('/__error/403')->post('/__error-invalid-form', [], $inertia)->assertRedirect('/__error/403');
    $this->get('/__error/403', $inertia)->assertForbidden()->assertJsonPath('props.errors.name', 'Enter a name.');
    $this->get('/__error-recovered', $inertia)->assertJsonPath('props.errors', fn (mixed $errors): bool => empty($errors));
});

it('keeps the status of a failed Inertia change and offers the retry only to a page visit', function () {
    config(['app.debug' => false]);
    Route::middleware('web')->get('/__error-moved', fn () => abort(409, headers: ['X-Inertia-Location' => '/elsewhere']));
    Route::middleware('web')->get('/__error-get-only', fn () => 'ok');
    // The data export's own 429 page, also when its shared props fail.
    Route::middleware('web')->get('/__error-export-broken', function (): never {
        Inertia::share('broken', fn () => throw new RuntimeException('database down'));
        abort(429, headers: ['Retry-After' => '120']);
    })->name('profile.export');
    $inertia = [
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
    ];
    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value));

    $this->get('/__error/500', $inertia)->assertInternalServerError()->assertJsonPath('props.isRetryable', true);
    $this->post('/__error/500', [], $inertia)->assertInternalServerError()
        ->assertJsonPath('component', 'errors/error-page')->assertJsonPath('props.isRetryable', false);
    $this->call('HEAD', '/__error/503')->assertStatus(503);
    $this->get('/__error-moved', $inertia)->assertStatus(409)->assertHeader('X-Inertia-Location', '/elsewhere');
    $this->post('/__error-get-only', [], $inertia)->assertStatus(405)->assertHeader('Allow')
        ->assertJsonPath('component', 'errors/error-page');
    $this->get('/__error-export-broken', $inertia)->assertTooManyRequests()
        ->assertJsonPath('props.status', 429)->assertJsonPath('props.retryAfterSeconds', 120);
    // A bare /api path keeps Laravel's own answer.
    $this->get('/api', $inertia)->assertHeaderMissing('X-Inertia');
});

it('keeps rate-limit headers on any status and gives an Inertia forgot-password form the real 429', function () {
    config(['app.debug' => false]);
    $limits = ['Retry-After' => '60', 'X-RateLimit-Limit' => '5', 'X-RateLimit-Remaining' => '0'];
    Route::middleware('web')->get('/__error-limited-503', fn () => abort(503, headers: $limits));
    // Stands in for the throttled forgot-password route (#472).
    Route::middleware('web')->post('/__error-forgot', fn () => abort(429, headers: $limits))->name('password.email');
    $inertia = [
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'text/html, application/xhtml+xml',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
    ];

    $this->actingAs(assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value))
        ->get('/__error-limited-503', $inertia)->assertStatus(503)
        ->assertHeader('Retry-After', '60')->assertHeader('X-RateLimit-Limit', '5')->assertHeader('X-RateLimit-Remaining', '0');
    auth()->logout();

    $this->post('/__error-forgot', [], $inertia)->assertTooManyRequests()
        ->assertJsonPath('component', 'errors/error-page')
        ->assertHeader('Retry-After', '60')->assertHeader('X-RateLimit-Remaining', '0');
    // A full-page form stays on its page with a toast.
    $this->from('/forgot-password')->post('/__error-forgot')->assertStatus(303)->assertRedirect('/forgot-password');
});
