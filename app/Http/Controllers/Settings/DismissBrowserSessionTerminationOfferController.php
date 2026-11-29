<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\BrowserSessionTerminationOfferRequest;
use App\Services\BrowserSessionTerminationOfferService;
use Illuminate\Http\RedirectResponse;

/** Clears the one-browser factor-change offer when the user keeps their sessions. */
class DismissBrowserSessionTerminationOfferController extends Controller
{
    public function __invoke(BrowserSessionTerminationOfferRequest $request, BrowserSessionTerminationOfferService $terminationOffer): RedirectResponse
    {
        $terminationOffer->dismiss($request);

        return back();
    }
}
