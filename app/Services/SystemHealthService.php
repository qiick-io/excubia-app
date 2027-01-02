<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\PortfolioPageData;
use App\Http\Requests\StorePushedReportRequest;
use App\Jobs\RecordQueueHeartbeatJob;
use App\Models\AlertLog;
use App\Models\IngestRejection;
use App\Models\Project;
use App\Models\PushedBatch;
use App\Models\RuntimeAggregate;
use App\Models\RuntimeHourlyRollup;
use App\Models\User;
use Carbon\CarbonImmutable;
use Composer\InstalledVersions;
use Database\Seeders\CreateSuperAdminSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Qiick\Excubia\Laravel\ExcubiaHeartbeatCommand;
use Throwable;

/**
 * Read model of the System page (#117): the health of this Excubia install. Each item has a
 * status (ok, warning, error, unknown) and the `docs/self-hosting.md` anchor of its fix hint.
 * Only names, counts and times: no host, token, path or payload. Per-project rows list only the
 * projects the viewer may see (`Project::visibleTo`), so a non-admin holding `can-show-system`
 * never learns the names of projects restricted to admins (#152).
 *
 * @phpstan-type Status 'ok'|'warning'|'error'|'unknown'
 */
class SystemHealthService
{
    /** The fix hints, `docs/self-hosting.md` "System page". */
    public const DOCS_URL = 'https://github.com/qiick-io/excubia-app/blob/develop/docs/self-hosting.md';

    /** The excubia-core constraint this app accepts (`docs/compatibility.md`), as the first-run wizard shows. */
    public const CORE_CONSTRAINT = '^1.0@beta';

    /** Where the sidebar's build ID links to (#425). */
    private const UPSTREAM_COMMIT_URL = 'https://github.com/qiick-io/excubia-app/commit/';

    /** A heartbeat this many minutes older than its interval means the scheduler or the queue worker stopped. */
    private const HEARTBEAT_GRACE_MINUTES = 4;

    /** Runtime older than two push intervals is stale, but never before this many minutes. */
    private const RUNTIME_STALE_MINUTES = 15;

    private const ALERT_FAILURES_SHOWN = 10;

    /** The projects one cursor page of a project list holds. */
    public const LIST_PAGE_SIZE = 25;

    /** The project lists the page loads page by page. */
    public const LISTS = ['pushes', 'rejectedProjects', 'ambiguousSchedules', 'skippedRuntime'];

    /** The login of the development super-admin that `.env.example` used to seed with "password" (#225). */
    private const EXAMPLE_ADMIN_EMAIL = 'superadmin@example.com';

    private const EXAMPLE_ADMIN_PASSWORD = 'password';

    public function __construct(
        private ProjectStalenessService $staleness,
        private SettingsRepositoryService $settings,
        private SelfMonitoringService $selfMonitoring,
    ) {}

    /**
     * @return array<string, mixed> one entry per item: `status`, `hint` and its values
     */
    public function snapshot(User $viewer): array
    {
        $scheduler = $this->scheduler();

        return [
            'docsUrl' => self::DOCS_URL,
            'scheduler' => $scheduler,
            'queue' => $this->queue($scheduler['status'] === 'ok'),
            'pushes' => $this->pushes($viewer),
            'rejections' => $this->rejections($viewer),
            'skippedRuntime' => $this->skippedRuntime($viewer),
            'alertFailures' => $this->alertFailures($viewer),
            'rollups' => $this->rollups(),
            'selfMonitoring' => $this->selfMonitoring(),
            'exampleAdmin' => $this->exampleAdmin(),
            'version' => $this->version(),
        ];
    }

    /**
     * The app version from composer.json (the single version source, as in externa-core), or `dev`.
     */
    public static function appVersion(): string
    {
        return once(function (): string {
            $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);

            return is_array($composer) && is_string($composer['version'] ?? null) ? $composer['version'] : 'dev';
        });
    }

    /**
     * The build ID under the version in the sidebar (#425), from the first source that has one:
     *
     * 1. `APP_BUILD` (`app.build`), set by whatever deploys the app: CI, a Docker build arg, a
     *    deploy script. Any string; a commit SHA is shortened and linked.
     * 2. The commit `excubia:record-build` wrote at build time (Composer runs it after every
     *    install), so a host that builds from a git checkout needs no extra step even when it
     *    removes `.git` before the app runs.
     *
     * Null when neither has one: the sidebar shows only the version. docs/self-hosting.md
     * documents it.
     *
     * @param  string|null  $build  the build to describe, by default the configured or recorded one
     * @return array{id: string, url: string|null}|null
     */
    public static function appBuild(?string $build = null): ?array
    {
        $build ??= self::configuredOrRecordedBuild();

        if ($build === null) {
            return null;
        }

        if (preg_match('/^[0-9a-f]{7,40}$/', $build) === 1) {
            return ['id' => substr($build, 0, 7), 'url' => self::UPSTREAM_COMMIT_URL.$build];
        }

        return ['id' => mb_substr($build, 0, 40), 'url' => null];
    }

    /**
     * Where `excubia:record-build` writes the build commit and time.
     */
    public static function buildFile(): string
    {
        return base_path('bootstrap/cache/build.json');
    }

    private static function configuredOrRecordedBuild(): ?string
    {
        $configuredBuild = config('app.build');

        if (is_string($configuredBuild) && trim($configuredBuild) !== '') {
            return trim($configuredBuild);
        }

        // Best effort: a missing (even removed mid-read), unreadable or broken file shows no build
        // ID, never an error page.
        try {
            $recordedBuild = is_file(self::buildFile()) ? json_decode((string) file_get_contents(self::buildFile()), true) : null;
        } catch (Throwable) {
            $recordedBuild = null;
        }

        return is_array($recordedBuild) && is_string($recordedBuild['commit'] ?? null) ? $recordedBuild['commit'] : null;
    }

    /**
     * The last run of excubia-core's `excubia:heartbeat`, which
     * routes/console.php runs every background interval.
     *
     * ponytail: reads the core's cache key; ask the core for a public accessor if it moves.
     *
     * @return array{status: Status, hint: string, lastRunAt: string|null}
     */
    private function scheduler(): array
    {
        $lastRunAt = $this->cachedTime(ExcubiaHeartbeatCommand::CACHE_KEY);

        return [
            'status' => $this->isFresh($lastRunAt) ? 'ok' : 'error',
            'hint' => 'scheduler-heartbeat',
            'lastRunAt' => $lastRunAt?->toIso8601String(),
        ];
    }

    /**
     * The worker's heartbeat (RecordQueueHeartbeatJob, queued by the scheduler), the backlog of
     * the default queue and the failed jobs. Unknown while the scheduler is down, since nothing
     * queues the heartbeat then.
     *
     * @return array{status: Status, hint: string, connection: string, lastRunAt: string|null, pending: int|null, failed: int}
     */
    private function queue(bool $isSchedulerAlive): array
    {
        $connection = (string) config('queue.default');
        $lastRunAt = $this->cachedTime(RecordQueueHeartbeatJob::CACHE_KEY);
        $failed = DB::table((string) config('queue.failed.table', 'failed_jobs'))->count();

        try {
            $pending = Queue::connection()->size();
        } catch (Throwable) {
            $pending = null;
        }

        $status = match (true) {
            $connection === 'sync' || $this->isFresh($lastRunAt) => $failed > 0 ? 'warning' : 'ok',
            ! $isSchedulerAlive => 'unknown',
            default => 'error',
        };

        return [
            'status' => $status,
            'hint' => 'queue-worker',
            'connection' => $connection,
            'lastRunAt' => $lastRunAt?->toIso8601String(),
            'pending' => $pending,
            'failed' => $failed,
        ];
    }

    /**
     * The last report, runtime and exceptions push of each enabled project, one cursor page at a
     * time; the status covers every visible project. Reports are stale after the "Stale after"
     * setting, runtime after two push intervals; exceptions are only pushed when there are some,
     * so they are never stale.
     *
     * @return array{status: Status, hint: string, staleAfterHours: int, projects: list<array<string, mixed>>, projectsNext: string|null, projectsTotal: int}
     */
    private function pushes(User $viewer): array
    {
        $visible = Project::query()->visibleTo($viewer)->where('is_enabled', true);
        $page = $this->listPage($viewer, 'pushes');
        $runtimeCutoff = $this->runtimeCutoff();

        $isReportStale = (clone $visible)
            ->where(fn (Builder $projects) => $projects->whereNull('last_report_at')->orWhere('last_report_at', '<', $this->staleness->cutoff()))
            ->exists();
        $isRuntimeStale = ! $isReportStale && PushedBatch::query()
            ->whereIn('project_id', (clone $visible)->select('projects.id'))
            ->where('type', 'runtime')
            ->groupBy('project_id')
            ->havingRaw('max(received_at) < ?', [$runtimeCutoff])
            ->select('project_id')
            ->exists();

        return [
            'status' => $isReportStale || $isRuntimeStale ? 'warning' : 'ok',
            'hint' => 'pushes-per-project',
            'staleAfterHours' => $this->settings->staleAfterHours(),
            'projects' => $page['data'],
            'projectsNext' => $page['next'],
            'projectsTotal' => $page['total'],
        ];
    }

    /**
     * Rejected pushes of the last 24 hours per endpoint, status and reason, most frequent first,
     * and the visible projects whose accepted token pushed them (a 413 or 422).
     *
     * @return array{status: Status, hint: string, total: int, rows: list<array{endpoint: string, status: int, reason: string, count: int}>, projects: list<array<string, mixed>>, projectsNext: string|null, projectsTotal: int, ambiguousSchedules: list<array<string, mixed>>, ambiguousSchedulesNext: string|null, ambiguousSchedulesTotal: int}
     */
    private function rejections(User $viewer): array
    {
        // Bounded: endpoints, statuses and reasons are fixed words of RecordIngestRejectionMiddleware.
        $rows = array_values(IngestRejection::query()->toBase()
            ->where('bucket', '>=', Date::now()->subDay()->startOfHour())
            ->select(['endpoint', 'status', 'reason', DB::raw('sum(count) as total')])
            ->groupBy(['endpoint', 'status', 'reason'])
            ->orderByDesc('total')
            ->get()
            ->map(fn (object $row): array => [
                'endpoint' => (string) $row->endpoint,
                'status' => (int) $row->status,
                'reason' => (string) $row->reason,
                'count' => (int) $row->total,
            ])
            ->all());
        $total = array_sum(array_column($rows, 'count'));
        // Accepted reports whose applied schedule has ambiguous task ids: a warning, not a rejection.
        $ambiguous = $this->listPage($viewer, 'ambiguousSchedules');
        $rejectedProjects = $this->listPage($viewer, 'rejectedProjects');

        return [
            'status' => $total > 0 || $ambiguous['total'] > 0 ? 'warning' : 'ok',
            'hint' => 'ingest-rejections',
            'total' => $total,
            'rows' => $rows,
            'projects' => $rejectedProjects['data'],
            'projectsNext' => $rejectedProjects['next'],
            'projectsTotal' => $rejectedProjects['total'],
            'ambiguousSchedules' => $ambiguous['data'],
            'ambiguousSchedulesNext' => $ambiguous['next'],
            'ambiguousSchedulesTotal' => $ambiguous['total'],
        ];
    }

    /**
     * Projects whose pushes carried runtime types this app does not know (#111), skipped on store.
     *
     * @return array{status: Status, hint: string, projects: list<array<string, mixed>>, projectsNext: string|null, projectsTotal: int}
     */
    private function skippedRuntime(User $viewer): array
    {
        $projects = $this->listPage($viewer, 'skippedRuntime');

        return ['status' => $projects['total'] === 0 ? 'ok' : 'warning', 'hint' => 'unknown-runtime-types', 'projects' => $projects['data'], 'projectsNext' => $projects['next'], 'projectsTotal' => $projects['total']];
    }

    /**
     * One cursor page of a project list of the page, by name, with the next cursor and the
     * list's total: `pushes` (enabled projects), `rejectedProjects` (rejected pushes in the last
     * 24 hours), `ambiguousSchedules` or `skippedRuntime`. The cursor holds names and public
     * UUIDs only.
     *
     * @return array{data: list<array<string, mixed>>, next: string|null, total: int}
     */
    public function listPage(User $viewer, string $list, mixed $cursor = null): array
    {
        $visible = Project::query()->visibleTo($viewer);
        $projects = match ($list) {
            'pushes' => $visible->where('is_enabled', true),
            'rejectedProjects' => $visible->whereIn('id', app(IngestRejectionService::class)->rejectedProjectIds()),
            'ambiguousSchedules' => $visible->where('ambiguous_schedule_task_ids', '>', 0),
            default => $visible->where('skipped_runtime_aggregates', '>', 0),
        };
        $page = (clone $projects)->orderBy('name')->orderBy('public_id')
            ->cursorPaginate(self::LIST_PAGE_SIZE, ['*'], 'cursor', PortfolioPageData::cursor($cursor));
        $rows = $page->getCollection();
        $data = match ($list) {
            'pushes' => $this->pushRows($rows),
            'rejectedProjects' => $this->countRows($rows, app(IngestRejectionService::class)->totalsFor(array_values(array_map(intval(...), $rows->modelKeys())))),
            'ambiguousSchedules' => $this->countRows($rows, $rows->mapWithKeys(fn (Project $project): array => [$project->id => $project->ambiguous_schedule_task_ids])->all()),
            default => $this->countRows($rows, $rows->mapWithKeys(fn (Project $project): array => [$project->id => $project->skipped_runtime_aggregates])->all()),
        };

        return ['data' => $data, 'next' => $page->nextCursor()?->encode(), 'total' => $projects->count()];
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @param  array<int, int|string>  $counts  project id → count
     * @return list<array{name: string, slug: string, count: int}>
     */
    private function countRows(Collection $projects, array $counts): array
    {
        return array_values($projects->map(fn (Project $project): array => ['name' => $project->name, 'slug' => $project->slug, 'count' => (int) ($counts[$project->id] ?? 0)])->all());
    }

    /**
     * @param  Collection<int, Project>  $projects
     * @return list<array<string, mixed>>
     */
    private function pushRows(Collection $projects): array
    {
        $batches = PushedBatch::query()->toBase()
            ->whereIn('project_id', $projects->modelKeys())
            ->select(['project_id', 'type', DB::raw('max(received_at) as received_at')])
            ->groupBy(['project_id', 'type'])
            ->get()
            ->mapWithKeys(fn (object $row): array => [$row->project_id.'|'.$row->type => CarbonImmutable::parse((string) $row->received_at)]);
        $runtimeCutoff = $this->runtimeCutoff();

        return array_values($projects->map(function (Project $project) use ($batches, $runtimeCutoff): array {
            $runtimeAt = $batches->get($project->id.'|runtime');

            return [
                'name' => $project->name,
                'slug' => $project->slug,
                'reportAt' => $project->last_report_at?->toIso8601String(),
                'isReportStale' => $this->staleness->isStale($project),
                'runtimeAt' => $runtimeAt?->toIso8601String(),
                'isRuntimeStale' => $runtimeAt !== null && $runtimeAt->lt($runtimeCutoff),
                'exceptionsAt' => $batches->get($project->id.'|exceptions')?->toIso8601String(),
            ];
        })->all());
    }

    private function runtimeCutoff(): CarbonImmutable
    {
        return CarbonImmutable::instance(Date::now())->subMinutes(max(self::RUNTIME_STALE_MINUTES, 2 * config()->integer('excubia.push_interval_minutes', 15)));
    }

    /**
     * Alerts of the last 24 hours that one channel failed to deliver (#114), the newest first.
     *
     * @return array{status: Status, hint: string, total: int, latest: list<array{project: string, event: string, channels: list<string>, at: string}>}
     */
    private function alertFailures(User $viewer): array
    {
        $query = AlertLog::query()->where('status', AlertLog::FAILED)->where('created_at', '>=', Date::now()->subDay())
            ->whereIn('project_id', Project::query()->visibleTo($viewer)->select('id'));
        $total = (clone $query)->count();
        $latest = array_values($query->with('project:id,name')->latest()->limit(self::ALERT_FAILURES_SHOWN)->get()
            ->map(fn (AlertLog $log): array => [
                'project' => (string) $log->project?->name,
                'event' => $log->event,
                'channels' => array_keys(array_filter($log->deliveries, fn (string $outcome): bool => $outcome === AlertLog::FAILED)),
                'at' => $log->created_at->toIso8601String(),
            ])
            ->all());

        return ['status' => $total > 0 ? 'warning' : 'ok', 'hint' => 'alert-delivery-failures', 'total' => $total, 'latest' => $latest];
    }

    /**
     * Whether `excubia:backfill-runtime-rollups` (#137) still has to run: runtime aggregates exist
     * from before the oldest hourly rollup. Pruning drops rollups by hour and aggregates by
     * minute, so up to an hour of difference is normal.
     *
     * @return array{status: Status, hint: string, isBackfillPending: bool}
     */
    private function rollups(): array
    {
        $oldestAggregate = RuntimeAggregate::query()->min('bucket');
        $oldestRollup = RuntimeHourlyRollup::query()->min('bucket');
        $isPending = $oldestAggregate !== null && ($oldestRollup === null
            || Carbon::parse((string) $oldestAggregate)->lt(Carbon::parse((string) $oldestRollup)->subHour()));

        return ['status' => $isPending ? 'warning' : 'ok', 'hint' => 'runtime-rollups', 'isBackfillPending' => $isPending];
    }

    /**
     * The runtime types the system project records (#219), from `EXCUBIA_SELF_MONITORING_TYPES`
     * or the defaults of the installed core. A name of that variable that matches no type is a
     * warning: it is a typo, or a type this app or core does not have yet.
     *
     * @return array{status: Status, hint: string, isEnabled: bool, source: 'default'|'environment', types: list<array{type: string, isEnabled: bool, sampleRate: float}>, unknown: list<string>}
     */
    private function selfMonitoring(): array
    {
        $selection = $this->selfMonitoring->typeSelection();

        return [
            'status' => $selection['unknown'] === [] ? 'ok' : 'warning',
            'hint' => 'self-monitoring',
            'isEnabled' => $this->selfMonitoring->isEnabled(),
            ...$selection,
        ];
    }

    /**
     * Whether the example super-admin of the development seeder exists on a server (#225): an
     * error while it still has the password "password", a warning otherwise (a guessable login).
     * Local and testing installs are expected to have it.
     *
     * @return array{status: Status, hint: string, exists: bool, hasDefaultPassword: bool}
     */
    private function exampleAdmin(): array
    {
        $user = app()->environment(CreateSuperAdminSeeder::ENVIRONMENTS)
            ? null
            : User::query()->where('email', self::EXAMPLE_ADMIN_EMAIL)->first();
        $hasDefaultPassword = is_string($user?->password) && Hash::check(self::EXAMPLE_ADMIN_PASSWORD, $user->password);

        return [
            'status' => match (true) {
                $hasDefaultPassword => 'error',
                $user !== null => 'warning',
                default => 'ok',
            },
            'hint' => 'example-admin-account',
            'exists' => $user !== null,
            'hasDefaultPassword' => $hasDefaultPassword,
        ];
    }

    /**
     * @return array{status: Status, hint: string, app: string, core: string|null, coreConstraint: string, protocolVersions: list<int>}
     */
    private function version(): array
    {
        return [
            'status' => 'ok',
            'hint' => 'version-and-compatibility',
            'app' => self::appVersion(),
            'core' => InstalledVersions::isInstalled('qiick/excubia-core') ? InstalledVersions::getPrettyVersion('qiick/excubia-core') : null,
            'coreConstraint' => self::CORE_CONSTRAINT,
            'protocolVersions' => StorePushedReportRequest::PROTOCOL_VERSIONS,
        ];
    }

    private function cachedTime(string $key): ?CarbonImmutable
    {
        try {
            $timestamp = Cache::get($key);
        } catch (Throwable) {
            return null;
        }

        return is_int($timestamp) ? CarbonImmutable::createFromTimestamp($timestamp) : null;
    }

    private function isFresh(?CarbonImmutable $time): bool
    {
        return $time !== null && $time->gte(Date::now()->subMinutes(self::heartbeatStaleMinutes()));
    }

    /** Minutes without a scheduler or queue heartbeat after which it counts as stopped. */
    public static function heartbeatStaleMinutes(): int
    {
        return config()->integer('excubia.background_interval_minutes', 15) + self::HEARTBEAT_GRACE_MINUTES;
    }
}
