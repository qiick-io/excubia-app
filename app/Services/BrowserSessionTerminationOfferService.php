<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Middleware\RequireRecentIdentityMiddleware;
use App\Models\User;
use App\Services\StepUp\StepUpFactorsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/** A recent factor change authorizes one browser to request termination, including after guest password recovery. */
class BrowserSessionTerminationOfferService
{
    private const string SESSION_KEY = 'browser_session_termination_offer';

    public function offer(Request $request, User $user): void
    {
        $request->session()->put(self::SESSION_KEY, [
            'user_id' => $user->id,
            'expires_at' => Date::now()->addMinutes(5)->getTimestampMs(),
        ]);
    }

    public function eligibleUserId(Request $request): ?int
    {
        if ($request->session()->has('impersonated_by') || $request->session()->has(StepUpFactorsService::RECOVERED_SIGN_IN)) {
            return null;
        }

        $userId = $request->session()->get(self::SESSION_KEY.'.user_id');
        $currentUser = $request->user();

        if (! is_int($userId) || $this->activeOfferKey($request) === null
            || ($currentUser !== null && $currentUser->getAuthIdentifier() !== $userId)) {
            return null;
        }

        return $userId;
    }

    /**
     * Takes the offer for one request: of two overlapping requests only one revokes. The caller
     * returns it with release() when the revocation fails.
     */
    public function claim(Request $request): ?int
    {
        $userId = $this->eligibleUserId($request);

        return $userId !== null && Cache::add($this->claimKey($request, $userId), true, 300) ? $userId : null;
    }

    public function release(Request $request, int $userId): void
    {
        Cache::forget($this->claimKey($request, $userId));
    }

    private function claimKey(Request $request, int $userId): string
    {
        return self::SESSION_KEY.':'.hash('sha256', $userId.'|'.$request->session()->getId().'|'.$this->activeOfferKey($request));
    }

    /** A fresh key remounts a previously dismissed prompt after another change. */
    public function visibleOfferKey(Request $request): ?int
    {
        return $this->eligibleUserId($request) === null ? null : $this->activeOfferKey($request);
    }

    public function dismiss(Request $request): void
    {
        if ($request->user() !== null && $this->eligibleUserId($request) !== null) {
            RequireRecentIdentityMiddleware::continueSecurityVisit($request);
        }

        $request->session()->forget(self::SESSION_KEY);
    }

    private function activeOfferKey(Request $request): ?int
    {
        $expiresAt = $request->session()->get(self::SESSION_KEY.'.expires_at');

        return is_int($expiresAt) && $expiresAt > Date::now()->getTimestampMs() ? $expiresAt : null;
    }
}
