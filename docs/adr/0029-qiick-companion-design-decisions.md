# 0029 qiick Companion Design Decisions (Excubia Adopts First)

## Status
Accepted

## Context
The `qiick/laravel-companion` design describes how the native qiick Companion app finds, signs in to, pairs with, receives pushes from and approves actions on many qiick product instances. Section 9 asked twelve questions, each with a recommended answer. On 2026-11-27 Luca approved all twelve recommendations.

## Decision
- **Q1**: `qiick/laravel-mcp-oauth` gains multi-resource grants, per-install grants and a pre-registered Companion client. This amends its "OAuth for REST is a non-goal" line additively: the `/mcp` audience stays as it is. Work starts with the vendor-seam spike.
- **Q2**: The app's client id is a CIMD URL pre-registered in the package. Redirects are claimed HTTPS only, with no custom scheme. Every white-label app gets its own client id.
- **Q3**: Push uses Web Push encryption and VAPID from each instance to a qiick-run EU relay. The relay is opt-in on self-hosted instances and on by default on qiick Cloud. Notification text is generic in v1.
- **Q4**: The relay is a new open-source repo, `qiick-io/companion-relay`, outside the Laravel products.
- **Q5**: The package holds one approval state machine for both phone and web. Products register action types and their handlers. Placet comes later, on top of it.
- **Q6**: Web approvals use `device` assurance by default: the web inbox can reject those approvals but cannot approve them. A product can opt in to `web` assurance per action type.
- **Q7**: In v1, key protection is self-reported. Key attestation is a later admin option.
- **Q8**: v1 has no passcode fallback. Users without biometrics approve `web` action types on the web.
- **Q9**: A QR code carries only the instance URL, never a pairing secret.
- **Q10**: Companion grants expire after 180 days (configurable). This comes on top of the 30-day refresh idle limit.
- **Q11**: **Excubia (`qiick-io/excubia-app`) adopts first.** Signaculum is not a Companion target in v1.
- **Q12**: Android is native Kotlin, which replaces "PWA for Android". The PWA stays a later path.

## First Excubia Action Types
The first phone approvals in Excubia are **muting a critical alert** and **opening a maintenance window**.

## Consequences
- Excubia is the first product to adopt Companion integration
- Companion relay is a new public repo (`qiick-io/companion-relay`)
- Android app is native Kotlin, not PWA
- MCP OAuth package extended for multi-resource grants and pre-registered clients

## Links
- Applies to: qiick/laravel-companion design
- Amends: qiick/laravel-mcp-oauth design
- Follows: 0016 MCP OAuth Stays Laravel-native
- Related: 2026-10-22 Beyond qiick software ideas, Latin lexicon, roadmap and fleet ops
- Part of: Knowledge Base