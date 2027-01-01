<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\DeleteAssistantConversationsAction;
use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Enums\PermissionEnum;
use App\Http\Requests\DeleteAssistantConversationsRequest;
use App\Http\Requests\ResolveAssistantApprovalsRequest;
use App\Http\Requests\StoreAssistantMessageRequest;
use App\Models\User;
use App\Services\AssistantApprovalService;
use App\Services\AssistantConversationService;
use App\Services\SettingsRepositoryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Ai\Responses\AgentResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Assistant chat (#17), behind `excubia.ai_enabled` (404 while off) and `can-use-ai`. The page posts
 * with Inertia and is redirected; the ⌘J side panel posts JSON and gets the thread back. A turn
 * that calls a write tool (#320) waits for the user's approval, posted to approve().
 * ponytail: the answer is awaited in the request (no streaming); stream it when answers get long.
 */
class AssistantController extends Controller
{
    public function __construct(private AssistantConversationService $conversations) {}

    public function index(Request $request): Response
    {
        return $this->render($this->authorizedUser($request), null);
    }

    public function show(Request $request, string $conversation): Response
    {
        $user = $this->authorizedUser($request);

        abort_unless($this->conversations->belongsTo($conversation, $user), 404);

        $before = $request->query('before');
        abort_unless($before === null || (is_string($before) && Str::isUuid($before)), 404);

        return $this->render($user, $conversation, $before);
    }

    public function store(StoreAssistantMessageRequest $request): RedirectResponse|JsonResponse
    {
        /** @var User $user authorized by the request */
        $user = $request->user();
        $conversationId = $request->string('conversation_id')->toString();

        if ($conversationId !== '') {
            $conversationId = $this->conversations->storageId($user, $conversationId);
            abort_if($conversationId === null, 404);
        }

        $agent = new ExcubiaAssistantAgent($user);
        $conversationId === '' ? $agent->forUser($user) : $agent->continue($conversationId, as: $user);

        return $this->respond($request, $user, $conversationId, fn (): AgentResponse => $agent->prompt($request->string('message')->toString()));
    }

    /**
     * Approves or rejects the write calls the conversation waits on (#320) and resumes the turn.
     */
    public function approve(ResolveAssistantApprovalsRequest $request, AssistantApprovalService $approvals): RedirectResponse|JsonResponse
    {
        /** @var User $user authorized by the request */
        $user = $request->user();
        $conversationId = $this->conversations->storageId($user, $request->conversationId());
        abort_if($conversationId === null, 404);

        return $this->respond($request, $user, $conversationId, function () use ($approvals, $user, $conversationId, $request): AgentResponse {
            $response = $approvals->resolve($user, $conversationId, $request->boolean('approved'), $request->boolean('always'));
            abort_if($response === null, 422, __('Nothing in this chat waits for an approval.'));

            return $response;
        });
    }

    /**
     * Runs one assistant turn and answers the page (a redirect) or the side panel (JSON with the thread).
     *
     * @param  callable(): AgentResponse  $prompt
     */
    private function respond(Request $request, User $user, string $conversationId, callable $prompt): RedirectResponse|JsonResponse
    {
        try {
            $response = $prompt();
        } catch (HttpException|AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // The question itself is not logged: only that the provider failed.
            Log::warning('Assistant provider call failed.', ['exception' => $exception::class]);

            if ($request->wantsJson()) {
                return response()->json(['message' => __('The assistant is not reachable. Check the AI provider settings.')], 503);
            }

            Inertia::flash('toast', ['type' => 'error', 'message' => __('The assistant is not reachable. Check the AI provider settings.')]);

            return $conversationId === '' ? to_route('ai.index') : to_route('ai.show', $conversationId);
        }

        $conversationId = $response->conversationId ?? $conversationId;

        if ($request->wantsJson()) {
            return response()->json([
                'conversationId' => $conversationId,
                ...$this->conversations->messages($user, $conversationId),
            ]);
        }

        return to_route('ai.show', $conversationId);
    }

    /**
     * Deletes the selected conversations of the user, as externa-core's bulk delete.
     */
    public function destroy(DeleteAssistantConversationsRequest $request, DeleteAssistantConversationsAction $deleteConversations): RedirectResponse
    {
        $user = $this->authorizedUser($request);
        $count = $deleteConversations->execute($user, $request->conversationIds());

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{1} Chat deleted.|[2,*] :count chats deleted.', $count, ['count' => $count])]);

        return in_array($request->string('current')->toString(), $request->conversationIds(), true) ? to_route('ai.index') : back();
    }

    private function authorizedUser(Request $request): User
    {
        abort_unless(app(SettingsRepositoryService::class)->isAiEnabled(), 404);
        Gate::authorize(PermissionEnum::CanUseAi->value);

        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function render(User $user, ?string $conversationId, ?string $before = null): Response
    {
        return Inertia::render('assistant/index', [
            'conversations' => $this->conversations->conversationsFor($user),
            'conversationId' => $conversationId,
            'isOlderPage' => $before !== null,
            ...($conversationId === null ? ['messages' => [], 'olderMessageId' => null] : $this->conversations->messages($user, $conversationId, $before)),
        ]);
    }
}
