<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\AlertFilterData;
use App\Enums\AlertEventEnum;
use App\Enums\SeverityEnum;
use App\Jobs\DeliverAlertJob;
use App\Models\AlertLog;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends an alert (#22) to the configured channels, as queued jobs: the signed webhook, Slack and
 * Telegram each take the events, minimum severity and projects chosen for them in Settings →
 * Integrations; every user who turned alert emails on gets a mail, and every user with in-app
 * alerts on (the default, #296) a notification in the app, when their own filters take it and
 * they can see the project. Nothing is queued when no channel takes the alert. An event
 * without a finding severity takes the admin's severity for it, else its default.
 *
 * Every alert passes through here, so this is where mutes, maintenance windows and maintenance
 * mode suppress it (AlertSuppressionService) and where the alert history row is written (#114).
 * The finding fingerprints of the alert are kept on that row, for the duplicate check and the
 * health re-alert (#143).
 *
 * Inside grouped(), the alerts raised together (one report push) go out as one Slack, Telegram,
 * email and in-app message per channel instead of one per alert; the webhook still gets one signed
 * request per alert, so its payload and event ids stay as they are. Every alert keeps its own
 * history row.
 */
class AlertDispatcherService
{
    /** Lines listed in one grouped Slack or Telegram message; Telegram caps a message at 4096 characters. */
    public const GROUPED_LINES = 15;

    private const int SUBSCRIBER_BATCH_SIZE = 200;

    /**
     * The messages held back by grouped(), per channel.
     *
     * @var array<string, array<string, non-empty-list<array{payload: array<string, mixed>, summary: string, subjects: array<string, string>, projectPublicId: string}>>>|null
     */
    private ?array $group = null;

    public function __construct(
        private SettingsRepositoryService $settings,
        private AlertSuppressionService $suppression,
        private AlertWebhookService $webhooks,
    ) {}

    /**
     * @param  array<string, mixed>  $data  event details (no secrets, no user data)
     * @param  string  $summary  one line for Slack / Telegram, e.g. "laravel/framework: CVE-…"
     * @param  string|null  $subject  the issue the alert is about (finding identity, task id…), for mutes
     * @param  list<string>  $fingerprints  the core finding fingerprints the alert is about
     * @param  string|null  $subjectPublicId  the public id of the person the alert names, if any:
     *                                        its webhook delivery is erased with them
     */
    public function dispatch(AlertEventEnum $event, Project $project, string $summary, array $data = [], ?SeverityEnum $severity = null, ?string $subject = null, array $fingerprints = [], ?string $subjectPublicId = null): void
    {
        $severity ??= $this->settings->alertEventSeverity($event);
        // Stored cut to the column, so the mute, duplicate and throttle lookups compare the stored value.
        $subject = $subject === null ? null : mb_substr($subject, 0, AlertLog::SUBJECT_LENGTH);
        $payload = [
            'id' => (string) Str::uuid(),
            'event' => $event->value,
            'severity' => $severity->value,
            'project' => ['name' => $project->name, 'slug' => $project->slug],
            'occurredAt' => Date::now()->toIso8601ZuluString(),
            // A deleted project has no page any more.
            'url' => $event === AlertEventEnum::ProjectDeleted ? route('dashboard') : route('projects.show', $project->slug),
            'data' => (object) $data,
        ];

        $reason = $this->suppression->reason($project, $event, $subject)
            ?? ($this->suppression->isDuplicate($project, $event, $subject, $fingerprints) ? AlertSuppressionService::DUPLICATE : null)
            ?? ($this->suppression->isThrottled($project, $event, $subject, $severity, $fingerprints) ? AlertSuppressionService::THROTTLED : null);
        $channels = $reason === null ? $this->channels($event, $severity, $project) : [];

        // One transaction, also for a caller without its own (the scheduled stale and EOL
        // checks): the history row commits only with the webhook delivery stored for it.
        // The named person and the name as written into the texts, so a message still queued when
        // they are erased goes out without it (DeliverAlertJob).
        $assigneeName = $data['assignee'] ?? null;
        $subjects = $subjectPublicId !== null && is_string($assigneeName) ? [$subjectPublicId => $assigneeName] : [];

        DB::transaction(function () use ($payload, $project, $event, $severity, $subject, $summary, $reason, $channels, $fingerprints, $subjectPublicId, $subjects): void {
            // The named person under a shared lock, before anything is stored: an erasure locks
            // the row for update first, so either it waits for this alert to commit (and then
            // finds it by subject id), or this sees the person erased and stores no name.
            if ($subjectPublicId !== null && ! User::query()->where('public_id', $subjectPublicId)->where('is_active', true)->sharedLock()->exists()) {
                $summary = str_replace(array_values($subjects), '[erased]', $summary);
                $payload['data'] = (object) array_diff_key((array) $payload['data'], ['assignee' => true]);
                $subjectPublicId = null;
                $subjects = [];
            }

            AlertLog::query()->create([
                'uuid' => $payload['id'],
                'project_id' => $project->id,
                'event' => $event->value,
                'severity' => $severity->value,
                'subject' => $subject,
                'summary' => mb_substr($summary, 0, 500),
                'subject_public_id' => $subjectPublicId,
                'status' => match (true) {
                    $reason !== null => AlertLog::SUPPRESSED,
                    $channels === [] => AlertLog::SKIPPED,
                    default => AlertLog::QUEUED,
                },
                'reason' => $reason,
                'fingerprints' => $fingerprints === [] ? null : $fingerprints,
                'deliveries' => array_fill_keys($channels, AlertLog::QUEUED),
            ]);

            foreach ($channels as $channel) {
                $alert = ['payload' => $payload, 'summary' => $summary, 'subjects' => $subjects, 'projectPublicId' => $project->public_id];

                if ($this->group !== null && $channel !== DeliverAlertJob::WEBHOOK && $event !== AlertEventEnum::ProjectDeleted) {
                    $this->group[$channel][$project->public_id][] = $alert;

                    continue;
                }

                // A deletion snapshots recipient authorization while the project still exists.
                $this->queue($channel, [$alert], $subjectPublicId, $event === AlertEventEnum::ProjectDeleted ? $project->organisation_id : null);
            }
        });
    }

    /**
     * Runs `$callback` and sends the alerts it dispatches together: one message per Slack,
     * Telegram and email channel. Nested calls join the outer group. Nothing is sent when the
     * callback throws (its history rows roll back with the caller's transaction).
     *
     * @param  callable(): void  $callback
     */
    public function grouped(callable $callback): void
    {
        if ($this->group !== null) {
            $callback();

            return;
        }

        $this->group = [];

        try {
            $callback();
        } catch (Throwable $exception) {
            $this->takeGroup();

            throw $exception;
        }

        foreach ($this->takeGroup() as $channel => $alertsByProject) {
            foreach ($alertsByProject as $projectAlerts) {
                $this->queue($channel, $projectAlerts);
            }
        }
    }

    /**
     * Ends grouping and returns the messages it held back.
     *
     * @return array<string, array<string, non-empty-list<array{payload: array<string, mixed>, summary: string, subjects: array<string, string>, projectPublicId: string}>>>
     */
    private function takeGroup(): array
    {
        $group = $this->group ?? [];
        $this->group = null;

        return $group;
    }

    /**
     * Queues one message to one channel. A single alert keeps its own text; several alerts are
     * listed worst first, under the worst one's payload, and the job records the outcome on
     * every alert's history row.
     *
     * @param  non-empty-list<array{payload: array<string, mixed>, summary: string, subjects: array<string, string>, projectPublicId: string}>  $alerts
     * @param  string|null  $subjectPublicId  the person a single webhook alert names
     */
    private function queue(string $channel, array $alerts, ?string $subjectPublicId = null, ?string $deletionOrganisationId = null): void
    {
        // The per-user channels (mail, in-app) render the alerts themselves from the summaries.
        $isPerUser = DeliverAlertJob::emailUserId($channel) !== null || DeliverAlertJob::appUserId($channel) !== null;

        if ($channel === DeliverAlertJob::WEBHOOK) {
            // Never grouped: one signed delivery per alert, the alert id as `webhook-id`.
            $this->webhooks->send($alerts[0]['payload'], $subjectPublicId);

            return;
        }

        if (count($alerts) === 1) {
            ['payload' => $payload, 'summary' => $summary] = $alerts[0];
            $body = $isPerUser ? $summary : $this->line($payload, $summary, true).PHP_EOL.$payload['url'];

            DeliverAlertJob::dispatch($channel, $payload, $body, [], $alerts[0]['subjects'], [$alerts[0]['projectPublicId']], $deletionOrganisationId)->afterCommit();

            return;
        }

        usort($alerts, fn (array $first, array $second): int => SeverityEnum::from($first['payload']['severity'])->rank() <=> SeverityEnum::from($second['payload']['severity'])->rank());
        $lead = $alerts[0]['payload'];
        $items = array_map(fn (array $alert): array => [
            'id' => (string) $alert['payload']['id'],
            'event' => (string) $alert['payload']['event'],
            'severity' => (string) $alert['payload']['severity'],
            'summary' => $alert['summary'],
        ], $alerts);

        $text = '';

        if (! $isPerUser) {
            $lines = array_map(fn (array $alert): string => $this->line($alert['payload'], Str::limit($alert['summary'], 200), false), array_slice($alerts, 0, self::GROUPED_LINES));
            $hidden = count($alerts) - count($lines);
            $text = implode(PHP_EOL, [
                sprintf('[%s] %s: %d alerts', Str::upper((string) $lead['severity']), $lead['project']['name'], count($alerts)),
                ...$lines,
                ...($hidden > 0 ? ["… and {$hidden} more"] : []),
                (string) $lead['url'],
            ]);
        }

        DeliverAlertJob::dispatch($channel, $lead, $text, $items, array_merge(...array_column($alerts, 'subjects')), array_values(array_unique(array_column($alerts, 'projectPublicId'))))->afterCommit();
    }

    /**
     * `[HIGH] finding.new · Shop: summary`, or without the project inside a grouped message.
     *
     * @param  array<string, mixed>  $payload
     */
    private function line(array $payload, string $summary, bool $hasProject): string
    {
        $project = $hasProject ? ' · '.$payload['project']['name'] : '';

        return sprintf('[%s] %s%s: %s', Str::upper((string) $payload['severity']), $payload['event'], $project, $summary);
    }

    /**
     * The configured channels whose filters take the alert, then per active user whose own
     * filters take it and who can see the project: an `email:<user id>` channel when they
     * subscribed to alert emails and verified their address, an `app:<user id>` channel when
     * their in-app alerts are on (#296). Both read the same filters.
     *
     * @return list<string>
     */
    private function channels(AlertEventEnum $event, SeverityEnum $severity, Project $project): array
    {
        $isConfigured = [
            DeliverAlertJob::WEBHOOK => $this->webhooks->isReady(),
            DeliverAlertJob::SLACK => $this->settings->slackWebhookUrl() !== null,
            DeliverAlertJob::TELEGRAM => $this->settings->telegramBotToken() !== null && $this->settings->telegramChatId() !== null,
        ];
        $channels = array_keys(array_filter(
            $isConfigured,
            fn (bool $isReady, string $channel): bool => $project->organisation_id === Organisation::DEFAULT_ID
                && $isReady && $this->settings->alertChannelFilter($channel)->accepts($event, $severity, $project),
            ARRAY_FILTER_USE_BOTH,
        ));

        // Resolve each recipient's live project perimeter before queueing.
        $subscribers = User::query()
            ->inOrganisation($project->organisation_id)
            ->where('is_active', true)
            ->where(fn ($subscribed) => $subscribed
                ->where('has_alert_in_app', true)
                ->orWhere(fn ($mailed) => $mailed->where('has_alert_emails', true)->whereNotNull('email_verified_at')))
            ->lazyById(self::SUBSCRIBER_BATCH_SIZE)
            ->filter(fn (User $user): bool => AlertFilterData::fromStored($user->alert_email_filters, SeverityEnum::High)->accepts($event, $severity, $project)
                && app(ProjectPerimeterService::class)->asRecipient($user, fn (): bool => $user->can('view', $project)));

        // Retain channel names for the existing per-delivery history, not hydrated users.
        foreach ($subscribers as $user) {
            if ($user->has_alert_emails && $user->email_verified_at !== null) {
                $channels[] = DeliverAlertJob::EMAIL.':'.$user->id;
            }

            if ($user->has_alert_in_app) {
                $channels[] = DeliverAlertJob::APP.':'.$user->id;
            }
        }

        return $channels;
    }

    /**
     * A test event on one channel, sent whatever the event and severity filters say.
     */
    public function test(string $channel): void
    {
        $payload = [
            'id' => (string) Str::uuid(),
            'event' => AlertEventEnum::Ping->value,
            'severity' => SeverityEnum::Info->value,
            'project' => null,
            'occurredAt' => Date::now()->toIso8601ZuluString(),
            'url' => route('dashboard'),
            'data' => (object) [],
        ];

        if ($channel === DeliverAlertJob::WEBHOOK) {
            $this->webhooks->send($payload);

            return;
        }

        DeliverAlertJob::dispatch($channel, $payload, 'Excubia test notification: the channel works.');
    }
}
