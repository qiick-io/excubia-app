<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ApiKeyData;
use App\Enums\ActivityEventEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\RotationService;
use Qiick\ApiKeys\TokenCodecService;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Rotates a personal API key (#351): same row, public_id, key_prefix, scopes and audit trail; a new
 * secret from qiick/laravel-api-keys' RotationService. The previous full-token hash stays valid
 * until the grace window (`api-keys.rotation_grace_hours`) ends.
 *
 * Refuses revoked or expired keys with 409, and refuses when the actor no longer holds every
 * scope stored on the key (same ceiling as create). The row is locked for the rotation and every
 * field the service returns is written, as the package requires.
 */
final class RotateApiKeyAction
{
    public function __construct(
        private readonly RotationService $rotationService,
        private readonly TokenCodecService $tokenCodec,
        private readonly ClockContract $clock,
    ) {}

    /**
     * @return string the new plain token, shown once
     *
     * @throws HttpException 409 when the key is inactive or the actor lost a stored scope
     */
    public function execute(ApiKey $apiKey, User $actor): string
    {
        if (! $apiKey->isActive()) {
            throw new HttpException(409, __('Only an active API key can be rotated.'));
        }

        $allowedScopes = array_column(ApiKeyScopeEnum::scopesCreatorMayGrant($actor), 'value');

        if (array_diff($apiKey->scopes, $allowedScopes) !== []) {
            throw new HttpException(409, __('This API key cannot be rotated: you no longer hold its scopes.'));
        }

        $plainText = DB::transaction(function () use ($apiKey): string {
            $lockedApiKey = ApiKey::query()->whereKey($apiKey->id)->lockForUpdate()->firstOrFail();
            // Legacy keys adopt an expiry when a new secret is issued. An existing expiry stays fixed.
            $expiresAt = $lockedApiKey->expiresAt() ?? ApiKeyData::defaultExpiryAt(
                $this->clock->now(),
                config()->integer('api-keys.max_lifetime_days'),
            );

            $isGraceAllowed = self::isDigestValidForAlgorithm($lockedApiKey->key_hash, $lockedApiKey->hash_algorithm);

            try {
                $rotation = $this->rotationService->rotate(
                    $lockedApiKey,
                    $this->tokenCodec,
                    $this->clock,
                    config()->integer('api-keys.rotation_grace_hours', 24),
                    $expiresAt,
                );
            } catch (InvalidArgumentException) {
                // Revoked or expired since the check above, or outside the lifetime policy.
                throw new HttpException(409, __('Only an active API key can be rotated.'));
            }

            $lockedApiKey->forceFill([
                'key_prefix' => $rotation->newKeyPrefix,
                'key_hash' => $rotation->newKeyHash,
                'previous_key_hash' => $isGraceAllowed ? $rotation->previousKeyHash : null,
                'previous_key_valid_until' => $isGraceAllowed ? $rotation->previousKeyValidUntil : null,
                'previous_key_prefix' => $isGraceAllowed ? $rotation->previousKeyPrefix : null,
                'last_rotated_at' => $rotation->lastRotatedAt,
                'token_version' => $rotation->tokenVersion,
                'hash_algorithm' => $rotation->hashAlgorithm,
                'expires_at' => $expiresAt,
            ])->saveQuietly();

            return $rotation->newPlainText;
        });

        $apiKey->refresh();

        activity('api-keys')
            ->causedBy($actor)
            ->performedOn($apiKey)
            ->event(ActivityEventEnum::ApiKeyRotated->value)
            ->withProperties(['name' => $apiKey->name, 'scopes' => $apiKey->scopes, 'key_prefix' => $apiKey->key_prefix])
            ->log('API key rotated');

        return $plainText;
    }

    /**
     * Whether `TokenCodecService::match()` can accept the current digest under the row's
     * `hash_algorithm`. The package moves the digest into the grace slot and verifies it there by
     * its own tag, ignoring `hash_algorithm`, so a secret rejected today because the metadata does
     * not fit its digest would start working as the previous secret. Such a row rotates without grace.
     */
    private static function isDigestValidForAlgorithm(string $digest, string $algorithm): bool
    {
        if (! in_array($algorithm, TokenCodecService::SUPPORTED_HASH_ALGORITHMS, true)) {
            return false;
        }

        $hexPattern = '[0-9a-f]{'.strlen(hash($algorithm, '')).'}';

        if (preg_match('/\\A\\$'.$algorithm.'\\$v=1\\$'.$hexPattern.'\\z/', $digest) === 1) {
            return true;
        }

        // Bare hex is the legacy SHA-256 form only.
        return $algorithm === TokenCodecService::DEFAULT_HASH_ALGORITHM && preg_match('/\\A'.$hexPattern.'\\z/', $digest) === 1;
    }
}
