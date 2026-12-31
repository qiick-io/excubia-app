<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Actions\EnableTwoFactorAuthenticationAction;
use App\Models\BrowserSession;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\RecordIdParserService;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Passkey;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Enums\StepUpRequirementEnum as Requirement;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;

/** Resolves assurance from named routes and binds each proof to the original action and draft. */
final class StepUpActionService
{
    /** @var list<string> */
    public const array RECENT = [
        'security.edit', 'profile.export', 'activity-logs.export', 'browser-sessions.index', 'browser-sessions.confirm',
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
        'project.security.update', 'project.update', 'ai-settings.update', 'ai-tools.update',
        'projects.store', 'projects.update', 'projects.destroy', 'projects.token.rotate', 'projects.token.revoke',
        'project-groups.update', 'project-groups.destroy',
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
            'passport.authorizations.approve' => Requirement::StrongOrPasswordOnly,
            default => Requirement::Recent,
        };

        $parameters = [];
        foreach ($request->route()->parameters() as $key => $value) {
            $parameters[$key] = $value instanceof Model ? $this->boundState($value) : $value;
        }

        $project = $request->route('project');

        return new StepUpActionData(
            purpose: $name,
            fingerprint: hash_hmac('sha256', serialize([
                $user->id, $user->organisation_id, $request->method(), $parameters,
                $this->normalise($request->except(['_token', '_method', 'typed_name'])),
                $this->assignedRoles($request),
                $this->trashedGroupState($request, $user),
            ]), Crypt::getKey()),
            requirement: $requirement,
            requiresSingleUse: true,
            typedName: match (true) {
                $name === 'profile.destroy' => $user->name,
                $name === 'projects.destroy' && $project instanceof Project => $project->name,
                default => null,
            },
            continuation: route('identity-confirmation.complete', absolute: false),
        );
    }

    /** A proof is needed only for the part of a route that is sensitive. */
    public function requiresProof(Request $request, User $user): bool
    {
        $email = $request->input('email');

        return match ($request->route()?->getName()) {
            'profile.update' => is_string($email) && User::normaliseEmail($email) !== $user->email,
            // Renaming or disabling a project is ordinary work: changing who sees it is not.
            'projects.update' => $this->changesProjectVisibility($request),
            // Without an enrollment there is no secret to read: Fortify answers empty.
            'two-factor.qr-code', 'two-factor.secret-key' => $user->two_factor_secret !== null && ! $this->isEnrolling($request, $user)
                && $this->replacementSecret($request, $user) === null,
            'two-factor.confirm' => ! $this->isEnrolling($request, $user) && $this->replacementSecret($request, $user) === null,
            default => true,
        };
    }

    /**
     * One confirmation covers setting up an authenticator app: the proof that started the
     * enrollment also reads its QR code and setup key and submits its first code. That holds
     * in this browser only, for the freshness window, while the same secret is unconfirmed. A
     * replacement keeps its pending secret here, bound to the confirmed secret it replaces.
     *
     * @param  array{secret: string, expires: int, replacement?: string, replaces?: string}  $enrollment
     */
    public function beginEnrollment(Request $request, array $enrollment): void
    {
        $request->session()->put(self::ENROLLMENT, $enrollment);
    }

    /**
     * The enrollment a confirmed enable created, read inside its transaction: another browser
     * may replace the secret before the allowance is published, and must not inherit it.
     *
     * @return array{secret: string, expires: int, replacement?: string, replaces?: string}|null
     */
    public function pendingEnrollment(Request $request, User $user, int $verifiedAt): ?array
    {
        $secret = $user->newQuery()->useWritePdo()->whereKey($user->id)->value('two_factor_secret');
        $replacement = $request->attributes->get(EnableTwoFactorAuthenticationAction::REPLACEMENT_SECRET);
        if (! is_string($secret)) {
            return null;
        }

        // Five minutes from the identity verification, not from the moment its proof was used.
        $expires = $verifiedAt + StepUpService::FRESHNESS;

        return is_string($replacement)
            ? ['secret' => $this->hash($replacement), 'expires' => $expires, 'replacement' => $replacement, 'replaces' => $this->hash($secret)]
            : ['secret' => $this->hash($secret), 'expires' => $expires];
    }

    /**
     * The encrypted secret this browser is replacing the confirmed authenticator app with. It lapses
     * with the freshness window, and as soon as the confirmed secret changes in any browser.
     */
    public function replacementSecret(Request $request, User $user): ?string
    {
        $enrollment = $request->session()->get(self::ENROLLMENT);
        $replacement = is_array($enrollment) ? ($enrollment['replacement'] ?? null) : null;

        return is_string($replacement) && is_string($user->two_factor_secret) && $user->hasEnabledTwoFactorAuthentication()
            && ($enrollment['expires'] ?? 0) > now()->getTimestamp()
            && hash_equals((string) ($enrollment['replaces'] ?? ''), $this->hash($user->two_factor_secret))
            ? $replacement : null;
    }

    /** A verified replacement leaves nothing pending in the browser. */
    public function forgetEnrollment(Request $request): void
    {
        $request->session()->forget(self::ENROLLMENT);
    }

    /**
     * Runs a request that needed no proof when it arrived under the row lock of what that
     * decision was read from, and decides again on the live row: an enrollment replaced
     * meanwhile, a revoked browser or a project whose visibility changed is asked to confirm.
     *
     * @param  Closure(): Response  $step
     */
    public function withoutProof(Request $request, User $user, Closure $step): ?Response
    {
        return DB::transaction(function () use ($request, $user, $step): ?Response {
            $project = $request->route('project');

            if ($request->routeIs('two-factor.*')) {
                // Step-up state, then the browser's row, then the account's, as a confirmed factor change
                // takes them: confirming an authenticator claims its code in the step-up state.
                app(StepUpService::class)->lockAccountState((string) $user->id);
                if (! $this->hasUsableBrowser($request, $user)) {
                    return null;
                }
                // Fortify verifies and saves the instance the request holds: reload it under the lock.
                User::query()->whereKey($user->id)->lockForUpdate()->value('id');
                $user->refresh();
            } elseif ($project instanceof Project) {
                Project::query()->whereKey($project->id)->lockForUpdate()->value('id');
                $project->refresh();
            }

            if ($this->requiresProof($request, $user)) {
                return null;
            }

            $replacement = $request->routeIs('two-factor.qr-code', 'two-factor.secret-key') ? $this->replacementSecret($request, $user) : null;

            return $replacement === null ? $step() : $this->replacementSetup($request, $user, $replacement);
        });
    }

    /** Fortify's setup reads, answered from the pending secret instead of the confirmed one. */
    private function replacementSetup(Request $request, User $user, #[\SensitiveParameter] string $replacement): Response
    {
        $candidate = (clone $user)->forceFill(['two_factor_secret' => $replacement]);

        return response()->json($request->routeIs('two-factor.qr-code')
            ? ['svg' => $candidate->twoFactorQrCodeSvg(), 'url' => $candidate->twoFactorQrCodeUrl()]
            : ['secretKey' => Fortify::currentEncrypter()->decrypt($replacement)]);
    }

    private function hash(#[\SensitiveParameter] string $secret): string
    {
        return hash_hmac('sha256', $secret, Crypt::getKey());
    }

    /** A locking read: a revocation waits for the confirmed action, or the action sees the revocation. */
    public function hasUsableBrowser(Request $request, User $user): bool
    {
        $browserSession = $request->session()->get(BrowserSession::SESSION_KEY);

        return is_string($browserSession) && BrowserSession::query()->useWritePdo()->usable()
            ->where('user_id', $user->id)->where('public_id', $browserSession)->lockForUpdate()->exists();
    }

    private function changesProjectVisibility(Request $request): bool
    {
        $project = $request->route('project');

        // Without the permission the request fails validation: there is nothing to confirm.
        return $project instanceof Project && $request->filled('visibility')
            && $request->input('visibility') !== $project->visibility->value
            && $request->user('web')?->can('changeVisibility', $project) === true;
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

        // A project's report counters move while a person confirms: bind what the write decides on.
        return match (true) {
            $model instanceof Role => [$model->getRawOriginal(), $this->permissionIds($model)],
            $model instanceof Project => [$model->getKey(), $model->getRawOriginal('organisation_id'), $model->getRawOriginal('visibility')],
            // The write sets the group to the confirmed project list whatever it held before.
            $model instanceof ProjectGroup => [$model->getKey(), $model->getRawOriginal('organisation_id')],
            default => $model->getRawOriginal(),
        };
    }

    /**
     * Binds a role or group assignment to the role definitions the write resolves: a role
     * replaced under the same name, or one whose permissions changed, is another assignment.
     *
     * The rows are read with the locks the role and group save paths take first. While the proof
     * is consumed they are held until the assignment commits, so the write resolves the bound
     * definitions. Malformed identifiers are refused before the database lookup.
     *
     * @return array{list<array{int, string, int|string|null, list<int>}>, array<int, array{list<int>, array<int, list<int>>}>, array<int, list<int>>}
     */
    public function assignedRoles(Request $request): array
    {
        $names = array_values(array_filter((array) $request->input('roles', []), is_string(...)));
        $groupPublicIds = [];
        foreach ($request->array('group_ids') as $key => $value) {
            if (! is_string($value) || ! Str::isUuid($value)) {
                $attribute = "group_ids.{$key}";
                throw ValidationException::withMessages([$attribute => __('validation.uuid', ['attribute' => $attribute])]);
            }

            $groupPublicIds[] = strtolower($value);
        }

        $groups = UserGroup::query()->withTrashed()->whereIn('public_id', $groupPublicIds)
            ->orderBy('id')->lockForUpdate()->get()
            ->mapWithKeys(fn (UserGroup $group): array => [(int) $group->id => [$this->roleIdsOf($group), $this->projectGrantsOf($group)]])->all();
        // A group write grants the projects of the project groups it names, as they are when it runs.
        // A request without the field keeps the scope the group already has (UserGroupRequest).
        $group = $request->route('group');
        $scope = ! $request->has('project_groups') && $group instanceof UserGroup ? $this->projectGrantsOf($group) : [];
        foreach (RecordIdParserService::parseList((array) $request->input('project_groups', []), 'project_groups') as $projectGroupId) {
            $scope[$projectGroupId] = $this->projectIdsOf($projectGroupId);
        }
        ksort($scope);
        $ids = [...RecordIdParserService::parseList((array) $request->input('role_ids', []), 'role_ids'), ...array_merge(...array_column($groups, 0))];
        if ($names === [] && $ids === []) {
            return [[], $groups, $scope];
        }

        // Every definition a submitted name can resolve to is bound, whichever team the write selects.
        $roles = Role::query()->where(fn ($definitions) => $definitions
            ->where(fn ($named) => $named->where('guard_name', 'web')->whereIn('name', $names))
            ->orWhereIntegerInRaw('id', $ids))
            ->orderBy('id')->lockForUpdate()->get()
            ->map(fn (Role $role): array => [(int) $role->id, $role->name, $role->getRawOriginal('organisation_id'), $this->permissionIds($role)])
            ->all();

        return [array_values($roles), $groups, $scope];
    }

    /**
     * Restoring or permanently deleting a group acts on its roles, members and project grants as
     * they are stored: the proof is bound to them, read under the group's lock.
     *
     * @return array<array-key, mixed>|null
     */
    private function trashedGroupState(Request $request, User $user): ?array
    {
        $group = $request->routeIs('groups.restore', 'groups.force-destroy')
            ? UserGroup::resolveTrashedForActor((string) $request->route('group'), $user)
            : null;
        if ($group === null) {
            return null;
        }

        UserGroup::query()->withTrashed()->whereKey($group->id)->lockForUpdate()->first();
        $roles = Role::query()->whereIntegerInRaw('id', $this->roleIdsOf($group))->orderBy('id')->lockForUpdate()->get()
            ->map(fn (Role $role): array => [(int) $role->id, $role->name, $this->permissionIds($role)])->all();
        $members = DB::table('user_group_user')->where('user_group_id', $group->id)->orderBy('user_id')->lockForUpdate()->pluck('user_id')
            ->map(static fn (mixed $id): int => (int) $id)->all();

        return [$group->getRawOriginal(), $roles, $members, $this->projectGrantsOf($group)];
    }

    /**
     * The projects a group's members reach through its project groups.
     *
     * @return array<int, list<int>>
     */
    private function projectGrantsOf(UserGroup $group): array
    {
        return $group->projectGroups()->orderBy('project_groups.id')->pluck('project_groups.id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => $this->projectIdsOf((int) $id)])->all();
    }

    /** @return list<int> */
    private function projectIdsOf(int $projectGroupId): array
    {
        return array_values(DB::table('project_group_project')->where('project_group_id', $projectGroupId)
            ->orderBy('project_id')->lockForUpdate()->pluck('project_id')->map(static fn (mixed $id): int => (int) $id)->all());
    }

    /** @return list<int> */
    private function roleIdsOf(UserGroup $group): array
    {
        return array_values(DB::table('user_group_role')->where('user_group_id', $group->id)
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
