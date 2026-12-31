<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\ConfirmTwoFactorAuthenticationAction;
use App\Actions\DeletePasskeyAction;
use App\Actions\DisableTwoFactorAuthenticationAction;
use App\Actions\EnableTwoFactorAuthenticationAction;
use App\Http\Controllers\Settings\SavedRecoveryCodesController;
use App\Http\Controllers\Settings\TwoFactorSignInController;
use App\Http\Middleware\ConfirmLegacyIdentityMiddleware;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Middleware\RequireRecentIdentityMiddleware;
use App\Models\User;
use App\Notifications\AccountConfirmationChangedNotification;
use App\Services\StepUp\ExcubiaStepUpService;
use App\Services\StepUp\StepUpActionService;
use App\Services\StepUp\StepUpFactorsService;
use App\Services\StepUp\StepUpOidcService;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\RecoveryCode;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Qiick\Oidc\Events\OidcLoginSucceededEvent;
use Symfony\Component\HttpFoundation\Response;

/** Secures the named Fortify and product routes without replacing their domain actions. */
final class IdentityConfirmationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(StepUpProductContract::class, ExcubiaStepUpService::class);
        $this->app->bind(TwoFactorAuthenticatedSessionController::class, TwoFactorSignInController::class);
        $this->app->bind(RecoveryCodeController::class, SavedRecoveryCodesController::class);
        $this->app->bind(DeletePasskey::class, DeletePasskeyAction::class);
        $this->app->bind(DisableTwoFactorAuthentication::class, DisableTwoFactorAuthenticationAction::class);
        $this->app->bind(ConfirmTwoFactorAuthentication::class, ConfirmTwoFactorAuthenticationAction::class);
        $this->app->bind(EnableTwoFactorAuthentication::class, EnableTwoFactorAuthenticationAction::class);
    }

    public function boot(): void
    {
        RateLimiter::for('browser-session-revocation', static fn (Request $request): Limit => Limit::perMinute(6)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->after(static fn (Response $response): bool => $response->getStatusCode() !== 423));

        $this->app->booted(function (): void {
            $routes = Route::getRoutes();
            $routes->refreshNameLookups();

            foreach (StepUpActionService::RECENT as $name) {
                $routes->getByName($name)?->middleware(RequireRecentIdentityMiddleware::class);
            }

            foreach (StepUpActionService::PROTECTED as $name) {
                $routes->getByName($name)?->middleware(RequireIdentityConfirmationMiddleware::class);
            }

            foreach (['password.confirm.store', 'passkey.confirm-options', 'passkey.confirm'] as $name) {
                $routes->getByName($name)?->middleware(ConfirmLegacyIdentityMiddleware::class);
            }
        });

        Event::listen(RecoveryCodesGenerated::class, static function (RecoveryCodesGenerated $event): void {
            DB::table('user_recovery_code_generations')->upsert(
                ['user_id' => $event->user->getAuthIdentifier(), 'generation' => (string) Str::uuid()],
                ['user_id'],
                ['generation'],
            );
        });

        Event::listen(PasskeyRegistered::class, static function (PasskeyRegistered $event): void {
            $user = $event->user;
            if (! $user instanceof User) {
                return;
            }

            $request = app(Request::class);
            if ($request->routeIs('identity-confirmation.complete-recovered-passkey')) {
                return; // The enrollment rotates the full batch before it commits.
            }
            // The row lock orders this decision with a Security read that clears an abandoned enrollment's codes.
            $codes = User::query()->whereKey($user->id)->lockForUpdate()->first()?->recoveryCodes() ?? [];
            if ($request->attributes->get(RequireIdentityConfirmationMiddleware::CONFIRMED_METHOD) === StepUpMethodEnum::RecoveryCode) {
                $codes[] = RecoveryCode::generate();
                $user->forceFill([
                    'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($codes, JSON_THROW_ON_ERROR)),
                ])->save();
            } elseif ($codes === []) {
                app(GenerateNewRecoveryCodes::class)($user);
            }
        });

        Event::listen(PasskeyVerified::class, static function (PasskeyVerified $event): void {
            $request = app(Request::class);
            if ($request->routeIs('passkey.login')) {
                $request->attributes->set('identity_confirmation.sign_in_passkey', $event->passkey->credential_id);
            }
        });

        Event::listen(TwoFactorAuthenticationChallenged::class, static function (TwoFactorAuthenticationChallenged $event): void {
            $request = app(Request::class);
            if ($request->routeIs('login.store')) {
                $userId = (string) $event->user->id;
                $hasVerifiedPassword = $request->attributes->get(StepUpFactorsService::VERIFIED_PASSWORD_USER) === $userId;
                $request->session()->put(StepUpFactorsService::VERIFIED_PASSWORD_USER, $hasVerifiedPassword ? $userId : null);
            }
        });

        Event::listen(Login::class, static function (Login $event): void {
            if ($event->guard !== 'web' || ! $event->user instanceof User) {
                return;
            }

            $request = app(Request::class);
            $userId = (string) $event->user->id;
            $passkey = $request->attributes->get('identity_confirmation.sign_in_passkey');
            if (is_string($passkey) && $request->routeIs('passkey.login')) {
                app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::Passkey, $passkey);
            } elseif ($request->routeIs('login.store') && $request->attributes->get(StepUpFactorsService::VERIFIED_PASSWORD_USER) === $userId) {
                app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::Password);
            }
        });

        Event::listen(OidcLoginSucceededEvent::class, static function (): void {
            $request = app(Request::class);
            $user = $request->user('web');
            if ($request->routeIs('oidc.callback') && $user instanceof User) {
                app(StepUpOidcService::class)->restoreAfterSignIn($request, $user);
            }
        });

        Event::listen(
            [PasskeyRegistered::class, PasskeyDeleted::class, TwoFactorAuthenticationConfirmed::class, TwoFactorAuthenticationDisabled::class, RecoveryCodesGenerated::class],
            static function (object $event): void {
                if (isset($event->user) && $event->user instanceof User
                    && ! ($event instanceof PasskeyRegistered && app(Request::class)->routeIs('identity-confirmation.complete-recovered-passkey'))) {
                    $event->user->notify(new AccountConfirmationChangedNotification);
                }
            },
        );

        Event::listen(TwoFactorAuthenticationDisabled::class, static function (TwoFactorAuthenticationDisabled $event): void {
            if ($event->user->passkeys()->exists()) {
                app(GenerateNewRecoveryCodes::class)($event->user);
            }
        });
    }
}
