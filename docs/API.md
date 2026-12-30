# Ingest API

The machine-readable contract is available at `GET /api/v1/openapi.json` (OpenAPI 3.1).

Projects that install [`qiick/excubia-core`](https://github.com/qiick-io/excubia-core) push to three endpoints of the app under `/api/v1` (the unversioned paths are [deprecated aliases](#deprecated-unversioned-paths) until 2.0). This page describes them as they are frozen for the 1.x line: every excubia-core 1.x can push to every Excubia App 1.x. Which core version each feature needs: [compatibility.md](./compatibility.md). How the data is validated, stored and kept: [SECURITY-MODEL.md](./SECURITY-MODEL.md).

| Endpoint                  | Sent by (excubia-core)                                        | Payload                                                                                                                               |
| ------------------------- | ------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| `POST /api/v1/reports`    | `vendor/bin/excubia push`, `php artisan excubia:push`         | a health report ([`report-schema.json`](https://github.com/qiick-io/excubia-core/blob/develop/docs/report-schema.json))               |
| `POST /api/v1/runtime`    | `php artisan excubia:push-runtime` (every 15 minutes, opt-in) | runtime aggregates ([`runtime-schema.json`](https://github.com/qiick-io/excubia-core/blob/develop/docs/runtime-schema.json))          |
| `POST /api/v1/exceptions` | `php artisan excubia:push-runtime` (every 15 minutes, opt-in) | masked exception groups ([`exception-schema.json`](https://github.com/qiick-io/excubia-core/blob/develop/docs/exception-schema.json)) |

The envelope of all three is [`push-schema.json`](https://github.com/qiick-io/excubia-core/blob/develop/docs/push-schema.json) (`$defs.runtimeEnvelope`, `$defs.exceptionsEnvelope` for the batches). The core freezes these files in its [`docs/CONTRACTS.md`](https://github.com/qiick-io/excubia-core/blob/develop/docs/CONTRACTS.md) and describes the protocol in [`docs/SPEC.md` section 13](https://github.com/qiick-io/excubia-core/blob/develop/docs/SPEC.md#13-push-protocol-approved-2026-11-02). The unauthenticated `GET /api/v1/openapi.json` route serves this ingest contract as OpenAPI 3.1.

## Common rules

### Transport and authentication

- `POST`, JSON body (`Content-Type: application/json`), answers are always JSON. Send `Accept: application/json`.
- The JSON body is the sole source of envelope and payload fields. Send unique object member names. If a name is repeated, PHP retains the last value and that value reaches both validation and storage.
- HTTPS. excubia-core refuses plain HTTP except to `localhost` and does not follow redirects, so a redirect is a failed push.
- `Authorization: Bearer <project token>`. The token is created per project in the app (shown once) and stored only as a SHA-256 hash. It never goes in the URL or the body. A user session does not authenticate a push.

### Request correlation IDs

Every response carries `X-Request-Id`. A well-formed client value is preserved, otherwise Excubia generates a UUID. The same value is recorded in request logs as `request_id`. No database reset is required.

### Protocol version

- Every envelope carries `protocolVersion`. The app accepts **`1`**, which every excubia-core 1.x sends, for the whole 1.x line.
- The report inside `/api/v1/reports` also carries `report.schemaVersion`, which must be `1`.
- `/api/v1/runtime` and `/api/v1/exceptions` also need `type` (`runtime`, `exceptions`); `/api/v1/runtime` needs `runtime.bucketSeconds` = `60`.

### Language negotiation

API and MCP clients can send `Accept-Language`. Excubia returns its negotiated BCP 47 language in `Content-Language` on success and error responses, with `Vary: Accept-Language` on those machine routes. Supported languages are English, Italian and German. No database reset is required.

### Idempotency (`batchId`)

- `batchId` is a UUID v4 (`^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$`, lower case), unique per project and endpoint.
- The first push of a `batchId` is stored and answers `201`. Any later push with the same `batchId` to the same project and endpoint stores nothing and answers `200` with `"status": "duplicate"`, also when two retries arrive at once. The body of the repeat is not compared with the first one.
- excubia-core keeps the `batchId` across HTTP retries and resends a runtime or exception batch with the same id until it gets a 2xx, so a retry never counts twice.
- The body is validated before the `batchId` is looked up: an invalid repeat still answers `422`.

### HTTP request replay

Send `Idempotency-Key` as a UUID on a retryable push. Within the replay window, the same credential, key and payload return the original status and body with `Idempotent-Replayed: true`. Reusing the key with a different payload yields HTTP 422 and `idempotency_payload_mismatch`. An in-flight duplicate receives HTTP 409 with `Retry-After`. Keys are scoped to the current project credential and endpoint. The push body limit applies with or without the header.

Older excubia-core clients that omit the header continue to deduplicate by `batchId`. The default replay window is 24 hours and requires a shared cache when the app runs on multiple servers.

### Limits

| Limit         | Value                                                                                                                                                                          | Answer |
| ------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------ |
| Body size     | `EXCUBIA_PUSH_MAX_KILOBYTES` (default 1024 KB), checked after the token. PHP's `post_max_size` caps it first (16 MB in the Docker image).                                      | `413`  |
| JSON depth    | PHP's default decoding depth (512). A deeper body or malformed JSON fails validation.                                                                                          | `422`  |
| Batch size    | Up to 100 exception groups per push. The collector splits the batch and retries smaller batches.                                                                               | `413`  |
| Report lists  | Up to 100 checks, 2000 findings across all checks, 1000 upgrade steps, 500 schedule entries and 50 environments per schedule entry.                                            | `422`  |
| Field lengths | Per field in the request validators (for example an exception message of at most 1000 characters, at most 50 frames, runtime dimensions of at most 2000 characters).           | `422`  |
| Rate          | `EXCUBIA_PUSH_REQUESTS_PER_MINUTE` (default 30) per minute, per project for a valid token, per client IP for a missing or unknown token. The three endpoints share the bucket. | `429`  |

The request limit runs before the token check. An authenticated push also uses one unit of the project's shared body budget for each started 64 KiB, with a minimum of one unit. The per-minute budget is four units per configured request and always fits at least one maximum-size body. Every response carries `RateLimit-Policy` and `RateLimit` for the request limit (draft-ietf-httpapi-ratelimit-headers-12, for example `RateLimit-Policy: "excubia-push";q=30;w=60` and `RateLimit: "excubia-push";a=29;w=60`). A `429` also carries `Retry-After` (seconds). `X-RateLimit-Limit` / `X-RateLimit-Remaining` are deprecated and will be removed with laravel-http-basics 1.1. Excubia-core retries throttled requests with backoff and keeps batches for the next run.

### Order of the checks

1. Rate limit → `429`
2. Token: missing, unknown or revoked → `401`; the project is disabled → `403`
3. Body size → `413`
4. Project body budget → `429`
5. With `Idempotency-Key`, validate the key and media type, then check for an existing request.
6. Validation of the envelope and the payload → `422`; exception batch size → `413`
7. Store, or find the `batchId` → `201` or `200`

Settings → System counts rejected requests per hour after throttling. Counters include the endpoint, status and a reason such as `token`, `disabled`, `too_large`, or the first invalid field such as `runtime.aggregates.*.count`. The body, the token and the IP are never kept.

### Status codes and bodies

Success bodies are JSON objects; excubia-core decodes them and fails a push whose 2xx body is not a JSON object or list.

| Status | When                                       | Body                                                                                                                                                                  |
| ------ | ------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `201`  | new `batchId`, stored                      | `{"status": "stored"}`; `/api/v1/reports` adds `"reportId": "<UUID>"`, `/api/v1/runtime` and `/api/v1/exceptions` add `capabilities`                                  |
| `200`  | `batchId` already received                 | `{"status": "duplicate"}`; `/api/v1/reports` adds the `reportId` of the stored report, `/api/v1/runtime` and `/api/v1/exceptions` add `capabilities`                  |
| `400`  | malformed idempotency key                  | `idempotency_key_invalid`                                                                                                                                             |
| `401`  | missing, unknown or revoked token          | `{"error": "unauthenticated", "message": "Missing, unknown or revoked project token."}`                                                                               |
| `403`  | the project is disabled in the app         | `{"error": "forbidden", "message": "This project is disabled in Excubia."}`                                                                                           |
| `405`  | unsupported HTTP method                    | `{"error": "method_not_allowed", "message": "The GET method is not supported for route api/v1/reports. Supported methods: POST."}`                                    |
| `409`  | keyed duplicate in flight or sealed        | `idempotency_in_progress` with `Retry-After`, or `idempotency_not_replayable`                                                                                         |
| `413`  | body or exception batch above its limit    | `{"error": "http_error", "message": "The body is larger than 1024 KB."}` or `{"error": "http_error", "message": "An exception push may contain at most 100 groups."}` |
| `415`  | keyed request with a non-JSON Content-Type | `idempotency_unsupported_media`                                                                                                                                       |
| `422`  | invalid envelope or payload, invalid JSON  | `{"error": "validation_failed", "message": "<first error>[ (and N more errors)]", "errors": {"<field path>": ["<message>", …]}}`                                      |
| `422`  | same key and different payload             | `idempotency_payload_mismatch`                                                                                                                                        |
| `429`  | rate limit                                 | `{"error": "too_many_requests", "message": "Too Many Attempts."}` with `Retry-After`                                                                                  |
| `503`  | application or replay store unavailable    | `service_unavailable` or `idempotency_unavailable`, with `Retry-After` on a replay store failure                                                                      |
| `5xx`  | server error                               | `{"error": "server_error", "message": "Server Error"}` (with `APP_DEBUG` off); excubia-core keeps batches and retries                                                 |

Clients must ignore keys of a success body they do not know: within 1.x the app may add keys to success bodies (see the versioning policy). excubia-core decodes the body as a JSON object and reads no key of it up to 1.0.

Every HTTP error body has a human-readable `message` and a stable `error` string. An unknown API route returns `not_found` (404). With `APP_DEBUG=true` (never in production) framework errors such as `405`, `429` and `5xx` also carry `exception`, `file`, `line` and `trace`. Field validation includes `errors`: the keys are field paths of the envelope with list indexes as numbers (`runtime.aggregates.0.count`), the values lists of messages. An unsupported protocol version answers:

```json
{
    "error": "validation_failed",
    "message": "Unsupported protocolVersion. This Excubia app accepts: 1. Update qiick/excubia-core or the app.",
    "errors": {
        "protocolVersion": [
            "Unsupported protocolVersion. This Excubia app accepts: 1. Update qiick/excubia-core or the app."
        ]
    }
}
```

and an unsupported report schema version answers the same way under `report.schemaVersion` (`Unsupported report schemaVersion. This Excubia app accepts: 1.`).

excubia-core maps the status to its exit code (`3` for every non-2xx) and prints `excubia-app rejected the project token (HTTP 401)` for `401` / `403`, `excubia-app did not accept the report (HTTP <status>)` otherwise.

### Capabilities

From app 1.0 the `201` and `200` answers of `/api/v1/runtime` and `/api/v1/exceptions` carry `capabilities` (#239, excubia-core design 1.1 §6.4). A newer core reads them to stop sending runtime types this app drops (and to tell the operator to upgrade the app), and to agree on how much personal data it may send. A core that finds no `capabilities` (an older app) treats it as `privacyLevel` `aggregate` and sends every type.

```json
{
    "status": "stored",
    "capabilities": {
        "privacyLevel": "aggregate",
        "types": ["request", "slowQuery", "job", "…", "pennant"],
        "skipped": 0
    }
}
```

| Key            | Type            | Meaning                                                                                                                                                                                           |
| -------------- | --------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `privacyLevel` | string          | The most personal data the app accepts. Always `aggregate` in this version: no personal fields (users only as counts, routes by name, no URL, IP, headers or payload). Later levels are additive. |
| `types`        | list of strings | Every runtime aggregate type this app stores, the same on both endpoints. An entry of a type not listed is skipped and counted (see below).                                                       |
| `skipped`      | integer         | The entries of this batch the app does not store: unknown runtime types and `health` samples it cannot rank. The same on a duplicate as on the first push. Always `0` on `/api/v1/exceptions`.    |

### Unknown fields and types

- Unknown keys anywhere in the envelope or payload are accepted and ignored, so a newer core with additive fields keeps pushing.
- Unknown fields and entries still count toward the body size: above `EXCUBIA_PUSH_MAX_KILOBYTES` the push answers `413`, never `5xx`.
- `/api/v1/runtime`: an aggregate whose `type` the app does not know (sent by a newer core) only needs a string `type`. It is skipped, counted on the project (`skipped_runtime_aggregates`, shown on Settings → System) and never stored, and the push still answers `201` (or `200`) for the known types. Its other fields may have any shape (nested lists of objects, long strings, numbers, nulls, booleans, empty lists) and are never validated, so they never reject the batch.
- `/api/v1/runtime`: a value the app does not know in a field core enumerates (`statusClass`, `outcome`, `level`, `origin`, `exitCodeClass`, the `ai` `operation`, such as `classification` from excubia-core #212) only needs to be a string. It is stored as a dimension and shown under its own name; a `scheduledTask` outcome the app does not know stays out of the schedule monitoring. A `health` sample whose `status` or `severity` the app does not know cannot be ranked, so it is skipped and counted like an unknown type. None of them rejects the batch.
- `/api/v1/exceptions`: a `context.kind` the app does not know only needs to be a string and is stored as `unknown`.
- New check ids in a report are stored and shown under their own id.

## `POST /api/v1/reports`

Envelope: `protocolVersion`, `batchId`, `sentAt` (UTC, `Y-m-d\TH:i:s\Z`), `report`. Payload: [`report-schema.json`](https://github.com/qiick-io/excubia-core/blob/develop/docs/report-schema.json) version 1. The app requires `report.schemaVersion`, `report.checks` (each with `checkId`, `name`, `status` and `findings`) and `report.upgradePlan`; `generatedAt`, `release`, `deployedAt`, `schedule` and `environment` are optional. `environment` (excubia-core 1.0.0-beta.4, `php artisan excubia:check` / `excubia:push` only) is the pushing app's `app.env`: a value that does not match `^[A-Za-z0-9_-]{1,64}$` is dropped, never rejected, and a report without it keeps the project's last known environment.

```http
POST /api/v1/reports HTTP/1.1
Authorization: Bearer <project token>
Content-Type: application/json
Accept: application/json

{"protocolVersion": 1, "batchId": "6f1c2b8e-4d3a-4f5b-9c7d-1e2f3a4b5c6d", "sentAt": "2026-11-07T08:00:00Z",
 "report": {"schemaVersion": 1, "checks": [], "upgradePlan": []}}
```

```http
HTTP/1.1 201 Created
Content-Type: application/json

{"status": "stored", "reportId": "01932e93-22e0-7ee1-9c2a-a200d2d68c69"}
```

## `POST /api/v1/runtime`

Envelope (`$defs.runtimeEnvelope`): `protocolVersion`, `type: "runtime"`, `batchId`, `sentAt`, `runtime` with `bucketSeconds` (`60`), `aggregates` (a list, may be empty), an optional `release` and an optional `environment` (excubia-core 1.0.0-beta.4, the same pattern and rules as the report's). Payload: [`runtime-schema.json`](https://github.com/qiick-io/excubia-core/blob/develop/docs/runtime-schema.json). Each aggregate of a known type must carry `bucket`, `sampleRate`, `count`, `errorCount`, the dimensions and metrics of its type, and, for timed types, `totalMs`, `maxMs` and an optional 12-bucket `histogram` (a `scout` `search` entry has no duration, so for `scout` they are optional; an entry without them is stored untimed). Each bucket is a real UTC calendar time aligned to the minute. The app preserves distinct buckets up to 24 hours ahead to accommodate collector clock skew. Invalid dates and timestamps beyond that window return HTTP 422. Aggregates are additive: the app sums entries with the same type, bucket, sample rate and dimensions, also across batches.

```json
{
    "protocolVersion": 1,
    "type": "runtime",
    "batchId": "6f1c2b8e-4d3a-4f5b-9c7d-1e2f3a4b5c6d",
    "sentAt": "2026-11-07T08:00:00Z",
    "runtime": { "bucketSeconds": 60, "aggregates": [] }
}
```

Answers `201 {"status": "stored", "capabilities": {…}}` or `200 {"status": "duplicate", "capabilities": {…}}` ([capabilities](#capabilities)).

## `POST /api/v1/exceptions`

Envelope (`$defs.exceptionsEnvelope`): `protocolVersion`, `type: "exceptions"`, `batchId`, `sentAt`, `exceptions` with `groups` (a list, may be empty) and an optional `release`. Payload: [`exception-schema.json`](https://github.com/qiick-io/excubia-core/blob/develop/docs/exception-schema.json). Each group carries `class`, `fingerprint` (64 hex characters), the masked `message`, `frames` (paths relative to the project), `previous`, `context` (`kind`, `name`), `environment`, `count`, `firstSeen` and `lastSeen`. Both timestamps use real UTC calendar times with whole seconds (`Y-m-d\TH:i:s\Z`). Timestamps up to 24 hours ahead are clamped to the server time. Invalid dates and larger clock differences return HTTP 422. Groups are additive: the app adds `count` and widens `firstSeen` / `lastSeen` for the same fingerprint.

```json
{
    "protocolVersion": 1,
    "type": "exceptions",
    "batchId": "6f1c2b8e-4d3a-4f5b-9c7d-1e2f3a4b5c6d",
    "sentAt": "2026-11-07T08:00:00Z",
    "exceptions": { "groups": [] }
}
```

Answers `201 {"status": "stored", "capabilities": {…}}` or `200 {"status": "duplicate", "capabilities": {…}}` ([capabilities](#capabilities)).

## Deprecated unversioned paths

Before 1.0 the push endpoints had no version in their path. `POST /api/reports`, `POST /api/runtime`, `POST /api/exceptions` and `GET /api/openapi.json` stay as deprecated aliases of the `/api/v1` routes for the whole 1.x line and are removed in Excubia 2.0. An alias runs the same handler with the same token, body limit, validation and rate limit (one bucket per project across both paths), and answers the same status and body. Every answer that reaches the route, errors included, also carries:

```http
Deprecation: @1798329600
Link: <https://github.com/qiick-io/excubia-app/blob/develop/docs/API.md#deprecated-unversioned-paths>; rel="deprecation"
Link: </api/v1/reports>; rel="successor-version"
```

`Deprecation` (RFC 9745) is the date of the decision, 2026-12-27. The `successor-version` link (RFC 5829) names the `/api/v1` path of the same endpoint. A `405` (wrong method) is answered before the route is matched, so it carries neither header. There is no `Sunset` header yet: the aliases go only with a major release, and a `Sunset` date (RFC 8594) is announced at least six months before it. Point a client at `/api/v1`: an excubia-core release that does so is listed in [compatibility.md](./compatibility.md).

## Versioning policy

- **1.x is additive only.** Within 1.x the app may add an endpoint, accept a new optional field, accept a new runtime type or check id, or add a key to a success body. It never removes or renames an endpoint, a field it accepts or a key it answers, never makes an optional field required, never narrows a value it accepts, and never changes a status code or the shape of an error body (`error` and `message`, with field-level `errors` when validation fails).
- **Protocol version 1 for the whole 1.x line.** A breaking change to the envelope or a payload would be `protocolVersion` 2, shipped only in a new major of both the app and the core.
- **Frozen by tests.** `tests/Feature/Api/IngestApiContractTest.php` sends every case above to every endpoint and compares the status and body with `tests/Fixtures/ingest-api-contract.json`; `tests/Feature/Api/ForwardCompatibilityTest.php` pushes 1 MB batches of runtime types and fields the app does not know yet (nested span lists, 10 KB strings) to every endpoint; `scripts/e2e/core-contract.sh` pushes with a real excubia-core. A change to the snapshot must come with a CHANGELOG entry and an update of this page.
