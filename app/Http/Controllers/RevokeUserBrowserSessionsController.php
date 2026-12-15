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
        $isComplete = $revoke->execute($administrator, $user);
        Inertia::flash('toast', match ($isComplete) {
            true => ['type' => 'success', 'message' => __('Browser sessions signed out.')],
            null => ['type' => 'info', 'message' => __('Browser sessions signed out. Connected app revocation has been queued.')],
            false => ['type' => 'warning', 'message' => __('Browser sessions signed out. Some connected apps could not be fully revoked.')],
        });

        return back();
    }
}
