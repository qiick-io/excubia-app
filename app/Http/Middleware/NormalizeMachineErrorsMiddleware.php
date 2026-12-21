<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Qiick\HttpBasics\Errors\FrameworkErrorCodeResolver;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Give HTTP failures the fleet error shape while retaining protocol errors and HTTP headers. */
class NormalizeMachineErrorsMiddleware
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();

        if ($status < 400 || ! $request->is('api', 'api/*', 'mcp')) {
            return $response;
        }

        $content = $response->getContent();
        $contentType = $response->headers->get('Content-Type') ?? '';
        $payload = is_string($content) && str_contains($contentType, 'json') ? json_decode($content, true) : [];
        $payload = is_array($payload) ? $payload : [];

        if (isset($payload['jsonrpc'])) {
            return $response;
        }

        $payload['error'] ??= app(FrameworkErrorCodeResolver::class)->forException(new HttpException($status));
        $payload['message'] ??= Response::$statusTexts[$status] ?? 'Request failed.';

        if ($response instanceof JsonResponse) {
            return $response->setData($payload);
        }

        $headers = $response->headers->all();
        unset($headers['content-type'], $headers['content-length']);

        return response()->json($payload, $status, $headers);
    }
}
