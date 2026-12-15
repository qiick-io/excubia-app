<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Mcp\McpOAuthGrantService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Qiick\McpOAuth\Actions\RevokeConnectedAppAction;
use Qiick\McpOAuth\Services\ConnectedAppsService;
use Symfony\Component\HttpFoundation\Response;

/** Users can review and revoke their own previously authorized clients. */
class ConnectedAppsController extends Controller
{
    private const string PENDING = 'connected-apps.pending-revocations';

    public function index(Request $request, ConnectedAppsService $connectedApps, McpOAuthGrantService $grants): InertiaResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $active = $connectedApps->forUser($user);
        $pending = array_values(array_intersect($request->session()->get(self::PENDING, []), array_column($active, 'id')));
        $request->session()->put(self::PENDING, $pending);
        $organisation = $user->organisation_id;

        return Inertia::render('settings/connected-apps', [
            'connectedApps' => $active,
            'pendingRevocations' => $pending,
            'revokedApps' => $connectedApps->historyForUser($user) ?? [],
            'adminOrganisation' => $organisation !== null && $grants->canManageOrganisation($user, $organisation)
                ? $organisation : null,
        ]);
    }

    public function destroy(Request $request, string $grantId, ConnectedAppsService $connectedApps, RevokeConnectedAppAction $revoke): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $grant = $connectedApps->activeGrantOf($user, $grantId);
        abort_if($grant === null, 404);
        if (! $revoke->execute($grant, $user)) {
            $pending = $request->session()->get(self::PENDING, []);
            $request->session()->put(self::PENDING, array_values(array_unique([...$pending, $grantId])));

            return response()->json(['message' => __('Credentials are disabled. Grant revocation is still pending.')], 409);
        }

        return $request->expectsJson() ? response()->noContent() : back();
    }
}
