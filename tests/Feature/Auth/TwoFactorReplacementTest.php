<?php

declare(strict_types=1);

use App\Actions\RegisterBrowserSessionAction;
use App\Enums\ActivityEventEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\Activity;
use App\Models\BrowserSession;
use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

const REPLACED_SECRET = 'JBSWY3DPEHPK3PXP';

function replacementUser(): User
{
    return User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt(REPLACED_SECRET),
        'two_factor_confirmed_at' => now()->subDay(),
    ]);
}

function startReplacement(TestCase $test): void
{
    $draft = ['force' => true];
    $context = $test->postJson(route('two-factor.enable'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($test, $context, 'password_and_totp', [
        'password' => 'password', 'code' => (new Google2FA)->getCurrentOtp(REPLACED_SECRET),
    ])['proof'];
    $test->post(route('two-factor.enable'), $draft, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect();
}

function storedSecret(User $user): string
{
    return Fortify::currentEncrypter()->decrypt((string) $user->fresh()?->two_factor_secret);
}

it('keeps the old authenticator until the replacement is verified, then ends the other browsers', function (): void {
    $this->freezeSecond();
    Notification::fake();
    $user = replacementUser();
    $confirmedAt = $user->two_factor_confirmed_at;
    $other = app(RegisterBrowserSessionAction::class)->execute($user->id, now(), null, null, false);
    $current = app(RegisterBrowserSessionAction::class)->execute($user->id, now(), null, null, false);
    signInForConfirmation($this, $user, $current);

    startReplacement($this);

    // Nothing is saved yet: the authenticator app in use still signs in.
    expect(storedSecret($user))->toBe(REPLACED_SECRET)
        ->and($user->fresh()->two_factor_confirmed_at?->equalTo($confirmedAt))->toBeTrue();
    Notification::assertNothingSentTo($user);
    $secret = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
    expect($secret)->toBeString()->not->toBe(REPLACED_SECRET);
    expect($this->getJson(route('two-factor.qr-code'))->assertOk()->json('url'))->toContain('secret='.$secret);

    $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp(REPLACED_SECRET)])
        ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code');
    expect(storedSecret($user))->toBe(REPLACED_SECRET)->and($other->fresh()->revoked_at)->toBeNull();

    $code = (new Google2FA)->getCurrentOtp($secret);
    $this->post(route('two-factor.confirm'), ['code' => $code])->assertRedirect()->assertSessionHasNoErrors()
        ->assertSessionMissing('identity_confirmation.totp_enrollment');

    expect(storedSecret($user))->toBe($secret)
        ->and($other->fresh()->revoked_at)->not->toBeNull()
        ->and($current->fresh()->revoked_at)->toBeNull()
        ->and(BrowserSession::query()->where('user_id', $user->id)->usable()->count())->toBe(1);
    Notification::assertSentToTimes($user, AccountConfirmationChangedNotification::class, 1);
    $entry = Activity::query()->where('event', ActivityEventEnum::TwoFactorReplaced->value)->sole();
    expect($entry->subject?->is($user))->toBeTrue()->and($entry->properties->get('revoked_count'))->toBe(1);

    // The pending secret is forgotten: it is a credential again.
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);

    // The confirm code counts as a used TOTP code for confirmations too.
    $context = $this->deleteJson(route('two-factor.disable'))->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password_and_totp'])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password', 'code' => $code])
        ->assertJsonMissingPath('proof');
});

it('refuses to confirm an active authenticator without a replacement pending in this browser', function (): void {
    $user = replacementUser();
    signInForConfirmation($this, $user);
    $draft = ['code' => (new Google2FA)->getCurrentOtp(REPLACED_SECRET)];

    $context = $this->postJson(route('two-factor.confirm'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context, 'password_and_totp', ['password' => 'password', ...$draft])['proof'];
    $this->post(route('two-factor.confirm'), $draft, [RequireIdentityConfirmationMiddleware::PROOF => $proof])
        ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', ['code' => __('Start replacing the authenticator app again.')]);

    expect(storedSecret($user))->toBe(REPLACED_SECRET);
});

it('drops a pending replacement once the confirmed authenticator changed', function (): void {
    $user = replacementUser();
    signInForConfirmation($this, $user);
    startReplacement($this);
    $this->getJson(route('two-factor.secret-key'))->assertOk();

    $user->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('KRSXG5CTMVRXEZLU')])->save();

    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
    $this->postJson(route('two-factor.confirm'), ['code' => '000000'])->assertStatus(423);
});

it('claims the first code of a confirmed enrollment after the proof is saved', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create(['two_factor_secret' => Fortify::currentEncrypter()->encrypt(REPLACED_SECRET)]);
    signInForConfirmation($this, $user);
    $draft = ['code' => (new Google2FA)->getCurrentOtp(REPLACED_SECRET)];

    // No enrollment started in this browser: the confirm itself needs a proof.
    $context = $this->postJson(route('two-factor.confirm'), $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $this->post(route('two-factor.confirm'), $draft, [RequireIdentityConfirmationMiddleware::PROOF => $proof])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($user->fresh()->two_factor_confirmed_at)->not->toBeNull();

    $context = $this->deleteJson(route('two-factor.disable'))->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password_and_totp'])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password', ...$draft])
        ->assertJsonMissingPath('proof');
});

/** The code at the test clock, which travel() moves and Google2FA's own clock does not. */
function codeAt(string $secret): string
{
    return (new Google2FA)->oathTotp($secret, intdiv(now()->unix(), 30));
}

/** A two-factor sign-in challenge in another browser: whether it accepts the code. */
function challengeAccepts(TestCase $test, User $user, string $code, string $browser): bool
{
    $cookie = config()->string('session.cookie');
    $test->flushSession();
    app('auth')->forgetGuards();
    $test->withCookie($cookie, Str::random(40))->withSession(['login.id' => $user->id]);

    $isAccepted = $test->post(route('two-factor.login.store'), ['code' => $code])->isRedirect(route('dashboard'));
    expect(auth('web')->check())->toBe($isAccepted);

    // Back to the browser that is replacing the authenticator app.
    $test->flushSession();
    app('auth')->forgetGuards();
    $test->withCookie($cookie, $browser);

    return $isAccepted;
}

it('signs in with the old authenticator while the replacement is pending, and only with the new one after', function (): void {
    $this->freezeSecond();
    $user = replacementUser();
    signInForConfirmation($this, $user);
    startReplacement($this);
    $secret = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
    $browser = app('session.store')->getId();
    // The proof used the old app's current code: move to a fresh time step.
    $this->travel(31)->seconds();

    expect(challengeAccepts($this, $user, '000000', $browser))->toBeFalse()
        ->and(challengeAccepts($this, $user, codeAt($secret), $browser))->toBeFalse()
        ->and(challengeAccepts($this, $user, codeAt(REPLACED_SECRET), $browser))->toBeTrue();

    $this->post(route('two-factor.confirm'), ['code' => codeAt($secret)])->assertRedirect()->assertSessionHasNoErrors();
    expect(storedSecret($user))->toBe($secret);
    // The confirm code is claimed: the new app signs in from its next code.
    $this->travel(31)->seconds();

    expect(challengeAccepts($this, $user, codeAt(REPLACED_SECRET), $browser))->toBeFalse()
        ->and(challengeAccepts($this, $user, codeAt($secret), $browser))->toBeTrue();
});
