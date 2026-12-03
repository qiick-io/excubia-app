<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\AiConversations\ConversationLifecycleService;
use Illuminate\Console\Command;

/** Removes inactive conversations and orphan messages after the operator's retention window. */
final class PruneAssistantConversationsCommand extends Command
{
    protected $signature = 'excubia:prune-assistant-conversations {--dry-run : Count records without deleting them}';

    protected $description = 'Prune expired assistant conversations and orphan messages';

    public function handle(ConversationLifecycleService $conversations): int
    {
        $retentionSetting = config('excubia.ai_conversation_retention_days');

        if ($retentionSetting === null) {
            $this->info('Assistant conversation retention is disabled.');

            return self::SUCCESS;
        }

        $retentionDays = (is_int($retentionSetting) || is_string($retentionSetting))
            ? filter_var($retentionSetting, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($retentionDays === false) {
            $this->error('EXCUBIA_AI_CONVERSATION_RETENTION_DAYS must be a positive integer or null.');

            return self::FAILURE;
        }

        $isDryRun = (bool) $this->option('dry-run');
        $count = $conversations->prune($retentionDays, $isDryRun);
        $this->info(($isDryRun ? 'Would prune' : 'Pruned')." {$count} conversations or orphan messages.");

        return self::SUCCESS;
    }
}
