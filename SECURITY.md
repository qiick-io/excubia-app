# Security Policy

## Supported versions

| Version                       | Security fixes                                       | Supported until                             |
| ----------------------------- | ---------------------------------------------------- | ------------------------------------------- |
| 1.x, latest minor             | Yes, as a patch release                              | 6 months after the next major version ships |
| 1.x, older minors             | No: upgrade to the latest 1.x minor                  | Ended when the next minor ships             |
| Latest pre-release            | Fixed in the next pre-release (not a supported line) | None                                        |
| Older pre-releases, `develop` | No: upgrade to the latest pre-release                | Ended                                       |

One major line supports several Laravel versions for as long as that is easy. Excubia 1.x runs on Laravel 13 today, and Laravel 14 is added in a minor release when it ships. When keeping the oldest Laravel version becomes a burden, a new major version requires a newer one. There are never two full lines.

The current major version gets every fix. When the next one ships, the previous major version gets security fixes only, for 6 months and never past the end of [security support](https://laravel.com/docs/releases#support-policy) of the newest Laravel version it supports. The table then gives that end as a calendar date, which is never moved to an earlier day.

There are no breaking changes within 1.x.

Run the latest pre-release until 1.0.0 ships: the Docker image tag and `composer.json` carry the version, and Settings → System shows it.

The threat model, data flows, retention and who can see what are in [`docs/SECURITY-MODEL.md`](docs/SECURITY-MODEL.md).

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting ("Report a vulnerability" on the Security tab of `qiick-io/excubia-app`). We aim to acknowledge reports within 72 hours.

While Excubia has no public release and all instances are operated by the maintainer, fixes use a normal pull request to `develop` and are deployed promptly after merge. Keep reproduction details in the private report. Once Excubia has a public release or external operators, prepare vulnerability fixes in the temporary private fork attached to the GitHub security advisory and request a CVE through that advisory.

## Security updates

From 1.0.0, a security fix ships free of charge as a separate release: a patch of the supported version, without new features, with a `Security` entry in the [changelog](CHANGELOG.md). Each fix is published in a GitHub security advisory with a CVE ID, requested before the advisory is published. To hear of a fix on the day it ships, watch the releases and security advisories of this repository.

Each of these releases attaches a CycloneDX SBOM and a source archive with build provenance. Check them with `gh attestation verify`.

## Data that leaves the instance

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
