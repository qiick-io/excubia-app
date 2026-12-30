<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Traits\BuildsPerIndexRulesTrait;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Validates an exceptions push of excubia-core (`docs/push-schema.json`
 * `$defs.exceptionsEnvelope`, payload `docs/exception-schema.json`, protocol version 1). The
 * core masks every group before it leaves the project. The
 * token was checked by AuthenticateProjectTokenMiddleware.
 */
class StorePushedExceptionsRequest extends IngestRequest
{
    use BuildsPerIndexRulesTrait;

    private const int MAX_GROUPS = 100;

    private const int MAX_FRAMES = 50;

    private const int MAX_PREVIOUS = 5;

    /**
     * The group rules are built per index of the pushed groups (BuildsPerIndexRulesTrait, #238).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $groups = data_get($this->validationData(), 'exceptions.groups');

        // Core splits a batch on 413 and retries the smaller batches.
        if (is_array($groups) && count($groups) > self::MAX_GROUPS) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'An exception push may contain at most '.self::MAX_GROUPS.' groups.');
        }

        $timestamps = $this->telemetryTimestampRules();

        return $this->perIndexRules([
            'protocolVersion' => ['required', 'integer', Rule::in(StorePushedReportRequest::PROTOCOL_VERSIONS)],
            'type' => ['required', 'in:exceptions'],
            'batchId' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/'],
            'sentAt' => ['required', 'date'],
            'exceptions' => ['required', 'array'],
            'exceptions.release' => ['sometimes', 'string', 'max:100'],
            'exceptions.groups' => ['present', 'list'],
            'exceptions.groups.*' => ['array'],
            'exceptions.groups.*.class' => ['required', 'string', 'max:255'],
            'exceptions.groups.*.fingerprint' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'exceptions.groups.*.message' => ['present', 'string', 'max:1000'],
            'exceptions.groups.*.frames' => ['present', 'list', 'max:'.self::MAX_FRAMES],
            'exceptions.groups.*.frames.*.file' => ['present', 'nullable', 'string', 'max:500'],
            'exceptions.groups.*.frames.*.line' => ['present', 'nullable', 'integer', 'min:0', 'max:'.StorePushedRuntimeRequest::MAX_COUNTER],
            'exceptions.groups.*.frames.*.function' => ['present', 'nullable', 'string', 'max:500'],
            'exceptions.groups.*.frames.*.inApp' => ['required', 'boolean'],
            'exceptions.groups.*.previous' => ['present', 'list', 'max:'.self::MAX_PREVIOUS],
            'exceptions.groups.*.previous.*' => ['string', 'max:255'],
            'exceptions.groups.*.context' => ['required', 'array'],
            // A kind this app does not know is stored as unknown, never rejected (#169).
            'exceptions.groups.*.context.kind' => ['required', 'string', 'max:64'],
            'exceptions.groups.*.context.name' => ['present', 'string', 'max:255'],
            'exceptions.groups.*.environment' => ['required', 'string', 'max:64'],
            'exceptions.groups.*.count' => ['required', 'integer', 'min:1', 'max:'.StorePushedRuntimeRequest::MAX_COUNTER],
            'exceptions.groups.*.firstSeen' => $timestamps,
            'exceptions.groups.*.lastSeen' => $timestamps,
        ], [
            'exceptions.groups' => self::MAX_GROUPS,
            'exceptions.groups.*.frames' => self::MAX_FRAMES,
            'exceptions.groups.*.previous' => self::MAX_PREVIOUS,
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'protocolVersion.in' => 'Unsupported protocolVersion. This Excubia app accepts: '.implode(', ', StorePushedReportRequest::PROTOCOL_VERSIONS).'. Update qiick/excubia-core or the app.',
        ];
    }
}
