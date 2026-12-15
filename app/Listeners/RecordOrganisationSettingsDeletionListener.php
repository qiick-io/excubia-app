<?php

declare(strict_types=1);

namespace App\Listeners;

use Qiick\Audit\Audit;
use Qiick\Settings\Events\OrganisationSettingsDeletedEvent;

/** Records the committed settings deletion even after the organisation row is gone. */
final class RecordOrganisationSettingsDeletionListener
{
    public function handle(OrganisationSettingsDeletedEvent $event): void
    {
        activity('settings')
            ->event('organisation_settings_deleted')
            ->tap(Audit::inOrganisation($event->organisationId))
            ->withProperties(['deleted_count' => $event->deletedRows])
            ->log('Organisation settings deleted');
    }
}
