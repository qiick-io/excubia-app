# Deploy, upgrade and rollback

Commands in order, and what success looks like after each one (fleet convention F30).

## Deploy or upgrade

Read [UPGRADING.md](../../UPGRADING.md) before deploying. For the December 26 outbound upgrade, stop the queue and scheduler before switching versions and back up the database with its application key. A rollback to the old version after webhook conversion needs that backup.

1. Back up first (`backup.md`): the database and `.env`.
    - The daily activity log purge (03:00 UTC) permanently removes the IP address, user agent and sign-in identifier from kept entries older than both the maximum age and 730 days. To keep them, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before the deployment. Older versions ignore it, so you can set it early.
2. Put the new release in place (`git checkout vX.Y.Z` or the new image) and install its dependencies (`composer install --no-dev --optimize-autoloader`). Build the frontend when the release changed it (`npm ci && npm run build`).

   When the release bumps `qiick/laravel-oidc` to 1.0.0-rc.13 or later, flush caches and queues that may still hold a serialized `ProviderConfigurationData` from an earlier package version and drain workers **before** you restart traffic. See [UPGRADING.md](../../UPGRADING.md).

3. Run `php artisan excubia:upgrade --force` to migrate, sync permissions and the system project, run the other package checks, and run `excubia:upgrade-outbound` (`outbound:reencrypt` and `outbound:check`). The upgrade clears any on-disk config cache before these steps and restarts the queue after success. A zero exit status and the line "Automated subset done" confirm completion.
4. Rebuild the configuration cache in the **deploy pipeline** (not in upgrade), only when the cache build will select the same dotenv files as production boots:
    - Set `APP_ENV` in the **real process environment** (platform / host env vars — the way Laravel Cloud injects them), not only as a key inside `.env`. A value that exists only in `.env` can make `php artisan config:cache` load `.env.production` (or another `.env.{name}`) and bake the wrong database target into the cache.
    - Use the same exported `APP_ENV` (or explicit `--env=`) for build, `config:cache` / `optimize`, and runtime.
    - After caching, verify the effective target (`php artisan about`, or `php artisan env` / a config value you know differs per environment) before treating the deploy as successful.
    - If you cannot keep those inputs identical, **leave the deployment uncached** (`config:clear` / no `config:cache`) rather than shipping a wrong cache.
      Laravel Cloud does not persist deploy-time cache writes into the running app, so the build must still produce the cache that will ship when you do cache. If Artisan fails to boot on a stale cache before upgrade runs, **prefer deleting** `bootstrap/cache/config.php` (or `php scripts/clear-config-cache.php`) and retry. `APP_CONFIG_CACHE` pointing at a non-existent path is only a temporary bypass: clear or rebuild the real cache path before normal service.
5. Check `GET /health/ready` (`200`) and the dashboard, then sign in.

On Docker Compose the `app` entrypoint migrates, seeds permissions, runs `php artisan optimize` and then runs the package checks, ending with `excubia:upgrade-outbound`. Its `optimize` command is the pipeline cache step above.

`TRUSTED_PROXIES` holds the reverse proxy addresses as the app sees them, never a catch-all: with `*`, `**`, `0.0.0.0/0` or `::/0` the app refuses to boot and the deploy fails. On Laravel Cloud leave it empty; for Docker see [HTTPS](../self-hosting.md#https).

### Laravel Cloud MySQL

A 1 GB Flex cluster supports 102 backend connections. Budget for web replicas, queue workers, the scheduler, and deploy commands together. Check the cluster's connection, CPU, and memory graphs before increasing concurrency. The proxy can multiplex eligible reads, while writes and transactions consume backend connections. [Laravel Cloud MySQL sizing and metrics](https://laravel.com/cloud/docs/resources/databases/laravel-mysql#connection-limits)

After an idle period, check `/health/ready`, submit a report, and verify that the queue heartbeat advances and the scheduler runs. The first request can take longer while the proxy wakes the database. Laravel reconnects an expired idle connection on the next query or at the start of a transaction. If a connection drops during ingestion, retry the same batch ID so the database's unique key handles an ambiguous commit. [Laravel Cloud MySQL scale to zero](https://laravel.com/cloud/docs/resources/databases/laravel-mysql#scale-to-zero)

A `queue:work` daemon whose cache or queue is on MySQL keeps polling through a short disconnect. If maintenance status is unreadable it waits before reserving work, keeps the last readable restart signal, and backs off. After eight failed iterations it exits with an error so the supervisor can replace the process. Schema errors still surface. Delivery is at-least-once: a job reserved when MySQL drops is not acknowledged until it finishes, so `retry_after` can make another worker run it again. The workers do not poll `queue:pause`, so `queue:pause` and `queue:resume` refuse with an error; stop the workers to halt processing. A SIGTERM that arrives while `getNextJob` is reading the queue can still reserve one job; that matches stock Laravel, which checks `shouldQuit` after the job. A job class `$timeout` wins over the worker `--timeout` (60 seconds by default): the system report may run for 300 seconds. `retry_after` defaults to 360. If you set `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER` or `BEANSTALKD_QUEUE_RETRY_AFTER`, keep it above 300, the longest job timeout, and above the worker timeout. On Laravel Cloud, configure a Custom worker with `php artisan queue:work database --sleep=3 --tries=3 --timeout=60`. For a disposable beta database reset, stop the queue workers and the scheduler first, then start them again after upgrade and `/health/ready`.

### Laravel Cloud at low cost

The database is billed while it is awake. To let it sleep, in this order:

1. Deploy a release with `EXCUBIA_BACKGROUND_INTERVAL_MINUTES` (default 15), with `EXCUBIA_QUEUE_RUNNER=scheduler` set in the environment.
2. Remove the `queue:work` background process, then redeploy. While both run, nothing is lost: each job is reserved by one of them.
3. Keep **Scheduler** on. Run `php artisan schedule:list`: no task may be more frequent than every 15 minutes.
4. Point the startup and readiness [health checks](https://laravel.com/cloud/docs/health-checks) at `/up`, never at `/health/ready`: that one queries the database.
5. Set the MySQL cluster's idle timeout to 1 minute. Any query wakes it, so an application that shares the cluster must be quiet too.
6. Optionally turn on [Scale to zero](https://laravel.com/cloud/docs/compute#scale-to-zero) for the App cluster, with a sleep timeout well below 15 minutes and longer than the longest job. Cloud wakes the app for the scheduled tasks it read from `schedule:list` at deploy, so redeploy after changing an interval. Local files do not survive a new instance: Excubia's own runtime data recorded since the last interval can be lost, the data projects push is not.
7. Upgrade excubia-core in the monitored projects: before 1.0.0-rc.4 they push every minute while their own scheduler runs, and each push wakes this database.
8. After the deploy, open the system project and choose **Refresh now**: its stored schedule still lists the old frequencies, and would alert `schedule.scheduler_down` until the daily report replaces it.

To go back, start the `queue:work` process, then set `EXCUBIA_QUEUE_RUNNER=worker`.

## Rollback

- **Code only** (the new release broke something, its migrations were expand-only, F21): put the previous release back, `composer install --no-dev`, `php artisan optimize:clear`, `php artisan queue:restart`. The schema stays; the previous release works with it. Visitor details that an activity log purge has already removed stay gone: they need the backup taken before that purge.
- **Code and data** (a migration damaged data, or the release contracted a column): put the app in maintenance mode (`php artisan down`), restore the backup taken in step 1 (`backup.md`), put the previous release back, `php artisan up`.

Write down what happened in `incident.md`.
