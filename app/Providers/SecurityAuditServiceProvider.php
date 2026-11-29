<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Activity;
use App\Observers\SecurityAuditExportObserver;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

/** Registers the security log export only when the operator opts in. */
class SecurityAuditServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (Config::boolean('logging.security_audit_export', false)) {
            Activity::observe(SecurityAuditExportObserver::class);
        }
    }
}
