<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Qiick\Audit\Concerns\LogsActivityTrait;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * Spatie role with activity logging (`permission.models.role`), as in qiick-io/externa-core.
 * `public_id` is the role's public UUID (qiick/laravel-access reference schema): resource grants
 * and audit entries name a role by it, since a role name can change.
 *
 * @property string $public_id
 */
class Role extends SpatieRole
{
    use HasUuids, LogsActivityTrait;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }
}
