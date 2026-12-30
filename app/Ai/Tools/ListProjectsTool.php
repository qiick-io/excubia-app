<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Services\AssistantQueryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;
use Stringable;

/**
 * One page of projects with staleness and the latest report summary.
 */
class ListProjectsTool extends AssistantTool
{
    private const int MAX_PROJECT_NAME_LENGTH = 255;

    public function description(): Stringable|string
    {
        return 'List up to '.AssistantQueryService::PROJECT_PAGE_SIZE.' projects by name, with slug, enabled, stale and last report time. Includes the latest report summary when report access is granted. Pass nextAfter as after to get the next page.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['after' => $schema->string()->max(self::MAX_PROJECT_NAME_LENGTH)->description('The nextAfter value from the previous page. Omit for the first page.')];
    }

    protected function rules(Request $request): array
    {
        return ['after' => ['nullable', 'string', 'max:'.self::MAX_PROJECT_NAME_LENGTH]];
    }

    protected function read(AssistantQueryService $query, Request $request): ?array
    {
        $scopes = request()->attributes->get(ScopeSetData::class);
        $canReadReports = $this->surface !== 'mcp' || ($scopes instanceof ScopeSetData && $scopes->allows(new ScopeData('reports', 'read')));

        return $query->projects($canReadReports, $request['after'] ?? null);
    }
}
