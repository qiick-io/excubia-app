### Fixed

- **System report on several queue workers.** A report that takes longer than 90 seconds is no longer started a second time while the first still runs: the queue now waits 360 seconds, above the job's limit of 300.
- **SSO logout cleanup.** The hourly cleanup of expired logout records is scheduled once instead of twice.

### Upgrade notes

- If you set `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER`, `BEANSTALKD_QUEUE_RETRY_AFTER` or an SQS visibility timeout, raise it above 300 seconds.
