<?php

declare(strict_types=1);

namespace App\AiConversations;

use Illuminate\Database\Eloquent\Model;

/**
 * App-owned identity and boundary for one SDK conversation. A missing row confers no access.
 *
 * @property string $public_id
 * @property string $organisation_id
 */
final class ConversationContext extends Model
{
    public const string TABLE = 'agent_conversation_contexts';

    protected $table = self::TABLE;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }
}
