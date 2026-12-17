<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Qiick\Access\StepUp\StepUpService;

/** Delivers the proof to the original browser tab after the linked provider returns. */
final class StepUpCallbackController
{
    /** Access verifies the original state against the session that began the action. */
    public function complete(Request $request, StepUpService $stepUp): Response
    {
        $state = $request->query('state');
        abort_unless(is_string($state), 403);
        $result = $stepUp->verify($request, isCallback: true);
        $request->session()->forget(StepUpService::CALLBACK_PROOF);
        Cache::put($this->cacheKey($request, $state), Crypt::encrypt([$result->status, $result->body]), StepUpService::FRESHNESS);

        return response(__('Identity confirmation finished. Return to your original tab.'), headers: ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function result(Request $request): JsonResponse
    {
        $input = $request->validate(['attempt' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/D']]);
        $pending = Cache::pull($this->cacheKey($request, $input['attempt']));
        [$status, $body] = is_string($pending) ? Crypt::decrypt($pending) : [202, []];

        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }

    private function cacheKey(Request $request, string $attempt): string
    {
        return 'identity-confirmation:'.hash_hmac('sha256', $request->session()->getId().':'.$attempt, Crypt::getKey());
    }
}
