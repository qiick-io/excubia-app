### Fixed

- **Rate-limited endpoints under load.** With the default `database` cache store, parallel requests could answer `500` when a rate limit window expired, because MySQL reports a deadlock and SQLite a locked database. The store now sends the refused write again. Limits still apply, and a store that keeps failing still refuses the request.
- **Erasing a person with many idempotency records.** When these records are kept in the database, they are now deleted in small batches instead of one long transaction, so a large erasure no longer locks them all until it ends. A retry after a failure continues with the rest.
