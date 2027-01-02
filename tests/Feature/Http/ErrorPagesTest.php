<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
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

    $this->from('/projects')->post('/__error/419')->assertRedirect('/projects');
    $this->from('https://evil.example/phish')->post('/__error/419')->assertRedirect(route('dashboard'));
});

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
