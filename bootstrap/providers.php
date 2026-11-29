<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\SecurityAuditServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    SecurityAuditServiceProvider::class,
];
