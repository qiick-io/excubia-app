<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;

/**
 * One browser sign-in, shared across session ID regenerations and remember-me restores.
 *
 * @property string $public_id
 * @property int $user_id
 * @property string|null $ip_address
 * @property string|null $user_agent_summary
 * @property bool $is_remembered
 * @property Carbon $authenticated_at
 * @property Carbon $last_activity_at
 * @property Carbon $expires_at
 */
#[Fillable(['public_id', 'user_id', 'ip_address', 'user_agent_summary', 'is_remembered', 'authenticated_at', 'last_activity_at', 'expires_at', 'revoked_at'])]
class BrowserSession extends Model
{
    public const string SESSION_KEY = 'browser_session_public_id';

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_remembered' => 'boolean',
            'authenticated_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function usable(Builder $query): void
    {
        $now = Date::now();

        $query->whereNull('revoked_at')->where('expires_at', '>', $now)
            ->where(function (Builder $query) use ($now): void {
                $query->where('is_remembered', true)
                    ->orWhere('last_activity_at', '>', $now->copy()->subMinutes(Config::integer('session.lifetime')));
            });
    }
}
