<?php

declare(strict_types=1);

use App\Models\User;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\Testing\StepUpFixtureService;

const LOCKED_AUTHENTICATOR_FAILURES = 100;

/**
 * Seed saturated budgets for tests that exercise what happens after an authenticator locks.
 *
 * @return Closure(): list<int|null>
 */
function seedLockedStepUpFactors(User $user, StepUpMethodEnum ...$methods): Closure
{
    $fixtures = app(StepUpFixtureService::class);
    $userId = (string) $user->id;

    foreach ($methods as $method) {
        $fixtures->seedAuthenticatorFailures($userId, $method, LOCKED_AUTHENTICATOR_FAILURES);
    }

    return static fn (): array => array_map(
        static fn (StepUpMethodEnum $method): ?int => $fixtures->authenticatorFailures($userId, $method),
        $methods,
    );
}
