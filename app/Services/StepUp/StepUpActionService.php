<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Enums\StepUpRequirementEnum as Requirement;
use Qiick\Access\StepUp\StepUpService;

/** Resolves assurance from named routes and binds each proof to the original action and draft. */
final class StepUpActionService
{
    /** @var list<string> */
    public const array RECENT = [
        'security.edit', 'profile.export', 'browser-sessions.index', 'browser-sessions.confirm',
        'passkey.registration-options',
    ];

    /** @var list<string> */
    public const array PROTECTED = [
        'profile.update', 'profile.destroy', 'user-password.update', 'browser-sessions.destroy',
        'passkey.store', 'passkey.destroy', 'two-factor.enable', 'two-factor.confirm', 'two-factor.disable',
        'two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes',
        'api-keys.store', 'api-keys.rotate', 'api-keys.destroy',
        'users.store', 'users.update', 'users.destroy', 'users.password-reset',
        'users.revoke-browser-sessions', 'users.revoke-all-browser-sessions',
        'groups.store', 'groups.update', 'groups.destroy', 'groups.restore', 'groups.force-destroy',
        'roles.store', 'roles.update', 'roles.destroy', 'permissions.sync',
        'passport.authorizations.approve', 'mcp-oauth.admin.grants.destroy', 'connected-apps.destroy',
        'project.integrations.mcp-oauth.update', 'project.integrations.mcp-oauth.cimd.update',
        'project.security.update', 'projects.store', 'projects.token.rotate', 'projects.token.revoke',
        'project.integrations.update', 'project.integrations.webhook-secret', 'project.integrations.webhook-enable',
    ];

    public const string REUSABLE = 'recent';

    private const string CONTEXTS = 'identity_confirmation.contexts';

    public function __construct(private readonly StepUpAuthorizationService $authorization) {}

    public function resolve(Request $request, User $user, ?string $reference): ?StepUpActionData
    {
        if ($reference === self::REUSABLE) {
            return $this->recent();
        }

        if ($reference !== null) {
            if (preg_match('/\A[0-9a-f]{48}\z/D', $reference) !== 1) {
                return null;
            }
            $entry = $request->session()->get(self::CONTEXTS.'.'.$reference);

            if (! is_array($entry) || $entry['user'] !== $user->id || $entry['expires'] <= now()->getTimestamp()
                || ! $this->authorization->allows($entry['purpose'], $user, $entry['targets'])
                || ($entry['pending'] !== null && $entry['pending'] !== $this->pendingConsent($request))) {
                return null;
            }

            $requirements = array_column(Requirement::cases(), null, 'name');
            $requirement = $requirements[$entry['requirement']] ?? null;

            return $requirement === null ? null : new StepUpActionData(
                purpose: $entry['purpose'],
                fingerprint: $entry['fingerprint'],
                requirement: $requirement,
                requiresSingleUse: true,
                typedName: $entry['typed_name'],
                continuation: route('identity-confirmation.complete', absolute: false),
            );
        }

        $name = $request->route()?->getName();
        if (in_array($name, self::RECENT, true)) {
            return $this->recent();
        }

        if (! in_array($name, self::PROTECTED, true) || ! $this->requiresProof($request, $user)
            || ! $this->authorization->allows($name, $user, $this->authorization->targets($request), isExecution: true)) {
            return null;
        }

        $requirement = match ($name) {
            'profile.update', 'profile.destroy', 'user-password.update' => Requirement::StrongOrPasswordOnly,
            'users.update' => $this->userUpdateRequirement($request, $user),
            'passkey.store' => $request->boolean('replace_lost_passkey') ? Requirement::ReplacePasskey : Requirement::FirstFactor,
            'two-factor.enable', 'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key' => Requirement::FirstFactor,
            'passkey.destroy', 'two-factor.disable', 'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes', 'mcp-oauth.admin.grants.destroy' => Requirement::Strong,
            'passport.authorizations.approve' => $this->isWriteConsent($request) ? Requirement::Strong : Requirement::Recent,
            default => Requirement::Recent,
        };

        $parameters = [];
        foreach ($request->route()->parameters() as $key => $value) {
            $parameters[$key] = $value instanceof Model
                ? $value->getRawOriginal()
                : $value;
        }

        return new StepUpActionData(
            purpose: $name,
            fingerprint: hash_hmac('sha256', serialize([
                $user->id, $user->organisation_id, $request->method(), $parameters,
                $this->normalise($request->except(['_token', '_method', 'typed_name'])),
            ]), Crypt::getKey()),
            requirement: $requirement,
            requiresSingleUse: true,
            typedName: $name === 'profile.destroy' ? $user->name : null,
            continuation: route('identity-confirmation.complete', absolute: false),
        );
    }

    public function requiresProof(Request $request, User $user): bool
    {
        if (! $request->routeIs('profile.update')) {
            return true;
        }

        $email = $request->input('email');

        return is_string($email) && User::normaliseEmail($email) !== $user->email;
    }

    private function userUpdateRequirement(Request $request, User $actor): Requirement
    {
        $target = $request->route('user');
        $email = $request->input('email');
        $changesCredentials = $request->filled('password')
            || ($target instanceof User && is_string($email) && User::normaliseEmail($email) !== $target->email);

        return ($target instanceof User && $target->is($actor)) || $changesCredentials
            ? Requirement::StrongOrPasswordOnly
            : Requirement::Recent;
    }

    public function remember(Request $request, User $user, StepUpActionData $action): string
    {
        $reference = bin2hex(random_bytes(24));
        $contexts = $request->session()->get(self::CONTEXTS, []);
        $contexts[$reference] = [
            'purpose' => $action->purpose,
            'fingerprint' => $action->fingerprint,
            'requirement' => $action->requirement->name,
            'typed_name' => $action->typedName,
            'user' => $user->id,
            'targets' => $this->authorization->targets($request),
            'expires' => now()->getTimestamp() + StepUpService::FRESHNESS,
            'pending' => $action->purpose === 'passport.authorizations.approve' ? $this->pendingConsent($request) : null,
        ];
        $request->session()->put(self::CONTEXTS, array_slice($contexts, -10, preserve_keys: true));

        return $reference;
    }

    private function recent(): StepUpActionData
    {
        return new StepUpActionData(
            self::REUSABLE,
            self::REUSABLE,
            Requirement::Recent,
            continuation: route('identity-confirmation.complete', absolute: false),
        );
    }

    private function pendingConsent(Request $request): ?string
    {
        $token = $request->session()->get('authToken');

        return is_string($token) ? hash_hmac('sha256', $token, Crypt::getKey()) : null;
    }

    private function isWriteConsent(Request $request): bool
    {
        foreach ($request->array('scopes') as $scope) {
            if (! is_string($scope) || ! str_ends_with($scope, ':read')) {
                return true;
            }
        }

        return $request->array('sensitive_scopes') !== [];
    }

    private function normalise(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            return [$value->getClientOriginalName(), hash_file('sha256', $value->getPathname())];
        }

        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($this->normalise(...), $value);
        }

        return $value;
    }
}
