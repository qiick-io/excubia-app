<?php

declare(strict_types=1);

/*
 * Excubia's overrides of qiick/laravel-audit. Keys left out keep the package defaults.
 *
 * Production activity_log rows sealed before rc.1 use unkeyed `sha256:v1` digests. Keep
 * keyed verification off until those chains are resealed; otherwise audit:check / verify
 * refuse the historical hashes. New rows still seal; plan a keyed cutover after reseal.
 */
return [

    'chain' => [
        'keyed' => false,
    ],

];
