<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * Permanent group delete from trash: typed confirmation is checked in the controller
 * after the trashed group is resolved and authorized (404 / 403 before confirmation).
 *
 * `confirmation` is excluded from TrimStrings so surrounding whitespace is significant.
 */
class ForceDestroyUserGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * @throws ValidationException
     */
    public function assertConfirmationMatches(string $expectedName): void
    {
        $confirmation = $this->input('confirmation');

        if (! is_string($confirmation) || $confirmation === '') {
            throw ValidationException::withMessages([
                'confirmation' => __('validation.required', ['attribute' => 'confirmation']),
            ]);
        }

        if ($confirmation !== $expectedName) {
            throw ValidationException::withMessages([
                'confirmation' => __('The typed name does not match.'),
            ]);
        }
    }
}
