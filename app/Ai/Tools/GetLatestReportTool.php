<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Services\AssistantQueryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * The findings that warn or fail in a project's latest report, and its skipped checks.
 */
class GetLatestReportTool extends AssistantTool
{
    public function description(): Stringable|string
    {
        return 'Get the latest report of one project: its summary, every finding that warns or fails (check, severity, subject, message, fix hint, evidence URL, advisory ID) and the names of skipped checks. Returns at most '.AssistantQueryService::FINDINGS_PAGE_SIZE.' findings with the total in findingCount. When nextOffset is not null, call again with that offset for the next ones.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug, from ListProjects.')->required(),
            'offset' => $schema->integer()->description('How many findings to skip: nextOffset of the previous call. Default 0.'),
        ];
    }

    protected function rules(Request $request): array
    {
        return [
            'project' => ['required', 'string'],
            'offset' => ['nullable', 'integer', 'min:0'],
        ];
    }

    protected function read(AssistantQueryService $query, Request $request): ?array
    {
        return $query->latestReport((string) $request['project'], (int) ($request['offset'] ?? 0));
    }
}
