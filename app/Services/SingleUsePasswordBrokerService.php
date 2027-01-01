<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Timebox;
use LogicException;
use SensitiveParameter;

/**
 * Commits reset-token redemption and the password change together.
 */
final class SingleUsePasswordBrokerService extends PasswordBroker
{
    public function __construct(
        private readonly DatabaseTokenRepository $tokenRepository,
        UserProvider $users,
        Dispatcher $events,
        int $timeboxDuration,
        private readonly string $tokenTable,
        private readonly int $expiresInMinutes,
    ) {
        parent::__construct($tokenRepository, $users, $events, timeboxDuration: $timeboxDuration);
    }

    /**
     * A reset link is account recovery and requires prior proof of the current mailbox.
     *
     * @param  array<string, mixed>  $credentials
     */
    public function getUser(#[SensitiveParameter] array $credentials): ?User
    {
        $user = parent::getUser($credentials);

        return $user instanceof User && $user->hasVerifiedEmail() ? $user : null;
    }

    /**
     * Consume the verified row before invoking the password update callback.
     *
     * @param  array<string, mixed>  $credentials
     */
    public function reset(#[SensitiveParameter] array $credentials, Closure $callback): string
    {
        return $this->timebox->call(function (Timebox $timebox) use ($credentials, $callback): string {
            $user = $this->getUser($credentials);

            if ($user === null) {
                return self::INVALID_USER;
            }

            $connection = $this->tokenRepository->getConnection();

            if ($user->getConnection() !== $connection) {
                throw new LogicException('Password reset and token redemption require the same database connection.');
            }

            $email = $user->getEmailForPasswordReset();
            $record = $connection->table($this->tokenTable)->useWritePdo()->where('email', $email)->first(['token', 'created_at']);
            $token = $credentials['token'] ?? null;

            if ($record === null || ! is_string($token)
                || Carbon::parse($record->created_at)->addMinutes($this->expiresInMinutes)->isPast()
                || ! $this->tokenRepository->getHasher()->check($token, $record->token)) {
                return self::INVALID_TOKEN;
            }

            $status = $connection->transaction(function () use ($connection, $email, $record, $callback, $user, $credentials): string {
                // Serialize with an admin email change and recheck the mailbox on the current row.
                $lockedUser = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();
                if ($lockedUser === null || $lockedUser->email !== $email || ! $lockedUser->hasVerifiedEmail()) {
                    return self::INVALID_USER;
                }

                // Claim the exact row that was verified. A replacement token belongs to a later request.
                $deleted = $connection->table($this->tokenTable)
                    ->where('email', $email)
                    ->where('token', $record->token)
                    ->delete();

                if ($deleted !== 1) {
                    return self::INVALID_TOKEN;
                }

                $callback($lockedUser, $credentials['password']);

                return self::PASSWORD_RESET;
            });

            if ($status === self::PASSWORD_RESET) {
                $timebox->returnEarly();
            }

            return $status;
        }, $this->timeboxDuration);
    }
}
