<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\Principal;

/**
 * Excubia's overrides of the qiick/laravel-access defaults (vendor/qiick/laravel-access/config/access.php,
 * which documents every key). Keys left out here keep the package value.
 */
return [

    // `api_key` resolves the owner of a personal API key: an API actor, never a web session.
    'api_guards' => ['api_key'],

    'web_guards' => ['web'],

    'permission_enum' => PermissionEnum::class,

    'principals' => [
        // Excubia's subclass adds the `apiKeys` relation.
        'model' => Principal::class,
        'types' => ['user', 'service', 'ingest', 'scheduler', 'ceiling'],
        'organisation_required' => true,
        'instance_types' => [],
    ],

    'resource_grants' => [
        'enabled' => true,
    ],

    'step_up' => [
        'enabled' => true,
        'guard' => 'web',
        'oidc_mfa_acr' => json_decode((string) env('ACCESS_STEP_UP_OIDC_MFA_ACR', '{}'), true, flags: JSON_THROW_ON_ERROR),
    ],

    'two_factor' => [
        // Routes needed to enrol a factor (or leave) without a redirect loop.
        'exempt_route_names' => [
            'logout',
            'security.edit',
            'user-password.update',
            'profile.edit',
            'profile.update',
            'password.confirm*',
            'access.step-up.*',
            'identity-confirmation.*',
            'two-factor.*',
            'passkey.*',
        ],
    ],

    'passwords' => [
        // Product words a password may not be built from (NIST SP 800-63B-4 context-specific words).
        'context_words' => ['excubia', 'qiick'],
    ],

];
