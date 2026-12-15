<?php

declare(strict_types=1);

use App\Models\Activity;
use Illuminate\Support\Str;
use Qiick\Settings\Events\OrganisationSettingsDeletedEvent;

it('audits committed settings deletions against the removed organisation', function (): void {
    $organisationId = (string) Str::uuid7();

    event(new OrganisationSettingsDeletedEvent($organisationId, 2));

    $activity = Activity::query()->where('event', 'organisation_settings_deleted')->sole();

    expect($activity->log_name)->toBe('settings')
        ->and($activity->organisation_id)->toBe($organisationId)
        ->and($activity->properties->all())->toBeSameJson([
            'deleted_count' => 2,
            'actor_kind' => 'unattended',
        ]);
});
