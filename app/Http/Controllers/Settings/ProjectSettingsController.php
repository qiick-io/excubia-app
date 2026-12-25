<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\RenameInstallationOrganisationAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Controllers\Settings\Concerns\SavesSettingsFormTrait;
use App\Http\Requests\Settings\UpdateProjectSettingsRequest;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * General project settings, as in externa-core: identity (name, description, URL), the
 * reporting links, Checks (stale projects, stale Pennant flags), Data retention (reports, runtime, exceptions)
 * and Activity log retention. The routes require `can-manage-project-settings`.
 */
class ProjectSettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;
    use SavesSettingsFormTrait;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    public function edit(ActivityRetentionService $activityRetention): Response
    {
        return Inertia::render('settings/general', [
            'settingsRevision' => $this->settings->revision(),
            'organisationName' => $this->settings->installationOrganisationName(),
            'project' => $this->settings->forEditOnly([
                'app_name', 'description', 'url', 'report_issue_url', 'report_bug_url', 'report_error_url',
                'stale_after_hours', 'pennant_stale_after_days', 'reports_kept_per_project', 'runtime_retention_days', 'exceptions_retention_days',
                'activity_keep_latest', 'activity_retention_days', 'activity_max_rows',
            ]),
            'activityRetention' => $activityRetention->floors() + [
                'lastPurge' => $activityRetention->lastPurge(),
                'readiness' => $activityRetention->readiness(),
            ],
        ]);
    }

    public function update(UpdateProjectSettingsRequest $request, RenameInstallationOrganisationAction $renameOrganisation): RedirectResponse
    {
        $values = $request->settings();
        $this->saveSettingsForm($request, $this->settings, $values);
        if ($request->has('organisation_name')) {
            $name = $request->string('organisation_name')->toString();
            $renameOrganisation->execute($name);
            $values['organisation_name'] = $name;
        }

        $this->logProjectSettingsUpdate($request, 'general', $values);

        return to_route('project.edit');
    }
}
