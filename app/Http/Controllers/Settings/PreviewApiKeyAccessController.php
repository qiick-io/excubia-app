<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PreviewApiKeyAccessRequest;
use App\Models\User;
use App\Services\ApiKeyEffectiveAccessService;
use Illuminate\Http\JsonResponse;

/** Returns the effective access for the current drawer selection without issuing a key. */
final class PreviewApiKeyAccessController extends Controller
{
    public function __invoke(PreviewApiKeyAccessRequest $request, ApiKeyEffectiveAccessService $effectiveAccess): JsonResponse
    {
        /** @var User $owner */
        $owner = $request->user('web');
        /** @var list<string> $scopes */
        $scopes = $request->validated('scopes', []);

        return response()->json($effectiveAccess->preview($owner, $scopes), headers: ['Cache-Control' => 'private, no-store']);
    }
}
