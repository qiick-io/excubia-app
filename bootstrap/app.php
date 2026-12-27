<?php

declare(strict_types=1);

use App\Http\Middleware\AddSuccessorVersionLinkMiddleware;
use App\Http\Middleware\BindWebAccessActorMiddleware;
use App\Http\Middleware\EnforceAbsoluteSessionLifetimeMiddleware;
use App\Http\Middleware\EnsureUserIsActiveMiddleware;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\NormalizeMachineErrorsMiddleware;
use App\Http\Middleware\PreventSensitiveResponseCachingMiddleware;
use App\Http\Middleware\RecordIngestRejectionMiddleware;
use App\Http\Middleware\ScrubInvalidUtf8Middleware;
use App\Http\Middleware\SetResponseLanguageMiddleware;
use App\Http\Middleware\UseHostBoundCookiesMiddleware;
use App\Http\Responses\ErrorPageResponse;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Http\Middleware\EnsureTwoFactorIsEnabledMiddleware;
use Qiick\HttpBasics\Http\SetDeprecationHeadersMiddleware;
use Qiick\HttpBasics\Locale\SetLocaleMiddleware;
use Qiick\HttpBasics\RequestId\AssignRequestIdMiddleware;
use Qiick\HttpBasics\Security\SetSecurityHeadersMiddleware;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\HttpFoundation\Response;

$application = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Auth-free liveness and readiness probes, as externa-core.
        then: function (): void {
            require __DIR__.'/../routes/health.php';
            // The read-only MCP server (#234), outside the web group: no session, no CSRF.
            require __DIR__.'/../routes/mcp.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Apply the cache policy even to errors rendered outside the web group.
        $middleware->prepend([PreventSensitiveResponseCachingMiddleware::class, NormalizeMachineErrorsMiddleware::class]);

        // Pushed reports are stored as sent, so their strings are neither trimmed nor nulled.
        // Permanent-delete confirmation must keep surrounding whitespace for a literal match.
        $middleware->trimStrings(except: [
            'confirmation',
            'typed_name',
            fn (Request $request) => $request->is('api/*'),
        ]);
        $middleware->convertEmptyStringsToNull(except: [fn (Request $request) => $request->is('api/*')]);

        // The throttle is in Laravel's priority list and would be sorted ahead of the rejection
        // recorder, so its 429s were never counted (#244). Rate-limited pushes still cost one
        // counter upsert per endpoint, status, reason and hour, never a row per request.
        $middleware->prependToPriorityList(ThrottleRequests::class, RecordIngestRejectionMiddleware::class);
        // The deprecated push aliases mark their 429s too, so their headers sort ahead of the throttle.
        $middleware->prependToPriorityList(RecordIngestRejectionMiddleware::class, SetDeprecationHeadersMiddleware::class);
        $middleware->prependToPriorityList(RecordIngestRejectionMiddleware::class, AddSuccessorVersionLinkMiddleware::class);
        $middleware->appendToPriorityList(StartSession::class, EnforceAbsoluteSessionLifetimeMiddleware::class);
        $middleware->appendToPriorityList(EnforceAbsoluteSessionLifetimeMiddleware::class, BindWebAccessActorMiddleware::class);

        // Health probes answer in maintenance too, so a platform (Laravel Cloud, Docker) does not
        // mark a deploy failed or restart a container that is down on purpose.
        $middleware->preventRequestsDuringMaintenance(except: ['health/live', 'health/ready']);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'locale', 'accessibility_high_contrast', 'accessibility_reduce_motion', 'table_density_compact']);
        // qiick/laravel-http-basics: the request id outermost, so every response carries
        // X-Request-Id (401, 404, maintenance); the security headers on every response, the full
        // set on web pages and the baseline on the API and MCP.
        $middleware->prepend([AssignRequestIdMiddleware::class, SetSecurityHeadersMiddleware::class, UseHostBoundCookiesMiddleware::class, SetResponseLanguageMiddleware::class]);
        $middleware->web(prepend: [ScrubInvalidUtf8Middleware::class], append: [
            EnforceAbsoluteSessionLifetimeMiddleware::class,
            BindWebAccessActorMiddleware::class,
            EnsureUserIsActiveMiddleware::class,
            SetLocaleMiddleware::class,
            EnsureTwoFactorIsEnabledMiddleware::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Two reset requests for one account at once: the first one stored its token and sends the link.
        // The second is a repeated request, and an error would show that the account exists.
        $isConcurrentPasswordReset = static fn (Throwable $exception): bool => $exception instanceof UniqueConstraintViolationException
            && request()->routeIs('password.email')
            && str_contains($exception->getSql(), config()->string('auth.passwords.'.config()->string('fortify.passwords').'.table'));
        $exceptions->dontReportWhen($isConcurrentPasswordReset);
        $exceptions->render(fn (UniqueConstraintViolationException $exception, Request $request): ?Response => $isConcurrentPasswordReset($exception)
            ? app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => PasswordBroker::RESET_LINK_SENT])->toResponse($request)
            : null);

        // Never flashed back as old input on a validation error (the session is not encrypted).
        $exceptions->dontFlash([
            'current_password',
            'password',
            'password_confirmation',
            'auth_token',
            'assertion',
            'attempt',
            'code',
            'credential',
            'recovery_code',
            'setup_token',
            // Settings secrets (OIDC, Slack, Telegram) and the alert webhook URL.
            'oidc_client_secret',
            'notifier_slack_webhook_url',
            'notifier_telegram_bot_token',
            'webhook_url',
        ]);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*', 'mcp') || $request->expectsJson(),
        );
        // Role writes route through ExclusiveSuperAdmin::write(); a refusal (a race past the form
        // checks, or a promotion by an actor who may not manage super-admins) is a form error.
        $exceptions->map(ExclusiveSuperAdminException::class, fn (): ValidationException => ValidationException::withMessages([
            'roles' => __('This role change is refused: super-admin stands alone, and only a super-admin may make someone one.'),
        ]));
        // The qiick 403 / 404 / 500 / 503 pages for browser requests (#423).
        $exceptions->respond(fn (Response $response, Throwable $exception, Request $request): Response => ErrorPageResponse::from($response, $request));
    })->create();

$application->beforeBootstrapping(RegisterProviders::class, static function (Application $app): void {
    $command = PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === $app->basePath('artisan')
        ? (new ArgvInput)->getFirstArgument()
        : null;
    LegacyMcpOAuthEnvironmentService::prepare($app, $command);
});

return $application;
