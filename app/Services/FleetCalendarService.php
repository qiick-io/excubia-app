<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\FleetCalendarQueryData;
use App\Enums\RuntimeSupportStatusEnum;
use App\Models\Project;
use App\Models\ProjectGroup;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Fleet support dates from the latest stored reports, within the already authorized projects.
 *
 * @phpstan-type Option array{value: string, label: string}
 * @phpstan-type CalendarProject array{slug: string, name: string, logoUrl: string|null, groups: list<Option>}
 * @phpstan-type CalendarRow array{project: CalendarProject, name: string, version: string|null, cycle: string|null, activeSupportEndsOn: string|null, securitySupportEndsOn: string|null, deadline: string, status: RuntimeSupportStatusEnum}
 */
class FleetCalendarService
{
    private const IMMINENT_DAYS = 30;

    private const UPCOMING_DAYS = 90;

    public function __construct(private ReportHealthService $health) {}

    /**
     * Options come from visible project memberships before filtering, so changing one field
     * keeps the other options available and never exposes a group with only hidden projects.
     * Rows stay grouped by project so the table shows each project once: the sort orders the
     * runtimes inside a project, then the projects by their first (best) runtime.
     *
     * @param  Collection<int, Project>  $projects  with latestReport and projectGroups loaded
     * @return array{rows: LengthAwarePaginator<int, covariant CalendarRow>, filters: FleetCalendarQueryData, hasRows: bool, projects: list<Option>, groups: list<Option>, today: string, timelineEndsOn: string}
     */
    public function list(Collection $projects, FleetCalendarQueryData $filters): array
    {
        $today = Date::today('UTC')->toImmutable();
        $rows = [];
        $projectOptions = [];
        $groupOptions = [];
        $timelineEndsOn = $today->toDateString();

        foreach ($projects as $project) {
            $projectOptions[] = ['value' => $project->slug, 'label' => $project->name];
            $groups = array_values($project->projectGroups
                ->where('organisation_id', $project->organisation_id)
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->map(fn (ProjectGroup $group): array => ['value' => $group->public_id, 'label' => $group->name])
                ->all());

            foreach ($groups as $group) {
                $groupOptions[$group['value']] = $group;
            }

            foreach ($this->health->runtimes($project->latestReport->report ?? []) as $name => $runtime) {
                $activeEndsOn = $runtime['activeSupportEndsOn'];
                $securityEndsOn = $runtime['securitySupportEndsOn'];
                $deadline = $securityEndsOn ?? $activeEndsOn;

                if ($deadline === null) {
                    continue;
                }

                $timelineEndsOn = max($timelineEndsOn, $activeEndsOn ?? $deadline, $deadline);
                $rows[] = [
                    'project' => ['slug' => $project->slug, 'name' => $project->name, 'logoUrl' => $project->logoUrl(), 'groups' => $groups],
                    'name' => $name,
                    ...$runtime,
                    'deadline' => $deadline,
                    'status' => $this->status($securityEndsOn, $today),
                ];
            }
        }

        [$from, $to] = match ($filters->deadline) {
            'overdue' => [null, $today->subDay()->toDateString()],
            'imminent' => [$today->toDateString(), $today->addDays(self::IMMINENT_DAYS)->toDateString()],
            'upcoming' => [$today->toDateString(), $today->addDays(self::UPCOMING_DAYS)->toDateString()],
            'near-or-ended' => [null, $today->addDays(RuntimeSupportStatusEnum::ENDING_SOON_DAYS)->toDateString()],
            'year' => [$today->toDateString(), $today->addYearNoOverflow()->toDateString()],
            'custom' => [$filters->from, $filters->to],
            default => [null, null],
        };
        $matches = array_values(array_filter($rows, fn (array $row): bool => $this->matches($row, $filters, $from, $to)));
        $projectRows = [];

        foreach ($matches as $row) {
            $projectRows[$row['project']['slug']][] = $row;
        }

        foreach ($projectRows as &$runtimeRows) {
            usort($runtimeRows, function (array $first, array $second) use ($filters): int {
                $sort = $filters->sort === 'name'
                    ? strnatcasecmp($first['name'], $second['name'])
                    : $first['deadline'] <=> $second['deadline'];

                return ($filters->direction === 'desc' ? -$sort : $sort)
                    ?: strnatcasecmp($first['name'], $second['name']);
            });
        }

        unset($runtimeRows);

        $projectGroups = array_values($projectRows);
        usort($projectGroups, function (array $firstRows, array $secondRows) use ($filters): int {
            $first = $firstRows[0];
            $second = $secondRows[0];
            $sort = $filters->sort === 'name'
                ? strnatcasecmp($first['project']['name'], $second['project']['name'])
                : $first['deadline'] <=> $second['deadline'];

            return ($filters->direction === 'desc' ? -$sort : $sort)
                ?: strnatcasecmp($first['project']['slug'], $second['project']['slug']);
        });

        $matches = array_merge(...$projectGroups);
        usort($groupOptions, fn (array $first, array $second): int => strnatcasecmp($first['label'], $second['label']));

        $page = min($filters->page, max(1, (int) ceil(count($matches) / $filters->perPage)));
        $paginator = new LengthAwarePaginator(
            array_slice($matches, ($page - 1) * $filters->perPage, $filters->perPage),
            count($matches),
            $filters->perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        );

        return [
            'rows' => $paginator->withQueryString(),
            'filters' => $filters,
            'hasRows' => $rows !== [],
            'projects' => $projectOptions,
            'groups' => $groupOptions,
            'today' => $today->toDateString(),
            'timelineEndsOn' => $timelineEndsOn,
        ];
    }

    /**
     * The badge measures security support only. An active-only date can still match a deadline.
     */
    private function status(?string $securityEndsOn, CarbonImmutable $today): RuntimeSupportStatusEnum
    {
        return match (true) {
            $securityEndsOn === null => RuntimeSupportStatusEnum::Unknown,
            $securityEndsOn < $today->toDateString() => RuntimeSupportStatusEnum::Ended,
            $securityEndsOn <= $today->addDays(RuntimeSupportStatusEnum::ENDING_SOON_DAYS)->toDateString() => RuntimeSupportStatusEnum::Ending,
            default => RuntimeSupportStatusEnum::Supported,
        };
    }

    /** @param CalendarRow $row */
    private function matches(array $row, FleetCalendarQueryData $filters, ?string $from, ?string $to): bool
    {
        $project = $row['project'];
        $groups = $project['groups'];

        if (($filters->project !== [] && ! in_array($project['slug'], $filters->project, true))
            || ($filters->group !== [] && array_intersect($filters->group, array_column($groups, 'value')) === [])
            || ($filters->status !== null && $row['status'] !== $filters->status)
            || ($filters->deadline === 'near-or-ended' && $row['securitySupportEndsOn'] === null)
            || ($from !== null && $row['deadline'] < $from)
            || ($to !== null && $row['deadline'] > $to)) {
            return false;
        }

        return $filters->search === ''
            || mb_stripos(implode(' ', [
                $project['name'], $project['slug'], ...array_column($groups, 'label'),
                $row['name'], $row['version'] ?? $row['cycle'] ?? '',
            ]), $filters->search) !== false;
    }
}
