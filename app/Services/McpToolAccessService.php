<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ApiKeyScopeEnum as ScopeName;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;

/** The resource requirements for tool discovery, execution and access summaries. */
final readonly class McpToolAccessService
{
    /**
     * Each inner group is required together. More than one group means the tool
     * handles distinct targets, with the arguments selecting the group at execution.
     */
    private const array TOOL_SCOPES = [
        'list-projects' => [[ScopeName::ProjectsRead]],
        'search-findings' => [[ScopeName::FindingsRead]],
        'get-latest-report' => [[ScopeName::ReportsRead, ScopeName::FindingsRead]],
        'compare-reports' => [[ScopeName::ReportsRead, ScopeName::FindingsRead]],
        'get-report-history' => [[ScopeName::ReportsRead]],
        'get-upgrade-plan' => [[ScopeName::ReportsRead]],
        'list-exception-groups' => [[ScopeName::ExceptionsRead]],
        'get-runtime-summary' => [[ScopeName::RuntimeRead]],
        'get-schedule-status' => [[ScopeName::RuntimeRead]],
        // Only someone who may end a mute or window can list them: there is no read scope for alerts.
        'list-alert-mutes' => [[ScopeName::AlertsWrite], [ScopeName::MaintenanceWindowsWrite]],
        'update-exception-status' => [[ScopeName::ExceptionsWrite]],
        'assign-items' => [[ScopeName::ExceptionsWrite], [ScopeName::FindingsWrite]],
        'dismiss-finding' => [[ScopeName::FindingsWrite]],
        'restore-finding' => [[ScopeName::FindingsWrite]],
        'mute-alert' => [[ScopeName::AlertsWrite], [ScopeName::MaintenanceWindowsWrite]],
        'unmute-alert' => [[ScopeName::AlertsWrite], [ScopeName::MaintenanceWindowsWrite]],
        'refresh-report' => [[ScopeName::ReportsWrite]],
    ];

    public function __construct(private SettingsRepositoryService $settings) {}

    /**
     * Whether the credential must also pass the MCP write perimeter: every tool behind write
     * scopes only, so `list-alert-mutes` too, although it changes nothing.
     */
    public function needsWriteAccess(string $name): bool
    {
        return array_all(
            array_merge(...self::TOOL_SCOPES[$name] ?? []),
            fn (ScopeName $scope): bool => $scope->isWrite(),
        );
    }

    /** @param array<string, mixed>|null $arguments Null queries discovery across allowed targets. */
    public function allowsTool(string $name, ScopeSetData $granted, ?array $arguments = null): bool
    {
        if (! in_array($name, $this->settings->aiEnabledTools(), true)) {
            return false;
        }

        foreach ($this->requirements($name, $arguments) as $requirements) {
            if ($this->allowsRequirements($granted, $requirements)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<ScopeName> $requirements */
    private function allowsRequirements(ScopeSetData $granted, array $requirements): bool
    {
        foreach ($requirements as $requirement) {
            $scope = ScopeData::tryFromString($requirement->value);

            if ($scope === null || ! $granted->allows($scope)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $arguments
     * @return list<list<ScopeName>>
     */
    private function requirements(string $name, ?array $arguments): array
    {
        if ($arguments === null) {
            return self::TOOL_SCOPES[$name] ?? [];
        }

        return match ($name) {
            'assign-items' => filled($arguments['exception_group_ids'] ?? null)
                ? [[ScopeName::ExceptionsWrite]]
                : [[ScopeName::FindingsWrite]],
            'list-alert-mutes', 'mute-alert', 'unmute-alert' => match ($arguments['target'] ?? null) {
                'rule' => [[ScopeName::AlertsWrite]],
                'maintenance_window' => [[ScopeName::MaintenanceWindowsWrite]],
                // The tool validates malformed targets before it touches a resource.
                default => self::TOOL_SCOPES[$name],
            },
            default => self::TOOL_SCOPES[$name] ?? [],
        };
    }
}
