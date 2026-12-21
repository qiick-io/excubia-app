<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\ActivityEventEnum;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * Validates the activity log filters (user, action, log, date range) on top of search and
 * pagination. An unknown action is ignored rather than rejected, as in qiick-io/externa-core.
 * The controller authorizes through ActivityPolicy.
 */
class ActivityLogRequest extends ListQueryRequest
{
    /**
     * Log names written by the app: models (`default`), logins (`auth`) and settings.
     *
     * @var list<string>
     */
    public const LOG_NAMES = ['default', 'auth', 'settings'];

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $userIdentifier = static function (string $attribute, mixed $value, \Closure $fail): void {
            if ((! is_string($value) && ! is_int($value)) || (! ctype_digit((string) $value) && ! Str::isUuid((string) $value))) {
                $fail('validation.uuid')->translate();
            }
        };

        return [
            ...parent::rules(),
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => [$userIdentifier],
            'user_id' => ['nullable', $userIdentifier],
            'event' => ['nullable', 'string'],
            'log_name' => ['nullable', 'string'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * The filters for ActivityLogService and the page, normalized.
     *
     * @return array{search: string, user_ids: list<int|string>, user_id: int|string|null, event: string, log_name: string, date_from: string, date_to: string}
     */
    public function activityFilters(): array
    {
        $userIds = $this->userIds();
        $event = $this->string('event')->toString();
        $logName = $this->string('log_name')->toString();

        return [
            'search' => $this->search(),
            'user_ids' => $userIds,
            'user_id' => count($userIds) === 1 ? $userIds[0] : null,
            'event' => ActivityEventEnum::tryFrom($event) !== null ? $event : '',
            'log_name' => in_array($logName, self::LOG_NAMES, true) ? $logName : '',
            'date_from' => $this->string('date_from')->toString(),
            'date_to' => $this->string('date_to')->toString(),
        ];
    }

    /**
     * Causer ids from `user_ids[]`, or the single `user_id` of a deep link.
     *
     * @return list<int|string>
     */
    private function userIds(): array
    {
        $raw = $this->input('user_ids', $this->input('user_id'));
        $ids = is_array($raw) ? $raw : [$raw];

        return array_values(array_unique(array_map(
            static fn (int|string $id): int|string => is_int($id) || ctype_digit($id) ? (int) $id : strtolower($id),
            array_filter($ids, static fn (mixed $id): bool => is_int($id) || is_string($id)),
        )));
    }
}
