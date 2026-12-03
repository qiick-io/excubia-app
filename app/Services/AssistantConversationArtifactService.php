<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Qiick\AiConversations\Contracts\ConversationArtifactEraserContract;

/** Clears approval preferences left permanently in cache by older Excubia releases. */
final class AssistantConversationArtifactService implements ConversationArtifactEraserContract
{
    public function forget(array $conversationIds): void
    {
        foreach ($conversationIds as $conversationId) {
            Cache::forget('assistant-always-approved:'.$conversationId);
        }
    }
}
