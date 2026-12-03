<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Qiick\AiConversations\Services\ConversationLifecycleService;

/**
 * Deletes selected chats within the owner's current organisation.
 */
class DeleteAssistantConversationsAction
{
    public function __construct(private readonly ConversationLifecycleService $conversations) {}

    /**
     * @param  list<string>  $conversationIds
     * @return int the number of conversations deleted
     */
    public function execute(User $user, array $conversationIds): int
    {
        return $this->conversations->deleteSelected($user, $conversationIds);
    }
}
