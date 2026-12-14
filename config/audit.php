<?php

declare(strict_types=1);

/*
 * Excubia's overrides of qiick/laravel-audit. Keys left out keep the package defaults.
 *
 * Chain sealing stays on the package default (`chain.keyed` true: HMAC-SHA-256 with an
 * HKDF key from APP_KEY). Pre-rc.1 unkeyed digests cannot verify after the schema expand
 * adds chain_position to the content payload; excubia:upgrade clears those incomplete
 * seals, writes a legacy_chain_checkpoint activity row, and reseals under the keyed chain.
 */
return [

];
