<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ProjectGroup;
use App\Models\UserGroup;
use App\Services\ProjectPerimeterService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;

/**
 * Replaces the user group's project scopes under the group write lock.
 * The grant is the assignment and project membership remains a live SQL relation.
 */
class SyncUserGroupProjectGrantsAction
{
    /** The removed grants one ID page of a sync holds. */
    private const int GRANT_PAGE_SIZE = 500;

    public function __construct(private readonly WriteResourceGrantAction $grants) {}

    /** @param list<int> $projectGroupIds */
    public function execute(UserGroup $group, array $projectGroupIds, bool $isProvisioning = false): bool
    {
        $boundary = $group->organisation_id;
        $requested = ProjectGroup::query()->where('organisation_id', $boundary)->whereKey($projectGroupIds)->get();

        if ($requested->count() !== count(array_unique($projectGroupIds))) {
            throw new RuntimeException('A project group is unavailable in this organisation.');
        }

        // Set differences in SQL: only the requested grants are looked up, removals are read in pages.
        $kept = $projectGroupIds === [] ? [] : array_map(intval(...), $group->projectGroups()->whereIntegerInRaw('project_groups.id', $projectGroupIds)->pluck('project_groups.id')->all());
        $revoked = 0;

        foreach ($group->projectGroups()->when($projectGroupIds !== [], fn ($scope) => $scope->whereNotIn('project_groups.id', $projectGroupIds))
            ->select(['project_groups.id', 'resource_grants.public_id as grant_public_id'])->lazyById(self::GRANT_PAGE_SIZE, 'project_groups.id', 'id') as $projectGroup) {
            $this->grants->revoke((string) $projectGroup->getAttribute('grant_public_id'), $boundary, 'scope-removed');
            $revoked++;
        }

        $added = $requested->whereNotIn('id', $kept);

        foreach ($added as $projectGroup) {
            $revision = DB::table('resource_grant_source_slots')->where('source', 'excubia.project-group')
                ->where('source_public_id', $group->public_id)
                ->where('source_slot', $projectGroup->id)->value('highest_applied_revision');

            $this->grants->create(new ResourceGrantData(
                GrantSubjectEnum::Group,
                $group->public_id,
                $boundary,
                ProjectPerimeterService::PROJECT,
                new ResourceScopeData('project-group', $projectGroup->public_id),
                ProjectPerimeterService::VISIBILITY_BUNDLE,
                GrantEffectEnum::Allow,
                bundleVersion: 1,
                source: 'excubia.project-group',
                sourcePublicId: $group->public_id,
                sourceSlot: $projectGroup->id,
                sourceRevision: (int) $revision + 1,
            ), $isProvisioning);
        }

        return $revoked > 0 || $added->isNotEmpty();
    }
}
