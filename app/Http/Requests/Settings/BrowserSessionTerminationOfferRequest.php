<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Services\BrowserSessionTerminationOfferService;
use Illuminate\Foundation\Http\FormRequest;

/** The server-side factor change grant selects the account even during password recovery. */
class BrowserSessionTerminationOfferRequest extends FormRequest
{
    public function authorize(BrowserSessionTerminationOfferService $terminationOffer): bool
    {
        return $terminationOffer->eligibleUserId($this) !== null;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [];
    }
}
