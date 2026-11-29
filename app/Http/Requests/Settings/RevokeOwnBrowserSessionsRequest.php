<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Services\BrowserSessionVerificationService;
use Illuminate\Foundation\Http\FormRequest;

/** Requires recent proof of a factor in this browser before changing any sessions. */
class RevokeOwnBrowserSessionsRequest extends FormRequest
{
    public function authorize(BrowserSessionVerificationService $verification): bool
    {
        return $verification->isRecentlyConfirmed($this);
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [];
    }
}
