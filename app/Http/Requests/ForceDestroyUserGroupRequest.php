<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * Permanent group delete from trash: requires a typed confirmation payload.
 *
 * Exact name matching runs in the controller after the trashed group is resolved
 * under the actor's organisation perimeter (404 before policy).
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
        return [
            'confirmation' => ['required', 'string'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function assertConfirmationMatches(string $expectedName): void
    {
        if ($this->string('confirmation')->toString() !== $expectedName) {
            throw ValidationException::withMessages([
                'confirmation' => __('The typed name does not match.'),
            ]);
        }
    }
}
