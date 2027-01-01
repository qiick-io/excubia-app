<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\HealthReport;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;

/** SQL projections of the latest report for each project in an already authorized portfolio. */
class PortfolioReportService
{
    /** @param Builder<Project> $projects */
    public function latest(Builder $projects): QueryBuilder
    {
        $latest = HealthReport::query()->whereColumn('project_id', 'projects.id')
            ->orderByDesc('received_at')->orderByDesc('id')->limit(1)->select('id');
        $scope = (clone $projects)->reorder()
            ->select(['projects.id as project_id', 'projects.slug as project_slug', 'projects.name as project_name', 'projects.public_id'])
            ->selectSub($latest, 'report_id');

        return $scope->getQuery()->newQuery()->fromSub($scope, 'portfolio_projects')
            ->leftJoin('health_reports', 'health_reports.id', '=', 'portfolio_projects.report_id')
            ->select(['portfolio_projects.*', 'health_reports.report']);
    }

    /**
     * Read JSON fields on the database server. Column names and paths are fixed by these queries.
     *
     * @param  literal-string  $column
     * @param  literal-string  $path
     * @return literal-string
     */
    public function field(string $column, string $path): string
    {
        return match ($this->driver()) {
            'pgsql' => "(jsonb_path_query_first(cast({$column} as jsonb), '$.{$path}') #>> '{}')",
            'mysql', 'mariadb' => "nullif(json_unquote(json_extract({$column}, '$.{$path}')), 'null')",
            default => "json_extract({$column}, '$.{$path}')",
        };
    }

    /**
     * Expand a report array in SQL, yielding no rows for an absent or malformed array.
     *
     * @param  literal-string  $column
     * @param  literal-string  $path
     * @param  literal-string  $alias
     * @return Expression<literal-string&non-falsy-string>
     */
    public function arrayRows(string $column, string $path, string $alias): Expression
    {
        $postgres = "jsonb_path_query_first(cast({$column} as jsonb), '$.{$path}')";
        $json = "json_extract({$column}, '$.{$path}')";

        return new Expression(match ($this->driver()) {
            'pgsql' => "jsonb_array_elements(case when jsonb_typeof({$postgres}) = 'array' then {$postgres} else '[]'::jsonb end) as {$alias}(value)",
            'mysql', 'mariadb' => "json_table(case when json_type({$json}) = 'ARRAY' then {$json} else json_array() end, '$[*]' columns (value json path '$')) as {$alias}",
            default => "json_each(case when json_type({$column}, '$.{$path}') = 'array' then {$json} else '[]' end) as {$alias}",
        });
    }

    /**
     * @param  literal-string  $alias
     * @return literal-string
     */
    public function checkValue(string $alias): string
    {
        return $this->driver() === 'sqlite' ? "case when {$alias}.type = 'object' then {$alias}.value else '{}' end" : "{$alias}.value";
    }

    public function driver(): string
    {
        return (new HealthReport)->getConnection()->getDriverName();
    }
}
