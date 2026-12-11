<?php

declare(strict_types=1);

use App\Actions\CreateUserAction;
use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** The algorithm of the stored hash, read past the `hashed` cast. */
function storedPasswordAlgorithm(User $user): ?string
{
    $hash = DB::table('users')->where('id', $user->id)->value('password');

    return password_get_info((string) $hash)['algoName'];
}

it('moves a legacy bcrypt hash to Argon2id at the next password sign-in', function () {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('legacy passphrase', PASSWORD_BCRYPT)]);

    $this->post(route('login'), ['email' => $user->email, 'password' => 'legacy passphrase'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user);
    expect(storedPasswordAlgorithm($user))->toBe('argon2id')
        ->and(Hash::check('legacy passphrase', $user->refresh()->password))->toBeTrue();
});

it('leaves a legacy bcrypt hash alone after a failed sign-in', function () {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('legacy passphrase', PASSWORD_BCRYPT)]);

    $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong passphrase'])
        ->assertSessionHasErrors();

    $this->assertGuest();
    expect(storedPasswordAlgorithm($user))->toBe('bcrypt');
});

it('stores a changed password as Argon2id', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('security.edit'))->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'chestnut moon flowers',
        'password_confirmation' => 'chestnut moon flowers',
    ])->assertSessionHasNoErrors();

    expect(storedPasswordAlgorithm($user))->toBe('argon2id');
});

it('validates and hashes the password of a user created outside a form request', function () {
    $this->seed(PermissionSeeder::class);
    $createUser = app(CreateUserAction::class);

    expect(fn () => $createUser->execute(null, 'Short', null, 'short@example.com', null, 'too short', [RoleEnum::Reader->value]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $createUser->execute(null, 'Hash', null, 'hash@example.com', null, Hash::make('chestnut moon flowers'), [RoleEnum::Reader->value]))
        ->toThrow(ValidationException::class);

    $user = $createUser->execute(null, 'Long', null, 'long@example.com', null, 'chestnut moon flowers', [RoleEnum::Reader->value]);

    expect(User::query()->count())->toBe(1)
        ->and(storedPasswordAlgorithm($user))->toBe('argon2id')
        ->and(Hash::check('chestnut moon flowers', $user->password))->toBeTrue();
});

it('stops a legacy sign-in whose rehash would overwrite a password reset committed meanwhile', function () {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('legacy passphrase', PASSWORD_BCRYPT)]);
    $resetHash = Hash::make('the reset passphrase');
    // The reset commits right after the sign-in read the account, so the hash it verifies is stale.
    $isReset = false;
    DB::listen(function (QueryExecuted $query) use ($user, $resetHash, &$isReset): void {
        if (! $isReset && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"users"') && str_contains($query->sql, '"email"')) {
            $isReset = true;
            DB::table('users')->where('id', $user->id)->update(['password' => $resetHash]);
        }
    });

    $this->post(route('login'), ['email' => $user->email, 'password' => 'legacy passphrase'])
        ->assertSessionHasErrors();

    $this->assertGuest();
    expect(DB::table('users')->where('id', $user->id)->value('password'))->toBe($resetHash);
});
