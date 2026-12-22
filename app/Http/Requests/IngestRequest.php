<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Gives ingest validators a single JSON body and the project authenticated by the token middleware.
 */
abstract class IngestRequest extends FormRequest
{
    /** A fast collector clock may be corrected within this window. */
    private const int TELEMETRY_CLOCK_SKEW_HOURS = 24;

    /** MySQL DATETIME cannot represent earlier instants. */
    private const string MIN_TELEMETRY_TIMESTAMP = '1000-01-01T00:00:00Z';

    /** @return list<string> */
    protected function telemetryTimestampRules(): array
    {
        $limit = now('UTC')->addHours(self::TELEMETRY_CLOCK_SKEW_HOURS)->format('Y-m-d\TH:i:s\Z');

        return ['bail', 'required', 'string', 'date_format:Y-m-d\TH:i:s\Z', 'after_or_equal:'.self::MIN_TELEMETRY_TIMESTAMP, 'before_or_equal:'.$limit];
    }

    public function authorize(): bool
    {
        return $this->project() instanceof Project;
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : [];
    }

    /** @return array{batchId: string, sentAt: string} */
    public function envelope(): array
    {
        /** @var array{batchId: string, sentAt: float|int|string} $validated */
        $validated = $this->validated();

        return [
            'batchId' => $validated['batchId'],
            'sentAt' => (string) $validated['sentAt'],
        ];
    }

    public function project(): ?Project
    {
        $project = $this->attributes->get('project');

        return $project instanceof Project ? $project : null;
    }
}
