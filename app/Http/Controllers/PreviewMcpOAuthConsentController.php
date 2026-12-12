<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ApiKeyEffectiveAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Qiick\McpOAuth\Services\ConsentPreviewService;

/** Describes the proposed OAuth grant after the same validation used for approval. */
final class PreviewMcpOAuthConsentController extends Controller
{
    public function __invoke(Request $request, ConsentPreviewService $consent, ApiKeyEffectiveAccessService $effectiveAccess): JsonResponse
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 403);
        $decision = $consent->decision($request);

        return response()->json(
            $effectiveAccess->preview($owner, $decision->scopes, isOAuthClient: true),
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}
