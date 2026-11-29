<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\RevokeBrowserSessionsAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\ListQueryRequest;
use App\Http\Requests\Settings\RevokeOwnBrowserSessionsRequest;
use App\Http\Resources\BrowserSessionResource;
use App\Models\BrowserSession;
use App\Models\User;
use App\Services\BrowserSessionVerificationService;
use Illuminate\Auth\SessionGuard;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/** Shows the viewer's active browser sign-ins and applies their confirmed sign-out choices. */
class BrowserSessionController extends Controller
{
    public function index(ListQueryRequest $request, #[CurrentUser] User $user, BrowserSessionVerificationService $verification): Response
    {
        $sessions = BrowserSession::query()->usable()->where('user_id', $user->id)
            ->orderByDesc('last_activity_at')->orderByDesc('id')->paginate($request->perPage())->withQueryString();

        return Inertia::render('settings/browser-sessions', [
            'browserSessions' => BrowserSessionResource::collection($sessions),
            'isRecentlyConfirmed' => $verification->isRecentlyConfirmed($request),
            'canConfirmLocally' => $user->password !== null || $user->passkeys()->exists(),
            'canConfirmWithSso' => $verification->canConfirmWithSso($user),
        ]);
    }

    public function destroy(RevokeOwnBrowserSessionsRequest $request, #[CurrentUser] User $user, RevokeBrowserSessionsAction $revoke, ?string $publicId = null): RedirectResponse
    {
        $revoked = $revoke->execute($user->id, onlyPublicId: $publicId);
        abort_if($publicId !== null && $revoked === 0, 404);

        if ($publicId === null || $publicId === $request->session()->get(BrowserSession::SESSION_KEY)) {
            return $this->signOut($request);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Browser sessions signed out.')]);

        return back();
    }

    private function signOut(Request $request): RedirectResponse
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');
        $guard->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
