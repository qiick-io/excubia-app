<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Services\AssistantQueryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * What changed between two reports of a project: new and resolved findings.
 */
class CompareReportsTool extends AssistantTool
{
    public function description(): Stringable|string
    {
        return 'Compare two reports of one project and return the findings that are new and those that are resolved. Without report ids it compares the latest report with the previous one. Returns at most '.AssistantQueryService::FINDINGS_PAGE_SIZE.' findings of each kind, with the totals in newCount and resolvedCount, and says when a list is truncated.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug, from ListProjects.')->required(),
            'from_report_id' => $schema->string()->description('Older report UUID, from GetReportHistory.'),
            'to_report_id' => $schema->string()->description('Newer report UUID, from GetReportHistory.'),
        ];
    }

    protected function rules(Request $request): array
    {
        return [
            'project' => ['required', 'string'],
            'from_report_id' => ['nullable', 'uuid'],
            'to_report_id' => ['nullable', 'uuid'],
        ];
    }

    protected function read(AssistantQueryService $query, Request $request): ?array
    {
        return $query->compareReports(
            (string) $request['project'],
            isset($request['from_report_id']) ? (string) $request['from_report_id'] : null,
            isset($request['to_report_id']) ? (string) $request['to_report_id'] : null,
        );
    }
}
