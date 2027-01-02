<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\ErasureRequest;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Contracts\ApiKeyExportRepositoryContract;
use Qiick\ApiKeys\Contracts\ApiKeyLinkedTextErasureRepositoryContract;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Erasure\ApiKeysEraser;
use RuntimeException;
use SensitiveParameter;
use stdClass;

/**
 * Excubia's `api_keys` persistence for qiick/laravel-api-keys' ApiKeysEraser, called only by
 * ErasureOrchestratorService.
 *
 * Owned keys are the ones whose owner is the user, or whose owner principal or key UUID is in the
 * trusted snapshot. `anonymise` (Excubia's mode) keeps them as inert rows: revoked, their token
 * material replaced, a new UUID, every free-text, usage and restriction column cleared. They stay
 * on the user's tombstone row and erased principal, which can never authenticate again (the FKs
 * are RESTRICT, so audit links survive). `delete` removes them. Other people's keys lose the
 * person's attribution (`created_by`, `revoked_by`) and trusted identifiers in those linked rows.
 * Query-builder writes only: no model event and no activity entry carries the old values.
 *
 * It also serves the read side for ApiKeysExporter (the personal data export): the same owner
 * matching, read in one query, without writing.
 */
class ApiKeyErasureRepositoryService implements ApiKeyExportRepositoryContract, ApiKeyLinkedTextErasureRepositoryContract
{
    private const ERASED_TEXT = '[erased]';

    /** Keep each expression below PCRE's size limit even for accounts with many keys. */
    private const int UUIDS_PER_PATTERN = 256;

    /** The erasure requests or keys one ID page holds. */
    private const int REQUEST_PAGE_SIZE = 200;

    public function connection(): Connection
    {
        return DB::connection((new ApiKey)->getConnectionName());
    }

    /**
     * @return array<string, int|string>
     */
    public function keyIdsFromSnapshot(#[SensitiveParameter] string $userPublicId, #[SensitiveParameter] ?string $organisationId = null): array
    {
        if ($organisationId !== null) {
            // Excubia's encrypted snapshot represents a full-account case.
            return [];
        }

        // ID pages of the open requests, stopping at the person's: a backlog never loads at once.
        $openRequests = ErasureRequest::query()
            ->whereIn('status', [ErasureRequest::STATUS_PENDING, ErasureRequest::STATUS_RUNNING, ErasureRequest::STATUS_FAILED])
            ->whereNotNull('subject')
            ->lazyById(self::REQUEST_PAGE_SIZE);

        foreach ($openRequests as $openRequest) {
            try {
                $subject = $openRequest->readSubject();
            } catch (DecryptException) {
                continue;
            }

            if ($subject !== null && $subject['userPublicId'] === $userPublicId) {
                return $subject['apiKeyIdsByPublicId'];
            }
        }

        return [];
    }

    /**
     * @param  list<string>  $publicIds
     * @param  list<string>  $identifiers
     * @return array{deleted: int, anonymised: int, keyIdsByPublicId: array<string, int|string>}
     */
    public function eraseForUser(
        string $userId,
        #[SensitiveParameter] string $userPublicId,
        string $mode,
        #[SensitiveParameter] array $publicIds,
        #[SensitiveParameter] array $identifiers,
        bool $isDryRun,
        ?string $organisationId = null,
    ): array {
        $connection = $this->connection();
        $inScope = $this->keysInOrganisation($connection, $organisationId);
        $ownedKeys = fn (): Builder => (clone $inScope)->where(fn (Builder $keys) => $keys
            ->where('owner_id', $userId)
            ->orWhereIn('owner_principal_id', [$userPublicId, ...$publicIds])
            ->orWhereIn('public_id', $publicIds));
        // The erase set, read once as IDs under lock (the eraser contract returns it); the
        // rewrites below run in ID pages.
        /** @var array<string, int|string> $keyIdsByPublicId */
        $keyIdsByPublicId = $ownedKeys()->lockForUpdate()->pluck('id', 'public_id')->all();
        $ownedIds = array_values($keyIdsByPublicId);
        // Not yet a tombstone: the persisted state decides, never the name alone (an owner may
        // have named a key `[erased]`). A rotated UUID is part of it, so a key still carrying a
        // snapshot UUID is anonymised whatever else it looks like.
        $notYetErased = fn (): Builder => $ownedKeys()->where(fn (Builder $keys) => $keys
            ->whereIn('public_id', $publicIds)
            ->orWhere('name', '!=', self::ERASED_TEXT)
            ->orWhereNull('revoked_at')
            ->orWhereNotNull('description')
            ->orWhereNotNull('ceiling_principal_id')
            ->orWhereNotNull('actor_principal_id')
            ->orWhereNotNull('previous_key_hash')
            ->orWhereNotNull('created_by')
            ->orWhereNotNull('revoked_by')
            ->orWhereNotNull('ip_allowlist')
            ->orWhereNotNull('restrictions')
            ->orWhereNotNull('metadata')
            ->orWhereNotNull('last_used_ip')
            ->orWhereNotNull('last_used_user_agent')
            ->orWhereNotNull('revocation_note')
            ->orWhereNotNull('expiry_notice_claim_token'));
        $ownedToChange = $mode === ApiKeysEraser::DELETE ? count($ownedIds) : $notYetErased()->count();
        $attributed = (clone $inScope)->whereNotIn('id', $ownedIds)
            ->where(fn (Builder $keys) => $keys->where('created_by', $userId)->orWhere('revoked_by', $userId));

        if ($isDryRun) {
            return [
                'deleted' => $mode === ApiKeysEraser::DELETE ? $ownedToChange : 0,
                'anonymised' => ($mode === ApiKeysEraser::DELETE ? 0 : $ownedToChange) + $attributed->count(),
                'keyIdsByPublicId' => $keyIdsByPublicId,
            ];
        }

        $anonymisedOthers = 0;
        $patterns = $this->identifierPatterns($userPublicId, $publicIds, $identifiers);

        foreach ($attributed->select(['id', 'created_by', 'revoked_by', 'name', 'description', 'revocation_note', 'metadata'])
            ->lockForUpdate()->lazyById() as $key) {
            $updates = (string) $key->created_by === $userId ? ['created_by' => null] : [];

            if ((string) $key->revoked_by === $userId) {
                $updates += ['revoked_by' => null, 'revocation_note' => null];
            }

            $connection->table('api_keys')->where('id', $key->id)->update($updates + $this->redactedText($key, $patterns));
            $anonymisedOthers++;
        }

        if ($mode === ApiKeysEraser::DELETE) {
            $connection->table('api_keys')->whereIn('id', $ownedIds)->delete();

            return ['deleted' => $ownedToChange, 'anonymised' => $anonymisedOthers, 'keyIdsByPublicId' => $keyIdsByPublicId];
        }

        // Row by row: each key gets its own new UUID and unusable hash (both are unique).
        foreach ($notYetErased()->select('id')->lazyById(self::REQUEST_PAGE_SIZE) as $ownedKey) {
            $ownedId = $ownedKey->id;
            $connection->table('api_keys')->where('id', $ownedId)->update([
                'public_id' => (string) Str::uuid7(),
                'name' => self::ERASED_TEXT,
                'description' => null,
                'ceiling_principal_id' => null,
                'actor_principal_id' => null,
                'key_hash' => hash('sha256', Str::random(64)),
                'previous_key_prefix' => null,
                'previous_key_hash' => null,
                'previous_key_valid_until' => null,
                'created_by' => null,
                'ip_allowlist' => null,
                'restrictions' => null,
                'metadata' => null,
                'expiry_notice_claimed_at' => null,
                'expiry_notice_claim_token' => null,
                'last_used_ip' => null,
                'last_used_user_agent' => null,
                'exposure_source' => null,
                'revoked_at' => $connection->table('api_keys')->where('id', $ownedId)->value('revoked_at') ?? now(),
                'revocation_reason' => ApiKeyRevocationReasonEnum::Owner->value,
                'revoked_by' => null,
                'revocation_note' => null,
            ]);
        }

        return ['deleted' => 0, 'anonymised' => $ownedToChange + $anonymisedOthers, 'keyIdsByPublicId' => $keyIdsByPublicId];
    }

    /**
     * Owned keys by their current owner only (a key UUID in the snapshot never makes a key the
     * person's: it may have changed owner); other owners' keys the person created or revoked are
     * attributed.
     *
     * @param  list<string>  $publicIds
     * @return array{owned: list<array<string, mixed>>, attributed: list<array<string, mixed>>}
     */
    public function exportForUser(
        #[SensitiveParameter] string $userId,
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] array $publicIds,
        #[SensitiveParameter] ?string $organisationId = null,
    ): array {
        $keys = $this->keysInOrganisation($this->connection(), $organisationId)
            ->where(fn (Builder $matching) => $matching
                ->where('owner_id', $userId)
                ->orWhereIn('owner_principal_id', $publicIds)
                ->orWhere('created_by', $userId)
                ->orWhere('revoked_by', $userId))
            ->orderBy('id')
            ->get();
        $credentials = ['owned' => [], 'attributed' => []];

        foreach ($keys as $key) {
            $isOwned = (string) $key->owner_id === $userId || in_array((string) $key->owner_principal_id, $publicIds, true);
            $credentials[$isOwned ? 'owned' : 'attributed'][] = (array) $key;
        }

        return $credentials;
    }

    /**
     * The key repository's text boundaries depend on the identifier's format.
     *
     * @param  list<string>  $publicIds
     * @param  list<string>  $identifiers
     * @return list<string>
     */
    private function identifierPatterns(string $userPublicId, array $publicIds, array $identifiers): array
    {
        $emails = array_filter($identifiers, static fn (string $identifier): bool => filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false);
        $ips = array_filter($identifiers, static fn (string $identifier): bool => filter_var($identifier, FILTER_VALIDATE_IP) !== false);
        $patterns = array_map(fn (array $uuidBatch): string => $this->wholeTokenPattern($uuidBatch, '\\p{L}\\p{M}\\p{N}_\\-'),
            array_chunk([$userPublicId, ...$publicIds], self::UUIDS_PER_PATTERN));

        if ($emails !== []) {
            $patterns[] = $this->wholeTokenPattern($emails, '\\p{L}\\p{M}\\p{N}_@!#$%&\\x27*+\\/=?^\\x60{|}\\x7e\\-', hasDottedParts: true);
        }

        if ($ips !== []) {
            $patterns[] = $this->wholeTokenPattern($ips, '\\p{L}\\p{M}\\p{N}_%:/\\-', hasDottedParts: true);
        }

        return $patterns;
    }

    /** @param  array<int, string>  $identifiers */
    private function wholeTokenPattern(array $identifiers, string $tokenCharacters, bool $hasDottedParts = false): string
    {
        $alternatives = array_map(static fn (string $identifier): string => preg_quote($identifier, '~'), $identifiers);
        // A dot can continue a domain or IP address, or end a sentence.
        $leadingDot = $hasDottedParts ? '(?<![\\p{L}\\p{M}\\p{N}]\\.)' : '';
        $trailingDot = $hasDottedParts ? '|\\.[\\p{L}\\p{M}\\p{N}]' : '';

        return '~(?<!['.$tokenCharacters.'])'.$leadingDot.'(?:'.implode('|', $alternatives).')(?!['.$tokenCharacters.']'.$trailingDot.')~iur';
    }

    /**
     * @param  list<string>  $patterns
     * @return array<string, string>
     */
    private function redactedText(stdClass $key, array $patterns): array
    {
        $changes = [];

        foreach (['name', 'description', 'revocation_note'] as $column) {
            if (is_string($key->{$column})) {
                $changes[$column] = $this->redact($patterns, $key->{$column});
            }
        }

        if (is_string($key->metadata)) {
            $metadata = json_decode($key->metadata, flags: JSON_THROW_ON_ERROR);
            $redacted = $this->redactMetadata($patterns, $metadata);

            if ($redacted != $metadata) {
                $changes['metadata'] = json_encode($redacted, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            }
        }

        return $changes;
    }

    /** @param  list<string>  $patterns */
    private function redact(array $patterns, string $text): string
    {
        return preg_replace($patterns, self::ERASED_TEXT, $text) ?? throw new RuntimeException('Erasure could not redact credential text.');
    }

    /** @param  list<string>  $patterns */
    private function redactMetadata(array $patterns, mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->redactMetadata($patterns, $item), $value);
        }

        if ($value instanceof stdClass) {
            $redacted = new stdClass;

            foreach (get_object_vars($value) as $property => $item) {
                // Drop an identifying key so it cannot collide with another metadata key.
                if ($this->redact($patterns, (string) $property) === (string) $property) {
                    $redacted->{$property} = $this->redactMetadata($patterns, $item);
                }
            }

            return $redacted;
        }

        return is_string($value) ? $this->redact($patterns, $value) : $value;
    }

    private function keysInOrganisation(Connection $connection, ?string $organisationId): Builder
    {
        $keys = $connection->table('api_keys')->useWritePdo();

        return $organisationId === null ? $keys : $keys->where('organisation_id', $organisationId);
    }
}
