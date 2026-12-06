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
use Illuminate\Support\Facades\Gate;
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
            'users' => User::query()->visibleTo($viewer)
                ->whereIn('id', $filters['user_ids'])
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(['id', 'first_name', 'last_name', 'email'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]),
            'events' => ActivityEventEnum::values(),
            'logNames' => ActivityLogRequest::LOG_NAMES,
            'filters' => $filters,
            'exportRowLimit' => self::EXPORT_ROW_LIMIT,
        ]);
    }

    /**
     * Stream filtered activity logs as CSV or JSON (same filters and perimeter as index).
     *
     * Side effects: writes an `activity_exported` audit row after the stream finishes
     * (who, filters, format, exported row count).
     */
    public function export(ActivityLogRequest $request, ActivityLogService $activityLogs, #[CurrentUser] User $viewer): StreamedResponse
    {
        Gate::authorize('viewAny', Activity::class);

        $format = strtolower($request->string('format')->toString());

        if (! in_array($format, ['csv', 'json'], true)) {
            $format = 'csv';
        }

        $filters = $request->activityFilters();
        // lazyByIdDesc (not cursor): MorphTo causer/subject eager loads must stay hydrated under
        // Model::shouldBeStrict, and descending order keeps the newest rows under the 10k cap.
        $activities = $activityLogs->filteredQuery($filters, $viewer)
            ->limit(self::EXPORT_ROW_LIMIT)
            ->lazyByIdDesc(200);
        $stamp = now('UTC')->format('Y-m-d-His');
        $filename = "activity-logs-{$stamp}.{$format}";

        $logExport = function (int $rowCount) use ($viewer, $format, $filters): void {
            activity()
                ->causedBy($viewer)
                ->event(ActivityEventEnum::ActivityExported->value)
                ->withProperties([
                    'format' => $format,
                    'filters' => $filters,
                    'row_count' => $rowCount,
                ])
                ->useLog('default')
                ->log('Activity log exported');
        };

        if ($format === 'json') {
            return response()->streamDownload(function () use ($activities, $logExport): void {
                echo '[';
                $isFirst = true;
                $rowCount = 0;

                foreach ($activities as $activity) {
                    /** @var Activity $activity */
                    if (! $isFirst) {
                        echo ',';
                    }

                    $isFirst = false;
                    $rowCount++;
                    echo json_encode($this->exportRow($activity), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }

                echo ']';
                $logExport($rowCount);
            }, $filename, [
                'Content-Type' => 'application/json; charset=UTF-8',
            ]);
        }

        return response()->streamDownload(function () use ($activities, $logExport): void {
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
                'properties',
            ]);

            $rowCount = 0;

            foreach ($activities as $activity) {
                /** @var Activity $activity */
                $row = $this->exportRow($activity);
                $rowCount++;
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
                    $this->csvSafeCell($row['properties']),
                ]);
            }

            fclose($output);
            $logExport($rowCount);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array{
     *     public_id: string,
     *     created_at: string|null,
     *     log_name: string|null,
     *     event: string|null,
     *     description: string|null,
     *     causer_id: int|string|null,
     *     causer_email: string|null,
     *     subject_type: string|null,
     *     subject_id: int|string|null,
     *     properties: string
     * }
     */
    private function exportRow(Activity $activity): array
    {
        // Ids come from the loaded relations so organisation MorphTo constraints hide the same
        // outsiders the index already shows as null.
        $causer = $activity->causer;
        $subject = $activity->subject;
        $email = $causer instanceof User ? $causer->email : null;

        return [
            'public_id' => $activity->public_id,
            'created_at' => $activity->created_at?->toIso8601String(),
            'log_name' => $activity->log_name,
            'event' => $activity->event,
            'description' => $activity->description,
            'causer_id' => $causer?->getKey(),
            'causer_email' => $email,
            'subject_type' => $subject !== null ? $activity->subject_type : null,
            'subject_id' => $subject?->getKey(),
            'properties' => json_encode($activity->properties?->toArray() ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
        ];
    }

    /**
     * Neutralise Excel / LibreOffice CSV formula injection (=, +, -, @, tab, CR).
     */
    private function csvSafeCell(mixed $value): string
    {
        $string = match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_scalar($value) => (string) $value,
            default => '',
        };

        if ($string !== '' && preg_match('/^[=+\-@\t\r]/', $string) === 1) {
            return "'{$string}";
        }

        return $string;
    }
}
