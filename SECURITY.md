# Security Policy

## Supported versions

| Version                        | Supported                                                            |
| ------------------------------ | -------------------------------------------------------------------- |
| Latest `0.1.0` pre-release     | Yes: until 1.0.0, the latest pre-release only                        |
| Older `0.1.0` pre-releases     | No: upgrade to the latest pre-release                                |
| 1.x (latest minor, from 1.0.0) | Yes: security fixes ship as a patch release of the latest 1.x minor  |
| 1.x (older minors)             | No: upgrade to the latest 1.x minor (no breaking changes within 1.x) |

Run the latest pre-release until 1.0.0 ships: the Docker image tag and `composer.json` carry the version, and Settings → System shows it.

The threat model, data flows, retention and who can see what are in [`docs/SECURITY-MODEL.md`](docs/SECURITY-MODEL.md).

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting ("Report a vulnerability" on the Security tab of `qiick-io/excubia-app`). We aim to acknowledge reports within 72 hours.

While Excubia has no public release and all instances are operated by the maintainer, fixes use a normal pull request to `develop` and are deployed promptly after merge. Keep reproduction details in the private report. Once Excubia has a public release or external operators, prepare vulnerability fixes in the temporary private fork attached to the GitHub security advisory and request a CVE through that advisory.

Excubia App has no telemetry. Unsolicited telemetry is treated as critical. The [security model](docs/SECURITY-MODEL.md) describes outbound requests, including dependency checks and the [password breach lookup](docs/privacy.md#local-passwords).

The optional AI assistant is off by default (an administrator turns it on in Settings → AI → Models). When you turn it on, its read-only tools send data to the AI provider in `config/ai.php` (Ollama on the same network by default):

- project names and slugs;
- report summaries;
- finding details: package names, versions, messages, fix hints, advisory IDs;
- upgrade steps;
- exception groups (class, masked message, where, counts), runtime tables and scheduled tasks;
- for users who may manage alerts: active alert mutes (event and times) and maintenance windows (times and the name a user gave them);
- the questions users type.

Push tokens, user data and file paths are never sent. A cloud provider is an explicit choice of the operator.

## Dependency remediation

The maintainer triages advisories from Dependabot, dependency audits and upstream notices within five business days. Remediation targets start when an advisory is found to affect a supported version. Start with the upstream severity and raise the priority when the affected code is reachable in a supported deployment, exposes sensitive data or is being exploited.

| Risk                           | Remediation target                                              |
| ------------------------------ | --------------------------------------------------------------- |
| Critical or actively exploited | Mitigate within 72 hours and remediate within 14 calendar days. |
| High                           | Remediate within 30 calendar days.                              |
| Moderate                       | Remediate within 60 calendar days.                              |
| Low                            | Remediate within 120 calendar days or in the next release.      |

Remediate by upgrading, replacing or removing the affected component. If a fix cannot ship within the target, record the mitigation, owner, reason and next review date in the advisory or its tracking issue.

Review the weekly Dependabot updates for Composer, npm, Docker and GitHub Actions. Apply compatible patch and minor updates within 120 calendar days and review available major upgrades and upstream support deadlines at least quarterly.

At release verification, run `composer audit --locked` and `npm audit --omit=dev` against the release candidate and review the open Dependabot alerts. Confirm that each applicable advisory has a fix or a tracked mitigation with an owner and review date.
