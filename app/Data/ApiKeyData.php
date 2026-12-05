<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\ApiKeyScopeEnum;
use Carbon\CarbonImmutable;
use DateInterval;
use DateTimeImmutable;

/**
 * A personal API key to create (#315, #351). Trusted callers can omit expiry to use the default
 * lifetime. A missing per-key rate limit uses the app default limiter.
 */
final readonly class ApiKeyData
{
    public const int DEFAULT_EXPIRY_DAYS = 90;

    /**
     * @param  list<ApiKeyScopeEnum>  $scopes
     * @param  list<string>|null  $ipAllowlist
     */
    public function __construct(
        public string $name,
        public array $scopes,
        public ?CarbonImmutable $expiresAt,
        public ?array $ipAllowlist = null,
        public ?int $rateLimitPerMinute = null,
    ) {}

    public static function defaultExpiryAt(DateTimeImmutable $now, int $maximumDays): DateTimeImmutable
    {
        $defaultDays = min(self::DEFAULT_EXPIRY_DAYS, $maximumDays);

        return $now->add(new DateInterval('P'.$defaultDays.'D'));
    }
}
