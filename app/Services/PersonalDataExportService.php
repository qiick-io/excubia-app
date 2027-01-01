<?php

declare(strict_types=1);

namespace App\Services;

use App\Ai\Agents\ExcubiaAssistantAgent;
use App\Enums\ActivityEventEnum;
use App\Models\Principal;
use App\Models\Project;
use App\Models\User;
use DateTimeInterface;
use Generator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Qiick\Access\Export\AccessExporter;
use Qiick\AiConversations\Export\ConversationExporterService;
use Qiick\AiConversations\Models\ConversationContext;
use Qiick\ApiKeys\Export\ApiKeysExporter;
use Qiick\Audit\Export\AuditExporter;
use Qiick\HttpBasics\Export\HttpBasicsExporter;
use Qiick\McpOAuth\Export\McpOAuthExporter;
use Qiick\Oidc\Export\OidcExporter;
use Qiick\Outbound\Export\OutboundExporter;
use Qiick\Settings\Export\SettingsExporter;
use RuntimeException;
use Throwable;

/**
 * Excubia's export orchestrator (fleet F37, GDPR Art. 15 access and Art. 20 portability): the
 * read-only twin of ErasureOrchestratorService.
 *
 * Every qiick package exporter gets the same trusted subject keys its eraser gets (the user id
 * and public id, the principal and API key public ids), then Excubia adds the stores only it
 * knows, the ones `eraseProductData()` and the tombstone touch. Each store is marked `provided`
 * (portable) or `observed` (access only), and a row may override the store's basis.
 *
 * Fail closed: an exporter that throws aborts the whole export, so a partial document is never
 * handed out as complete. The document is spooled to a private temporary file before download. Records the person only
 * acted on for someone else are references, secrets the person set are presence rows
 * (`value: null, is_secret: true`), and internal digests (token hashes, 2FA secrets, session ids,
 * passkey credentials) are left out.
 *
 * @phpstan-type ExportRow array<string, scalar|null>
 * @phpstan-type ExportStore array{basis: 'provided'|'observed', rows: iterable<ExportRow>}
 */
class PersonalDataExportService
{
    private const PROVIDED = 'provided';

    private const int BATCH_SIZE = 200;

    private const int JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    private const OBSERVED = 'observed';

    public function __construct(
        private AccessExporter $accessExporter,
        private ApiKeysExporter $apiKeysExporter,
        private OidcExporter $oidcExporter,
        private OutboundExporter $outboundExporter,
        private HttpBasicsExporter $httpBasicsExporter,
        private AuditExporter $auditExporter,
        private SettingsExporter $settingsExporter,
        private ConversationExporterService $conversationExport,
    ) {}

    /**
     * The whole document, audited like the erasure: one `personal_data_exported` activity entry
     * that names who asked and how, never the content.
     *
     * @param  'profile'|'cli'  $surface
     * @return array{product: string, exported_at: string, packages: array<string, array<string, array{basis: string, rows: list<array<string, mixed>>}>>}
     *
     * @side-effect Writes one activity log entry once the document is complete.
     */
    public function export(User $user, string $surface, ?User $requestedBy = null): array
    {
        $stream = $this->openStream($user, $surface, $requestedBy);

        try {
            return json_decode((string) stream_get_contents($stream), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Build the complete file before sending a response or writing the audit entry. Spooling to
     * disk keeps the failure behavior of both entry points without building a PHP document.
     *
     * @param  'profile'|'cli'  $surface
     * @return resource
     */
    public function openStream(User $user, string $surface, ?User $requestedBy = null)
    {
        $stream = tmpfile();

        if ($stream === false) {
            throw new RuntimeException('Unable to allocate the personal data export.');
        }

        try {
            $this->write($stream, '{"product":"excubia","exported_at":'.json_encode(now()->utc()->toRfc3339String(), self::JSON_FLAGS).',"packages":{');
            $packageSeparator = '';

            foreach ($this->packages($user) as $package => $stores) {
                $this->write($stream, $packageSeparator.json_encode($package, self::JSON_FLAGS).':{');
                $storeSeparator = '';

                foreach ($stores as $name => $store) {
                    $this->write($stream, $storeSeparator.json_encode($name, self::JSON_FLAGS).':{"basis":'.json_encode($store['basis'], self::JSON_FLAGS).',"rows":[');
                    $rowSeparator = '';

                    foreach ($store['rows'] as $row) {
                        $this->write($stream, $rowSeparator.json_encode($row, self::JSON_FLAGS));
                        $rowSeparator = ',';
                    }

                    $this->write($stream, ']}');
                    $storeSeparator = ',';
                }

                $this->write($stream, '}');
                $packageSeparator = ',';
            }

            $this->write($stream, '}}
');

            if (! rewind($stream)) {
                throw new RuntimeException('Unable to rewind the personal data export.');
            }

            $activity = activity('auth')->performedOn($user)->event(ActivityEventEnum::PersonalDataExported->value)->withProperties(['surface' => $surface]);

            if ($requestedBy instanceof User) {
                $activity->causedBy($requestedBy);
            }

            $activity->log('Personal data exported');

            return $stream;
        } catch (Throwable $exception) {
            fclose($stream);

            throw $exception;
        }
    }

    /** @param resource $stream */
    private function write($stream, string $json): void
    {
        if (fwrite($stream, $json) !== strlen($json)) {
            throw new RuntimeException('Unable to write the personal data export.');
        }
    }

    /** @return Generator<string, array<string, array{basis: string, rows: iterable<array<string, mixed>>}>> */
    private function packages(User $user): Generator
    {
        // Every column, whatever the caller loaded; a read, never PrincipalDirectoryContract::forMember(),
        // which would create a principal.
        $user = User::query()->whereKey($user->getKey())->firstOrFail();
        $userId = (string) $user->getKey();
        $userPublicId = $user->public_id;
        // Package exporters currently accept the complete subject-key array. Read the keys
        // in batches and retain only their UUIDs for that contract.
        $publicIds = array_values(Principal::query()->where('type', 'user')->where('user_id', $user->id)
            ->select('id')->lazyById(self::BATCH_SIZE)->map(fn (Principal $principal): string => (string) $principal->id)
            ->concat($user->apiKeys()->select(['id', 'public_id'])->lazyById(self::BATCH_SIZE)->map(fn ($key): string => $key->public_id))
            ->unique()->all());

        // shortcut: the bounded personal data export contract keeps package export() results as arrays for 1.0, switch each package to its stream when it ships one after 1.0.
        yield 'access' => $this->accessExporter->export($userId, $userPublicId, $publicIds);
        yield 'mcp-oauth' => app(McpOAuthExporter::class)->export($userId, $userPublicId, $publicIds);
        yield 'api-keys' => $this->apiKeysExporter->export($userId, $userPublicId, $publicIds);
        yield 'oidc' => $this->oidcExporter->export($userId, $userPublicId, $publicIds);
        yield 'outbound' => $this->outboundExporter->stream($userId, $userPublicId, $publicIds);
        yield 'http-basics' => $this->httpBasicsExporter->export($userId, $userPublicId, $publicIds);
        yield 'audit' => $this->auditExporter->export($userId, $userPublicId, $publicIds);
        yield 'settings' => $this->settingsExporter->export($userId, $userPublicId, $publicIds);
        yield 'excubia' => $this->productData($user);
    }

    /**
     * Excubia's own stores, named by their tables.
     *
     * @return array<string, ExportStore>
     */
    private function productData(User $user): array
    {
        $projects = Project::query()->visibleTo($user)->select('id', 'slug');

        return [
            'users' => $this->store(self::OBSERVED, $this->userRows($user)),
            'sessions' => $this->store(self::OBSERVED, DB::table('sessions')->where('user_id', $user->id)->select(['id', 'ip_address', 'user_agent', 'last_activity'])->lazyById(self::BATCH_SIZE)
                ->map(fn (object $session): array => [
                    'ip_address' => $session->ip_address,
                    'user_agent' => $session->user_agent,
                    'last_activity_at' => $this->instant(Carbon::createFromTimestampUTC((int) $session->last_activity)),
                ])),
            'browser_sessions' => $this->store(self::OBSERVED, DB::table('browser_sessions')->where('user_id', $user->id)->select(['id', 'public_id', 'ip_address', 'user_agent_summary', 'is_remembered', 'authenticated_at', 'last_activity_at', 'expires_at', 'revoked_at'])->lazyById(self::BATCH_SIZE)
                ->map(fn (object $session): array => [
                    'public_id' => $session->public_id,
                    'ip_address' => $session->ip_address,
                    'user_agent_summary' => $session->user_agent_summary,
                    'is_remembered' => (bool) $session->is_remembered,
                    'authenticated_at' => $this->instant($session->authenticated_at),
                    'last_activity_at' => $this->instant($session->last_activity_at),
                    'expires_at' => $this->instant($session->expires_at),
                    'revoked_at' => $this->instant($session->revoked_at),
                ])),
            // The token is a digest: only that a reset is pending.
            'password_reset_tokens' => $this->store(self::OBSERVED, DB::table('password_reset_tokens')->where('email', $user->email)->get(['created_at'])
                ->map(fn (object $token): array => ['created_at' => $this->instant($token->created_at)])),
            // The credential is the authenticator's key material: the name and the stamps only.
            'passkeys' => $this->store(self::OBSERVED, DB::table('passkeys')->where('user_id', $user->id)->select(['id', 'name', 'created_at', 'last_used_at'])->lazyById(self::BATCH_SIZE)
                ->map(fn (object $passkey): array => [
                    'name' => $passkey->name,
                    'created_at' => $this->instant($passkey->created_at),
                    'last_used_at' => $this->instant($passkey->last_used_at),
                ])),
            'user_project_pins' => $this->store(self::PROVIDED, DB::table('user_project_pins')->useWritePdo()->joinSub($projects, 'projects', 'projects.id', '=', 'user_project_pins.project_id')
                ->where('user_project_pins.user_id', $user->id)
                ->select(['user_project_pins.id', 'projects.slug', 'user_project_pins.position', 'user_project_pins.created_at'])
                ->lazyById(self::BATCH_SIZE, 'user_project_pins.id', 'id')
                ->map(fn (object $pin): array => ['project' => $pin->slug, 'position' => (int) $pin->position, 'created_at' => $this->instant($pin->created_at)])),
            ...$this->conversationExport->export($user, static fn (ConversationContext $context): array => [
                'always_approved_tools' => json_encode(
                    array_values(array_intersect(
                        array_keys(ExcubiaAssistantAgent::TOOLS),
                        is_array($context->metadata['always_approved_tools'] ?? null)
                            ? array_filter($context->metadata['always_approved_tools'], is_string(...))
                            : [],
                    )),
                    JSON_THROW_ON_ERROR,
                ),
            ]),
            'notifications' => $this->store(self::OBSERVED, app(UserNotificationsService::class)->visibleTo($user)->reorder()
                ->select(['id', 'type', 'data', 'read_at', 'created_at'])->lazyById(self::BATCH_SIZE)
                ->map(fn (object $notification): array => [
                    'type' => class_basename($notification->type),
                    'data' => (string) $notification->getRawOriginal('data'),
                    'read_at' => $this->instant($notification->read_at),
                    'created_at' => $this->instant($notification->getAttribute('created_at')),
                ])),
            // Alerts that name the person (an assignee), found by public id as the erasure does.
            'alert_logs' => $this->store(self::OBSERVED, DB::table('alert_logs')->useWritePdo()->joinSub($projects, 'projects', 'projects.id', '=', 'alert_logs.project_id')
                ->where('alert_logs.subject_public_id', $user->public_id)
                ->select(['alert_logs.id', 'projects.slug', 'alert_logs.event', 'alert_logs.summary', 'alert_logs.created_at'])
                ->lazyById(self::BATCH_SIZE, 'alert_logs.id', 'id')
                ->map(fn (object $alert): array => ['project' => $alert->slug, 'event' => $alert->event, 'summary' => $alert->summary, 'created_at' => $this->instant($alert->created_at)])),
            // Records the person acted on: references, never the project's data.
            'findings' => $this->store(self::OBSERVED, $this->references('findings', 'assigned_user_id', $user, 'assigned', 'updated_at')
                ->concat($this->references('findings', 'dismissed_by_user_id', $user, 'dismissed', 'dismissed_at', ['dismissed_reason']))),
            'finding_events' => $this->store(self::OBSERVED, DB::table('finding_events')->useWritePdo()->join('findings', 'findings.id', '=', 'finding_events.finding_id')
                ->where('finding_events.user_id', $user->id)
                ->whereIn('findings.project_id', (clone $projects)->select('id'))
                ->select(['finding_events.id', 'findings.public_id', 'finding_events.event', 'finding_events.reason', 'finding_events.occurred_at'])
                ->lazyById(self::BATCH_SIZE, 'finding_events.id', 'id')
                ->map(fn (object $event): array => [
                    'finding_id' => (string) $event->public_id,
                    'event' => $event->event,
                    'reason' => $event->reason,
                    'occurred_at' => $this->instant($event->occurred_at),
                ])),
            'exception_groups' => $this->store(self::OBSERVED, $this->references('exception_groups', 'assigned_user_id', $user, 'assigned', 'updated_at')),
            'alert_mutes' => $this->store(self::OBSERVED, $this->references('alert_mutes', 'user_id', $user, 'created', 'created_at')),
            // Anonymous rows whose typed identifier is the only link, so only when and that it failed.
            'activity_log' => $this->store(self::OBSERVED, $this->failedSignIns($user)),
        ];
    }

    /**
     * Anonymous attempts on the account's verified email since the account acquired the address.
     *
     * @return Generator<int, ExportRow>
     */
    private function failedSignIns(User $user): Generator
    {
        $dates = app(UserIdentifierDatesService::class);

        foreach ($dates->failedSignIns($dates->verifiedFailedSignInIdentifiers($user)) as $activity) {
            yield ['event' => 'failed', 'at' => $this->instant($activity->created_at)];
        }
    }

    /**
     * The profile the person set (portable), what Excubia recorded about it, and presence rows for
     * the password and two-factor setup: never their hashes, secrets or recovery codes.
     *
     * @return list<ExportRow>
     */
    private function userRows(User $user): array
    {
        $rows = [
            [
                'basis' => self::PROVIDED,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'username' => $user->username,
                'locale' => $user->locale,
                'timezone' => $user->timezone,
                'has_weekly_digest' => (bool) $user->has_weekly_digest,
                'has_alert_emails' => (bool) $user->has_alert_emails,
                'has_alert_in_app' => (bool) $user->has_alert_in_app,
                'alert_email_filters' => $user->getRawOriginal('alert_email_filters'),
            ],
            [
                'basis' => self::OBSERVED,
                'public_id' => $user->public_id,
                'is_active' => (bool) $user->is_active,
                'email_verified_at' => $this->instant($user->email_verified_at),
                'email_set_at' => $this->instant($user->email_set_at),
                'username_set_at' => $this->instant($user->username_set_at),
                'last_login_at' => $this->instant($user->last_login_at),
                'last_login_ip' => $user->last_login_ip,
                'two_factor_confirmed_at' => $this->instant($user->two_factor_confirmed_at),
                'created_at' => $this->instant($user->created_at),
                'updated_at' => $this->instant($user->updated_at),
            ],
        ];

        // Presence only: the raw column is checked, never decrypted.
        foreach (['password', 'two_factor_secret', 'two_factor_recovery_codes'] as $secretColumn) {
            if ($user->getRawOriginal($secretColumn) !== null) {
                $rows[] = ['basis' => self::PROVIDED, 'field' => $secretColumn, 'value' => null, 'is_secret' => true];
            }
        }

        return $rows;
    }

    /**
     * Reference rows for project records the person acted on: which record, what, when.
     *
     * @param  list<string>  $ownColumns  free text the person wrote on the record
     * @return LazyCollection<int, non-empty-array<string, string|null>>
     */
    private function references(string $table, string $userColumn, User $user, string $action, string $atColumn, array $ownColumns = []): LazyCollection
    {
        $projects = Project::query()->visibleTo($user)->select('id', 'slug');

        return DB::table($table)->useWritePdo()->joinSub($projects, 'projects', 'projects.id', '=', $table.'.project_id')
            ->where($table.'.'.$userColumn, $user->id)
            ->select([$table.'.id as cursor_id', $table.'.public_id', 'projects.slug', $table.'.'.$atColumn.' as at', ...array_map(fn (string $column): string => $table.'.'.$column, $ownColumns)])
            ->lazyById(self::BATCH_SIZE, $table.'.id', 'cursor_id')
            ->map(fn (object $record): array => [
                'type' => $table,
                'id' => (string) $record->public_id,
                'project' => (string) $record->slug,
                'action' => $action,
                'at' => $this->instant($record->at),
                ...array_map(fn (string $column): ?string => $record->{$column} === null ? null : (string) $record->{$column}, array_combine($ownColumns, $ownColumns)),
            ]);
    }

    /**
     * @param  'provided'|'observed'  $basis
     * @param  iterable<ExportRow>  $rows
     * @return ExportStore
     */
    private function store(string $basis, iterable $rows): array
    {
        return ['basis' => $basis, 'rows' => $rows];
    }

    /** Stored timestamps are UTC (the app timezone); RFC 3339 UTC out. */
    private function instant(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return ($value instanceof DateTimeInterface ? Carbon::instance($value) : Carbon::parse((string) $value, 'UTC'))->utc()->toRfc3339String();
    }
}
