<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Responses\PasswordResetFailedResponse;
use App\Http\Responses\PasswordResetLinkResponse;
use App\Http\Responses\SsoLogoutResponse;
use App\Models\User;
use App\Services\BrowserSessionTerminationOfferService;
use App\Services\SettingsRepositoryService;
use App\Services\SingleUsePasswordBrokerManagerService;
use App\Services\StepUp\StepUpFactorsService;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use Qiick\Access\Passwords\PasswordSignInTimeboxService;
use Qiick\Oidc\Services\RpInitiatedLogoutService;
use Qiick\Oidc\Services\SsoOnlyModeService;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->extend('auth.password', static fn ($manager, Application $application): SingleUsePasswordBrokerManagerService => new SingleUsePasswordBrokerManagerService($application));

        // The same answer for every address (#472); Fortify passes a `status` we ignore.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, fn (): PasswordResetLinkResponse => new PasswordResetLinkResponse);
        $this->app->bind(SuccessfulPasswordResetLinkRequestResponse::class, fn (): PasswordResetLinkResponse => new PasswordResetLinkResponse);
        $this->app->bind(FailedPasswordResetResponse::class, fn (): PasswordResetFailedResponse => new PasswordResetFailedResponse);
        $this->app->bind(LogoutResponse::class, SsoLogoutResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureAuthentication();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->captureEndSessionUrl();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }

    /**
     * Refuse inactive users on every local login path (password, two-factor and passkey), and
     * in SSO-only mode everyone but the break-glass accounts (OidcBreakGlassPolicyService).
     *
     * Both callbacks bypass Auth::attempt(), so qiick/laravel-oidc's own SSO-only listener never
     * sees these logins. Both paths apply its local sign-in policy explicitly.
     */
    private function configureAuthentication(): void
    {
        Fortify::authenticateUsing(fn (Request $request): ?User => app(PasswordSignInTimeboxService::class)
            ->authenticate(fn (): ?User => $this->authenticatePassword($request)));

        // A passkey may outlive its user (a soft-deleted account, or an orphaned row): the
        // relation resolves to null, so this must be an ordinary refusal, not a TypeError → 500.
        Passkeys::authorizeLoginUsing(
            fn (Request $request, ?PasskeyUser $user): bool => $user instanceof User
                && $user->is_active
                && app(SsoOnlyModeService::class)->canUseLocalLogin($user),
        );
    }

    /**
     * Verify credentials and rehash within the same Timebox. In SSO-only mode a valid password of
     * a non-break-glass user gets the answer of a wrong one, so nobody can test leaked passwords here.
     */
    private function authenticatePassword(Request $request): ?User
    {
        $user = User::query()->where('email', $request->input(Fortify::username()))->first();

        if ($user === null || ! $user->is_active || $user->password === null || ! Hash::check((string) $request->input('password'), $user->password)) {
            return null;
        }

        $ssoOnlyMode = app(SsoOnlyModeService::class);

        // A break-glass password sign-in needs a confirmed TOTP, which Fortify then challenges:
        // a passkey qualifies the account for the passkey login, never for a password alone.
        if (! $ssoOnlyMode->canUseLocalLogin($user) || ($ssoOnlyMode->isActive() && ! $user->hasEnabledTwoFactorAuthentication())) {
            return null;
        }

        // A custom callback skips Fortify's own rehash, so a legacy bcrypt hash moves to
        // Argon2id here (qiick/laravel-access accepts it only below 72 bytes without NUL).
        if (config('hashing.rehash_on_login', true) === true && Hash::needsRehash($user->password)) {
            $rehash = Hash::make((string) $request->input('password'));
            // Only over the hash just verified, on a still active account: a password reset
            // or change committed meanwhile wins, and this sign-in with the old one stops.
            $isRehashed = User::query()->whereKey($user->getKey())
                ->where('password', $user->password)
                ->where('is_active', true)
                ->update(['password' => $rehash]) === 1;

            if (! $isRehashed) {
                return null;
            }

            $user->setRawAttributes(['password' => $rehash] + $user->getAttributes(), true);
        }

        // Login listeners see the original HTTP request, not the resolved Fortify FormRequest.
        app(Request::class)->attributes->set(StepUpFactorsService::VERIFIED_PASSWORD_USER, (string) $user->id);

        return $user;
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'sessionTerminationOfferKey' => app(BrowserSessionTerminationOfferService::class)->visibleOfferKey($request),
            ...$this->ssoLoginProps($request),
            'status' => $request->session()->get('status'),
            // A fresh install has no user yet: the login page links to the first-run wizard (#116).
            'needsSetup' => ! User::query()->exists(),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn (Request $request) => Inertia::render('auth/confirm-password', [
            'canRecoverAccount' => Features::enabled(Features::resetPasswords())
                && in_array($request->session()->get('url.intended'), [route('security.edit'), route('security.edit', absolute: false)], true),
        ]));
    }

    /**
     * The SSO part of the login page, from qiick/laravel-oidc's login options. The button label
     * stays the admin's own (null lets the page translate the default).
     *
     * @return array{canUseOidc: bool, oidcButtonLabel: string|null, oidcRedirectUrl: string|null, isPasswordLoginVisible: bool}
     */
    private function ssoLoginProps(Request $request): array
    {
        $loginOptions = app(SsoOnlyModeService::class)->loginOptions($request);

        return [
            'canUseOidc' => $loginOptions->isSsoAvailable,
            'oidcButtonLabel' => app(SettingsRepositoryService::class)->oidcButtonLabel(),
            'oidcRedirectUrl' => $loginOptions->redirectUrl,
            'isPasswordLoginVisible' => $loginOptions->isPasswordLoginVisible,
        ];
    }

    /**
     * Fortify invalidates the session before it builds the logout response, so the IdP's logout URL
     * is read here, while the session still holds the SSO identity. An SSO problem never blocks the
     * local logout.
     */
    private function captureEndSessionUrl(): void
    {
        Event::listen(Logout::class, function (): void {
            $request = request();

            if ($request->routeIs('logout') && $request->hasSession()) {
                $request->attributes->set(
                    SsoLogoutResponse::END_SESSION_URL_ATTRIBUTE,
                    rescue(fn (): ?string => app(RpInitiatedLogoutService::class)->endSessionUrl($request->session())),
                );
            }
        });
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(app(SettingsRepositoryService::class)->loginMaxAttempts())->by($throttleKey);
        });

        // Fortify registers `password.email` without a limiter: 5 requests a minute per IP (#472).
        RateLimiter::for('password-reset', fn (Request $request): Limit => Limit::perMinute(5)->by((string) $request->ip()));
        $this->app->booted(function (): void {
            Route::getRoutes()->refreshNameLookups();
            Route::getRoutes()->getByName('password.email')?->middleware('throttle:password-reset');
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
