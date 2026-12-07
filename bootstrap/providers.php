<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\ExcubiaMcpOAuthServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\SecurityAuditServiceProvider;

return [
    AppServiceProvider::class,
    ExcubiaMcpOAuthServiceProvider::class,
    FortifyServiceProvider::class,
    SecurityAuditServiceProvider::class,
];
