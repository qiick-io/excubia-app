<?php

declare(strict_types=1);

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use App\Services\EffectivePermissionResolverService;
use App\Services\UserIdentifierDatesService;
use App\Traits\NormalisesUserEmailTrait;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Resources\GuardsResourceRoleWritesTrait;
use Qiick\Audit\Concerns\LogsActivityTrait;
use Qiick\Oidc\Models\UserIdentity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property-read string|null $organisation_id
 * @property string $public_id fleet public UUID v7; never the primary key
 * @property string $first_name
 * @property string|null $last_name
 * @property-read string $name first and last name
 * @property string $email
 * @property string|null $username optional, unique and stored lowercase (fleet baseline #84)
 * @property-read bool|null $identities_exists from withExists('identities')
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $email_set_at since when the account has its email
 * @property Carbon|null $username_set_at since when the account has its username
 * @property string|null $password
 * @property bool $is_active
 * @property string $locale
 * @property string $timezone IANA zone for the account (fleet baseline, default UTC)
 * @property bool $has_weekly_digest weekly email digest (#114)
 * @property bool $has_alert_emails alert emails (#22)
 * @property array<string, mixed>|null $alert_email_filters see AlertFilterData; the in-app alerts read them too
 * @property bool $has_alert_in_app in-app alert notifications (#296), on by default
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at soft-delete marker; deleting a user keeps the audit trail
 */
#[Fillable(['first_name', 'last_name', 'username', 'email', 'locale', 'timezone', 'password', 'has_weekly_digest'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'email_set_at', 'username_set_at'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use GuardsResourceRoleWritesTrait, HasFactory, HasUuids, LogsActivityTrait, NormalisesUserEmailTrait, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

    /**
     * The full name travels with the user to the pages (avatar, menus).
     *
     * @var list<string>
     */
    protected $appends = ['name'];

    /**
     * Records when the email and username became this account's, and asks to verify a changed email.
     * A new account starts with the organisation's approved member baseline.
     */
    protected static function booted(): void
    {
        // Saved with the value itself: somebody else may have used the same email or username before.
        // Left to the database until it dates every change itself: a date it cannot keep would go stale.
        static::saving(function (User $user): void {
            if (! $user->isDirty(['email', 'username']) || ! app(UserIdentifierDatesService::class)->isKept()) {
                return;
            }

            foreach (['email', 'username'] as $field) {
                if (! $user->exists || $user->isDirty($field)) {
                    $user->setAttribute("{$field}_set_at", $user->getAttribute($field) === null ? null : now());
                }
            }
        });

        // Every write path: the new address is unproven until its owner opens the link sent there.
        static::updating(function (User $user): void {
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }
        });

        static::updated(function (User $user): void {
            if ($user->wasChanged('email')) {
                // The change is saved: a mail server that is down must not turn it into an error.
                $user->getConnection()->afterCommit(fn () => rescue(fn () => $user->sendEmailVerificationNotification()));
            }
        });

        static::created(function (User $user): void {
            $team = getPermissionsTeamId();
            app(PrincipalDirectoryContract::class)->forMember($user, is_string($team) ? $team : Organisation::DEFAULT_ID, isProvisioning: true);
        });
    }

    /**
     * The column defaults a freshly created user does not read back from the
     * database (same values as the users migration): strict models throw on a
     * missing attribute.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'username' => null,
        'locale' => 'en',
        'timezone' => 'UTC',
        'has_weekly_digest' => false,
        'has_alert_emails' => false,
        'has_alert_in_app' => true,
        'alert_email_filters' => null,
    ];

    /**
     * Only `public_id` is a generated UUID; the primary key stays an auto-increment id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * Groups the user belongs to; their roles add to the user's own (EffectivePermissionResolverService).
     *
     * @return BelongsToMany<UserGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        $groups = UserGroup::groupsFor($this);
        $boundary = $this->exists ? $this->organisation_id : getPermissionsTeamId();
        $groups->where(fn ($visible) => $visible->where('user_groups.organisation_id', $boundary)
            ->orWhere(fn ($instance) => $instance->whereNull('user_groups.organisation_id')->where('user_groups.is_instance', true)));

        return $groups;
    }

    /**
     * Projects pinned to the sidebar (#273), in pin order. Visibility is not checked here: the
     * sidebar reads them through `Project::visibleTo()`.
     *
     * @return BelongsToMany<Project, $this>
     */
    public function pinnedProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'user_project_pins')
            ->withPivot('position')
            ->withTimestamps()
            ->orderByPivot('position');
    }

    /**
     * Personal API keys (#315, #351) this user owns, revoked and expired ones included. Deleting
     * the user revokes them; their rows and audit trail stay.
     *
     * @return HasMany<ApiKey, $this>
     */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class, 'owner_id');
    }

    /**
     * Fleet principal for this person (one per user).
     *
     * @return HasOne<Principal, $this>
     */
    public function principal(): HasOne
    {
        return $this->hasOne(Principal::class)->where('type', 'user');
    }

    /**
     * The principal is the membership record. A missing link supplies no
     * organisation authority to a persisted user.
     */
    public function getOrganisationIdAttribute(): ?string
    {
        $organisationId = $this->principal()->useWritePdo()->value('organisation_id');

        return is_string($organisationId) ? $organisationId : null;
    }

    /** @param Builder<self> $users */
    #[Scope]
    protected function inOrganisation(Builder $users, ?string $organisationId): void
    {
        $users->useWritePdo()->whereHas('principal', fn (Builder $principal) => $principal->where('organisation_id', $organisationId));
    }

    /** @param Builder<self> $users */
    #[Scope]
    protected function visibleTo(Builder $users, User $actor): void
    {
        if (! app(EffectivePermissionResolverService::class)->isActorSuperAdmin($actor)) {
            // Route binding can run before the middleware selects the signed-in member's team.
            $users->inOrganisation($actor->organisation_id);
        }
    }

    /** Administrative routes bind only accounts listed in the caller's current team. */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        $field ??= $this->getRouteKeyName();

        if ($field === 'public_id') {
            if (! Str::isUuid($value)) {
                return null;
            }

            $value = strtolower($value);
        }

        $actor = auth()->user();

        return $actor instanceof self
            ? $this->newQuery()->visibleTo($actor)->where($field, $value)->first()
            : null;
    }

    /**
     * SSO identities (issuer + `sub`) linked to this user by qiick/laravel-oidc (#356).
     *
     * @return HasMany<UserIdentity, $this>
     */
    public function identities(): HasMany
    {
        return $this->hasMany(UserIdentity::class);
    }

    /**
     * Roles and permissions live on the `web` guard. API-key auth switches the default guard to
     * `api_key` for the request (#351); Spatie must still resolve against `web` or every can()
     * and assignRole() would look for a second set of roles that does not exist.
     */
    public function getDefaultGuardName(): string
    {
        return 'web';
    }

    /**
     * The one canonical form of a username, shared by the model and the request validators.
     */
    public static function normalizeUsername(?string $value): ?string
    {
        $normalized = mb_strtolower(trim($value ?? ''));

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Canonicalize usernames on every write, including CLI and seeder writes that bypass the
     * request validators. The unique index then compares lowercase values on every database.
     */
    public function setUsernameAttribute(?string $value): void
    {
        $this->attributes['username'] = self::normalizeUsername($value);
    }

    public function setFirstNameAttribute(?string $value): void
    {
        $this->attributes['first_name'] = self::withoutDirectionOverrides($value);
    }

    public function setLastNameAttribute(?string $value): void
    {
        $this->attributes['last_name'] = self::withoutDirectionOverrides($value);
    }

    /**
     * Bidi embeddings, overrides and isolates make a name read as another one ("evil Tile" as
     * "eliT live") in lists and assignee pickers. Right-to-left scripts do not need them.
     */
    private static function withoutDirectionOverrides(?string $value): ?string
    {
        return $value === null ? null : preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value) ?? $value;
    }

    /**
     * The attributes qiick/laravel-access reads for context-specific password words, for an
     * account being created or edited (PasswordPolicyService::forAccount()). The new values
     * count, not the signed-in admin's. Takes raw input, since form requests build it before
     * validation: a value that is not a string adds no word.
     *
     * @return array{email: ?string, name: string, username: ?string}
     */
    public static function passwordOwner(mixed $firstName, mixed $lastName, mixed $email, mixed $username = null): array
    {
        return [
            'email' => is_string($email) ? $email : null,
            'name' => implode(' ', array_filter([$firstName, $lastName], is_string(...))),
            'username' => is_string($username) ? $username : null,
        ];
    }

    /**
     * Full display name from first and last name, as in externa-core.
     */
    public function getNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /** The change of an email or username is logged itself, so its date adds nothing. */
    public function getActivitylogOptions(): LogOptions
    {
        return $this->auditActivityLogOptions()->logExcept(['email_set_at', 'username_set_at']);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_set_at' => 'datetime',
            'username_set_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'has_weekly_digest' => 'boolean',
            'has_alert_emails' => 'boolean',
            'has_alert_in_app' => 'boolean',
            'alert_email_filters' => 'array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Queued (#472), so an existing address does not answer slower than an unknown one.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
