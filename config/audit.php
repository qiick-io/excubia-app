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
    'retention' => [
        // The entries that "Latest entries kept per log" keeps past their maximum age stay complete.
        // The package default removes their IP address, user agent and sign-in identifier for good.
        'context_keys' => [],
    ],

    'prune' => [
        // routes/console.php schedules the purge instead, to record the result of each run.
        'schedule' => false,
    ],
];
