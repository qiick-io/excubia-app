<?php

use App\Http\Controllers\Api\PushedExceptionsController;
use App\Http\Controllers\Api\PushedReportController;
use App\Http\Controllers\Api\PushedRuntimeController;
use App\Http\Middleware\AuthenticateProjectTokenMiddleware;
use App\Http\Middleware\RecordIngestRejectionMiddleware;
use Illuminate\Support\Facades\Route;
use Qiick\HttpBasics\Http\ThrottleRequestsWithRateLimitHeadersMiddleware;
use Qiick\HttpBasics\Idempotency\HandleIdempotencyMiddleware;

// Push endpoints for qiick/excubia-core, authenticated by the project token (never a session).
// Rejections (4xx) are counted for the System page (#117). The throttle adds the IETF
// RateLimit-Policy / RateLimit fields next to Laravel's X-RateLimit-* headers.
Route::middleware([
    RecordIngestRejectionMiddleware::class,
    ThrottleRequestsWithRateLimitHeadersMiddleware::using('excubia-push'),
    AuthenticateProjectTokenMiddleware::class,
    // Existing excubia-core clients send batchId but do not send this header.
    HandleIdempotencyMiddleware::class.':optional',
])->group(function () {
    Route::post('reports', [PushedReportController::class, 'store'])->name('api.reports.store');
    Route::post('runtime', [PushedRuntimeController::class, 'store'])->name('api.runtime.store');
    Route::post('exceptions', [PushedExceptionsController::class, 'store'])->name('api.exceptions.store');
});

Route::get('openapi.json', static fn () => response()->file(
    resource_path('openapi/ingest-v1.json'),
    ['Content-Type' => 'application/json'],
))->name('api.openapi');
