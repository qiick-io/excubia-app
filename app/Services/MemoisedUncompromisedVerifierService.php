<?php

declare(strict_types=1);

namespace App\Services;

use ArrayObject;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Validation\UncompromisedVerifier;

/**
 * Wraps the qiick/laravel-access Have I Been Pwned verifier so one request or job asks once per
 * password. An administrator's user create or update validates the password in its form request
 * and again in the action (PasswordPolicyService::validatedHash() for direct callers), and the
 * second check must not send a second range request.
 *
 * The verifier is a container singleton, so the verdicts live in a scoped store that Laravel
 * forgets at the end of each request and job; they are keyed by a SHA-256 of the password.
 */
final readonly class MemoisedUncompromisedVerifierService implements UncompromisedVerifier
{
    public const string VERDICTS = 'excubia.uncompromised-verdicts';

    public function __construct(
        private UncompromisedVerifier $verifier,
        private Container $container,
    ) {}

    /**
     * @param  array{value: string, threshold: int}  $data
     */
    public function verify($data): bool
    {
        /** @var ArrayObject<string, bool> $verdicts */
        $verdicts = $this->container->make(self::VERDICTS);
        $key = hash('sha256', (string) $data['value']).':'.$data['threshold'];

        return $verdicts[$key] ??= $this->verifier->verify($data);
    }
}
