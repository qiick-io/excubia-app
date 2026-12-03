<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Enums\AiToolKindEnum;
use App\Models\Project;
use App\Models\User;
use App\Policies\AssistantConversationPolicy;
use App\Services\AssistantQueryService;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Base of the assistant tools, served in the Assistant and over MCP (#17, #234): checks
 * `can-show-projects` for the user who asked, returns the tool's data as JSON, and writes every
 * call to the `ai` activity log (surface, tool, outcome). A missing
 * permission or project comes back as an `error` the model can explain to the user.
 *
 * Read tools implement read(); write tools (#320) extend AssistantWriteTool.
 */
abstract class AssistantTool implements Tool
{
    private bool $isAssistantTurn = false;

    private ?string $conversationId = null;

    /**
     * Over MCP the issuing key is attributed by qiick/laravel-audit (the bound credential).
     *
     * @param  'assistant'|'mcp'  $surface  where the call comes from, for the activity log
     */
    public function __construct(
        protected User $user,
        protected string $surface = 'assistant',
    ) {}

    /**
     * What the tool does to data: read tools never change anything.
     */
    public static function kind(): AiToolKindEnum
    {
        return AiToolKindEnum::Read;
    }

    /**
     * The tool's key in ExcubiaAssistantAgent::TOOLS, also its MCP name and its name in the settings.
     */
    public static function toolName(): string
    {
        return (string) array_search(static::class, ExcubiaAssistantAgent::TOOLS, true);
    }

    /** Recheck the live perimeter at execution, including when a paused turn resumes. */
    public function withinAssistantTurn(?string $conversationId): static
    {
        $this->isAssistantTurn = true;
        $this->conversationId = $conversationId;

        return $this;
    }

    public function handle(Request $request): Stringable|string
    {
        if ($this->isAssistantTurn) {
            app(AssistantConversationPolicy::class)->authorizeTurn($this->user, $this->conversationId);
        }

        $result = $this->run($request);
        $isError = array_key_exists('error', $result);

        $properties = [
            'surface' => $this->surface,
            'tool' => static::toolName(),
            'kind' => static::kind()->value,
            'status' => $isError ? 'error' : 'ok',
        ];

        activity()
            ->useLog('ai')
            ->causedBy($this->user)
            ->event('ai_tool')
            ->withProperties($properties)
            ->log(($this->surface === 'mcp' ? 'MCP' : 'Assistant').' tool '.static::toolName());

        return (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * @return array<mixed> the tool's data, or `['error' => …]`
     */
    protected function run(Request $request): array
    {
        if (! $this->user->can('viewAny', Project::class)) {
            return ['error' => 'The user lacks the can-show-projects permission.'];
        }

        // A missing or invalid argument is an error the model can act on, never a silent default
        // or an exception (#435, #436).
        try {
            $request->validate($this->rules($request), ['in' => 'The :attribute must be one of: :values.']);
        } catch (ValidationException $exception) {
            return ['error' => $exception->validator->errors()->first()];
        }

        return $this->read(app(AssistantQueryService::class)->forUser($this->user), $request)
            ?? ['error' => 'No project or report matches these arguments. Call ListProjects for the slugs.'];
    }

    /**
     * The rules of the tool's arguments, checked before the tool runs.
     *
     * @return array<string, mixed>
     */
    protected function rules(Request $request): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>|list<array<string, mixed>>|null null when nothing matches
     */
    protected function read(AssistantQueryService $query, Request $request): ?array
    {
        return null;
    }
}
