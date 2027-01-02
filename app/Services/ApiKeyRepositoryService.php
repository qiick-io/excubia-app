<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\RecordApiKeyUseAction;
use App\Models\ApiKey;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\ExpiryNoticeClaimSqlService;
use Qiick\ApiKeys\Http\ClientIpService;
use Qiick\ApiKeys\IpAllowlistService;
use RuntimeException;
use Throwable;

/**
 * Excubia's storage behind qiick/laravel-api-keys: finds keys for the authenticator, stamps their
 * use, and claims expiry notices for `api-keys:notify-expiring`.
 *
 * Every write is a conditional query-builder update, never a model save: usage stamps must not
 * write model activity, and the first-use stamp and the expiry claim are compare-and-sets so two
 * requests or workers cannot both win them.
 */
class ApiKeyRepositoryService implements ApiKeyRepositoryContract
{
    /** The expiring keys one ID page of the notice run holds. */
    private const int EXPIRY_PAGE_SIZE = 200;

    public function __construct(
        private readonly RecordApiKeyUseAction $recordApiKeyUse,
        private readonly IpAllowlistService $ipAllowlist,
    ) {}

    /**
     * The row with this prefix, or the row still inside its rotation grace under its old prefix.
     *
     * Relations load only for rows the request IP may use. The package drops the others before
     * reading anything else (and reports a malformed allowlist itself), so a blocked request runs
     * the same queries as an unknown prefix.
     *
     * @return list<ApiKey>
     */
    public function findCandidatesByPrefix(#[\SensitiveParameter] string $keyPrefix): iterable
    {
        $candidates = $this->candidatesByPrefix($keyPrefix)->get();
        $clientIp = ClientIpService::from(request());
        $candidates->filter(fn (ApiKey $candidate): bool => $this->allowsClientIp($candidate, $clientIp))
            ->load(['owner', 'ownerPrincipal']);

        return array_values($candidates->all());
    }

    /** The package's allowlist decision on the stored value; anything it would refuse is false. */
    private function allowsClientIp(ApiKey $candidate, ?string $clientIp): bool
    {
        $stored = $candidate->rawIpAllowlist();

        if (is_string($stored)) {
            try {
                $stored = json_decode($stored, false, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return false;
            }

            // JSON null is a stored value, not SQL NULL: the package denies it.
            if ($stored === null) {
                return false;
            }
        }

        return $this->ipAllowlist->allows($clientIp, $stored);
    }

    /** A public prefix can route authentication only when all candidates name the same organisation. */
    public function organisationForPrefix(#[\SensitiveParameter] string $keyPrefix): ?string
    {
        $organisations = $this->candidatesByPrefix($keyPrefix)->distinct()->limit(2)->pluck('organisation_id');
        $organisationId = $organisations->count() === 1 ? $organisations->first() : null;

        return is_string($organisationId) ? $organisationId : null;
    }

    /** @return EloquentBuilder<ApiKey> */
    private function candidatesByPrefix(#[\SensitiveParameter] string $keyPrefix): EloquentBuilder
    {
        return ApiKey::query()->useWritePdo()->where(fn (EloquentBuilder $candidates) => $candidates
            ->where('key_prefix', $keyPrefix)
            ->orWhere(fn (EloquentBuilder $previousCandidates) => $previousCandidates
                ->where('previous_key_prefix', $keyPrefix)
                ->where('previous_key_valid_until', '>', now())));
    }

    public function findByPublicId(string $publicId): ?ApiKey
    {
        return ApiKey::query()->where('public_id', $publicId)->first();
    }

    /**
     * Stamps the use. The first use and its `auth` activity are one transition: only the request
     * whose conditional update takes the stamp from null logs it, and a failed audit write rolls
     * the stamp back, so the next request logs the first use instead of skipping it forever.
     *
     * @throws Throwable when the audit entry cannot be written (the package reports it and the
     *                   request still authenticates)
     */
    public function recordUsage(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, DateTimeImmutable $usedAt): void
    {
        $stamp = [
            'last_used_at' => $usedAt,
            'last_used_ip' => $ip,
            'last_used_user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
        ];

        try {
            // Once stamped, the key can only lose the timestamp by being revoked and erased.
            if ($record->lastUsedAt() !== null) {
                ApiKey::query()->whereKey($record->id())->whereNull('revoked_at')->toBase()->update($stamp);

                return;
            }

            DB::transaction(function () use ($record, $stamp): void {
                // Never on a revoked key: a request authorised before an erasure revoked (and
                // anonymised) the key must not write its IP and user agent back.
                $isFirstUse = ApiKey::query()->whereKey($record->id())->whereNull('revoked_at')->whereNull('last_used_at')->toBase()->update($stamp) === 1;

                if (! $isFirstUse) {
                    ApiKey::query()->whereKey($record->id())->whereNull('revoked_at')->toBase()->update($stamp);

                    return;
                }

                if ($record instanceof ApiKey) {
                    $this->recordApiKeyUse->execute($record);
                }
            });
        } catch (QueryException) {
            // The UPDATE binds last_used_ip; the package authenticator reports the failure.
            // Never let those bindings reach application logs (Codex P1 on #564).
            throw new RuntimeException('Failed to record API key usage.');
        }
    }

    /**
     * ID pages, with owner and creator loaded per page: a day of many expiries never loads at once.
     *
     * @return iterable<ApiKey>
     */
    public function expiringUnnotified(DateTimeImmutable $from, DateTimeImmutable $until): iterable
    {
        return ApiKey::query()
            ->with(['owner', 'creator'])
            ->where('credential_kind', CredentialKindEnum::ApiKey->value)
            ->whereNull('revoked_at')
            ->whereNull('expiry_notified_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', $from)
            ->where('expires_at', '<=', $until)
            ->lazyById(self::EXPIRY_PAGE_SIZE);
    }

    /**
     * Stamps the notice as sent, only while this worker's claim still holds the row for the
     * expiry it selected.
     *
     * @return bool false when the claim was lost (nothing stamped)
     */
    public function markExpiryNotified(ApiKeyRecordContract $record, DateTimeImmutable $notifiedAt, string $claimToken): bool
    {
        return $this->claimedBy($record, $claimToken)
            ?->update(['expiry_notified_at' => $notifiedAt, 'expiry_notice_claimed_at' => null, 'expiry_notice_claim_token' => null]) === 1;
    }

    /**
     * Wins only when the notice is unsent and unclaimed, or its lease (app clock) has lapsed, and
     * the key still has the expiry the command selected: a rotation in between never matches.
     * A revoked key is never claimed, in the same atomic update (qiick/laravel-api-keys 0.3.0-beta.4).
     */
    public function claimExpiryNotice(ApiKeyRecordContract $record, DateTimeImmutable $now, int $leaseSeconds, string $claimToken): bool
    {
        $leaseCutoff = $now->modify('-'.$leaseSeconds.' seconds');

        return $this->forSelectedExpiry($record)
            ?->whereNull('revoked_at')
            ->where(fn ($query) => $query
                ->whereNull('expiry_notice_claimed_at')
                ->orWhere('expiry_notice_claimed_at', '<', $leaseCutoff))
            ->update(['expiry_notice_claimed_at' => $now, 'expiry_notice_claim_token' => $claimToken]) === 1;
    }

    public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): void
    {
        $this->claimedBy($record, $claimToken)
            ?->update(['expiry_notice_claimed_at' => null, 'expiry_notice_claim_token' => null]);
    }

    /**
     * Excubia never issued a legacy token format, so there is nothing to warn about.
     *
     * @return list<ApiKey>
     */
    public function findActiveLegacy(): iterable
    {
        return [];
    }

    /**
     * The unsent notice row of the key, matched on the expiry the command selected
     * ({@see ExpiryNoticeClaimSqlService::expiryWindow()}); null for a key without an expiry.
     */
    private function forSelectedExpiry(ApiKeyRecordContract $record): ?Builder
    {
        $expiresAt = $record->expiresAt();

        if ($expiresAt === null) {
            return null;
        }

        [$expiresFrom, $expiresUntil] = ExpiryNoticeClaimSqlService::expiryWindow($expiresAt);

        return ApiKey::query()
            ->where('public_id', $record->publicId())
            ->whereBetween('expires_at', [$expiresFrom, $expiresUntil])
            ->whereNull('expiry_notified_at')
            ->toBase();
    }

    private function claimedBy(ApiKeyRecordContract $record, string $claimToken): ?Builder
    {
        return $this->forSelectedExpiry($record)?->where('expiry_notice_claim_token', $claimToken);
    }
}
