<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\AdminRevokeBrowserSessionsAction;
use App\Http\Requests\Admin\RevokeUserBrowserSessionsRequest;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Ends browser sign-ins on behalf of the administrator. */
class RevokeUserBrowserSessionsController extends Controller
{
    public function __invoke(RevokeUserBrowserSessionsRequest $request, AdminRevokeBrowserSessionsAction $revoke, #[CurrentUser] User $administrator, ?User $user = null): RedirectResponse
    {
        $revoke->execute($administrator, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Browser sessions signed out.')]);

        return back();
    }
}
