<?php

declare(strict_types=1);

namespace App\Services;

use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Enums\AiToolKindEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Support\Arr;
use Qiick\ApiKeys\ScopeSetData;

/** Describes what the installed MCP tools expose under the principal's current ceiling. */
final readonly class ApiKeyEffectiveAccessService
{
    public function __construct(
        private ApiKeyAuthorizerService $authorizer,
        private McpToolAccessService $tools,
    ) {}

    /**
     * @param  list<string>  $selectedScopes
     * @return array{can: string, cannot: string}
     */
    public function preview(User $owner, array $selectedScopes, bool $isOAuthClient = false): array
    {
        $grantable = array_column(ApiKeyScopeEnum::scopesCreatorMayGrant($owner), 'value');
        $scopes = ScopeSetData::parseStoredExpanded($selectedScopes, $this->authorizer)->narrowedTo($grantable);

        return $this->describe($scopes, $owner->is_active, isOAuthClient: $isOAuthClient);
    }

    /** @return array{can: string, cannot: string} */
    public function forKey(ApiKey $key): array
    {
        $storedScopes = ScopeSetData::parseStoredExpanded($key->scopes, $this->authorizer);
        $scopes = $storedScopes->narrowedTo($this->authorizer->availableOwnerScopes($key, $storedScopes->valuesOfferedToAuthorizer()));

        return $this->describe(
            $scopes,
            $key->isActive() && $this->authorizer->isOwnerActive($key) && $this->authorizer->allowsMcp($key, false),
            $this->authorizer->allowsMcp($key, true),
        );
    }

    /** @return array{can: string, cannot: string} */
    private function describe(ScopeSetData $scopes, bool $isActive, bool $canWrite = true, bool $isOAuthClient = false): array
    {
        $allowed = [];
        $denied = [];

        foreach ([
            ['list-projects', 'list projects', []],
            ['get-report-history', 'read report history', []],
            ['get-latest-report', 'read reports with findings', []],
            ['get-upgrade-plan', 'read upgrade plans', []],
            ['search-findings', 'search findings', []],
            ['list-exception-groups', 'read exception groups', []],
            ['get-runtime-summary', 'read runtime summaries', []],
            ['get-schedule-status', 'read scheduled task status', []],
            ['compare-reports', 'compare reports', []],
            ['refresh-report', 'refresh the system project report', null],
            ['update-exception-status', 'resolve, ignore or reopen exceptions', null],
            ['assign-items', 'assign exceptions', ['exception_group_ids' => [1]]],
            ['assign-items', 'assign findings', ['finding_fingerprints' => ['selected']]],
            ['dismiss-finding', 'dismiss findings', null],
            ['restore-finding', 'restore findings', null],
            ['mute-alert', 'mute alert rules', ['target' => 'rule']],
            ['list-alert-mutes', 'list alert mutes', ['target' => 'rule']],
            ['unmute-alert', 'unmute alert rules', ['target' => 'rule']],
            ['mute-alert', 'open maintenance windows', ['target' => 'maintenance_window']],
            ['list-alert-mutes', 'list maintenance windows', ['target' => 'maintenance_window']],
            ['unmute-alert', 'close maintenance windows', ['target' => 'maintenance_window']],
        ] as [$tool, $action, $arguments]) {
            $isWrite = ExcubiaAssistantAgent::TOOLS[$tool]::kind() === AiToolKindEnum::Write;
            $hasAccess = $isActive && config()->boolean('excubia.mcp_enabled')
                && (! $isWrite || $canWrite) && $this->tools->allowsTool($tool, $scopes, $arguments ?? []);

            if ($hasAccess) {
                $allowed[] = __($action);
            } else {
                $denied[] = __($action);
            }
        }

        $denied[] = __('manage users, keys or settings');
        $allowedActions = Arr::join($allowed, ', ', __(' and '));
        $can = match (true) {
            $isOAuthClient && $allowed === [] => __('This client has no effective access.'),
            $isOAuthClient => __('This client can :actions in projects its owner can access.', ['actions' => $allowedActions]),
            $allowed === [] => __('This key has no effective access.'),
            default => __('This key can :actions in projects its owner can access.', ['actions' => $allowedActions]),
        };

        return [
            'can' => $can,
            'cannot' => __('It cannot :actions.', ['actions' => Arr::join($denied, ', ', __(' or '))]),
        ];
    }
}
