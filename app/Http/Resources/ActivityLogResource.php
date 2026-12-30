<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Activity;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * An activity log entry for the activity log page, as in qiick-io/externa-core.
 *
 * Only public UUIDs cross the resource boundary; database keys and FQCN morph
 * types never do. Soft-deleted causers stay null, matching the index MorphTo
 * (SoftDeletes excludes them from the default eager load).
 *
 * @mixin Activity
 */
class ActivityLogResource extends JsonResource
{
    /**
     * Reserved laravel-audit attribution keys; never leave the trust boundary.
     *
     * @var list<string>
     */
    public const RESERVED_PROPERTY_KEYS = [
        'ip',
        'user_agent',
        'actor_kind',
        'api_key_id',
        'api_key_prefix',
        'api_key_created_by',
        'oauth_client_id',
        // Keep the visibility boundary without adding it to the displayed changes.
        'project_public_id',
    ];

    /**
     * The same properties shape the index and the CSV/JSON export share.
     *
     * @param  array<string, mixed>  $properties
     * @return array{ip: mixed, user_agent: mixed, meta: array<string, mixed>}
     */
    public static function publicProperties(array $properties): array
    {
        // Earlier activity rows used database keys for these references.
        foreach (['assigned_user_id', 'maintenance_window_id', 'alert_mute_id', 'finding_id'] as $name) {
            $value = $properties[$name] ?? null;

            if ($value !== null && (! is_string($value) || ! Str::isUuid($value))) {
                unset($properties[$name]);
            }
        }

        if (is_array($properties['project_ids'] ?? null)) {
            $properties['project_ids'] = array_values(array_filter(
                $properties['project_ids'],
                static fn (mixed $id): bool => is_string($id) && Str::isUuid($id),
            ));
        } else {
            unset($properties['project_ids']);
        }

        return [
            'ip' => $properties['ip'] ?? null,
            'user_agent' => $properties['user_agent'] ?? null,
            // Product payload only. qiick/laravel-audit always writes the reserved
            // attribution keys; they are not "field changes" meta.
            'meta' => collect($properties)->except(self::RESERVED_PROPERTY_KEYS)->all(),
        ];
    }

    /**
     * Keep historical group changes readable without exposing their stored database key.
     *
     * @return array<string, mixed>
     */
    public static function publicChanges(Activity $activity): array
    {
        $changes = $activity->attribute_changes?->toArray() ?? [];

        if ($activity->subject_type === (new UserGroup)->getMorphClass()) {
            Arr::forget($changes, ['attributes.id', 'old.id']);
        }

        return $changes;
    }

    /**
     * @return array{
     *     public_id: string,
     *     event: string|null,
     *     description: string,
     *     log_name: string|null,
     *     created_at: string|null,
     *     causer: mixed,
     *     subject: mixed,
     *     changes: array<string, mixed>,
     *     properties: array{ip: mixed, user_agent: mixed, meta: array<string, mixed>}
     * }
     */
    public function toArray(Request $request): array
    {
        /** @var Activity $activity */
        $activity = $this->resource;
        $properties = $activity->properties?->toArray() ?? [];

        return [
            // F8: never the internal bigint; the package hides `id` for the same reason.
            'public_id' => $activity->public_id,
            'event' => $activity->event,
            'description' => $activity->description,
            'log_name' => $activity->log_name,
            'created_at' => $activity->created_at?->toIso8601String(),
            'causer' => $this->whenLoaded('causer', function () use ($activity) {
                $causer = $activity->causer;

                if (! $causer instanceof User || $causer->trashed()) {
                    return null;
                }

                return [
                    'id' => $this->publicIdFor($causer),
                    'name' => $causer->name,
                    'email' => $causer->email,
                ];
            }),
            'subject' => $this->whenLoaded('subject', fn () => $activity->subject !== null ? [
                'type' => class_basename((string) $activity->subject_type),
                'id' => $this->publicIdFor($activity->subject),
                'label' => $this->subjectLabel($activity->subject),
            ] : null),
            'changes' => self::publicChanges($activity),
            'properties' => self::publicProperties($properties),
        ];
    }

    /**
     * A readable label for the subject: its name, or its public id.
     */
    private function subjectLabel(Model $subject): string
    {
        $name = $subject->hasAttribute('name') ? $subject->getAttribute('name') : null;

        if (is_string($name) && trim($name) !== '') {
            return trim($name);
        }

        return $this->publicIdFor($subject) ?? 'record';
    }

    /**
     * A public UUID from the model's public_id or from a UUID primary key.
     */
    private function publicIdFor(Model $model): ?string
    {
        if (array_key_exists('public_id', $model->getAttributes())) {
            $publicId = $model->getAttribute('public_id');

            if (is_string($publicId) && Str::isUuid($publicId)) {
                return $publicId;
            }
        }

        $databaseKey = $model->getKey();

        return is_string($databaseKey) && Str::isUuid($databaseKey) ? $databaseKey : null;
    }
}
