<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\CreateFirstAdminAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFirstAdminRequest;
use App\Http\Requests\ValidateSetupLinkRequest;
use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * First-run wizard at /setup (#116): create the first admin through the one-time
 * `excubia:setup-link` token. Once any user exists, GET /setup always renders the
 * closed page — first projects are created under the normal Projects flow.
 */
class SetupController extends Controller
{
    public function show(SetupTokenService $setupTokens): Response
    {
        if (! User::query()->useWritePdo()->exists()) {
            // The one-time token stays in the link's `#token=` fragment: the browser reads it and
            // posts it with the form, so no GET (and no previous-URL session entry) carries it.
            return Inertia::render('auth/setup', [
                'step' => 'admin',
                'defaultOrganisationName' => $setupTokens->defaultOrganisationName(),
                'passwordRules' => Password::defaults()->toPasswordRulesString(),
            ]);
        }

        // Closed setup is its own page: never a 403 and never reopen the wizard.
        return Inertia::render('auth/setup-closed');
    }

    public function validateLink(ValidateSetupLinkRequest $request): HttpResponse
    {
        return response()->noContent();
    }

    public function storeAdmin(StoreFirstAdminRequest $request, CreateFirstAdminAction $createFirstAdmin): RedirectResponse
    {
        $user = $createFirstAdmin->execute(
            $request->string('first_name')->trim()->toString(),
            $request->filled('last_name') ? $request->string('last_name')->trim()->toString() : null,
            $request->string('email')->toString(),
            $request->string('password')->toString(),
            $request->string('setup_token')->toString(),
            $request->organisationName(),
        );

        abort_if($user === null, 403);

        Auth::login($user);
        $request->session()->regenerate();

        // The new owner lands in the app; GET /setup is the closed page for everyone from now on.
        return to_route('dashboard');
    }
}
