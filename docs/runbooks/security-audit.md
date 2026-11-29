# Protected remote security audit logs

Enable `EXCUBIA_SECURITY_AUDIT_EXPORT=true` on the web and queue processes and refresh the application's cached configuration. Excubia writes committed events from the `auth`, `security`, `access` and `api-keys` audit logs as JSON lines on stderr. The message marker is `excubia.security_audit`. The context contains the event, log name, UTC occurrence time, audit `public_id` and `request_id` when available. Use the IDs to correlate with records in the access-controlled application audit log.

## Configure the collector

Run the log shipper with a runtime identity separate from Excubia. Give its destination a separate storage and administrator boundary. Give the shipper an ingestion credential scoped to append only. Keep query, deletion, retention and alert configuration under separate credentials. Place the ingestion credential and trusted CA in the shipper's secret store.

Send to the collector over HTTPS with certificate and hostname verification enabled. Use a disk buffer with retry and monitor its age and capacity. Configure log retention and investigation access on the remote system. Alert on bursts of `failed` events, security control failures, and interrupted delivery, and route those alerts to the incident responder.

For Docker, this Vector 0.62 example filters the application stream before shipping it. Replace the example URL with the collector's HTTPS JSON ingestion endpoint and mount the write-only token at `/run/secrets/security_collector_token` with read access restricted to Vector. Adjust `include_containers` to match the deployed application. Store Vector's `data_dir` on a restricted persistent volume. [Vector Docker source](https://vector.dev/docs/reference/configuration/sources/docker_logs/), [Vector HTTP sink](https://vector.dev/docs/reference/configuration/sinks/http/), [Vector secrets](https://vector.dev/docs/reference/configuration/secrets/).

```toml
data_dir = "/var/lib/vector"

[secret.collector]
type = "directory"
path = "/run/secrets"
remove_trailing_whitespace = true

[sources.excubia]
type = "docker_logs"
include_containers = ["excubia-app"]

[transforms.security_audit]
type = "remap"
inputs = ["excubia"]
drop_on_abort = true
drop_on_error = true
source = '''
decoded = parse_json!(string!(.message))
if decoded.message != "excubia.security_audit" { abort }
. = decoded.context
'''

[sinks.security_collector]
type = "http"
inputs = ["security_audit"]
uri = "https://collector.example.com/v1/security-audit"
method = "post"
encoding.codec = "json"
auth.strategy = "bearer"
auth.token = "SECRET[collector.security_collector_token]"
tls.verify_certificate = true
tls.verify_hostname = true
buffer.type = "disk"
buffer.max_size = 268435488
```

On a managed platform, use its log drain or an independent shipper with the same JSON marker filter, destination isolation, authenticated TLS and monitored buffering.

## Verify the deployment

1. In a staging deployment, sign in as a test user and intentionally fail one sign-in. Find the corresponding `login` and `failed` events in the remote collector. Compare the `public_id` and `request_id` values with the local audit trail and verify that the exported fields match the envelope above.
2. Test the ingestion credential's effective access against the staging collector. An append should succeed and read and delete attempts must be refused. Check that a collector certificate from an untrusted CA or with the wrong hostname prevents delivery.
3. Pause receipt at the staging collector and generate another event. Verify a buffer or delivery alert, restore the collector, and confirm that the event arrives. Exercise the failed-sign-in alert and confirm it reaches the incident responder.
4. Record the date, operator, collector identity, event IDs and checks in the deployment's evidence. Repeat after changes to log routing, TLS, credentials or retention.

The application regression test checks committed-event selection and the emitted JSON envelope. Each operator verifies the external collector, ACLs and alerting for the deployed installation.
