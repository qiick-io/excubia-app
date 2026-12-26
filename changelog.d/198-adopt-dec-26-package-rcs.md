### Security

- Upgrade outbound webhooks to row-bound encryption for signing secrets, headers and delivery bodies. [GHSA-rhg7-5ff2-679h](https://github.com/qiick-io/laravel-outbound/security/advisories/GHSA-rhg7-5ff2-679h)
- Expand audit secret redaction and fix erasure of audit and settings data.

### Upgrade notes

- Back up the database and application key, then stop the queue workers and scheduler before deploying. The CLI upgrade and Docker app record the one-time webhook conversion after it passes validation. API key quota windows start again at cutover. Review the [26 December upgrade steps](UPGRADING.md#qiick-package-release-candidates-of-2026-12-26) for Cloud maintenance, webhook rollback and affected erasures.
