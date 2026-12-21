<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ActivityEventEnum;
use App\Http\Requests\ActivityLogRequest;
use App\Http\Resources\ActivityLogResource;
use App\Models\Activity;
use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Activity log browser with user, action, log and date filters, behind `can-show-activity-logs`
 * (ActivityPolicy). Copied from qiick-io/externa-core; export follows Signaculum's perimeter,
 * newest-first cap, CSV formula neutralisation and export audit lessons.
 */
class ActivityLogController extends Controller
{
    /**
     * ponytail: sync stream cap — queue/zip export if product needs more than 10k rows.
     */
    private const EXPORT_ROW_LIMIT = 10_000;

    public function index(ActivityLogRequest $request, ActivityLogService $activityLogs, #[CurrentUser] User $viewer): Response
    {
        Gate::authorize('viewAny', Activity::class);

        $filters = $request->activityFilters();

        return Inertia::render('admin/activity-logs/index', [
            'activityLogs' => ActivityLogResource::collection($activityLogs->filteredQuery($filters, $viewer)
                ->paginate($request->perPage())
                ->withQueryString()),
            // Labels for the selected users of the user filter; the picker searches the rest.
            'users' => $activityLogs->filterUsers($filters['user_ids'], $viewer)
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(['id', 'public_id', 'first_name', 'last_name', 'email'])
                ->map(fn (User $user): array => ['id' => in_array($user->id, $filters['user_ids'], true) ? $user->id : $user->public_id, 'name' => $user->name, 'email' => $user->email]),
            'events' => ActivityEventEnum::values(),
            'logNames' => ActivityLogRequest::LOG_NAMES,
            'filters' => $filters,
            'exportRowLimit' => self::EXPORT_ROW_LIMIT,
        ]);
    }

    /**
     * Stream filtered activity logs as CSV or JSON (same filters and perimeter as index).
     *
     * Side effects: writes an `activity_exported` audit row before the stream starts
     * (who, filters, format, planned row_count). That audit row is excluded from the stream.
     */
    public function export(ActivityLogRequest $request, ActivityLogService $activityLogs, #[CurrentUser] User $viewer): StreamedResponse
    {
        Gate::authorize('viewAny', Activity::class);

        $format = strtolower($request->string('format')->toString());

        if (! in_array($format, ['csv', 'json'], true)) {
            $format = 'csv';
        }

        $filters = $request->activityFilters();
        $filteredQuery = $activityLogs->filteredQuery($filters, $viewer);
        $plannedCount = min(self::EXPORT_ROW_LIMIT, (clone $filteredQuery)->count());

        // Audit before any bytes leave: a client that never reads the body still leaves a trail.
        // Activity rows are immutable after insert, so row_count is the planned/capped total.
        $exportAudit = activity()
            ->causedBy($viewer)
            ->event(ActivityEventEnum::ActivityExported->value)
            ->withProperties([
                'format' => $format,
                'filters' => $filters,
                'row_count' => $plannedCount,
            ])
            ->useLog('default')
            ->log('Activity log exported');

        $exportAuditId = $exportAudit instanceof Activity ? $exportAudit->getKey() : null;

        // lazyByIdDesc (not cursor): MorphTo causer/subject eager loads must stay hydrated under
        // Model::shouldBeStrict, and descending order keeps the newest rows under the 10k cap.
        // Exclude this request's audit row so an unfiltered export does not include itself.
        $activities = $filteredQuery
            ->when(
                $exportAuditId !== null,
                fn ($activityQuery) => $activityQuery->whereKeyNot($exportAuditId),
            )
            ->limit(self::EXPORT_ROW_LIMIT)
            ->lazyByIdDesc(200);
        $stamp = now('UTC')->format('Y-m-d-His');
        $filename = "activity-logs-{$stamp}.{$format}";

        if ($format === 'json') {
            return response()->streamDownload(function () use ($activities): void {
                echo '[';
                $isFirst = true;

                foreach ($activities as $activity) {
                    /** @var Activity $activity */
                    if (! $isFirst) {
                        echo ',';
                    }

                    $isFirst = false;
                    echo json_encode($this->exportRow($activity), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }

                echo ']';
            }, $filename, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }

        return response()->streamDownload(function () use ($activities): void {
            $output = fopen('php://output', 'w');

            if ($output === false) {
                return;
            }

            // UTF-8 BOM for Excel
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, [
                'public_id',
                'created_at',
                'log_name',
                'event',
                'description',
                'causer_id',
                'causer_email',
                'subject_type',
                'subject_id',
                'changes',
                'properties',
            ]);

            foreach ($activities as $activity) {
                /** @var Activity $activity */
                $row = $this->exportRow($activity);
                fputcsv($output, [
                    $this->csvSafeCell($row['public_id']),
                    $this->csvSafeCell($row['created_at']),
                    $this->csvSafeCell($row['log_name']),
                    $this->csvSafeCell($row['event']),
                    $this->csvSafeCell($row['description']),
                    $this->csvSafeCell($row['causer_id']),
                    $this->csvSafeCell($row['causer_email']),
                    $this->csvSafeCell($row['subject_type']),
                    $this->csvSafeCell($row['subject_id']),
                    $this->csvSafeCell($row['changes']),
                    $this->csvSafeCell($row['properties']),
                ]);
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Same public fields as {@see ActivityLogResource}: UUIDs, short subject type names,
     * filtered properties, and a null causer for soft-deleted users.
     *
     * @return array{
     *     public_id: string,
     *     created_at: string|null,
     *     log_name: string|null,
     *     event: string|null,
     *     description: string|null,
     *     causer_id: string|null,
     *     causer_email: string|null,
     *     subject_type: string|null,
     *     subject_id: string|null,
     *     changes: string,
     *     properties: string
     * }
     */
    private function exportRow(Activity $activity): array
    {
        // Ids come from the loaded relations so organisation MorphTo constraints hide the same
        // outsiders the index already shows as null. Soft-deleted causers stay null too.
        $causer = $activity->causer;
        $subject = $activity->subject;
        $isVisibleCauser = $causer instanceof User && ! $causer->trashed();
        $properties = ActivityLogResource::publicProperties($activity->properties?->toArray() ?? []);
        $changes = $activity->attribute_changes?->toArray() ?? [];

        return [
            'public_id' => $activity->public_id,
            'created_at' => $activity->created_at?->toIso8601String(),
            'log_name' => $activity->log_name,
            'event' => $activity->event,
            'description' => $activity->description,
            'causer_id' => $isVisibleCauser ? $this->publicIdForModel($causer) : null,
            'causer_email' => $isVisibleCauser ? $causer->email : null,
            'subject_type' => $subject !== null ? class_basename((string) $activity->subject_type) : null,
            'subject_id' => $this->publicIdForModel($subject),
            'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'properties' => json_encode($properties, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
        ];
    }

    /**
     * A public UUID from the model's public_id or from a UUID primary key.
     */
    private function publicIdForModel(?Model $model): ?string
    {
        if ($model === null) {
            return null;
        }

        if (array_key_exists('public_id', $model->getAttributes())) {
            $publicId = $model->getAttribute('public_id');

            if (is_string($publicId) && Str::isUuid($publicId)) {
                return $publicId;
            }
        }

        $databaseKey = $model->getKey();

        return is_string($databaseKey) && Str::isUuid($databaseKey) ? $databaseKey : null;
    }

    /**
     * Neutralise Excel / LibreOffice CSV formula injection (=, +, -, @, tab, CR, LF),
     * including cells that only look like formulas after leading spaces.
     */
    private function csvSafeCell(mixed $value): string
    {
        $string = match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_scalar($value) => (string) $value,
            default => '',
        };

        // Spaces only: tab/CR/LF are themselves formula markers and must stay for the check.
        $trimmedLeading = ltrim($string, ' ');

        if ($trimmedLeading !== '' && preg_match('/^[=+\-@\t\r\n]/', $trimmedLeading) === 1) {
            return "'{$string}";
        }

        return $string;
    }
}
