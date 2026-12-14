# 0030 Fleet Standards F36–F46 and Naming Rules

## Status
Accepted

## Context
The standards-adoption audit of 2026-11-29 compared the fleet with external standards (SLSA, GDPR, CRA, OpenAPI, AI Act, EAA, ISO 29147, OWASP, CWE, OpenSSF, REUSE, Conventional Comments, Diátaxis) across the 13 repos. Luca approved its ten priorities, asked for a periodic cross-review, and set naming rules.

## Decision
- Adopt the audit's ten priorities as numbered fleet conventions, continuing the F-numbering, in the app-ui standards pack, with templates and a check where the shape can be checked. The legal ones (GDPR, CRA, AI Act and accessibility statements) are **required before a product 1.0**.
- **Periodic cross-review**: every qiick repo gets a read-only review by two different model families on a daily rotation (the Reviewer bot), covering code quality, naming, comments, the app-ui standards and security smells. Findings go to the coordinator, who opens the issues. The security packages also get a weekly review by a frontier model.
- **Naming**: every class kind keeps its suffix (`Service`, `Action`, `Event`, `Enum`, `Trait`, `Middleware`, `Command`, `Contract` for interfaces; models excepted); the spelling is `organisation`; comments never cite private design docs; names are descriptive, with no cryptic abbreviations.

## The Conventions

| Id | Convention | Gate |
|----|------------|------|
| F36 | SLSA build provenance and SBOM attestation in the shared `release-sbom.yml` (`actions/attest`), verified before upload; callers grant `id-token` and `attestations: write` | always |
| F37 | GDPR records of processing, privacy by default, and an Art. 15/20 `<Package>Exporter` per package that mirrors its eraser | before 1.0 |
| F38 | CRA: support-until dates in `SECURITY.md`, a security-update policy, SBOM in every repo | before 1.0 |
| F39 | OpenAPI 3.1, conformance C26 in both directions | always |
| F40 | EAA / EN 301 549 accessibility statement and AI Act Art. 50 transparency statement | before 1.0 |
| F41 | A CVE ID for every published advisory, and the security-release procedure | always |
| F42 | OWASP API Security Top 10 2023 and 2025 CWE Top 25 traceability page | always |
| F43 | `GOVERNANCE.md`, Contributor Covenant 2.1, `CONTRIBUTING.md`, OpenSSF Best Practices badge | always |
| F44 | REUSE / SPDX (`REUSE.toml`, `reuse lint`) | always |
| F45 | Conventional Comments, the Diátaxis docs index, the `security` commit type in commitlint | always |
| F46 | Periodic cross-review | always |

## Consequences
- Rules in qiick-io/app-ui#316 (F36–F46), #318 (naming in `standards/rules/code.md`) and #314 (the `security` commit type, app-ui#312)
- Each of the 13 repos gets an adoption issue listing what it must do, linked from a tracking issue on app-ui
- externa-core has six published advisories without a CVE ID; `check-repo-settings.mjs` now reports them
- Whether each repo is a commercial product or free and open-source software under an open-source steward for the CRA (Art. 24) is Luca's decision, recorded in each repo's `GOVERNANCE.md`

## Links
- Refines: 0027 Fleet Conventions