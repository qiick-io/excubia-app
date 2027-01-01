<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passkeys\Passkeys;

it('sends guests to the login page', function (string $path) {
    $this->followingRedirects()
        ->get($path)
        ->assertInertia(fn (Assert $page) => $page->component('auth/login'));
})->with(['/', '/dashboard']);

it('requires a signed-in user for credential enrolment', function (string $routeName) {
    $this->postJson(route($routeName))->assertUnauthorized();

    $this->assertGuest();
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('passkeys', 0);
    $this->assertDatabaseCount('api_keys', 0);
})->with(['two-factor.enable', 'two-factor.confirm', 'passkey.store', 'api-keys.store']);

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

it('requires recent password confirmation to start passkey enrolment', function () {
    $user = User::factory()->create();

    signInForConfirmation($this, $user);
    $this->get(route('passkey.registration-options'))
        ->assertRedirect(route('password.confirm'));
    $this->post(route('password.confirm.store'), ['password' => 'password'])->assertSessionHasNoErrors();
    $this->getJson(route('passkey.registration-options'))->assertOk()
        ->assertJsonStructure(['options' => ['challenge', 'user' => ['id']]]);
});

it('creates a user from the CLI who can sign in and verify their email after setup is closed', function () {
    Notification::fake();
    User::factory()->create();

    $this->artisan('excubia:create-user')
        ->expectsQuestion('First name', 'Ada')
        ->expectsQuestion('Last name', 'Lovelace')
        ->expectsQuestion('Email', 'Ada@Example.com')
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->expectsChoice('Role', 'reader', ['admin', 'reader'])
        ->assertSuccessful();

    $user = User::query()->where('email', 'ada@example.com')->firstOrFail();

    expect($user->is_active)->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeFalse();

    $this->post(route('login.store'), [
        'email' => 'ada@example.com',
        'password' => 'correct-horse-battery',
    ])->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));

    $verification = Notification::sent($user, VerifyEmail::class)->sole();
    $this->get($verification->toMail($user)->actionUrl)
        ->assertRedirect(route('dashboard'));
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
    $this->get(route('dashboard'))->assertOk();
});

it('refuses a duplicate email from the CLI', function () {
    User::factory()->create(['email' => 'ada@example.com']);

    $this->artisan('excubia:create-user', ['--first-name' => 'Ada', '--last-name' => 'Lovelace', '--email' => 'ada@example.com'])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->expectsChoice('Role', 'reader', ['admin', 'reader'])
        ->assertFailed();

    expect(User::query()->count())->toBe(1);
});

it('refuses an inactive user with a password', function () {
    $user = User::factory()->inactive()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('refuses an inactive user with two-factor enabled', function () {
    $user = User::factory()->inactive()->withTwoFactor()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(session('login.id'))->toBeNull();
});

it('refuses an inactive user with a passkey', function () {
    $active = User::factory()->create();
    $inactive = User::factory()->inactive()->create();

    $passkeyFor = fn (User $user) => $user->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => 'credential-'.$user->id,
        'credential' => [],
    ]);

    expect(Passkeys::allowsLogin(new Request, $passkeyFor($active)))->toBeTrue()
        ->and(Passkeys::allowsLogin(new Request, $passkeyFor($inactive)))->toBeFalse();
});
