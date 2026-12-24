<?php

declare(strict_types=1);

use App\Actions\DeletePasskeyAction;
use App\Actions\DeleteUserAction;
use App\Actions\DisableTwoFactorAuthenticationAction;
use App\Actions\UpdateUserAction;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Validation\ValidationException;
use Qiick\Oidc\Models\UserIdentity;

/*
 * While SSO-only mode is on, one super-admin must stay able to sign in without the identity
 * provider: with a password and TOTP, or with a passkey.
 */

const BREAK_GLASS_ISSUER = 'https://idp.example.com/realms/test';

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    // Another super-admin remains, but signs in through SSO only.
    $this->actor = assignTestRole(User::factory()->create(), RoleEnum::SuperAdmin->value);
});

function setSsoOnly(bool $isOn): void
{
    app(SettingsRepositoryService::class)->save([
        'oidc_enabled' => true, 'oidc_issuer' => BREAK_GLASS_ISSUER, 'oidc_client_id' => 'app', 'oidc_client_secret' => 'secret', 'oidc_only' => $isOn,
    ]);
}

function breakGlassAdmin(bool $hasPasskey = false): User
{
    $user = assignTestRole(($hasPasskey ? User::factory() : User::factory()->withTwoFactor())->create(), RoleEnum::SuperAdmin->value);
    UserIdentity::query()->create(['user_id' => $user->id, 'issuer' => BREAK_GLASS_ISSUER, 'subject' => 'sub-'.$user->id]);

    if ($hasPasskey) {
        $user->passkeys()->create(['name' => 'Key', 'credential_id' => 'key-'.$user->id, 'credential' => []]);
    }

    return $user;
}

function saveAccount(User $actor, User $user, RoleEnum $role, bool $isActive): void
{
    app(UpdateUserAction::class)->execute($actor, $user, 'Changed', null, $user->email, $user->username, null, [$role->value], $isActive);
}

dataset('changes', [
    'deactivate' => [false, fn (User $actor, User $user) => saveAccount($actor, $user, RoleEnum::SuperAdmin, false)],
    'demote' => [false, fn (User $actor, User $user) => saveAccount($actor, $user, RoleEnum::Admin, true)],
    'delete' => [false, fn (User $actor, User $user) => app(DeleteUserAction::class)->execute($user, $actor)],
    'remove the authenticator app' => [false, fn (User $actor, User $user) => app(DisableTwoFactorAuthenticationAction::class)($user)],
    'remove the passkey' => [true, fn (User $actor, User $user) => app(DeletePasskeyAction::class)($user, $user->passkeys()->sole())],
]);

it('refuses to take away the last break-glass account in SSO-only mode', function (bool $hasPasskey, Closure $change): void {
    setSsoOnly(true);
    $user = breakGlassAdmin($hasPasskey);

    expect(fn () => $change($this->actor, $user))->toThrow(ValidationException::class, 'SSO-only mode needs an active super-admin');

    $stored = User::query()->findOrFail($user->id);
    expect($stored->is_active)->toBeTrue()
        ->and($stored->first_name)->not->toBe('Changed')
        ->and($stored->getRoleNames()->all())->toBe([RoleEnum::SuperAdmin->value])
        ->and($hasPasskey ? $stored->hasPasskeysEnabled() : $stored->hasEnabledTwoFactorAuthentication())->toBeTrue();
})->with('changes');

it('allows the change with another break-glass account or without SSO-only mode', function (bool $hasPasskey, Closure $change, bool $isSsoOnly): void {
    setSsoOnly($isSsoOnly);
    $user = breakGlassAdmin($hasPasskey);

    if ($isSsoOnly) {
        breakGlassAdmin();
    }

    $change($this->actor, $user);
})->with('changes')->with(['another account' => true, 'mode off' => false])->throwsNoExceptions();

it('still saves the last break-glass account while it stays one', function (): void {
    setSsoOnly(true);
    $user = breakGlassAdmin();

    saveAccount($this->actor, $user, RoleEnum::SuperAdmin, true);

    expect($user->fresh()->first_name)->toBe('Changed');
});
