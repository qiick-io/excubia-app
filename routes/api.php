<?php

declare(strict_types=1);

use App\Http\Controllers\Api\PushedExceptionsController;
use App\Http\Controllers\Api\PushedReportController;
use App\Http\Controllers\Api\PushedRuntimeController;
use App\Http\Middleware\AddSuccessorVersionLinkMiddleware;
use App\Http\Middleware\AuthenticateProjectTokenMiddleware;
use App\Http\Middleware\RecordIngestRejectionMiddleware;
use Illuminate\Support\Facades\Route;
use Qiick\HttpBasics\Http\SetDeprecationHeadersMiddleware;
use Qiick\HttpBasics\Http\ThrottleRequestsWithRateLimitHeadersMiddleware;
use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;

// Push endpoints for qiick/excubia-core, authenticated by the project token (never a session).
// Admitted requests that are rejected are counted for the System page (#117). The throttle adds the IETF
// RateLimit-Policy / RateLimit fields next to Laravel's X-RateLimit-* headers.
$pushMiddleware = [
    ThrottleRequestsWithRateLimitHeadersMiddleware::using('excubia-push'),
    RecordIngestRejectionMiddleware::class,
    AuthenticateProjectTokenMiddleware::class,
    // Existing excubia-core clients send batchId but do not send this header.
    HandleIdempotencyMiddleware::class.':optional',
];

$openApi = static fn () => response()->file(
    resource_path('openapi/ingest-v1.json'),
    ['Content-Type' => 'application/json'],
);

Route::prefix('v1')->name('api.v1.')->group(function () use ($pushMiddleware, $openApi) {
    Route::middleware($pushMiddleware)->group(function () {
        Route::post('reports', [PushedReportController::class, 'store'])->name('reports.store');
        Route::post('runtime', [PushedRuntimeController::class, 'store'])->name('runtime.store');
        Route::post('exceptions', [PushedExceptionsController::class, 'store'])->name('exceptions.store');
    });

    Route::get('openapi.json', $openApi)->name('openapi');
});

// Deprecated aliases of the v1 routes, kept until Excubia 2.0 for excubia-core clients that still
// push to the unversioned paths: same handlers, auth and rate limits, plus Deprecation and Link.
$deprecated = SetDeprecationHeadersMiddleware::using(
    deprecatedAt: new DateTimeImmutable('2026-12-27T00:00:00Z'),
    documentationUrl: 'https://github.com/qiick-io/excubia-app/blob/develop/docs/API.md#deprecated-unversioned-paths',
);

// The successor link comes before the push middleware so a rejected push (401, 429) carries it too.
$successor = static fn (string $path): string => AddSuccessorVersionLinkMiddleware::class.':'.$path;

Route::name('api.deprecated.')->middleware($deprecated)->group(function () use ($pushMiddleware, $openApi, $successor) {
    Route::post('reports', [PushedReportController::class, 'store'])->name('reports.store')
        ->middleware([$successor('/api/v1/reports'), ...$pushMiddleware]);
    Route::post('runtime', [PushedRuntimeController::class, 'store'])->name('runtime.store')
        ->middleware([$successor('/api/v1/runtime'), ...$pushMiddleware]);
    Route::post('exceptions', [PushedExceptionsController::class, 'store'])->name('exceptions.store')
        ->middleware([$successor('/api/v1/exceptions'), ...$pushMiddleware]);
    Route::get('openapi.json', $openApi)->name('openapi')->middleware($successor('/api/v1/openapi.json'));
});
