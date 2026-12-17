<?php

declare(strict_types=1);

use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\User;
use App\Services\StepUp\StepUpActionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Data\StepUpFactorsData;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\Enums\StepUpRequirementEnum;
use Qiick\Access\StepUp\StepUpMethodPolicy;
use Qiick\Access\StepUp\StepUpService;

require_once __DIR__.'/../../Support/IdentityConfirmation.php';

it('requires a method-bearing confirmation for security and sessions at the five-minute boundary', function () {
    $this->freezeSecond();
    signInForConfirmation($this, User::factory()->create());
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    $this->getJson(route('browser-sessions.index'))->assertStatus(423);
    identityProof($this, 'recent');
    $this->get(route('security.edit'))->assertOk();
    $this->travel(299)->seconds();
    $this->get(route('browser-sessions.index'))->assertOk();
    $this->travel(1)->seconds();
    $this->getJson(route('browser-sessions.index'))->assertStatus(423);
});

it('shows the session termination offer after a verified password change without extending confirmation', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    identityProof($this, 'recent');
    $security = route('security.edit');
    $draft = ['current_password' => 'password', 'password' => 'changed-passphrase', 'password_confirmation' => 'changed-passphrase'];
    $url = route('user-password.update');

    $context = $this->putJson($url, $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $this->from($security)->put($url, $draft, [RequireIdentityConfirmationMiddleware::PROOF => $proof])
        ->assertRedirect($security);
    $this->get($security)->assertOk()->assertInertia(fn ($page) => $page->whereType('sessionTerminationOfferKey', 'integer'));
    $this->getJson(route('browser-sessions.index'))->assertStatus(423);
    $this->getJson($security)->assertStatus(423);

    $this->from($security)->delete(route('security.dismiss-browser-session-termination-offer'))->assertRedirect($security);
    $this->get($security)->assertOk()->assertInertia(fn ($page) => $page->where('sessionTerminationOfferKey', null));
    $this->getJson($security)->assertStatus(423);
});

it('binds a password-only proof to one email change and preserves profile-only edits', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $url = route('profile.update');
    $draft = [
        'first_name' => 'Updated', 'last_name' => 'Name', 'email' => 'new@example.test',
        'username' => 'updated', 'locale' => 'en', 'timezone' => 'UTC',
    ];
    $this->patch($url, [...$draft, 'email' => $user->email])->assertRedirect();
    $context = $this->patchJson($url, $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $headers = [RequireIdentityConfirmationMiddleware::PROOF => $proof];

    $this->patchJson($url, [...$draft, 'email' => 'different@example.test'], $headers)->assertStatus(423);
    $this->patch($url, $draft, $headers)->assertRedirect(route('profile.edit'));
    expect($user->fresh()->email)->toBe('new@example.test');
    $this->patchJson($url, [...$draft, 'email' => 'third@example.test'], $headers)->assertStatus(423);
});

it('binds confirmation to the content of any file included in the submitted draft', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $draft = [
        'first_name' => 'Updated', 'last_name' => 'Name', 'email' => 'new@example.test',
        'username' => 'updated', 'locale' => 'en', 'timezone' => 'UTC',
    ];
    $url = route('profile.update');
    $json = ['Accept' => 'application/json'];
    $original = [...$draft, 'attachment' => UploadedFile::fake()->createWithContent('attachment.txt', 'original')];
    $context = $this->patch($url, $original, $json)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];
    $changed = [...$draft, 'attachment' => UploadedFile::fake()->createWithContent('attachment.txt', 'changed')];

    $this->patch($url, $changed, [...$json, RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertStatus(423);
    expect($user->fresh()->email)->toBe($user->email);
    $this->patch($url, $original, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect(route('profile.edit'));
    expect($user->fresh()->email)->toBe($draft['email']);
});

it('requires the typed name and removes a password-only account with the matching proof', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);

    $url = route('profile.destroy');
    $context = $this->deleteJson($url)->assertStatus(423)->assertJsonPath('typed_name', $user->name)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password', 'typed_name' => 'Wrong name'])->assertUnprocessable();
    $proof = identityProof($this, $context, credentials: ['password' => 'password', 'typed_name' => $user->name])['proof'];
    $this->delete($url, ['typed_name' => $user->name], [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertRedirect('/');
    expect(User::withTrashed()->findOrFail($user->id)->trashed())->toBeTrue();
});

it('never offers a password alone for a passkey holder changing email, deleting their account or removing a passkey', function () {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    signInForConfirmation($this, $user);

    $emailContext = $this->patchJson(route('profile.update'), ['email' => 'other@example.test'])->assertStatus(423)->json('context');
    $deleteContext = $this->deleteJson(route('profile.destroy'))->assertStatus(423)->json('context');
    $passkeyContext = $this->deleteJson(route('passkey.destroy', $passkey))->assertStatus(423)->json('context');

    foreach ([$emailContext, $deleteContext, $passkeyContext] as $context) {
        $this->postJson(route('access.step-up.begin'), ['context' => $context])->assertOk()->assertExactJson(['methods' => ['passkey']]);
        $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    }
});

it('denies protected writes and confirmation discovery during impersonation', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $this->withSession(['impersonated_by' => User::factory()->create()->id]);

    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])->assertForbidden();
    $this->getJson(route('security.edit'))->assertForbidden();
    $this->patchJson(route('profile.update'), ['email' => 'other@example.test'])->assertForbidden();
});

it('claims a saved code only once and returns a replacement proof rather than a reusable confirmation', function () {
    $user = User::factory()->create();
    $user->passkeys()->create(['name' => 'Lost', 'credential_id' => 'lost-passkey', 'credential' => []]);
    app(GenerateNewRecoveryCodes::class)($user);
    $code = $user->recoveryCodes()[0];
    signInForConfirmation($this, $user);
    $context = $this->postJson(route('passkey.store'), ['name' => 'Replacement', 'replace_lost_passkey' => true])
        ->assertStatus(423)->json('context');
    $confirmation = identityProof($this, $context, 'recovery_code', ['code' => $code]);
    $next = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'recovery_code'])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $next, 'code' => $code])->assertUnprocessable();
    $this->getJson(route('security.edit'))->assertStatus(423);
    $this->deleteJson(route('profile.destroy'), headers: [RequireIdentityConfirmationMiddleware::PROOF => $confirmation['proof']])->assertStatus(423);
});

it('allows lost-passkey recovery for an SSO-linked account with confirmed TOTP and no usable local password', function () {
    $factors = new StepUpFactorsData('fixture', false, true, ['lost-passkey'], issuer: 'https://identity.example.test', subject: 'account', hasRecoveryCode: true);
    expect((new StepUpMethodPolicy)->methods(StepUpRequirementEnum::ReplacePasskey, $factors))
        ->toContain(StepUpMethodEnum::RecoveryCode);
})->todo('Pending Laravel Access release with the confirmed-TOTP lost-passkey recovery correction');

it('mounts confirmation on every audited named route', function () {
    foreach (StepUpActionService::PROTECTED as $name) {
        expect(Route::getRoutes()->getByName($name)?->middleware())->toContain(RequireIdentityConfirmationMiddleware::class);
    }
});

it('claims an authenticator code across login and step-up for its entire accepted window', function () {
    $this->freezeSecond();
    $secret = 'JBSWY3DPEHPK3PXP';
    $user = User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ]);
    signInForConfirmation($this, $user);
    $code = (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30));

    identityProof($this, 'recent', 'totp', ['code' => $code]);
    $stepUp = app(StepUpService::class);
    expect($stepUp->verifySignInTotp(request(), $user, $code))->toBeFalse();
});

it('refuses a password proof after a new passkey changes the account assurance floor', function () {
    $user = User::factory()->create();
    signInForConfirmation($this, $user);
    $url = route('profile.update');
    $draft = ['email' => 'new@example.test'];
    $context = $this->patchJson($url, $draft)->assertStatus(423)->json('context');
    $proof = identityProof($this, $context)['proof'];

    $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'new-passkey', 'credential' => []]);
    $this->patchJson($url, $draft, [RequireIdentityConfirmationMiddleware::PROOF => $proof])->assertStatus(423);
    expect($user->fresh()->email)->toBe($user->email);
});
