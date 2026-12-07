<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\User;
use App\Services\EffectivePermissionResolverService;

/**
 * What a personal API key may be used for (#315, #351): `<resource>:(read|write)` only.
 * The scopes describe the resources available to personal API keys. Project push routes
 * have their own project-bound ingestion credentials.
 *
 * A key never holds a scope its creator lacks, and at use time its effective access is the
 * intersection of the stored scopes with the owner's current permissions (fleet rule).
 */
enum ApiKeyScopeEnum: string
{
    case ProjectsRead = 'projects:read';
    case ReportsRead = 'reports:read';
    case ReportsWrite = 'reports:write';
    case ExceptionsRead = 'exceptions:read';
    case ExceptionsWrite = 'exceptions:write';
    case FindingsRead = 'findings:read';
    case FindingsWrite = 'findings:write';
    case RuntimeRead = 'runtime:read';
    case AlertsWrite = 'alerts:write';
    case MaintenanceWindowsWrite = 'maintenance-windows:write';

    /** Fleet vocabulary: a resource noun and read or write, nothing else. `D` refuses a trailing newline. */
    public const PATTERN = '/^[a-z][a-z0-9-]*:(read|write)$/D';

    /**
     * The owner must use AI, see projects and hold the applicable ProjectPolicy permission.
     *
     * @return list<PermissionEnum>
     */
    public function requiredCreatorPermissions(): array
    {
        $writePermission = match ($this) {
            self::ReportsWrite => PermissionEnum::CanRunChecks,
            self::ExceptionsWrite => PermissionEnum::CanManageExceptions,
            self::FindingsWrite => PermissionEnum::CanDismissFindings,
            self::AlertsWrite, self::MaintenanceWindowsWrite => PermissionEnum::CanManageAlerts,
            default => null,
        };

        return [
            PermissionEnum::CanUseAi,
            PermissionEnum::CanShowProjects,
            ...($writePermission === null ? [] : [$writePermission]),
        ];
    }

    public function isWrite(): bool
    {
        return str_ends_with($this->value, ':write');
    }

    /**
     * Whether every permission this scope needs is within the user's owner ceiling (assigned, or
     * any permission for a super-admin): the same ceiling the key meets on every request, so
     * issuance, rotation and use agree.
     */
    public function isHeldBy(User $user): bool
    {
        $permissionResolver = app(EffectivePermissionResolverService::class);

        foreach ($this->requiredCreatorPermissions() as $requiredPermission) {
            if (! $permissionResolver->isWithinOwnerCeiling($user, $requiredPermission->value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Scopes the creator may put on a new key: only those whose permissions they hold now.
     *
     * @return list<self>
     */
    public static function scopesCreatorMayGrant(User $creator): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $scope): bool => $scope->isHeldBy($creator),
        ));
    }

    /**
     * One scope per resource, the highest held: write drops a sibling read (`write` implies `read`).
     *
     * @param  list<self>  $scopes
     * @return list<self>
     */
    public static function normalize(array $scopes): array
    {
        $highestByResource = [];

        foreach ($scopes as $scope) {
            [$resource] = explode(':', $scope->value, 2);

            if ($scope->isWrite() || ! isset($highestByResource[$resource])) {
                $highestByResource[$resource] = $scope;
            }
        }

        return array_values($highestByResource);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
