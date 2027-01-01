<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Actions\ConsumeSavedRecoveryCodeAction;
use App\Models\User;
use App\Notifications\IdentityConfirmationEndedNotification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Data\StepUpFactorsData;
use Qiick\Access\Data\StepUpIdentityData;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Oidc\Exceptions\OidcException;

/** Connects Laravel Access to Excubia's live browser, factor and security-audit services. */
final readonly class ExcubiaStepUpService implements StepUpProductContract
{
    private const string RECENT_FLOW = 'identity_confirmation.recent_flow';

    public function __construct(
        private StepUpActionService $actions,
        private StepUpFactorsService $factors,
        private StepUpOidcService $oidc,
        private ConsumeSavedRecoveryCodeAction $recovery,
    ) {}

    public function allowsBrowserSession(Request $request): bool
    {
        $user = $request->user('web');

        return $request->hasSession() && ! $request->session()->has('impersonated_by')
            && $user instanceof User && $user->is_active;
    }

    public function action(Request $request, Authenticatable $user, ?string $reference): ?StepUpActionData
    {
        // The package asks under the account lock. A browser signed out while its request waited
        // for that lock is read as revoked here, so a proof it already holds is refused.
        // The read locks the session row until the action commits, so a revocation cannot land in between.
        if (! $user instanceof User || ! $this->actions->hasUsableBrowser($request, $user)) {
            return null;
        }

        $action = $this->actions->resolve($request, $user, $reference);
        $request->attributes->set(self::RECENT_FLOW, $action !== null && ! $action->needsProof() ? $action->fingerprint : null);

        return $action;
    }

    public function factors(Request $request, Authenticatable $user): StepUpFactorsData
    {
        abort_unless($user instanceof User, 403);

        $recentFlow = $request->attributes->get(self::RECENT_FLOW);

        return $this->factors->read($request, $user, is_string($recentFlow) ? $recentFlow : null);
    }

    public function verifiesPassword(Authenticatable $user, #[\SensitiveParameter] string $password): bool
    {
        return $user instanceof User && $user->password !== null && Hash::check($password, $user->password);
    }

    public function totpReplayUntil(Authenticatable $user, #[\SensitiveParameter] string $code): ?int
    {
        return $user instanceof User ? $this->factors->totpReplayUntil($user, $code) : null;
    }

    /** @return array<string, mixed> */
    public function passkeyOptions(Authenticatable $user): array
    {
        abort_unless($user instanceof User, 403);

        return $this->factors->options($user);
    }

    /** @param array<array-key, mixed> $assertion
     * @param  array<string, mixed>  $options
     */
    public function verifiesPasskey(Authenticatable $user, #[\SensitiveParameter] array $assertion, array $options): bool
    {
        return $user instanceof User && $this->factors->verifyPasskey($user, $assertion, $options);
    }

    public function consumeRecoveryCode(Authenticatable $user, #[\SensitiveParameter] string $code): bool
    {
        return $user instanceof User && $this->recovery->execute($user, $code);
    }

    /** @param array{prompt: string, max_age: int, state: string, nonce: string, code_challenge: string, code_challenge_method: string} $parameters */
    public function identityProviderUrl(string $issuer, string $redirectUri, array $parameters): string
    {
        try {
            return $this->oidc->redirect($issuer, $parameters);
        } catch (OidcException) {
            abort(422);
        }
    }

    public function identityProviderClaims(string $issuer, string $redirectUri, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): ?StepUpIdentityData
    {
        return $this->oidc->claims($issuer, $code, $verifier);
    }

    public function acceptsIdentityAssurance(StepUpActionData $action, StepUpIdentityData $identity): bool
    {
        $levels = config()->array('access.step_up.oidc_mfa_acr')[$identity->issuer] ?? [];

        return in_array('mfa', $identity->amr, true) || in_array('hwk', $identity->amr, true)
            || ($identity->acr !== null && $identity->acr !== '' && in_array($identity->acr, $levels, true));
    }

    public function audit(Request $request, string $event, ?StepUpMethodEnum $method, ?bool $isBackupEligible = null, ?bool $isBackedUp = null): void
    {
        $subject = $request->user('web');
        $impersonator = $request->session()->get('impersonated_by');
        $actor = is_int($impersonator) || is_string($impersonator)
            ? User::query()->find($impersonator)
            : $subject;
        $activity = activity('auth')->event('identity_confirmation')->withProperties([
            'outcome' => $event, 'method' => $method?->value, 'request_id' => $request->header('X-Request-Id'),
            'is_backup_eligible' => $isBackupEligible, 'is_backed_up' => $isBackedUp,
        ]);

        if ($actor instanceof User) {
            $activity->causedBy($actor);
        }

        if ($subject instanceof User) {
            $activity->performedOn($subject);
        }

        $activity->log('Identity confirmation');
    }

    public function notifySessionTerminated(Authenticatable $user): void
    {
        if ($user instanceof User) {
            try {
                $user->notify(new IdentityConfirmationEndedNotification);
            } catch (\Exception) {
                Log::notice('Identity confirmation notification could not be sent.', ['user_public_id' => $user->public_id]);
            }
        }
    }
}
