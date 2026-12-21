<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SeverityEnum;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One report pushed by a project with `excubia push`. `report` is the excubia-core JSON report
 * as received; the severity columns count the findings that warn or fail.
 *
 * @property int $id
 * @property string $public_id
 * @property int $project_id
 * @property string $batch_id
 * @property Carbon $received_at
 * @property Carbon $generated_at
 * @property string|null $release release identifier of the deployed code (#106)
 * @property Carbon|null $deployed_at set by `excubia push --deploy`: the report is a deploy marker
 * @property SeverityEnum|null $worst_severity
 * @property int $critical_count
 * @property int $high_count
 * @property int $medium_count
 * @property int $low_count
 * @property int $info_count
 * @property string|null $worst_check_status worst status of the checks that ran: fail, warn or pass (#293)
 * @property int $checks_count checks that ran (not skipped)
 * @property int $failed_checks_count
 * @property array<string, mixed> $report
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['batch_id', 'received_at', 'generated_at', 'release', 'deployed_at', 'worst_severity', 'critical_count', 'high_count', 'medium_count', 'low_count', 'info_count', 'worst_check_status', 'checks_count', 'failed_checks_count', 'report'])]
class HealthReport extends Model
{
    use HasUuids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public const array SUMMARY_COLUMNS = [
        'health_reports.id', 'health_reports.public_id', 'health_reports.project_id', 'received_at', 'generated_at', 'release', 'deployed_at', 'worst_severity',
        'critical_count', 'high_count', 'medium_count', 'low_count', 'info_count',
    ];

    /**
     * Add just the requested payload fields to an explicit column selection. Rebuilding the
     * JSON object preserves types for both current and older report formats.
     *
     * @param  Builder<self>  $query
     * @param  list<string>  $fields
     */
    #[Scope]
    protected function withReportFields(Builder $query, array $fields): void
    {
        $driver = $query->getModel()->getConnection()->getDriverName();
        [$object, $value] = match ($driver) {
            'mysql', 'mariadb' => ['json_object', 'json_extract(report, ?)'],
            'pgsql' => ['json_build_object', 'report::json -> cast(? as text)'],
            default => ['json_object', 'json(report -> ?)'],
        };
        $pairs = [];
        $bindings = [];

        foreach ($fields as $field) {
            $pairs[] = 'cast(? as '.($driver === 'pgsql' ? 'text' : 'char')."), {$value}";
            $bindings[] = $field;
            $bindings[] = $driver === 'pgsql' ? $field : '$.'.$field;
        }

        $query->selectRaw($object.'('.implode(', ', $pairs).') as report', $bindings);
    }

    /** @return array{critical: int, high: int, medium: int, low: int, info: int} */
    public function severityCounts(): array
    {
        return [
            'critical' => $this->critical_count,
            'high' => $this->high_count,
            'medium' => $this->medium_count,
            'low' => $this->low_count,
            'info' => $this->info_count,
        ];
    }

    /**
     * Reports sent by `excubia push --deploy`, the project's deploys.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function deploys(Builder $query): void
    {
        $query->whereNotNull('deployed_at');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'generated_at' => 'datetime',
            'deployed_at' => 'datetime',
            'worst_severity' => SeverityEnum::class,
            'report' => 'array',
        ];
    }
}
