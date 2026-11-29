<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Restricts session termination to administratively manageable accounts or a super-admin. */
class RevokeUserBrowserSessionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->routeIs('users.revoke-all-browser-sessions')) {
            return Gate::allows('canRevokeAllBrowserSessions', User::class);
        }

        $target = $this->route('user');

        return $target instanceof User && Gate::allows('update', $target);
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [];
    }
}
