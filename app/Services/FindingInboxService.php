<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\FindingInboxData;
use App\Enums\CheckCategoryEnum;
use App\Enums\SeverityEnum;
use App\Models\Finding;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Pagination\LengthAwarePaginator;

/** Filters project findings before hydrating the displayed page. */
class FindingInboxService
{
    private const int FILTER_OPTIONS_LIMIT = 100;

    public function __construct(private FindingLifecycleService $lifecycle) {}

    /** @return array<string, mixed> */
    public function paginate(Project $project, FindingInboxData $inbox, ?User $user, CarbonImmutable $now): array
    {
        $all = Finding::query()->whereBelongsTo($project);
        $open = (clone $all)->active();
        $newSince = $now->subDay();
        $matching = $this->filter(clone $all, $inbox, $user, $newSince);
        $total = $matching->count();
        $page = min($inbox->page, max(1, (int) ceil($total / $inbox->perPage)));
        $rows = $this->order($matching, $inbox)->forPage($page, $inbox->perPage)->get();
        $this->lifecycle->loadSummaries($rows);
        $findings = new LengthAwarePaginator($rows->map(fn (Finding $finding): array => $this->lifecycle->row($finding)), $total, $inbox->perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
        $checkName = $this->jsonField($all, 'checkName');
        $checks = (clone $all)->select('check_id')->addSelect(new Expression("min({$checkName}) as check_name"))
            ->groupBy('check_id')->orderBy('check_id')->limit(self::FILTER_OPTIONS_LIMIT)->toBase()->get();
        $assigneeOptions = User::query()->whereIn('id', (clone $all)->select('assigned_user_id'));
        $assignees = (clone $assigneeOptions)->orderBy('first_name')->orderBy('last_name')->orderBy('public_id')->limit(self::FILTER_OPTIONS_LIMIT)
            ->get(['public_id', 'first_name', 'last_name']);

        return [
            'findings' => $findings->withQueryString()->toArray(),
            'filters' => $inbox->filters(),
            'counts' => ['all' => $all->count(), 'open' => $open->count(), 'mine' => $user === null ? 0 : (clone $open)->where('assigned_user_id', $user->id)->count(), 'new' => $open->where('first_seen_at', '>=', $newSince)->count()],
            'checkOptionsTotal' => (clone $all)->distinct()->count('check_id'),
            'assigneeOptionsTotal' => $assigneeOptions->count(),
            'checks' => $checks->map(fn (object $check): array => ['id' => $check->check_id, 'name' => $check->check_name])->all(),
            'categories' => array_values(array_map(fn (CheckCategoryEnum $category): string => $category->value, array_filter(
                CheckCategoryEnum::cases(), fn (CheckCategoryEnum $category): bool => $this->category(clone $all, $category)->exists(),
            ))),
            'assignees' => $assignees->map(fn (User $assignee): array => ['id' => $assignee->public_id, 'name' => $assignee->name])->all(),
        ];
    }

    /**
     * Resolve a public reference within the same project even when the row is outside the page.
     *
     * @return array<string, mixed>|null
     */
    public function linkedFinding(Project $project, string $reference, ?string $historyCursor): ?array
    {
        $query = Finding::query()->whereBelongsTo($project);
        $subject = $this->jsonField($query, 'subject');
        $advisory = $this->jsonField($query, 'advisoryId');
        $identity = $this->concatenate($query, ['check_id', "'|'", "coalesce({$subject}, '')", "'|'", "coalesce({$advisory}, '')"]);
        $finding = $query->where(fn (Builder $matches) => $matches->where('fingerprint', $reference)->orWhere(new Expression($identity), '=', $reference))
            ->with(['dismisser:id,first_name,last_name', 'assignee:id,public_id,first_name,last_name'])->first();

        return $finding === null ? null : $this->lifecycle->row($finding, $historyCursor, isDetail: true);
    }

    /**
     * @param  Builder<Finding>  $query
     * @return Builder<Finding>
     */
    private function filter(Builder $query, FindingInboxData $inbox, ?User $user, CarbonImmutable $newSince): Builder
    {
        match ($inbox->status) {
            'open' => $query->active(),
            'dismissed' => $query->where('status', 'open')->dismissed(),
            'resolved' => $query->where('status', 'resolved'),
            default => null,
        };

        if ($inbox->dismissalKind !== null) {
            $query->dismissed()->where('dismissed_kind', $inbox->dismissalKind->value);
        }

        if ($inbox->isMine) {
            $query->where('assigned_user_id', $user->id ?? 0);
        }

        if ($inbox->assignees !== []) {
            $assignedPublicIds = array_values(array_filter($inbox->assignees, fn (string $assignee): bool => $assignee !== 'none'));
            $includesUnassigned = in_array('none', $inbox->assignees, true);

            $query->where(function (Builder $assignees) use ($assignedPublicIds, $includesUnassigned): void {
                if ($assignedPublicIds !== []) {
                    $assignees->whereHas('assignee', fn (Builder $users) => $users->whereIn('public_id', $assignedPublicIds));
                }

                if ($includesUnassigned) {
                    $assignees->orWhereNull('assigned_user_id');
                }
            });
        }

        if ($inbox->search !== '') {
            $subject = $this->jsonField($query, 'subject');
            $message = $this->jsonField($query, 'message');
            $advisory = $this->jsonField($query, 'advisoryId');
            $searchText = $this->concatenate($query, ["coalesce({$subject}, '')", "' '", "coalesce({$message}, '')", "' '", "coalesce({$advisory}, '')"]);
            $pattern = '%'.strtr(mb_strtolower($inbox->search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw(new Expression("lower({$searchText}) like ? escape '!'"), [$pattern]);
        }

        $query->when($inbox->isNewOnly, fn (Builder $findings) => $findings->where('first_seen_at', '>=', $newSince))
            ->when($inbox->severity !== null, fn (Builder $findings) => $findings->where('severity', $inbox->severity?->value))
            ->when($inbox->checkId !== '', fn (Builder $findings) => $findings->where('check_id', $inbox->checkId));

        return $inbox->category === null ? $query : $this->category($query, $inbox->category);
    }

    /**
     * @param  Builder<Finding>  $query
     * @return Builder<Finding>
     */
    private function category(Builder $query, CheckCategoryEnum $category): Builder
    {
        $checkIds = CheckCategoryEnum::knownCheckIds();

        return $category === CheckCategoryEnum::Other ? $query->whereNotIn('check_id', $checkIds)
            : $query->whereIn('check_id', array_values(array_filter($checkIds, fn (string $id): bool => CheckCategoryEnum::forCheck($id) === $category)));
    }

    /**
     * Mirrors report priority, with the established opening and resolution tie-breaks.
     *
     * @param  Builder<Finding>  $query
     * @return Builder<Finding>
     */
    private function order(Builder $query, FindingInboxData $inbox): Builder
    {
        if ($inbox->assigneeSortDirection !== null) {
            $name = $this->concatenate($query, ['first_name', "' '", 'last_name']);
            $assignee = User::query()->whereColumn('users.id', 'findings.assigned_user_id')->select(new Expression("lower(trim({$name}))"));
            $query->orderByRaw('case when assigned_user_id is null then 1 else 0 end '.$inbox->assigneeSortDirection)
                ->orderBy($assignee, $inbox->assigneeSortDirection);
        }

        $checkGroups = [];

        foreach (CheckCategoryEnum::knownCheckIds() as $checkId) {
            $checkGroups[$checkId] = CheckCategoryEnum::forCheck($checkId)->rank();
        }

        $infrastructure = array_keys($checkGroups, CheckCategoryEnum::Infrastructure->rank());
        $marks = implode(', ', array_fill(0, count($infrastructure), '?'));
        $status = $this->jsonField($query, 'status');
        $severityRanks = [];

        foreach (SeverityEnum::cases() as $severity) {
            $severityRanks[$severity->value] = $severity->rank();
        }

        return $query->orderByRaw("case when check_id in ({$marks}) and {$status} = 'fail' then 0 else 1 end", $infrastructure)
            ->orderByRaw($this->rankCase('severity', count($severityRanks)), [...$this->rankBindings($severityRanks), count($severityRanks)])
            ->orderByRaw($this->rankCase('check_id', count($checkGroups)), [...$this->rankBindings($checkGroups), CheckCategoryEnum::Other->rank()])
            ->orderBy('status')->orderByDesc('resolved_at')
            ->orderByRaw("case when status = 'resolved' then findings.id end desc")
            ->orderBy('findings.id');
    }

    /** @param literal-string $column
     * @return literal-string
     */
    private function rankCase(string $column, int $count): string
    {
        return 'case '.$column.str_repeat(' when ? then ?', $count).' else ? end';
    }

    /**
     * @param  array<string, int>  $ranks
     * @return list<string|int>
     */
    private function rankBindings(array $ranks): array
    {
        $bindings = [];

        foreach ($ranks as $value => $rank) {
            $bindings[] = $value;
            $bindings[] = $rank;
        }

        return $bindings;
    }

    /**
     * @param  Builder<Finding>  $query
     * @param  literal-string  $field
     * @return literal-string
     */
    private function jsonField(Builder $query, string $field): string
    {
        return match ($query->getModel()->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => "json_unquote(json_extract(finding, '$.{$field}'))",
            'pgsql' => "(finding->>'{$field}')",
            default => "json_extract(finding, '$.{$field}')",
        };
    }

    /**
     * @param  Builder<Finding>  $query
     * @param  list<literal-string>  $expressions
     * @return literal-string
     */
    private function concatenate(Builder $query, array $expressions): string
    {
        return in_array($query->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? 'concat('.implode(', ', $expressions).')' : implode(' || ', $expressions);
    }
}
