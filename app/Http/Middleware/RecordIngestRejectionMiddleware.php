<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\RecordIngestRejectionAction;
use App\Enums\AlertEventEnum;
use App\Models\Project;
use App\Services\AlertDispatcherService;
use App\Services\ProjectPerimeterService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Counts the 4xx answers of admitted pushes (#117) for the System page. The reason is a fixed word
 * or, for a 422, the first invalid field with list indexes as `*`
 * (`runtime.aggregates.*.count`): field names come from the push schema, never values, the body
 * or the token. Recording never changes the answer.
 *
 * Token rejections also raise `push.rejected` (#22) once `excubia.push_rejected_alert_after`
 * of them come within an hour: per project for a disabled one (403), per client for a missing,
 * unknown or revoked token (401), which has no project and so alerts on the system project
 * (#70). The client is only a hashed cache key that expires with the hour: no IP is stored.
 *
 * A push whose token was accepted is also counted for its project. A 413 or 422 of such a push
 * is lost data the client does not send again, and a daily report has one chance a day, so the
 * first one raises `push.rejected` on the project at once, then at most once a day per endpoint
 * while the pushes keep being rejected.
 */
class RecordIngestRejectionMiddleware
{
    /** Rejections of the content of a push from a known project: too large or invalid. */
    private const array CONTENT_REJECTIONS = [Response::HTTP_REQUEST_ENTITY_TOO_LARGE, Response::HTTP_UNPROCESSABLE_ENTITY];

    private const int CONTENT_ALERT_SECONDS = 86400;

    public const string CONTENT_ALERT_KEY = 'push-rejected:content';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();

        if ($status >= 400 && $status < 500 && $status !== Response::HTTP_TOO_MANY_REQUESTS) {
            try {
                // Set by AuthenticateProjectTokenMiddleware once the token names an enabled project.
                $project = $request->attributes->get('project');
                $project = $project instanceof Project ? $project : null;
                $reason = $this->reason($response);

                app(RecordIngestRejectionAction::class)->execute($this->endpoint($request), $status, $reason, $project);
                $this->alertTokenRejections($request, $status);

                if ($project !== null) {
                    $this->alertContentRejections($project, $this->endpoint($request), $status, $reason);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $response;
    }

    /**
     * Counts a 401 or 403 in its hour and raises `push.rejected` when the count reaches the
     * threshold, so one burst alerts once (the hourly alert throttle covers several clients).
     */
    private function alertTokenRejections(Request $request, int $status): void
    {
        $isDisabled = $status === Response::HTTP_FORBIDDEN;

        if (! $isDisabled && $status !== Response::HTTP_UNAUTHORIZED) {
            return;
        }

        $resolvedProject = $request->attributes->get(Project::class);

        if ($isDisabled && ! $resolvedProject instanceof Project) {
            return;
        }

        $threshold = max(1, (int) config('excubia.push_rejected_alert_after'));
        $key = 'push-rejected:'.($resolvedProject instanceof Project && $isDisabled
            ? 'project:'.$resolvedProject->id
            : 'client:'.hash('sha256', (string) $request->ip()));

        if (RateLimiter::increment($key, 3600) !== $threshold) {
            return;
        }

        $project = $isDisabled ? $resolvedProject : app(ProjectPerimeterService::class)->scheduledProjects()->where('is_system', true)->first();

        if (! $project instanceof Project) {
            return;
        }

        $summary = $isDisabled
            ? "{$threshold} pushes to this disabled project within an hour"
            : "{$threshold} pushes with a missing, unknown or revoked token from one client within an hour";

        app(AlertDispatcherService::class)->dispatch(AlertEventEnum::PushRejected, $project, $summary, [
            'reason' => $isDisabled ? 'disabled' : 'token',
            'count' => $threshold,
            'endpoint' => $this->endpoint($request),
        ], subject: $isDisabled ? 'disabled' : 'token');
    }

    /**
     * Raises `push.rejected` for the first too large or invalid push of a project to one endpoint,
     * then again only after a day, so a push every minute alerts once a day, not every minute.
     * The day is claimed with Cache::add, which every supported store does atomically (the file
     * store under an exclusive lock): of two concurrent first rejections only one alerts.
     */
    private function alertContentRejections(Project $project, string $endpoint, int $status, string $reason): void
    {
        if (! in_array($status, self::CONTENT_REJECTIONS, true)
            || ! Cache::add(self::CONTENT_ALERT_KEY.":{$project->id}:{$endpoint}", true, self::CONTENT_ALERT_SECONDS)) {
            return;
        }

        app(AlertDispatcherService::class)->dispatch(AlertEventEnum::PushRejected, $project, "a {$endpoint} push was rejected ({$status}: {$reason})", [
            'reason' => $reason,
            'status' => $status,
            'endpoint' => $endpoint,
        ], subject: "content:{$endpoint}");
    }

    /** The last path segment (`reports`, `runtime`, `exceptions`) on `/api/v1/…` and the deprecated unversioned aliases alike. */
    private function endpoint(Request $request): string
    {
        return (string) $request->segment(count($request->segments()));
    }

    private function reason(Response $response): string
    {
        return match ($response->getStatusCode()) {
            Response::HTTP_UNAUTHORIZED => 'token',
            Response::HTTP_FORBIDDEN => 'disabled',
            Response::HTTP_REQUEST_ENTITY_TOO_LARGE => 'too_large',
            Response::HTTP_UNPROCESSABLE_ENTITY => $this->invalidField($response),
            default => 'other',
        };
    }

    /**
     * The first key of the validation errors, e.g. `runtime.aggregates.*.count`, or `invalid`.
     */
    private function invalidField(Response $response): string
    {
        $errors = $response instanceof JsonResponse ? ($response->getData(true)['errors'] ?? null) : null;
        $field = is_array($errors) ? array_key_first($errors) : null;

        return is_string($field) ? (string) preg_replace('/\.\d+(?=\.|$)/', '.*', $field) : 'invalid';
    }
}
