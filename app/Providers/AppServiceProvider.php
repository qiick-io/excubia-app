<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\RecordAlertDeliveryAction;
use App\Console\QueueResumeCommand;
use App\Console\ResilientQueueWorkCommand;
use App\Contracts\FileScannerContract;
use App\Enums\ActivityEventEnum;
use App\Jobs\DeliverAlertJob;
use App\Models\Activity as ActivityModel;
use App\Models\ApiKey;
use App\Models\Project;
use App\Models\User;
use App\Models\UserGroup;
use App\Policies\ActivityPolicy;
use App\Policies\AssistantConversationPolicy;
use App\Policies\JobPolicy;
use App\Policies\PermissionPolicy;
use App\Policies\RolePolicy;
use App\Policies\SystemHealthPolicy;
use App\Policies\UserGroupPolicy;
use App\Services\AccessResponderService;
use App\Services\ActiveUsersService;
use App\Services\ActivityRetentionService;
use App\Services\ApiKeyAuthorizerService;
use App\Services\ApiKeyDiagnosticReporterService;
use App\Services\ApiKeyErasureRepositoryService;
use App\Services\ApiKeyExpiryRecipientService;
use App\Services\ApiKeyRepositoryService;
use App\Services\AssistantConversationArtifactService;
use App\Services\AuditOrganisationResolverService;
use App\Services\ClamAvFileScannerService;
use App\Services\EnvironmentMaintenanceModeService;
use App\Services\ErasureOrchestratorService;
use App\Services\JobMonitorQueryService;
use App\Services\LocalePreferencesService;
use App\Services\MemoisedUncompromisedVerifierService;
use App\Services\OidcBreakGlassPolicyService;
use App\Services\OidcSecondFactorChallengeService;
use App\Services\OidcSettingsRepositoryService;
use App\Services\OidcSsoSettingsService;
use App\Services\OidcUserProvisioningService;
use App\Services\ProjectPerimeterService;
use App\Services\ProjectPushCredentialBucketService;
use App\Services\QueueBurstService;
use App\Services\ResourceAccessGovernanceService;
use App\Services\SelfMonitoringService;
use App\Services\SettingsRepositoryService;
use App\Services\SystemHealthService;
use App\Services\TwoFactorRequirementService;
use App\Services\UserIdentifierDatesService;
use App\Settings\ExcubiaSettingsSchema;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\FileBasedMaintenanceMode;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\MaintenanceModeManager;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Queue\Console\ResumeCommand;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Qiick\Access\Contracts\ActiveUsersContract;
use Qiick\Access\Contracts\AuthorizationResponderContract;
use Qiick\Access\Contracts\PerimeterActorResolverContract;
use Qiick\Access\Contracts\ResourceGrantGovernanceContract;
use Qiick\Access\Contracts\ResourceRoleDelegationContract;
use Qiick\Access\Contracts\RoleCatalogContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Contracts\TwoFactorPolicyContract;
use Qiick\Access\Contracts\TwoFactorResponderContract;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Access\Laravel\SpatieTeamContext;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\AiConversations\Contracts\ConversationArtifactEraserContract;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Events\ConversationChangedEvent;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\ApiKeyUsageService;
use Qiick\ApiKeys\Contracts\ApiKeyErasureRepositoryContract;
use Qiick\ApiKeys\Contracts\ApiKeyExportRepositoryContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\ExpiryRecipientResolverContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Qiick\ApiKeys\IpAllowlistService;
use Qiick\ApiKeys\TokenCodecService;
use Qiick\Audit\Contracts\OrganisationResolverContract;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;
use Qiick\HttpBasics\Contracts\DefaultLocaleResolverContract;
use Qiick\HttpBasics\Contracts\SupportedLocalesContract;
use Qiick\Oidc\Contracts\BreakGlassPolicyContract;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Contracts\SecondFactorChallengeContract;
use Qiick\Oidc\Contracts\SsoSettingsContract;
use Qiick\Oidc\Contracts\UserProvisioningContract;
use Qiick\Oidc\Services\SsoOnlyModeService;
use Qiick\Oidc\Services\UserLinkingService;
use Qiick\Outbound\Events\WebhookDeliveredEvent;
use Qiick\Outbound\Events\WebhookDeliveryFailedEvent;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Override only the opt-in flag after Inertia registers its defaults, including redaction.
        config(['inertia.devtools.enabled' => config('inertia.devtools_enabled') === true]);

        $this->app->extend(ResumeCommand::class, fn (): ResumeCommand => new QueueResumeCommand);
        $this->app->extend(WorkCommand::class, fn (): WorkCommand => new ResilientQueueWorkCommand(
            $this->app->make('queue.worker'), $this->app->make('cache.store'),
        ));
        $this->app->bind(ConversationPolicyContract::class, AssistantConversationPolicy::class);
        $this->app->bind(ConversationArtifactEraserContract::class, AssistantConversationArtifactService::class);

        // Scoped, not a singleton: it reads through qiick/laravel-settings, whose memo lives for
        // one request or job, so a queue worker never keeps a stale value.
        $this->app->scoped(SettingsRepositoryService::class);
        $this->app->singleton(UserIdentifierDatesService::class);
        $this->app->tag([ExcubiaSettingsSchema::class], SettingsSchemaContract::class);
        // Registered after qiick/laravel-access, so this wraps its Have I Been Pwned verifier.
        $this->app->scoped(MemoisedUncompromisedVerifierService::VERDICTS, fn (): ArrayObject => new ArrayObject);
        $this->app->extend(
            UncompromisedVerifier::class,
            fn (UncompromisedVerifier $verifier, Application $app): MemoisedUncompromisedVerifierService => new MemoisedUncompromisedVerifierService($verifier, $app),
        );
        // The `excubia` maintenance driver (config/app.php): the file one, plus EXCUBIA_MAINTENANCE_SECRET.
        $this->app->afterResolving(MaintenanceModeManager::class, fn (MaintenanceModeManager $manager) => $manager->extend(
            'excubia',
            fn (): EnvironmentMaintenanceModeService => new EnvironmentMaintenanceModeService(new FileBasedMaintenanceMode),
        ));
        $this->registerOidcBindings();
        $this->registerApiKeyBindings();
        $this->registerAccessBindings();
        $this->app->bind(OrganisationResolverContract::class, AuditOrganisationResolverService::class);
        $this->registerHttpBasicsBindings();
        $this->registerFileScannerBinding();
    }

    /** Keeps the scanner unbound until an operator explicitly enables it. */
    private function registerFileScannerBinding(): void
    {
        // An older release's configuration cache must still boot so upgrade can refresh it.
        $driver = config()->string('excubia.upload_scanner', 'off');

        if ($driver === 'off') {
            return;
        }

        if ($driver !== 'clamav') {
            throw new RuntimeException('excubia.upload_scanner must be off or clamav.');
        }

        $endpoint = config()->string('excubia.clamav_endpoint');

        if (! str_starts_with($endpoint, 'unix:///') && ! str_starts_with($endpoint, 'tcp://')) {
            throw new RuntimeException('excubia.clamav_endpoint must be a Unix or TCP socket URL.');
        }

        $this->app->singleton(FileScannerContract::class, fn (): FileScannerContract => new ClamAvFileScannerService($endpoint));
    }

    /**
     * Plugs Excubia's locales into qiick/laravel-http-basics' locale negotiation.
     */
    protected function registerHttpBasicsBindings(): void
    {
        config(['http-basics.idempotency.max_body_bytes' => config('excubia.push_max_kilobytes') * 1024]);
        $this->app->bind(CredentialBucketResolverContract::class, ProjectPushCredentialBucketService::class);
        $this->app->bind(SupportedLocalesContract::class, LocalePreferencesService::class);
        $this->app->bind(DefaultLocaleResolverContract::class, LocalePreferencesService::class);
    }

    /**
     * Plugs Excubia into qiick/laravel-access (Gate::before, resolver, 2FA middleware,
     * principals): the super-admin role name, the two-factor rule and the 403 response.
     */
    protected function registerAccessBindings(): void
    {
        $this->app->bind(RoleCatalogContract::class, AccessResponderService::class);
        $this->app->bind(ActiveUsersContract::class, ActiveUsersService::class);
        $this->app->bind(AuthorizationResponderContract::class, AccessResponderService::class);
        $this->app->bind(TwoFactorPolicyContract::class, TwoFactorRequirementService::class);
        $this->app->bind(TwoFactorResponderContract::class, TwoFactorRequirementService::class);
        $this->app->scoped(TeamContextContract::class, fn (): SpatieTeamContext => $this->app->make(SpatieTeamContext::class));
        $this->app->singleton(ResourceRegistryService::class, ProjectPerimeterService::registry(...));
        $this->app->scoped(ProjectPerimeterService::class);
        $this->app->alias(ProjectPerimeterService::class, PerimeterActorResolverContract::class);
        $this->app->scoped(ResourceAccessGovernanceService::class);
        $this->app->alias(ResourceAccessGovernanceService::class, ResourceGrantGovernanceContract::class);
        $this->app->alias(ResourceAccessGovernanceService::class, ResourceRoleDelegationContract::class);
    }

    /**
     * Plugs Excubia into qiick/laravel-api-keys: its storage, its owner and scope rules, the
     * expiry recipients (the first-use log is written by the repository, with the stamp). The authenticator is built here because its
     * limits come from config; the failed-attempt brake is the package's, sized by
     * `api-keys.failed_attempts_per_minute`.
     */
    protected function registerApiKeyBindings(): void
    {
        $this->app->bind(ApiKeyRepositoryContract::class, ApiKeyRepositoryService::class);
        $this->app->bind(KeyAuthorizerContract::class, ApiKeyAuthorizerService::class);
        $this->app->bind(ScopeVocabularyContract::class, ApiKeyAuthorizerService::class);
        $this->app->bind(ExpiryRecipientResolverContract::class, ApiKeyExpiryRecipientService::class);
        // Used only by the user erasure (ErasureOrchestratorService), never by authentication.
        $this->app->bind(ApiKeyErasureRepositoryContract::class, ApiKeyErasureRepositoryService::class);
        // Used only by the personal data export (PersonalDataExportService).
        $this->app->bind(ApiKeyExportRepositoryContract::class, ApiKeyErasureRepositoryService::class);

        $this->app->bind(ApiKeyAuthenticationService::class, fn (Application $app): ApiKeyAuthenticationService => new ApiKeyAuthenticationService(
            codec: $app->make(TokenCodecService::class),
            repository: $app->make(ApiKeyRepositoryContract::class),
            authorizer: $app->make(KeyAuthorizerContract::class),
            vocabulary: $app->make(ScopeVocabularyContract::class),
            ipAllowlist: new IpAllowlistService,
            usageRecorder: new ApiKeyUsageService,
            clock: $app->make(ClockContract::class),
            attemptLimiter: $app->make(AttemptLimiterContract::class),
            failedAttemptLimiter: $app->make(FailedAttemptLimiterService::class),
            usageThrottleSeconds: config()->integer('api-keys.usage_throttle_seconds', 60),
            bypassThrottleOnIpChange: config()->boolean('api-keys.usage_bypass_throttle_on_ip_change', true),
            defaultRateLimitPerMinute: config()->integer('api-keys.default_rate_limit_per_minute', 60),
            exceptionReporter: $app->make(ApiKeyDiagnosticReporterService::class),
        ));
    }

    /**
     * Plugs Excubia into qiick/laravel-oidc (#356). Its provider registers first, so these
     * bindings replace its defaults: the provider settings, JIT, auto-link, SSO-only mode and the
     * button label come from Settings → Application instead of `config('oidc.*')`.
     *
     * The package builds UserLinkingService and SsoOnlyModeService from config values, so both
     * are rebuilt here with the settings; their other arguments keep the package's config.
     */
    protected function registerOidcBindings(): void
    {
        $this->app->bind(ProviderConfigurationRepositoryContract::class, OidcSettingsRepositoryService::class);
        $this->app->bind(SsoSettingsContract::class, OidcSsoSettingsService::class);
        $this->app->bind(UserProvisioningContract::class, OidcUserProvisioningService::class);
        $this->app->bind(SecondFactorChallengeContract::class, OidcSecondFactorChallengeService::class);
        $this->app->bind(BreakGlassPolicyContract::class, OidcBreakGlassPolicyService::class);

        $this->app->bind(UserLinkingService::class, fn (Application $app): UserLinkingService => new UserLinkingService(
            userProvisioning: $app->make(UserProvisioningContract::class),
            events: $app->make(Dispatcher::class),
            isAutoLinkEnabled: $app->make(SsoSettingsContract::class)->isAutoLinkEnabled(),
            isJitEnabled: $app->make(SsoSettingsContract::class)->isUserProvisioningEnabled(),
            isVerifiedEmailRequired: config()->boolean('oidc.require_verified_email', true),
            allowedDomains: [],
            emailColumn: 'email',
            activeColumn: 'is_active',
        ));

        $this->app->bind(SsoOnlyModeService::class, fn (Application $app): SsoOnlyModeService => new SsoOnlyModeService(
            configurationRepository: $app->make(ProviderConfigurationRepositoryContract::class),
            breakGlassPolicy: $app->make(BreakGlassPolicyContract::class),
            isOnlyModeConfigured: $this->isSsoOnlyEnabledOrUnreadable($app),
            buttonLabel: $app->make(SettingsRepositoryService::class)->oidcButtonLabel(),
            breakGlassQueryParameter: 'local',
        ));
    }

    /** A settings outage keeps SSO-only mode on, as the package's own binding does. */
    private function isSsoOnlyEnabledOrUnreadable(Application $app): bool
    {
        try {
            return $app->make(SsoSettingsContract::class)->isSsoOnlyEnabled();
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Pause polling costs two cache reads per worker loop on the database store. Off for every
        // process, so queue:pause and queue:resume refuse instead of claiming a pause no worker reads.
        Worker::$pausable = false;
        $this->configureDefaults();
        $this->configureAuthorization();
        $this->registerAuthActivityListeners();
        $this->registerAlertWebhookListeners();
        // Inertia keeps shared props on a singleton: a long-lived worker would show one visitor's props to the next.
        Event::listen(RequestHandled::class, static fn () => Inertia::flushShared());
        // A purge run by hand uses the policy of Settings → General, like the scheduled one.
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (in_array($event->command, ActivityRetentionService::PURGE_COMMANDS, true)) {
                app(ActivityRetentionService::class)->applyPolicy();
            }

            // The minute cron asks the cache for `schedule:pause` even when no task is due: that query
            // alone keeps a database that suspends when idle awake. With a task due it still asks.
            if ($event->command === 'schedule:run' && app(Schedule::class)->dueEvents($this->app)->isEmpty()) {
                Schedule::withoutInterruptionPolling();
            }
        });
        $this->configureApiKeyGuard();
        $this->configureRateLimiting();
        $this->configureTrustedProxies();
        // Jobs queued by a command wait for the scheduler's next run; those of a request do not.
        if (config('excubia.queue_runner') === 'scheduler' && ! $this->app->runningInConsole()) {
            Event::listen(JobQueued::class, fn () => app(QueueBurstService::class)->startAfterResponse());
        }
        // Excubia's own runtime and exceptions for the system project (#84). Tests register the
        // collectors explicitly (SystemTelemetryTest), so the suite never records itself.
        if (! $this->app->runningUnitTests()) {
            app(SelfMonitoringService::class)->register($this->app);
        }
    }

    /**
     * Registers the `api_key` request guard (#351): resolves the owner from the ApiKey the
     * AuthenticateApiKeyMiddleware attached to the request. Never touches the web session.
     */
    protected function configureApiKeyGuard(): void
    {
        Auth::viaRequest('api_key', function (Request $request): ?User {
            $apiKey = $request->attributes->get(ApiKey::class);

            return $apiKey instanceof ApiKey ? $apiKey->owner : null;
        });
    }

    /**
     * Trusts the reverse proxies of `excubia.trusted_proxies` (`TRUSTED_PROXIES`), a
     * comma-separated list of addresses or CIDRs. Nothing is trusted by default, and an empty
     * value leaves Laravel Cloud's own load balancer detection in effect.
     *
     * @throws RuntimeException at boot when the list holds a catch-all entry
     */
    protected function configureTrustedProxies(): void
    {
        $proxies = array_values(array_filter(array_map(trim(...), explode(',', (string) config('excubia.trusted_proxies')))));

        if ($proxies === []) {
            return;
        }

        // A catch-all lets any client that reaches the app port forge its IP, scheme and host.
        foreach ($proxies as $proxy) {
            if (in_array($proxy, ['*', '**'], true) || str_ends_with($proxy, '/0')) {
                throw new RuntimeException("TRUSTED_PROXIES must list the reverse proxy addresses or CIDRs as the app sees them. Remove the catch-all entry \"{$proxy}\". On Laravel Cloud leave TRUSTED_PROXIES empty.");
            }
        }

        TrustProxies::at($proxies);
    }

    /**
     * `excubia-push`: pushes per minute for one project, or per IP for a missing or unknown token.
     * Keying on the token itself would give every made-up token its own bucket (#51), so a client
     * could send unlimited requests by changing the token on each one.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('excubia-push', function (Request $request): Limit {
            $project = app(ProjectPerimeterService::class)->ingestProject($request->bearerToken());
            $request->attributes->set(Project::class, $project);

            return Limit::perMinute(config('excubia.push_requests_per_minute'))
                ->by($project === null ? 'ip:'.$request->ip() : 'project:'.$project->id);
        });
    }

    /**
     * Policies of the models without a conventional name. qiick/laravel-access registers the only
     * Gate::before: permission abilities resolve from direct and group roles, super-admin passes
     * every ability without a Policy, and API actors (personal keys) never get either pass.
     * Policies still apply their own rules (for example, built-in roles stay read-only for everyone).
     */
    protected function configureAuthorization(): void
    {
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(UserGroup::class, UserGroupPolicy::class);
        Gate::policy(ActivityModel::class, ActivityPolicy::class);
        Gate::policy(Permission::class, PermissionPolicy::class);
        // Queue rows have no model: the queue monitor's policy is keyed on its read service.
        Gate::policy(JobMonitorQueryService::class, JobPolicy::class);
        Gate::policy(SystemHealthService::class, SystemHealthPolicy::class);

    }

    /**
     * Writes the alert webhook's outcome on the alert's history row (#114): qiick/laravel-outbound
     * announces a delivery the receiver accepted, or one that ran out of attempts (or was refused
     * for good). The delivery's `event_id` is the alert's id.
     */
    protected function registerAlertWebhookListeners(): void
    {
        $recordOutcome = function (string $deliveryPublicId, bool $isSent): void {
            $alertId = WebhookDelivery::query()->where('public_id', $deliveryPublicId)->value('event_id');

            if (is_string($alertId)) {
                app(RecordAlertDeliveryAction::class)->execute($alertId, DeliverAlertJob::WEBHOOK, $isSent);
            }
        };

        Event::listen(ConversationChangedEvent::class, static function (ConversationChangedEvent $event): void {
            $activity = activity('ai');

            if (($member = AccessContext::current()?->user) instanceof User) {
                $activity->causedBy($member);
            }

            $activity->event('ai_conversation_'.$event->action)->withProperties([
                'surface' => 'assistant',
                'public_id' => $event->publicId,
                'organisation_id' => $event->organisationId,
                'status' => $event->status,
            ])->log('Assistant conversation '.$event->action);
        });

        Event::listen(WebhookDeliveredEvent::class, fn (WebhookDeliveredEvent $event) => $recordOutcome($event->deliveryPublicId, true));
        Event::listen(WebhookDeliveryFailedEvent::class, fn (WebhookDeliveryFailedEvent $event) => $recordOutcome($event->deliveryPublicId, false));
    }

    /**
     * Logs logins, logouts and failed login attempts in the `auth` log.
     */
    protected function registerAuthActivityListeners(): void
    {
        ActivityModel::creating(function (ActivityModel $activity): void {
            if ($activity->event === ActivityEventEnum::BrowserSessionsRevoked->value) {
                // The actor and count are sufficient. The audit package's usual client
                // attribution would otherwise store the requesting browser's IP and user agent.
                $activity->properties = $activity->properties?->except(['ip', 'user_agent']);
            }
        });

        Event::listen(Login::class, function (Login $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            activity()
                ->causedBy($event->user)
                ->useLog('auth')
                ->event('login')
                ->log('User logged in');
        });

        Event::listen(Logout::class, function (Logout $event): void {
            // A self-deleted account logs out after its erasure: no new row with its IP.
            if (! $event->user instanceof User || app(ErasureOrchestratorService::class)->isBeingErased($event->user)) {
                return;
            }

            activity()
                ->causedBy($event->user)
                ->useLog('auth')
                ->event('logout')
                ->log('User logged out');
        });

        Event::listen(Failed::class, function (Failed $event): void {
            $identifier = $event->credentials['email'] ?? null;

            activity()
                ->causedByAnonymous()
                ->useLog('auth')
                ->event('failed')
                ->withProperties([
                    'identifier' => is_string($identifier) ? $identifier : null,
                ])
                ->log('Failed login attempt');
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        $this->assertOutboundHttpsOnly();

        // Lazy loading, silently discarded and missing attributes throw outside
        // production, so tests catch them (qiick standards, Automated checks).
        Model::shouldBeStrict(! app()->isProduction());

        // Replaces the qiick/laravel-access default with the administrator's settings.
        Password::defaults(fn (): Password => app(SettingsRepositoryService::class)->passwordRule());

        // Values echoed into Markdown mails (the weekly digest) come from pushed reports: escape
        // their `[` and `<`, so a package or task name cannot plant a link in the email (#51).
        Markdown::withSecuredEncoding();
    }

    /**
     * Alert deliveries are HTTPS-only: a self-hoster must not weaken that in production via
     * OUTBOUND_HTTPS_ONLY (adversarial review of #399 / #400).
     *
     * @throws RuntimeException when production would allow plain HTTP outbound
     */
    protected function assertOutboundHttpsOnly(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        // Read the published config (env() is forbidden outside config/). Config already
        // fail-closes via filter_var(…, FILTER_NULL_ON_FAILURE) === true.
        if (! self::outboundHttpsOnlyIsStrictlyEnabled(config('outbound.ssrf.https_only'))) {
            throw new RuntimeException(
                'OUTBOUND_HTTPS_ONLY must be true in production: alert deliveries must use HTTPS.',
            );
        }
    }

    /**
     * Fail-closed parse of OUTBOUND_HTTPS_ONLY: only filter_var(…, FILTER_VALIDATE_BOOLEAN,
     * FILTER_NULL_ON_FAILURE) === true counts as enabled. Values such as "0", "no", "off", ""
     * or null are rejected (a PHP (bool) cast or === false would let several of those through).
     */
    public static function outboundHttpsOnlyIsStrictlyEnabled(mixed $raw): bool
    {
        return filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }
}
