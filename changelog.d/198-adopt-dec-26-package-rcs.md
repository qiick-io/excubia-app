### Security

- Upgrade outbound webhooks to row-bound encryption for signing secrets, headers and delivery bodies. [GHSA-rhg7-5ff2-679h](https://github.com/qiick-io/laravel-outbound/security/advisories/GHSA-rhg7-5ff2-679h)
- Expand audit secret redaction and fix erasure of audit and settings data.

### Upgrade notes

- API key quota windows start again at cutover. The upgrade stops when it finds webhook values in the old encryption, which only development versions from before 26 December can hold. Review the [26 December upgrade steps](UPGRADING.md#qiick-package-release-candidates-of-2026-12-26) for the conversion and for affected erasures.
