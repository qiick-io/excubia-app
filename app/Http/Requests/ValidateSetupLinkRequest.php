<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Foundation\Http\FormRequest;

/** Only an unclaimed instance and its current link may open the first-owner form. */
class ValidateSetupLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return ! User::query()->useWritePdo()->exists()
            && app(SetupTokenService::class)->isValid($this->input('setup_token'));
    }
}
