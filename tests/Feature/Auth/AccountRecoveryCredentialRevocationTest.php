<?php

declare(strict_types=1);

use App\Actions\RegisterBrowserSessionAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Models\ApiKey;
use App\Models\BrowserSession;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

/**
 * Account recovery revokes the person's own API keys, OAuth grants and other sign-ins, and
 * leaves other people's credentials alone.
 *
 * @return array{key: ApiKey, grant: ApiKey, otherKey: ApiKey}
 */
function recoveryCredentials(User $user): array
{
    $other = User::factory()->create();
    $credential = fn (User $owner, CredentialKindEnum $kind): ApiKey => ApiKey::factory()->create([
        'owner_id' => $owner->id,
        'organisation_id' => $owner->organisation_id,
        'credential_kind' => $kind->value,
        'oauth_client_id' => $kind === CredentialKindEnum::OauthGrant ? (string) Str::uuid() : null,
    ]);

    return [
        'key' => $credential($user, CredentialKindEnum::ApiKey),
        'grant' => $credential($user, CredentialKindEnum::OauthGrant),
        'otherKey' => $credential($other, CredentialKindEnum::ApiKey),
    ];
}

it('revokes the person’s API keys, OAuth grants and sign-ins when the password is reset by email link', function (): void {
    $user = User::factory()->create();
    $credentials = recoveryCredentials($user);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    expect(BrowserSession::query()->usable()->where('user_id', $user->id)->count())->toBe(1);
    auth()->guard('web')->logout();

    $this->post(route('password.update'), [
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => 'changed-password',
        'password_confirmation' => 'changed-password',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    expect($credentials['key']->fresh()->revocationReason())->toBe(ApiKeyRevocationReasonEnum::Security)
        ->and($credentials['grant']->fresh()->revoked_at)->not->toBeNull()
        ->and($credentials['otherKey']->fresh()->revoked_at)->toBeNull()
        ->and(BrowserSession::query()->usable()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('revokes the person’s API keys, OAuth grants and other sign-ins when a factor is restored after a recovery-code sign-in', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $credentials = recoveryCredentials($user);
    $otherBrowser = app(RegisterBrowserSessionAction::class)->execute($user->id, now(), null, null, false);
    signInWithSavedCode($this, $user);
    Notification::fake();

    $secret = $this->postJson(route('identity-confirmation.begin-recovered-totp'))->assertOk()->json('secret_key');
    $code = (new Google2FA)->oathTotp($secret, intdiv(now()->unix(), 30));
    $this->postJson(route('identity-confirmation.complete-recovered-totp'), ['code' => $code])->assertOk();

    expect($credentials['key']->fresh()->revocationReason())->toBe(ApiKeyRevocationReasonEnum::Security)
        ->and($credentials['grant']->fresh()->revoked_at)->not->toBeNull()
        ->and($credentials['otherKey']->fresh()->revoked_at)->toBeNull()
        ->and($otherBrowser->fresh()->revoked_at)->not->toBeNull()
        ->and(BrowserSession::query()->usable()->where('user_id', $user->id)->count())->toBe(1);
});

it('rolls the password reset back when the credential revocation fails', function (): void {
    $user = User::factory()->create();
    $credentials = recoveryCredentials($user);
    $this->mock(RevokeBrowserSessionsAction::class)->shouldReceive('execute')->once()->andThrow(new RuntimeException('Session storage unavailable'));

    $this->post(route('password.update'), [
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => 'changed-password',
        'password_confirmation' => 'changed-password',
    ])->assertServerError();

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue()
        ->and($credentials['key']->fresh()->revoked_at)->toBeNull();
});

it('rolls the factor restore back when the credential revocation fails, so the recovery can be retried', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $credentials = recoveryCredentials($user);
    signInWithSavedCode($this, $user);
    Notification::fake();
    $recoveryCodes = $user->fresh()->recoveryCodes();
    $secret = $this->postJson(route('identity-confirmation.begin-recovered-totp'))->assertOk()->json('secret_key');
    $code = (new Google2FA)->oathTotp($secret, intdiv(now()->unix(), 30));
    $this->mock(RevokeBrowserSessionsAction::class)->shouldReceive('execute')->once()->andThrow(new RuntimeException('Session storage unavailable'));

    $this->postJson(route('identity-confirmation.complete-recovered-totp'), ['code' => $code])->assertServerError();

    expect(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret))->toBe('JBSWY3DPEHPK3PXP')
        ->and($user->fresh()->recoveryCodes())->toBe($recoveryCodes)
        ->and($credentials['key']->fresh()->revoked_at)->toBeNull();
});
