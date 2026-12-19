<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Passkey;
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

    private const string ENROLLMENT = 'identity_confirmation.totp_enrollment';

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
            $parameters[$key] = $value instanceof Model ? $this->boundState($value) : $value;
        }

        return new StepUpActionData(
            purpose: $name,
            fingerprint: hash_hmac('sha256', serialize([
                $user->id, $user->organisation_id, $request->method(), $parameters,
                $this->normalise($request->except(['_token', '_method', 'typed_name'])),
                $this->assignedRoles($request),
            ]), Crypt::getKey()),
            requirement: $requirement,
            requiresSingleUse: true,
            typedName: $name === 'profile.destroy' ? $user->name : null,
            continuation: route('identity-confirmation.complete', absolute: false),
        );
    }

    /** A proof is needed only for the part of a route that is sensitive. */
    public function requiresProof(Request $request, User $user): bool
    {
        $email = $request->input('email');

        return match ($request->route()?->getName()) {
            'profile.update' => is_string($email) && User::normaliseEmail($email) !== $user->email,
            // Without an enrollment there is no secret to read: Fortify answers empty.
            'two-factor.qr-code', 'two-factor.secret-key' => $user->two_factor_secret !== null && ! $this->isEnrolling($request, $user),
            'two-factor.confirm' => ! $this->isEnrolling($request, $user),
            default => true,
        };
    }

    /**
     * One confirmation covers setting up an authenticator app: the proof that started the
     * enrollment also reads its QR code and setup key and submits its first code. That holds
     * in this browser only, for the freshness window, while the same secret is unconfirmed.
     */
    public function beginEnrollment(Request $request, User $user): void
    {
        $secret = $user->newQuery()->useWritePdo()->whereKey($user->id)->value('two_factor_secret');

        if (is_string($secret)) {
            $request->session()->put(self::ENROLLMENT, [
                'secret' => hash_hmac('sha256', $secret, Crypt::getKey()),
                'expires' => now()->getTimestamp() + StepUpService::FRESHNESS,
            ]);
        }
    }

    private function isEnrolling(Request $request, User $user): bool
    {
        $enrollment = $request->session()->get(self::ENROLLMENT);

        return is_string($user->two_factor_secret) && $user->two_factor_confirmed_at === null && is_array($enrollment)
            && ($enrollment['expires'] ?? 0) > now()->getTimestamp()
            && hash_equals((string) ($enrollment['secret'] ?? ''), hash_hmac('sha256', $user->two_factor_secret, Crypt::getKey()));
    }

    /**
     * The stored state a proof stays bound to. A passkey rewrites its own credential and last
     * use when it confirms, so it is bound by identity. A role is bound with what it grants.
     *
     * @return array<array-key, mixed>
     */
    private function boundState(Model $model): array
    {
        if ($model instanceof Passkey) {
            return [$model->getKey(), $model->getRawOriginal('user_id'), $model->getRawOriginal('credential_id')];
        }

        return $model instanceof Role ? [$model->getRawOriginal(), $this->permissionIds($model)] : $model->getRawOriginal();
    }

    /**
     * Binds a role or group assignment to the role definitions the write resolves: a role
     * replaced under the same name, or one whose permissions changed, is another assignment.
     *
     * The rows are read with the locks the role and group save paths take first. While the proof
     * is consumed they are held until the assignment commits, so the write resolves the bound
     * definitions.
     *
     * @return array{list<array{int, string, int|string|null, list<int>}>, array<int, list<int>>}
     */
    public function assignedRoles(Request $request): array
    {
        $names = array_values(array_filter((array) $request->input('roles', []), is_string(...)));
        $groups = UserGroup::query()->withTrashed()->whereIntegerInRaw('id', array_filter((array) $request->input('group_ids', []), is_numeric(...)))
            ->orderBy('id')->lockForUpdate()->get()
            ->mapWithKeys(fn (UserGroup $group): array => [(int) $group->id => $this->roleIdsOf($group)])->all();
        $ids = [...array_filter((array) $request->input('role_ids', []), is_numeric(...)), ...array_merge(...array_values($groups))];
        if ($names === [] && $ids === []) {
            return [[], $groups];
        }

        // Every definition a submitted name can resolve to is bound, whichever team the write selects.
        $roles = Role::query()->where(fn ($definitions) => $definitions
            ->where(fn ($named) => $named->where('guard_name', 'web')->whereIn('name', $names))
            ->orWhereIntegerInRaw('id', $ids))
            ->orderBy('id')->lockForUpdate()->get()
            ->map(fn (Role $role): array => [(int) $role->id, $role->name, $role->getRawOriginal('organisation_id'), $this->permissionIds($role)])
            ->all();

        return [array_values($roles), $groups];
    }

    /** @return list<int> */
    private function roleIdsOf(UserGroup $group): array
    {
        return array_values(DB::table('model_has_roles')->where('model_type', $group->getMorphClass())->where('model_id', $group->id)
            ->orderBy('role_id')->lockForUpdate()->pluck('role_id')->map(static fn (mixed $id): int => (int) $id)->all());
    }

    /** @return list<int> */
    private function permissionIds(Role $role): array
    {
        // A locking read returns the committed state, also inside a transaction with an older snapshot.
        return array_values(DB::table('role_has_permissions')->where('role_id', $role->id)
            ->orderBy('permission_id')->lockForUpdate()->pluck('permission_id')->map(static fn (mixed $id): int => (int) $id)->all());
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
