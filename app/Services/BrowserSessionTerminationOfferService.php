<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Middleware\RequireRecentIdentityMiddleware;
use App\Models\User;
use App\Services\StepUp\StepUpFactorsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/** A recent factor change authorizes one browser to request termination, including after guest password recovery. */
class BrowserSessionTerminationOfferService
{
    private const string SESSION_KEY = 'browser_session_termination_offer';

    public function offer(Request $request, User $user): void
    {
        $request->session()->put(self::SESSION_KEY, [
            // The claim follows the offer through the session ID change of a sign-in.
            'id' => Str::random(40),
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
     * Takes the offer for one request: of two requests that hold it, in the same session or
     * across a sign-in, only one revokes. A claimed offer stays spent if the revocation fails.
     */
    public function claim(Request $request): ?int
    {
        $userId = $this->eligibleUserId($request);
        $offer = $request->session()->get(self::SESSION_KEY.'.id');

        return $userId !== null && is_string($offer) && Cache::add(self::SESSION_KEY.':'.hash('sha256', $offer), true, 300) ? $userId : null;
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
