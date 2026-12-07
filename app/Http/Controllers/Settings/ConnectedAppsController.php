<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Qiick\McpOAuth\Actions\RevokeConnectedAppAction;
use Qiick\McpOAuth\Services\ConnectedAppsService;

/** Users can review and revoke their own previously authorized clients. */
class ConnectedAppsController extends Controller
{
    public function index(Request $request, ConnectedAppsService $connectedApps): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return Inertia::render('settings/connected-apps', [
            'connectedApps' => $connectedApps->forUser($user),
        ]);
    }

    public function destroy(Request $request, string $grantId, ConnectedAppsService $connectedApps, RevokeConnectedAppAction $revoke): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $grant = $connectedApps->activeGrantOf($user, $grantId);
        abort_if($grant === null, 404);
        $revoke->execute($grant, $user);

        return back();
    }
}
