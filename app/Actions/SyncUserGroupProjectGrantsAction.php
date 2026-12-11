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
    public function __construct(private readonly WriteResourceGrantAction $grants) {}

    /** @param list<int> $projectGroupIds */
    public function execute(UserGroup $group, array $projectGroupIds, bool $isProvisioning = false): bool
    {
        $boundary = $group->organisation_id;
        $current = $group->projectGroups()->pluck('resource_grants.public_id', 'project_groups.id')->all();
        $requested = ProjectGroup::query()->where('organisation_id', $boundary)->whereKey($projectGroupIds)->get();

        if ($requested->count() !== count(array_unique($projectGroupIds))) {
            throw new RuntimeException('A project group is unavailable in this organisation.');
        }

        foreach (array_diff_key($current, array_flip($projectGroupIds)) as $publicId) {
            $this->grants->revoke($publicId, $boundary, 'scope-removed');
        }

        foreach ($requested->whereNotIn('id', array_keys($current)) as $projectGroup) {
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

        return array_diff(array_keys($current), $projectGroupIds) !== [] || array_diff($projectGroupIds, array_keys($current)) !== [];
    }
}
