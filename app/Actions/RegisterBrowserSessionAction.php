<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\BrowserSession;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/** Records a browser login independently of Laravel's session storage driver. */
class RegisterBrowserSessionAction
{
    public function execute(int $userId, CarbonInterface $authenticatedAt, ?string $ipAddress, ?string $userAgent, bool $isRemembered): BrowserSession
    {
        return BrowserSession::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $userId,
            'ip_address' => filter_var($ipAddress, FILTER_VALIDATE_IP) ?: null,
            'user_agent_summary' => $this->summarize($userAgent ?? ''),
            'is_remembered' => $isRemembered,
            'authenticated_at' => $authenticatedAt,
            'last_activity_at' => $authenticatedAt,
            'expires_at' => $authenticatedAt->copy()->addMinutes(Config::integer('session.absolute_lifetime')),
        ]);
    }

    /** Retain broad browser and platform labels without persisting request headers. */
    private function summarize(string $userAgent): ?string
    {
        $browser = match (true) {
            str_contains($userAgent, 'Edg') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'Firefox/'), str_contains($userAgent, 'FxiOS/') => 'Firefox',
            str_contains($userAgent, 'Chrome/'), str_contains($userAgent, 'CriOS/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => null,
        };
        $platform = match (true) {
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone'), str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };

        return $browser === null ? $platform : ($platform === null ? $browser : "$browser · $platform");
    }
}
