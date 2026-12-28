<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\SeverityEnum;
use App\Traits\BuildsPerIndexRulesTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validates the push envelope of excubia-core (`docs/push-schema.json`, protocol version 1) and
 * the report inside it (`docs/report-schema.json`, schema version 1). Unknown keys are allowed,
 * so additive core changes keep working. The token was checked by AuthenticateProjectTokenMiddleware.
 */
class StorePushedReportRequest extends IngestRequest
{
    use BuildsPerIndexRulesTrait;

    public const PROTOCOL_VERSIONS = [1];

    private const STATUSES = ['pass', 'warn', 'fail', 'skipped'];

    private const int MAX_CHECKS = 100;

    private const int MAX_FINDINGS = 2000;

    private const int MAX_UPGRADE_STEPS = 1000;

    private const int MAX_SCHEDULE_ENTRIES = 500;

    private const int MAX_SCHEDULE_ENVIRONMENTS = 50;

    /**
     * The check rules are built per index of the pushed checks (BuildsPerIndexRulesTrait, #238).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $this->assertReportFindingsWithinLimit();

        return $this->perIndexRules([
            'protocolVersion' => ['required', 'integer', Rule::in(self::PROTOCOL_VERSIONS)],
            'batchId' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/'],
            'sentAt' => ['required', 'date'],
            'report' => ['required', 'array'],
            'report.schemaVersion' => ['required', 'integer', Rule::in([1])],
            'report.generatedAt' => ['sometimes', 'nullable', 'date'],
            // Optional since excubia-core 1.0.0-beta.2 (#106): release and, with --deploy, deployedAt.
            'report.release' => ['sometimes', 'nullable', 'string', 'max:100'],
            'report.deployedAt' => ['sometimes', 'nullable', 'date'],
            'report.checks' => ['present', 'list', 'max:'.self::MAX_CHECKS],
            'report.upgradePlan' => ['present', 'list', 'max:'.self::MAX_UPGRADE_STEPS],
            'report.upgradePlan.*.stepNumber' => ['required', 'integer', 'min:1', 'max:1000'],
            'report.upgradePlan.*.message' => ['required', 'string'],
            // Schedule inventory (#110), optional: older cores and the standalone CLI omit it.
            'report.schedule' => ['sometimes', 'list', 'max:'.self::MAX_SCHEDULE_ENTRIES],
            'report.schedule.*' => ['array'],
            'report.schedule.*.taskId' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'report.schedule.*.task' => ['required', 'string'],
            'report.schedule.*.expression' => ['required', 'string', 'max:100'],
            'report.schedule.*.timezone' => ['required', 'string', 'max:64'],
            'report.schedule.*.withoutOverlapping' => ['required', 'boolean'],
            'report.schedule.*.onOneServer' => ['required', 'boolean'],
            'report.schedule.*.runsInMaintenanceMode' => ['required', 'boolean'],
            'report.schedule.*.environments' => ['present', 'list', 'max:'.self::MAX_SCHEDULE_ENVIRONMENTS],
            'report.schedule.*.environments.*' => ['string', 'max:64'],
            'report.schedule.*.lateAfterMinutes' => ['sometimes', 'integer', 'min:1', 'max:525600'],
            'report.checks.*' => ['array'],
            'report.checks.*.checkId' => ['required', 'string'],
            'report.checks.*.name' => ['required', 'string'],
            'report.checks.*.status' => ['required', Rule::in(self::STATUSES)],
            'report.checks.*.findings' => ['present', 'list'],
            'report.checks.*.findings.*' => ['array'],
            'report.checks.*.findings.*.checkId' => ['required', 'string'],
            'report.checks.*.findings.*.severity' => ['required', Rule::in(SeverityEnum::values())],
            'report.checks.*.findings.*.status' => ['required', Rule::in(self::STATUSES)],
            'report.checks.*.findings.*.subject' => ['present', 'string'],
            'report.checks.*.findings.*.message' => ['present', 'string'],
            'report.checks.*.findings.*.fixHint' => ['present', 'string'],
            'report.checks.*.findings.*.evidenceUrl' => ['present', 'nullable', 'string'],
            'report.checks.*.findings.*.advisoryId' => ['nullable', 'string'],
        ], [
            'report.checks' => self::MAX_CHECKS,
            'report.checks.*.findings' => self::MAX_FINDINGS,
            'report.upgradePlan' => self::MAX_UPGRADE_STEPS,
            'report.schedule' => self::MAX_SCHEDULE_ENTRIES,
            'report.schedule.*.environments' => self::MAX_SCHEDULE_ENVIRONMENTS,
        ]);
    }

    /** Bound the total findings across checks before building any of their rules. */
    private function assertReportFindingsWithinLimit(): void
    {
        $checks = data_get($this->validationData(), 'report.checks');

        if (! is_array($checks) || count($checks) > self::MAX_CHECKS) {
            return;
        }

        $findingCount = 0;
        foreach ($checks as $check) {
            $findings = is_array($check) ? ($check['findings'] ?? null) : null;
            $findingCount += is_array($findings) ? count($findings) : 0;
        }

        if ($findingCount > self::MAX_FINDINGS) {
            throw ValidationException::withMessages(['report.checks' => 'A report may contain at most '.self::MAX_FINDINGS.' findings.']);
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'protocolVersion.in' => 'Unsupported protocolVersion. This Excubia app accepts: '.implode(', ', self::PROTOCOL_VERSIONS).'. Update qiick/excubia-core or the app.',
            'report.schemaVersion.in' => 'Unsupported report schemaVersion. This Excubia app accepts: 1.',
        ];
    }
}
