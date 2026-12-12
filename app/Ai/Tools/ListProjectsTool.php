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
 * Every project with whether it is stale and the summary of its latest report.
 */
class ListProjectsTool extends AssistantTool
{
    public function description(): Stringable|string
    {
        return 'List every project: name, slug, enabled, stale and last report time. Includes the latest report summary when report access is granted. Call it first to learn the project slugs.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function read(AssistantQueryService $query, Request $request): ?array
    {
        $scopes = request()->attributes->get(ScopeSetData::class);
        $canReadReports = $this->surface !== 'mcp' || ($scopes instanceof ScopeSetData && $scopes->allows(new ScopeData('reports', 'read')));

        return ['projects' => $query->projects($canReadReports)];
    }
}
