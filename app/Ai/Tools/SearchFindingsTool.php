<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Enums\SeverityEnum;
use App\Services\AssistantQueryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Findings across projects, filtered by severity, package, advisory, check or dates.
 */
class SearchFindingsTool extends AssistantTool
{
    private const int MAX_FILTER_LENGTH = 255;

    public function description(): Stringable|string
    {
        return 'Search findings that warn or fail across projects (or one). It reads the latest reports by default, or reports received within from/to. It checks up to '.AssistantQueryService::SEARCH_PROJECT_LIMIT.' projects and '.AssistantQueryService::SEARCH_REPORT_LIMIT.' reports, and returns at most '.AssistantQueryService::SEARCH_LIMIT.' matches. If isTruncated is true, narrow the project or date range.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->max(self::MAX_FILTER_LENGTH)->description('Limit to one project slug.'),
            'minimum_severity' => $schema->string()->enum(SeverityEnum::values())->description('Only findings at this severity or worse.'),
            'package' => $schema->string()->max(self::MAX_FILTER_LENGTH)->description('Part of the subject, usually a Composer or npm package name such as guzzlehttp/guzzle.'),
            'advisory_id' => $schema->string()->max(self::MAX_FILTER_LENGTH)->description('Exact advisory id, such as GHSA-xxxx or CVE-xxxx.'),
            'check_id' => $schema->string()->max(self::MAX_FILTER_LENGTH)->description('Exact check id, such as composer-audit.'),
            'from' => $schema->string()->description('Start date, YYYY-MM-DD.'),
            'to' => $schema->string()->description('End date, YYYY-MM-DD.'),
        ];
    }

    protected function rules(Request $request): array
    {
        $textFilter = ['nullable', 'string', 'max:'.self::MAX_FILTER_LENGTH];

        return [
            'project' => $textFilter,
            'minimum_severity' => ['nullable', Rule::in(SeverityEnum::values())],
            'package' => $textFilter,
            'advisory_id' => $textFilter,
            'check_id' => $textFilter,
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    protected function read(AssistantQueryService $query, Request $request): ?array
    {
        return $query->searchFindings([
            'project' => $request['project'] ?? null,
            'minimumSeverity' => $request['minimum_severity'] ?? null,
            'package' => $request['package'] ?? null,
            'advisoryId' => $request['advisory_id'] ?? null,
            'checkId' => $request['check_id'] ?? null,
            // Optional rules skip a blank string, so a blank date counts as no date.
            'from' => filled($request['from'] ?? null) ? $request['from'] : null,
            'to' => filled($request['to'] ?? null) ? $request['to'] : null,
        ]);
    }
}
