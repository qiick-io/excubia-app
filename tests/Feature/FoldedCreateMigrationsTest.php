<?php

declare(strict_types=1);

/**
 * Before the first stable release, schema changes are folded into the create migrations, unless an
 * upgrade in place must preserve a database that cannot be reset. The C34 exception in
 * qiick-standards.json turns that check off for the whole repository, so this keeps it for every
 * other migration.
 */
it('allows only the declared in-place migrations before the first stable release', function (): void {
    $inPlace = array_values(preg_grep('/_(add|alter|drop)_/', array_map(basename(...), glob(database_path('migrations/*.php')) ?: [])) ?: []);

    expect($inPlace)->toBe(['2026_12_23_080000_add_identifier_dates_to_users.php']);
});
