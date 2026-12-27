<?php

declare(strict_types=1);

/*
 * Excubia's overrides of qiick/laravel-audit. Keys left out keep the package defaults.
 *
 * Chain sealing stays on the package default (`chain.keyed` true: HMAC-SHA-256 with an
 * HKDF key from APP_KEY). Pre-rc.1 unkeyed digests cannot verify after the schema expand
 * adds chain_position to the content payload; the rc.1 migration clears those incomplete
 * seals and writes a legacy_chain_checkpoint activity row; excubia:upgrade reseals under
 * the keyed chain.
 */
return [
    'erasure_tombstone' => '[erased]',

    // Historical user events can contain sign-in addresses no longer on the user row.
    'personal_keys' => ['last_login_ip'],

    'prune' => [
        // routes/console.php schedules the purge instead, to record the result of each run.
        'schedule' => false,
    ],

    // An empty list keeps the IP address, user agent and sign-in identifier of old entries, which the purge removes for good.
    'retention' => filter_var(env('AUDIT_KEEP_VISITOR_DETAILS', false), FILTER_VALIDATE_BOOL) ? ['context_keys' => []] : [],
];
