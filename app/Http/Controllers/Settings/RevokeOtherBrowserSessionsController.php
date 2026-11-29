<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\RevokeBrowserSessionsAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\RevokeOtherBrowserSessionsRequest;
use App\Models\BrowserSession;
use App\Services\BrowserSessionTerminationOfferService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Retires other browser sign-ins after a verified factor change. */
class RevokeOtherBrowserSessionsController extends Controller
{
    public function __invoke(RevokeOtherBrowserSessionsRequest $request, BrowserSessionTerminationOfferService $terminationOffer, RevokeBrowserSessionsAction $revoke): RedirectResponse
    {
        $userId = $terminationOffer->eligibleUserId($request);
        abort_if($userId === null, 403);
        $publicId = $request->session()->get(BrowserSession::SESSION_KEY);
        $revoke->execute($userId, exceptPublicId: is_string($publicId) ? $publicId : null);
        $terminationOffer->dismiss($request);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Other browser sessions signed out.')]);

        return back();
    }
}
