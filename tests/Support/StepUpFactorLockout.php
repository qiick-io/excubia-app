<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Enums\StepUpMethodEnum;

const LOCKED_AUTHENTICATOR_FAILURES = 100;

/**
 * shortcut: Seed saturated counters in the worktree test database. Replace with a package fake
 * when available. The public flow reaches this state only after failures across many sessions.
 *
 * @return Closure(): list<int|null>
 */
function seedLockedStepUpFactors(User $user, StepUpMethodEnum ...$methods): Closure
{
    $accountKey = hash_hmac('sha256', (string) $user->id, Crypt::getKey());
    $stored = DB::table('access_step_up_states')->where('account_key', $accountKey);
    $read = static function () use ($stored): array {
        $payload = $stored->value('payload');

        return is_string($payload) ? Crypt::decrypt($payload) : [];
    };
    $state = $read();

    foreach ($methods as $method) {
        $state['factor:'.$method->value] = ['expires' => null, 'value' => LOCKED_AUTHENTICATOR_FAILURES];
    }

    $stored->updateOrInsert(['account_key' => $accountKey], ['payload' => Crypt::encrypt($state)]);

    return static function () use ($read, $methods): array {
        $state = $read();

        return array_map(static fn (StepUpMethodEnum $method): ?int => $state['factor:'.$method->value]['value'] ?? null, $methods);
    };
}
