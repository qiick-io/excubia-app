<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Fleet core schema: activity morph ids are string(64). Instance activity can remain
 * unscoped even though user activity is attributed to its organisation.
 */
test('activity_log uses string morph ids and a nullable organisation_id', function (): void {
    expect(Schema::hasColumns('activity_log', [
        'subject_type',
        'subject_id',
        'causer_type',
        'causer_id',
        'organisation_id',
    ]))->toBeTrue();

    $user = User::factory()->create();

    activity()
        ->causedBy($user)
        ->performedOn($user)
        ->log('schema check');

    $row = Activity::query()->latest('id')->first();

    expect($row)->not->toBeNull()
        ->and($row?->subject_id)->toBe((string) $user->getKey())
        ->and($row?->causer_id)->toBe((string) $user->getKey())
        ->and($row?->organisation_id)->toBe($user->organisation_id);

    activity()->causedByAnonymous()->log('instance schema check');

    $instanceRow = Activity::query()->latest('id')->firstOrFail();
    expect($instanceRow->description)->toBe('instance schema check')
        ->and($instanceRow->organisation_id)->toBeNull();
});
