<?php

declare(strict_types=1);

/*
 * Excubia's overrides of the qiick/laravel-http-basics defaults
 * (vendor/qiick/laravel-http-basics/config/http-basics.php documents every key). Keys left out
 * keep the package value: the package fills every nested key this file leaves out. The supported
 * locales and the default locale come from `config/i18n.php` and Settings → Localization
 * (AppServiceProvider binds them), not from here.
 *
 * Security headers are literals only (package RC): a deploy cannot weaken them through env.
 */
return [

    'request_id' => [
        // Validated client correlation identifiers are safe to echo and include in logs.
        'accept_from' => 'any',
    ],

    'security' => [

        'csp' => [

            // No env read: a deploy cannot weaken enforcement. A rollout window changes this
            // literal in a reviewed commit.
            'mode' => 'enforce',
            'profile' => 'strict',

        ],

        'hsts' => [

            /*
             * Strict-Transport-Security max-age in seconds (#153, #478), on https requests only:
             * behind a TLS proxy set TRUSTED_PROXIES (Laravel Cloud is trusted automatically).
             * One year by default so production HTTPS keeps the develop-era header. Set 0 in a
             * reviewed commit when the proxy sends its own (it was HTTP_BASICS_HSTS_MAX_AGE_SECONDS).
             */
            'max_age_seconds' => 31536000,

        ],

    ],

];
