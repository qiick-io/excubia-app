<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\RecordAlertDeliveryAction;
use App\Jobs\DeliverAlertJob;
use App\Jobs\SendAlertWebhooksJob;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Qiick\Outbound\Contracts\WebhookSecretResolverContract;
use Qiick\Outbound\Delivery\WebhookDeliveryCoordinator;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookMessage;

/**
 * The signed alert webhook (#22) on qiick/laravel-outbound: Excubia has one instance-level
 * endpoint, subscribed to every alert type, with a signing secret the package generates.
 *
 * Sending stores one delivery per alert (the `webhook-id` is the alert's id) and queues a run of
 * the package's worker, so the first attempt goes out at once; retries, `Retry-After`,
 * auto-disable and body retention are the package's, driven by the per-minute schedule.
 */
class AlertWebhookService
{
    public function __construct(
        private readonly WebhookDeliveryCoordinator $coordinator,
        private readonly WebhookSecretResolverContract $secrets,
        private readonly RecordAlertDeliveryAction $recordDelivery,
    ) {}

    public function endpoint(): ?WebhookEndpoint
    {
        return WebhookEndpoint::query()->oldest('id')->first();
    }

    /**
     * Whether alerts can be sent: an active endpoint the package can sign for (exactly one live
     * primary secret, as its own resolver decides).
     */
    public function isReady(): bool
    {
        $endpoint = $this->endpoint();

        if ($endpoint === null || ! $endpoint->is_active) {
            return false;
        }

        try {
            $this->secrets->signingSetFor($endpoint);
        } catch (WebhookException) {
            return false;
        }

        return true;
    }

    /**
     * Stores the delivery of one alert payload, then queues the worker run that sends it once the
     * surrounding transaction commits.
     *
     * @param  array<string, mixed>  $payload  see AlertDispatcherService
     * @param  string|null  $subjectPublicId  the public id of the person the alert names (an
     *                                        assignee): OutboundEraser cancels the delivery and
     *                                        drops its body when that person is erased
     *
     * @side-effect Writes webhook_deliveries rows (or marks the alert's webhook failed without an
     * endpoint); queues SendAlertWebhooksJob after the commit.
     */
    public function send(array $payload, ?string $subjectPublicId = null): void
    {
        if ($subjectPublicId !== null && ! $this->isActiveSubject($subjectPublicId)) {
            // The person was erased (or deactivated) after the alert named them: neither their
            // name nor their id goes out.
            $payload['data'] = (object) array_diff_key((array) ($payload['data'] ?? []), ['assignee' => true]);
            $subjectPublicId = null;
        }

        $data = $payload;
        unset($data['id'], $data['event']);

        $message = new WebhookMessage(
            (string) $payload['id'],
            (string) $payload['event'],
            DateTimeImmutable::createFromInterface(Date::now()),
            $data,
        );

        // Stored with the alert, in the caller's transaction: a rollback drops both, and once the
        // alert is committed its delivery is too, for the schedule to send if the job never runs.
        if ($this->coordinator->dispatch($message, subjectPublicId: $subjectPublicId)->isEmpty()) {
            // The endpoint was cleared or disabled since the alert chose its channels: nothing
            // will send it, so the history says so instead of waiting forever.
            $this->recordDelivery->execute($message->id, DeliverAlertJob::WEBHOOK, false);

            return;
        }

        DB::afterCommit(fn () => SendAlertWebhooksJob::dispatch());
    }

    /**
     * Whether the person an alert names may still appear in it. A shared lock on their row, in the
     * alert's transaction: an erasure locks the row for update before it locks the person out, so
     * either it waits for this delivery to commit (and its outbound step then cancels it), or this
     * reads the person as inactive.
     */
    private function isActiveSubject(string $subjectPublicId): bool
    {
        return User::query()->where('public_id', $subjectPublicId)->where('is_active', true)->sharedLock()->exists();
    }
}
