<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Laravel\Ai\Jobs\InvokeAgent;
use RuntimeException;
use Throwable;

/** Reuses the SDK runner while keeping prompts and provider failures out of plaintext queue records. */
final class ReplyToAssistantConversationJob extends InvokeAgent implements ShouldBeEncrypted
{
    public function handle(): void
    {
        try {
            parent::handle();
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException('The queued assistant turn failed.');
        }
    }
}
