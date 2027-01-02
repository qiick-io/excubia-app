# Self-hosting Excubia App

Excubia App is in **beta**. The ingest API and the excubia-core contracts are frozen for 1.0, and until 1.0.0 only fixes and additive changes land. Expect rough edges, read the [changelog](../CHANGELOG.md) before each upgrade and keep backups.

- [Requirements](#requirements)
- [Install with Docker](#install-with-docker)
- [Install on a server (Composer, Forge, Ploi or by hand)](#install-on-a-server-composer-forge-ploi-or-by-hand)
- [First run](#first-run)
- [Set up with your AI](./setup-with-your-ai.md)
- [Scheduler and queue](#scheduler-and-queue)
- [Sizing](#sizing)
- [Health probes](#health-probes)
- [Backups](#backups)
- [Upgrades](#upgrades)
- [Excubia watches itself](#excubia-watches-itself)
- [System page](#system-page)
- [AI assistant (optional)](#ai-assistant-optional)

Which excubia-core version each feature needs: [compatibility.md](./compatibility.md).

## Requirements

- **HTTPS.** `excubia push` refuses plain HTTP except to localhost, so the app needs a public HTTPS URL that the monitored projects can reach.
- **A database.** SQLite is the default and enough for most installs. MySQL 8 and PostgreSQL work too and run the full test suite in CI; MariaDB works through the MySQL driver.
- **A scheduler and a queue worker.** Docker runs both for you; on a server, a cron entry and a daemon. The scheduler can also [work the queue](#background-work-on-a-database-that-sleeps) without a daemon.

## Install with Docker

The repository ships a production `Dockerfile` (FrankenPHP with PHP 8.4, no Octane) and a `docker-compose.yml` that runs three containers from the same image: `app` (web server on port 8080), `queue` (`queue:work`) and `scheduler` (`schedule:work`). All state lives in one volume mounted at `/app/storage`: the SQLite database, uploaded logos and the generated application key.

```bash
git clone https://github.com/qiick-io/excubia-app.git
cd excubia-app
docker compose up -d --build
```

Print the one-time setup link with `docker compose exec app php artisan excubia:setup-link`, open it and follow the [first run](#first-run). The `app` container is healthy once `/health/ready` answers (see [Health probes](#health-probes)); `queue` and `scheduler` start after it.

On start, the `app` container:

1. creates the SQLite database in the volume if it is missing;
2. generates an `APP_KEY` into `storage/app.key` when you did not set one (back it up with the database: it encrypts the OIDC client secret and the two-factor secrets);
3. runs `migrate --force`, then the idempotent `PermissionSeeder` and `SystemProjectSeeder`;
4. caches config, routes, views and events (`php artisan optimize`);
5. runs the same package deploy checks as `excubia:upgrade`, ending with `excubia:upgrade-outbound` (`outbound:reencrypt` and `outbound:check`). A failed check stops the container before it serves traffic.

Only the `app` container migrates (`EXCUBIA_RUN_MIGRATIONS=false` on the others), so migrations never run twice at once.

### Configuration

`docker compose` reads a `.env` file next to `docker-compose.yml`. The values it passes to the containers:

| Variable                                                                                       | Default                 | Purpose                                                                                    |
| ---------------------------------------------------------------------------------------------- | ----------------------- | ------------------------------------------------------------------------------------------ |
| `APP_URL`                                                                                      | `http://localhost:8080` | Public URL of the app (links in mails and digests).                                        |
| `APP_KEY`                                                                                      | generated in the volume | Set it to manage the key yourself (`base64:…`, 32 bytes).                                  |
| `TRUSTED_PROXIES`                                                                              | empty                   | Reverse proxies trusted for `X-Forwarded-*`: comma-separated proxy IPs or dedicated CIDRs. |
| `EXCUBIA_PORT`                                                                                 | `8080`                  | Host port of the web server.                                                               |
| `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | `log`                   | Mail for password resets, email verification, alerts and digests.                          |
| `AUDIT_KEEP_VISITOR_DETAILS`                                                                   | `false`                 | `true` keeps IP address, user agent and sign-in identifier of old activity log entries.    |

Any other setting of `.env.example` (another database, the AI provider, retention days…) can be added under `environment:` in `docker-compose.yml`. To use MySQL or PostgreSQL, set `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`.

**Uploaded files.** Project logos and the branding files (Settings → Appearance: logo, dark logo, favicon) are stored on `storage/app/public/project-logos/` and `storage/app/private/branding/` by default. Where the filesystem is rebuilt on every deploy (Laravel Cloud, some container platforms), set `EXCUBIA_FILES_DISK` to a bucket disk, for example `s3` with the `AWS_*` keys (`AWS_ENDPOINT` for R2 or MinIO). The S3 driver ships with Excubia. Both kinds of files then go to that disk under the same relative paths (`project-logos/…`, `branding/…`). The app streams them through its own routes, so the bucket can stay private. To move an existing install, copy those two directories to the bucket before you set the variable. On Laravel Cloud, follow [these steps](#keep-uploads-in-a-bucket).

### Upload malware scanning

`EXCUBIA_UPLOAD_SCANNER` defaults to `off`. Branding uploads still validate the file extension, detected MIME type and size. Enable the ASVS malware-scanning control for your installation by running `clamd` with current signatures and setting the following before you redeploy or rebuild the configuration cache.

```dotenv
EXCUBIA_UPLOAD_SCANNER=clamav
EXCUBIA_CLAMAV_ENDPOINT=unix:///run/clamav/clamd.ctl
```

Give the PHP process access to the Unix socket. For a daemon on the same trusted private network, set `EXCUBIA_CLAMAV_ENDPOINT=tcp://clamav:3310` instead. Restrict TCP access to the app. ClamAV's TCP protocol has no authentication or encryption. Configure `StreamMaxLength`, `MaxFileSize` and `MaxScanSize` to support uploads up to 1 MiB and keep the daemon's signatures current. [ClamAV daemon documentation](https://docs.clamav.net/manual/Usage/Scanning.html#clamd).

The app sends image bytes to `clamd` after MIME and size validation. Uploads require a clean reply before any project or branding changes are saved. A detection blocks the upload and logs `upload.malware_detected`. A timeout, connection failure or invalid reply also blocks the upload and logs `Upload malware scanner unavailable.` A `StreamMaxLength` below 1 MiB can produce the same unavailable error for otherwise valid uploads. Both warnings omit file names and contents. Verify the deployment with a clean image upload, then make the scanner unavailable in staging and check that the upload fails and the warning appears. Restart the scanner to restore uploads.

### Protected security audit logs

Configure an independent log shipper and remote collector using the [security audit runbook](runbooks/security-audit.md). It describes the opt-in JSON stream, verified TLS, append-only transport credentials and deployment checks.

### HTTPS

See [HTTP framing at the proxy boundary](http-framing.md) for verification of each protocol hop when choosing or upgrading the edge proxy.

Put a TLS reverse proxy (Caddy, Traefik, nginx) in front of port 8080 and set `APP_URL` to the public `https://` URL. For self-hosted deployments, set `TRUSTED_PROXIES` to the proxy addresses seen by Excubia or CIDRs dedicated to trusted proxies. Use commas to list multiple entries. Configure the edge proxy to discard client-supplied forwarding headers before setting its own. Without a trusted proxy, the app ignores the forwarded headers, so it sees the proxy's IP for every visitor and cannot use the visitor's IP for login rate limiting.

List the proxy as Excubia sees it:

- **Proxy on the same host as a non-Docker install:** `127.0.0.1`.
- **Proxy in another container on the same Docker network** (for example the [restricted-egress overlay](#restrict-application-egress)): the proxy container's address on that network, or a CIDR dedicated to that network.
- **Proxy on the Docker host in front of the published port:** the bridge gateway of the Compose network (`docker network inspect <project>_default --format '{{(index .IPAM.Config 0).Gateway}}'`, often `172.18.0.1`).
- **Laravel Cloud:** leave `TRUSTED_PROXIES` empty. Laravel trusts Cloud's load balancer itself.
- **No proxy** (the app serves clients directly): leave it empty.

Excubia refuses to boot when `TRUSTED_PROXIES` holds a catch-all entry (`*`, `**`, `0.0.0.0/0` or `::/0`): every request and Artisan command fails with an error naming the entry. With a catch-all, any client that reaches the app port could forge its IP address, scheme and host.

Excubia does not force `https` on the links it generates, also in production: the Docker quick start runs in production mode at `http://localhost:8080`, and forced `https` links would break it. This is a permanent exception to the fleet rule F25 (`qiick-standards.json`). A public installation behind your own proxy therefore needs both variables above: requests get `https` links through the trusted proxy, and mails and jobs from the queue get them from `APP_URL`.

Check the published origin with `docker compose port app 8080`, including your usual Compose files. A binding on `0.0.0.0` or `[::]` listens on every interface. Restrict it using the [private origin configuration below](#reject-cleartext-machine-requests-at-the-edge). Production Docker startup also warns about lists that still cover public addresses, such as `0.0.0.0/1, 128.0.0.0/1`. Run `docker compose exec app php artisan excubia:check-trusted-proxies` to check a running container.

The app sends `X-Frame-Options`, `nosniff`, `Referrer-Policy` and `Permissions-Policy` itself. `Strict-Transport-Security` comes from the literal `security.hsts.max_age_seconds` in `config/http-basics.php` (default `31536000` / one year; set `0` when the proxy sends its own) on requests the app sees as https, which behind a proxy needs `TRUSTED_PROXIES` (Laravel Cloud's load balancer is trusted automatically). Change HSTS or the CSP profile only in that file (the package no longer reads `HTTP_BASICS_*` security-header variables). `excubia:upgrade` warns when `APP_URL` is https and no proxy is trusted.

#### Content Security Policy at the edge

The application's strict profile sends a nonce-based policy on web pages. The reference Caddy edge sends a restrictive policy on the redirects and errors it generates. Preserve the application's CSP headers on proxied responses. Apply `Content-Security-Policy: default-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'` to any static documents or error pages rendered by another server, with explicit trusted sources where those pages need resources. Verify the policy on a browser page, a standalone uploaded SVG and an edge error against the public host.

Before upgrading, remove retired security-header variables (`HTTP_BASICS_CSP`, `HTTP_BASICS_CSP_REPORT_ONLY`, `HTTP_BASICS_CSP_PROFILE`, `HTTP_BASICS_HSTS_MAX_AGE_SECONDS`) and set the desired CSP profile / HSTS max-age as literals in `config/http-basics.php`. The published defaults use the strict CSP profile and a one-year HSTS (`max_age_seconds` 31536000); set `0` there when the proxy sends HSTS.

#### Reject cleartext machine requests at the edge

The [reference Caddy edge configuration](../docker/Caddyfile.edge) redirects cleartext `GET` and `HEAD` requests for browser pages to HTTPS. Cleartext requests to `/api`, `/mcp`, health endpoints and the OIDC back-channel logout endpoint receive a `400` at the edge. HTTPS requests continue to the application's private origin address.

Set `EXCUBIA_HOST` to the public DNS name and `EXCUBIA_UPSTREAM` to the private origin address. For a proxy on the Docker host, publish `127.0.0.1:${EXCUBIA_PORT:-8080}:8080` in Compose and point the proxy at that local port. Excubia usually sees connections from a host proxy as coming from the Docker bridge gateway. Verify the peer address seen by the app and trust that address. For a proxy on the same private Docker network, remove the origin's published host port and point the proxy at `app:8080`. On a managed platform or a different proxy, configure the same rejection at the first public listener ahead of any protocol redirect. Use HTTPS URLs for API clients, push jobs, MCP and public health monitoring. Internal readiness probes can reach the private origin directly.

After applying the edge configuration in a deployment you operate, set `excubia_host` to its public DNS name and verify the first response to each request. These probes use empty requests without credentials.

```sh
for endpoint in /api/v1/reports /api/v1/runtime /api/v1/exceptions /mcp /auth/oidc/backchannel-logout; do
    curl -sS -D - -o /dev/null -X POST "http://$excubia_host$endpoint"
done
for endpoint in /health/live /health/ready /up; do
    curl -sS -D - -o /dev/null "http://$excubia_host$endpoint"
done
curl -sS -D - -o /dev/null "http://$excubia_host/login"
curl -sS -D - -o /dev/null "https://$excubia_host/health/live"
```

Expect `400` with no `Location` header for each cleartext machine request, `308` with an HTTPS location for the browser login request, and `200` for the HTTPS health request when the app is live. Check that the origin port is reachable from the proxy and inaccessible from outside its private network.

#### Verify the edge TLS cipher policy

`docker/Caddyfile.edge` enables TLS 1.3 and TLS 1.2. TLS 1.3 uses the AES-GCM and ChaCha20-Poly1305 suites supplied by Go. TLS 1.2 supports clients that cannot use TLS 1.3 and permits the six ECDHE suites with AES-GCM or ChaCha20-Poly1305 in the TLSRef Intermediate profile. The client and server negotiate within that strong set. Keep the same policy on another public TLS terminator and review it when upgrading the proxy. [TLSRef server-side policy](https://docs.tlsref.org/server-side-tls#intermediate-compatibility-recommended), [Caddy TLS configuration](https://caddyserver.com/docs/caddyfile/directives/tls).

With `excubia_host` set to the expected DNS name, check the certificate and the negotiated protocol and cipher. Both forced TLS versions must report a successful connection with an approved cipher, and the CBC-only offer must fail its handshake.

```sh
for protocol in -tls1_3 -tls1_2; do
    openssl s_client -connect "$excubia_host:443" -servername "$excubia_host" \
        -verify_hostname "$excubia_host" -verify_return_error -brief "$protocol" </dev/null
done
openssl s_client -connect "$excubia_host:443" -servername "$excubia_host" \
    -verify_hostname "$excubia_host" -verify_return_error -brief -tls1_2 \
    -cipher 'ECDHE-ECDSA-AES128-SHA:ECDHE-RSA-AES128-SHA:@SECLEVEL=0' </dev/null
```

Use `-CAfile` with the deployment's trusted CA bundle for a staging edge with a private certificate authority. Record only public certificate details and negotiated settings in the [deployment certificate inventory](cryptographic-inventory.md#deployment-certificates).

#### Trust private certificates between services

Give each TLS client only the authority bundle required for its internal services, or the specific self-signed leaf approved for that connection. Mount the public trust material read-only in the client environment. Keep the private keys with the service that presents each certificate. Set the expected DNS name to a certificate SAN, including when the client connects by address. Keep certificate, rotation and expiry records in the [deployment inventory](cryptographic-inventory.md#deployment-certificates).

For a Caddy deployment with a TLS-enabled private origin, replace the HTTPS site's `reverse_proxy` directive with this transport. Substitute the origin address, its certificate name and the path to the dedicated PEM bundle in the proxy environment.

```caddyfile
reverse_proxy https://10.0.0.10:8443 {
    transport http {
        tls_trust_pool file /run/secrets/excubia-origin-ca.pem
        tls_server_name origin.example.internal
    }
}
```

Configure each other TLS client at its connection boundary. For PostgreSQL, set `DB_SSLMODE=verify-full`, use the certificate hostname as `DB_HOST`, and set `PGSSLROOTCERT` in the web, queue and scheduler process environment to the approved CA file. For MySQL or MariaDB, point `MYSQL_ATTR_SSL_CA` at the approved CA and require secure server transport. For Redis, apply the trusted CA and peer and name verification to the TLS connection context of every configured Redis connection. For mail or internal HTTPS integrations, use the endpoint's TLS scheme and explicitly configure the client trust bundle for that service. [PostgreSQL client certificate verification](https://www.postgresql.org/docs/current/libpq-ssl.html), [Caddy upstream TLS trust](https://caddyserver.com/docs/caddyfile/directives/reverse_proxy#the-http-transport).

In a dedicated staging stack, request `GET /health/live` over the trusted public edge and expect `200` from the private origin. Switch the proxy's upstream trust bundle to an unrelated staging CA and repeat, then restore the bundle and test an incorrect expected name. Both negative cases must fail (`502` at the edge and certificate verification details in the proxy log). Restore the proper CA and name and check for `200` again. Repeat the valid, wrong-authority and wrong-name checks through the actual client of each enabled internal TLS service before production deployment. Record only certificate metadata and outcomes as evidence.

#### Disable HTTP TRACE

`docker/Caddyfile.edge` denies HTTPS `TRACE` with `403` before proxying. The cleartext edge policy rejects `TRACE` with `400`. Apply equivalent method denial on any other public proxy and keep the private origin accessible only from approved clients.

In a staging deployment, set `excubia_host` to the edge hostname and verify that `TRACE` receives an empty `403` response over both HTTP versions. A regular health request still reaches the origin and returns `200` when healthy.

```sh
curl --http1.1 -sS -i -X TRACE -H 'X-Trace-Check: excubia-edge-test' "https://$excubia_host/login"
curl --http2 -sS -i -X TRACE -H 'X-Trace-Check: excubia-edge-test' "https://$excubia_host/login"
curl -sS -i "https://$excubia_host/health/live"
```

#### Restrict application egress

Use the [restricted-egress Compose overlay](../docker-compose.egress.yml) for a deployment with local SQLite, log mail and a private web origin. It attaches `app`, `queue` and `scheduler` only to an internal IPv4 bridge with an isolated gateway, clears the origin port publication, and uses Docker DNS for private service names with no external resolver. The private network's membership is the reference egress allowlist. [Docker internal networks](https://docs.docker.com/reference/compose-file/networks/#internal), [Docker bridge gateway modes](https://docs.docker.com/engine/network/port-publishing/#gateway-modes).

Set `APP_URL` to the public HTTPS URL. Use the overlay alongside `docker-compose.yml` with Docker Engine and Compose that support the isolated gateway mode and `!reset` syntax.

```sh
docker compose -p excubia -f docker-compose.yml -f docker-compose.egress.yml up -d
docker network connect excubia_private excubia-edge
```

Here `excubia-edge` is the operator's existing public Caddy container. Set its upstream to `app:8080` and set Excubia's `TRUSTED_PROXIES` to the proxy address on the isolated network. Keep the proxy's public listener on its public network and attach only approved service containers to `excubia_private`.

When enabling an integration, record each approved source, destination, port and purpose. Use a private service endpoint or a dedicated egress gateway that permits only the approved destinations and DNS resolution from this network. Apply the same default-deny policy in the host firewall or platform network policy when running outside Docker. Cloud AI, external mail and storage, remote OIDC and webhooks, password breach lookup and external self-checks need explicit egress when enabled. An optional TCP ClamAV daemon also needs an approved private route.

In a staging stack, use `docker compose config` with both files to confirm that the three services use only `private` and the origin has no published port. From each service, an HTTP probe to `app:8080/health/live` must return `200`, and a probe to a known working fixture outside `excubia_private` must fail by IP. Probe every additional approved destination after changing the allowlist, and test an unapproved destination through any added egress gateway.

### Image without compose

```bash
docker run -d -p 127.0.0.1:8080:8080 -v excubia-storage:/app/storage --name excubia ghcr.io/qiick-io/excubia-app:1.0.0
```

Every release tag publishes `ghcr.io/qiick-io/excubia-app` (amd64 and arm64) with its exact version (`1.0.0`, `1.0.0-beta.2`), `MAJOR.MINOR` for stable releases, and `latest` for the newest stable one. Pin an exact version in production. To build the image yourself instead: `docker build -t excubia-app .` from the tag you want.

The container then serves the web only: run the scheduler and the queue with the same image and volume (`docker run … excubia-app php artisan schedule:work` and `… php artisan queue:work`, both with `-e EXCUBIA_RUN_MIGRATIONS=false`), or set `QUEUE_CONNECTION=sync` and call `php artisan schedule:run` every minute with `docker exec`.

## Install on a server (Composer, Forge, Ploi or by hand)

Requirements: PHP 8.4 with `pdo_sqlite` (or the driver of your database), Composer 2, Node 26 and npm (to build the frontend), and a web server pointing to `public/`.

### With Composer (recommended)

Packagist does not publish `qiick/excubia-app` yet. Until it does, clone the repository or use Docker. When Packagist has the package:

```bash
composer create-project --no-dev qiick/excubia-app excubia
cd excubia
nvm use   # Node 26
php artisan excubia:install
```

`composer create-project` copies the app once, copies `.env` from `.env.example` and generates `APP_KEY`; it runs no migration. `php artisan excubia:install` then asks for:

1. the app name and the public URL (`APP_NAME`, `APP_URL`);
2. the database: SQLite (default), PostgreSQL, MySQL or MariaDB, with host, port, name, user and password for the last three;
3. whether to seed the permissions and the system project (yes by default).

It writes `.env`, keeps a valid `APP_KEY`, migrates, seeds, links storage and builds the frontend (`--no-npm` skips the build). It refuses to run where `APP_ENV` is `production` unless you pass `--force`, and asks before overwriting an existing `.env`. Pin a release tag if needed once Packagist publishes the package.

**Scripts and CI:** every answer is an option, so `-n` installs without questions:

```bash
php artisan excubia:install -n --force \
  --name=Excubia --url=https://excubia.example.com \
  --db=pgsql --db-host=127.0.0.1 --db-port=5432 --db-database=excubia --db-username=excubia --db-password=secret
```

The installer creates no user. End every fresh install with the browser setup link:

```bash
php artisan excubia:setup-link
# Open the printed APP_URL/setup#token=… link within one hour ([First run](#first-run)).
```

Then add the cron entry and the queue worker ([Scheduler and queue](#scheduler-and-queue)). A copyable agent prompt lives in [Set up with your AI](./setup-with-your-ai.md).

> **Install only, not the update channel.** Composer copies the app once and never updates it. To upgrade, follow [Upgrades](#upgrades).

### Laravel Forge or Ploi

1. Create a site with PHP 8.4 and the web directory `/public`, and enable a Let's Encrypt certificate.
2. Install the repository `qiick-io/excubia-app`, branch `main` (or a release tag).
3. Environment: start from `.env.example` and set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://your-domain`, `APP_KEY` (Forge and Ploi generate it), and `DB_DATABASE` to an absolute path outside the release directory for SQLite (for example `/home/forge/excubia.sqlite`), or the credentials of a database the panel created.
4. Deploy script:

    ```bash
    cd $FORGE_SITE_PATH   # Ploi: cd {SITE_DIRECTORY}
    git pull origin $FORGE_SITE_BRANCH
    composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
    npm ci && npm run build
    php artisan excubia:upgrade --force   # clear config cache, migrate, permissions, package checks, queue restart
    # Rebuild caches here (not inside upgrade). Export APP_ENV in the process environment first
    # (platform env vars), then verify with `php artisan about` / `php artisan env`.
    php artisan optimize
    ```

5. Enable the scheduler (Forge: **Scheduler** → `php artisan schedule:run` every minute; Ploi: **Cronjobs** or the Laravel scheduler toggle).
6. Add a queue worker / daemon: `php artisan queue:work --tries=3 --max-time=3600`.

### Laravel Cloud

On [Laravel Cloud](https://laravel.com/cloud/docs) every deploy is a fresh build from git, and files written at runtime do not survive it. You update Excubia by changing the branch that Cloud deploys, never on the server.

**Choose the repository:**

| Repository                                     | Updates                                                                                                                              | Limits                                                                                                                                |
| ---------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------- |
| `qiick-io/excubia-app`, branch `main`          | Automatic: `main` moves only on a release, and Cloud deploys each push.                                                              | No extra packages. The S3 driver is included: attach a [bucket](#keep-uploads-in-a-bucket) to keep uploaded logos and branding files. |
| Your own repository, cloned from a release tag | You merge each release tag and push ([Path A](#path-a-git-tag-recommended)). Run `--sync-upstream` on your computer, never on Cloud. | You resolve the merge conflicts of your own changes. The S3 driver is included here too.                                              |

**Set up the environment:**

1. Attach a MySQL or PostgreSQL database, never SQLite. An installation in use writes several times an hour: read [Background work on a database that sleeps](#background-work-on-a-database-that-sleeps) before you choose a database that bills by the hour.
2. Build commands:

    ```bash
    composer install --no-dev --optimize-autoloader
    npm ci && npm run build
    ```

3. Deploy command:

    ```bash
    php artisan excubia:upgrade --force
    ```

    Deploy commands cannot save files into the running app, so `php artisan optimize` has no effect there. To cache the configuration, add it to the build commands and follow [Deploy, upgrade and rollback](./runbooks/deploy.md#deploy-or-upgrade).

4. Set your own variables: `APP_KEY` (from `php artisan key:generate --show`; keep a copy), `APP_NAME`, `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `QUEUE_CONNECTION=database` and `MAIL_*`. Cloud sets `APP_ENV`, `APP_DEBUG`, `APP_URL`, `LOG_CHANNEL` and `DB_*`: do not override them.
5. Turn on the **Scheduler**. Without it there is no heartbeat, no telemetry of the installation itself and no time-based alert.
6. Work the queue in one of two ways: a background process `php artisan queue:work database --sleep=3 --tries=3 --timeout=60`, or `EXCUBIA_QUEUE_RUNNER=scheduler` without that process. The second lets the database sleep: [Laravel Cloud at low cost](./runbooks/deploy.md#laravel-cloud-at-low-cost).
7. To keep uploads, [attach a bucket](#keep-uploads-in-a-bucket).
8. Deploy, then run `php artisan excubia:setup-link` from the environment's **Commands** tab and open the link ([First run](#first-run)).

**Move an existing installation:** restore a dump of the same database engine into the Cloud database ([Backups](#backups)) and set the **same** `APP_KEY`. Copy the uploads to the bucket first.

If a monitored project or a script gets error 1010, the edge in front of Cloud refused its user agent. Python's `urllib` is one such client; Guzzle, curl and Node pass.

#### Keep uploads in a bucket

Without a bucket, every deploy loses the uploaded logos and branding files.

1. On the environment's infrastructure canvas, click **Add bucket** and create a **Laravel Object Storage** bucket with **private** visibility.
2. Choose a disk name, for example `uploads`. Cloud configures a disk with that name when the app boots, so you set no `AWS_*` variables.
3. Set `EXCUBIA_FILES_DISK` to the same name (`EXCUBIA_FILES_DISK=uploads`). Making the bucket the default disk is not enough: Excubia reads only this variable.
4. Redeploy. Cloud applies the bucket and the variable only on a new deploy.
5. Upload a logo in **Settings → Appearance**, deploy again and check that it still shows.

See [Laravel Object Storage](https://laravel.com/cloud/docs/resources/object-storage) for locations, access keys and prices.

### By hand

```bash
git clone https://github.com/qiick-io/excubia-app.git
cd excubia-app
git checkout v1.0.0   # the release you want
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan excubia:install
```

Then set `APP_ENV=production` and `APP_DEBUG=false` in `.env` and run `php artisan optimize`.

Add the cron entry and a queue worker as in [Scheduler and queue](#scheduler-and-queue).

## First run

Open the one-time setup link: `php artisan excubia:setup-link` prints it on the server. It works once and expires after an hour; a new one replaces the previous. Without it `/setup` only explains how to get one, so nobody who finds a fresh install first can claim its super-admin account. The first owner is created **only** through that browser link (proof of identity stays with the person who opens it).

1. **Owner.** Create the first account on `/setup`. It becomes super-admin and can sign in before mail is configured. There is no public sign-up. Once any account exists, GET `/setup` always shows the closed page. Configure outgoing mail so later users created through **Users** or `excubia:create-user` can verify their addresses.
2. **First project.** Under **Projects**, create the first Laravel app to watch. The create flow shows the push token **once** on that operator surface (keep it there). Copy **Ask your AI** for the non-secret steps: `composer require qiick/excubia-core:^1.0@rc`, `EXCUBIA_APP_URL`, scheduler line, optional `excubia.json`, and how to verify. In the monitored project's `.env`, set `EXCUBIA_APP_URL` to the dashboard's base URL and paste the token as `EXCUBIA_APP_TOKEN` yourself. Run `php artisan excubia:push` once in that project and confirm the report on the project page.

`php artisan db:seed` creates the initial super-admin **only in `local` and `testing`**, and only when `INITIAL_SUPER_ADMIN_PASSWORD` is set, is not `password` (any case) and passes the password policy. Outside those environments it skips and points at `excubia:setup-link`. It never rewrites an existing account. `excubia:create-user` refuses a fresh instance (no users yet) with the same setup-link instruction, and applies the same password checks for later accounts. The install paths (`excubia:install`, `excubia:upgrade`, the Docker entrypoint) seed only the permissions and the system project.

### Recover super-admin access

An existing super-admin can grant the role to another user under **Users**. After super-admin setup is complete, the CLI and the initial-admin seeder refuse to create a replacement. Keep the existing role assignments and setup state intact during recovery.

- For a lost local password, use **Forgot password?** on the sign-in page when you can receive mail at the account's verified address. If the account has an enrolled second factor, it is still required at sign-in after the reset. If you have a saved recovery code, follow [Confirm your identity](identity-confirmation.md) to enroll a replacement factor.
- For an SSO outage, an active super-admin can open `/login?local=1` and sign in with an enrolled passkey or with their local password and confirmed authenticator app.

If nobody can recover an existing super-admin account, restore a verified backup.

1. Stop the Compose stack with `docker compose stop`. On a Composer deployment run `php artisan down` and stop the managed queue workers and scheduler. Back up the current database, uploaded files and deployment configuration. Keep the application key in the secret store. See [Backups](#backups).
2. Select the most recent backup with a super-admin account whose sign-in credentials and factors are available. In a private environment, restore the database and uploaded files using the backup's application version, database engine and original `APP_KEY`. Connect only to the restored database, separate cache and restored file storage. Clear the restored application's caches with `php artisan optimize:clear` and keep background services off while you verify recovery. Follow [Backup and restore](runbooks/backup.md#restore).
3. Start the restored web app privately, check `/health/ready`, and sign in as that super-admin. Verify the restored data and account access before returning the instance to service. Keep the snapshot of the current database so writes made since the restored backup are preserved for review.

If no backup has a recoverable administrator, keep the current database and contact your deployment maintainer. Excubia has no supported in-place replacement for an established super-admin when every account is unrecoverable.

## Scheduler and queue

The app runs scheduled tasks:

- `excubia:system-report` checks this install and stores the report on the system project (daily);
- `excubia:system-telemetry` stores this install's own runtime and exceptions on the system project (every 15 minutes);
- `excubia:prune-reports` keeps the newest reports of each project (30 by default, in **Settings → Project**). `--dry-run` counts what it would delete; `excubia:prune-telemetry` has the same option;
- `excubia:resume-erasures` finishes user erasures that stopped after the person was locked out (hourly; `--dry-run` lists them; see [docs/privacy.md](./privacy.md#erasure));
- `excubia:evaluate-schedules` flags late, missed and failed scheduled tasks of the projects (every 15 minutes, and when a project's runtime arrives);
- `excubia:downsample-runtime` folds the runtime minutes older than 48 hours into hourly rows (`EXCUBIA_RUNTIME_MINUTE_HOURS`, hourly; after an upgrade its first run folds the whole backlog);
- `excubia:prune-telemetry` keeps 14 days of runtime aggregates, their hourly rollups and scheduled-task runs, and exception groups seen in the last 90 days (`EXCUBIA_RUNTIME_RETENTION_DAYS`, `EXCUBIA_EXCEPTIONS_RETENTION_DAYS`), the alert history for the longer of the two, and the pushed batch ids for 14 days;
- `excubia:evaluate-runtime-alerts` runs the optional runtime alert rules of **Settings → Integrations** (every 15 minutes);
- `excubia:prune-oauth-tokens` deletes the OAuth tokens and codes of AI clients more than 30 days after they expire, in small batches (daily; `--dry-run` counts them; see [docs/privacy.md](./privacy.md#personal-data));
- `excubia:alert-stale` alerts on projects that stopped reporting (hourly);
- `excubia:send-digests` mails the weekly digest to the users who turned it on in **Settings → Profile** (Mondays at 08:00; needs a mailer). A digest lists up to 25 changed projects and says when more changed;
- the activity log purge (`audit:prune`) trims the activity log with the policy of **Settings → General** (daily at 03:00 UTC; see [Activity log retention](#activity-log-retention));
- `excubia:heartbeat` (scheduled by excubia-core) and a small queued heartbeat job tell the **System** page that the scheduler and the queue worker run (every 15 minutes).

### Background work on a database that sleeps

Some hosts suspend an idle database and bill only the hours it is awake. Excubia leaves it idle between two runs of its frequent tasks: a minute without a due task, a health probe (`/up`, `/health/live`) and an unknown URL query nothing. `/health/ready` does query it.

| Variable                              | Default  | Meaning                                                                                                                                                                                                                                                                           |
| ------------------------------------- | -------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `EXCUBIA_BACKGROUND_INTERVAL_MINUTES` | `15`     | Minutes between runs of the tasks above that say "every 15 minutes", of alert webhook retries and of the MCP revocation retries. 1 to 30, rounded down to a divisor of 60.                                                                                                        |
| `EXCUBIA_PUSH_INTERVAL_MINUTES`       | `15`     | The longest interval at which your projects push runtime (`schedule.pushRuntimeMinutes` in their `excubia.json`). A server is silent 4 minutes after it, a scheduled task without a run is judged 1 minute after it.                                                              |
| `EXCUBIA_QUEUE_RUNNER`                | `worker` | `worker`: you keep a `queue:work` process running. It polls the database every few seconds, so the database never sleeps. `scheduler`: no such process. The scheduler works the queue after its tasks, and a web request that queued a job starts a short run after its response. |

With the defaults and projects on excubia-core 1.0.0-rc.4 or later:

- an exception, a failed task or a failing check alerts when its push arrives, up to 15 minutes later. A failing check alerts at its first failing sample; with a push interval of 5 minutes or less it takes two in a row;
- silence takes longer to notice: 15 to 30 minutes for a server that stopped, up to 35 for a task that never ran;
- with `scheduler`, a failed alert delivery is retried at the next run instead of seconds later. A run stops when the queue is empty, or after the job in progress at four minutes.

For alerts within minutes set both intervals to `1`, and `schedule.pushRuntimeMinutes` to `1` in the projects.

A signed-in visitor, an MCP client and every push also wake the database. Projects push at the same minutes as the tasks run, and an open dashboard or project overview reloads its live health between 20 and 40 seconds after they start, in server time, so they share one wake-up. A reload whose timer fires later (a throttled or sleeping tab) waits for the next interval. One exception: a tab that comes back (switching tabs, Back) with live health older than the interval reloads it at once, which wakes the database like any visit. The cards show the time of their data. The database stays awake if anything else uses the same server.

### Activity log retention

**Settings → General → Activity log retention** (`can-manage-project-settings`) sets what the daily purge keeps. Each change is recorded in the activity log with its old and new value.

| Setting                     | Default | Accepted            | Effect                                                                                                                                                                                         |
| --------------------------- | ------- | ------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Latest entries kept per log | 10,000  | 0 or more           | The newest entries of each log stay even past the maximum age, but permanently lose their visitor details once older than both that age and 730 days. 0 applies the maximum age to every entry |
| Maximum age (days)          | 365     | 365 to 365,000      | Older entries are deleted                                                                                                                                                                      |
| Maximum entries             | none    | empty, or 1 or more | Above this total, the purge deletes the oldest entries that no other rule protects                                                                                                             |

The defaults suit most installs. Set a maximum number of entries only when the database has little space, and raise the maximum age when a policy requires a longer audit trail.

No setting shortens these limits: every entry is kept for 365 days, entries in the `auth`, `security`, `access` and `api-keys` logs for 730 days, entries under a legal hold (`retain_until`) until it ends, and records of user erasures forever. The log can therefore stay above the maximum number of entries; the section says so after such a purge.

Entries that **Latest entries kept per log** keeps past the maximum age lose their visitor details: once an entry is older than the maximum age and 730 days, whichever is longer, the purge permanently removes its IP address, user agent and sign-in identifier. This applies to every log. The entry itself stays, and entries under a legal hold are not touched. Only a database backup taken before that purge can bring the values back. To keep them, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before the first purge that reaches such entries: with Docker Compose in the `.env` next to `docker-compose.yml`, followed by `docker compose up -d`: a plain `restart` does not read `.env` again. Without Docker, run `php artisan config:cache` again if you cache the configuration. You then store personal data for longer: check that your privacy notice allows it.

The section also shows the result of the last scheduled purge and whether the purge can run: the retention settings, the signing key, the structure of the activity log table and the cache lock, checked at most once a minute. `php artisan audit:check` also checks the format of the stored hashes and runs at every upgrade; `php artisan audit:verify` verifies the chain.

Each run processes at most 20,000 entries and stops after about 30 seconds. Entries it deletes and entries it reads to remove visitor details both count, so a large backlog or a stricter policy takes several days to apply. The section says when entries remain. Run `php artisan audit:prune` by hand to continue sooner: each run has the same limits.

A run, scheduled or by hand, also stops when it waits 5 seconds for a lock or when a query takes 10 seconds (MySQL, MariaDB and PostgreSQL; on MySQL a running `DELETE` or `UPDATE` has no time limit, but a `DELETE` removes at most 1,000 entries and an `UPDATE` changes one), so other scheduled tasks are not held up. A scheduled run stopped this way is recorded as failed and the next daily run tries again. `php artisan audit:prune --dry-run` prints what one run with the saved policy would delete and how many entries would lose their visitor details.

The purge requires a cache store with shared locks. Keep `CACHE_STORE=database` (the default) or use `redis`, with the same backend and `CACHE_PREFIX` on every server. With `array` or `null` the purge does not run, and `audit:check` stops `excubia:upgrade` and the Docker start.

Upgrading from a version without the hourly runtime rollups of the dashboard? Run `php artisan excubia:backfill-runtime-rollups` once after `migrate` (Docker: `docker compose exec app php artisan excubia:backfill-runtime-rollups`), so the dashboard totals include the runtime pushed before.

Outside Docker, run the scheduler with a cron entry:

```cron
* * * * * cd /path/to/excubia-app && php artisan schedule:run >> /dev/null 2>&1
```

or keep `php artisan schedule:work` running. **Refresh now** on the system project queues its report, so run a queue worker (`php artisan queue:work`), or set `EXCUBIA_QUEUE_RUNNER=scheduler` or `QUEUE_CONNECTION=sync`. Failed jobs show under **Settings → Jobs**.

The longest job, the system report, may run for 300 seconds. If you set `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER` or `BEANSTALKD_QUEUE_RETRY_AFTER` (360 seconds by default), or the visibility timeout of an SQS queue, keep it above that, or a second worker starts the same job while the first still runs it.

## Alerts

Alerts go out through the queue, so the queue worker is required for them (Docker runs it), or `EXCUBIA_QUEUE_RUNNER=scheduler`.

- **Settings → Integrations** (the `can-manage-project-settings` permission, super-admin by default) configures the signed webhook, Slack and Telegram. Each channel has its own minimum severity, events and, optionally, projects (none checked: every project), and a **Send test** button. The same page sets the default severity of every event that does not take one from a finding.
- **Email:** every user who can see projects turns alert emails on in **Settings → Profile**, with their own minimum severity, events and projects, and can send a test mail to themselves. A mail goes only to active, verified users who can see the project, in their language, through the `MAIL_*` settings.
- **In app:** the same filters also add a notification to the bell in the sidebar (on by default, from High severity; each user can turn it off in **Settings → Profile**). The alerts one report raises are one notification, and each leads to the finding or the project. Notifications older than 30 days are deleted by the daily `excubia:prune-telemetry`. Without broadcasting, the unread badge updates on every page change.
- Every delivery is recorded in the project's **Alerts** tab; failed ones also show under **Settings → Jobs**. `can-manage-alerts` is needed to mute alerts and add maintenance windows there.
- **One message per report:** the alerts one report push raises (new and resolved findings, worse or better worst severity, skipped checks, reporting again) go out as one Slack, Telegram and email message per channel, worst first; Slack and Telegram list at most 15 of them and say how many more there are. Each alert keeps its own row in the history, with the outcome of the grouped message. The webhook is not grouped: it still gets one signed request per alert, with the payload below.
- **Throttle:** the same event, project and subject alerts at most once in `EXCUBIA_ALERT_THROTTLE_MINUTES` (60; `0` turns it off). A repeat is kept in the history as suppressed with the reason `throttled`. It still goes out when it is worse than the one sent (a higher severity, or a finding fingerprint the sent one did not have), and `project.token_changed` is never throttled. Only alerts that reached a channel count.

#### Events

| Event                                                    | Default severity             | When                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| -------------------------------------------------------- | ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `finding.new`                                            | the finding's                | A finding that warns or fails and was not in the previous report.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| `finding.resolved`                                       | `info`                       | A finding of the previous report is gone because its check ran without it.                                                                                                                                                                                                                                                                                                                                                                                                                                                                             |
| `project.worsened`                                       | the new worst                | The worst severity of the open findings is higher than before.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| `project.recovered`                                      | `info`                       | The worst severity is lower than before.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| `report.checks_skipped`                                  | `low`                        | A check was skipped because its data source failed (`skipReason: data-source-failure`), and it was not in the previous report: the report is incomplete. `data`: `checkIds`, `count`.                                                                                                                                                                                                                                                                                                                                                                  |
| `infrastructure.failed`                                  | `critical`                   | A database, storage or disk check fails.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                               |
| `project.stale`                                          | `medium`                     | No report within the stale window.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| `project.reporting_again`                                | `info`                       | A stale project reports again.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| `eol.approaching`                                        | `medium`, `high` from 7 days | The security support of the project's PHP, Laravel or Node cycle ends within `EXCUBIA_EOL_ALERT_DAYS` days (`90,30,7`), from the support dates of the latest report. Only the tightest threshold reached alerts, once per runtime, cycle and threshold (subject `<runtime>:<cycle>:<days>`); checked after every report and daily (`excubia:alert-eol`). A project that upgrades gets a new cycle and stops alerting for the old one. `data`: `runtime`, `version`, `cycle`, `securitySupportEndsOn`, `daysLeft`, `thresholdDays`.                     |
| `eol.reached`                                            | `high`                       | The security support of that cycle has ended. Once per runtime and cycle (subject `<runtime>:<cycle>:reached`), same `data` with `thresholdDays: null`. An alert held back by a maintenance window or maintenance mode is tried again the next day; a muted one is not.                                                                                                                                                                                                                                                                                |
| `push.rejected`                                          | `high`                       | `EXCUBIA_PUSH_REJECTED_ALERT_AFTER` (10) pushes rejected for their token within an hour: per project for a disabled project, per client for a missing, unknown or revoked token, raised on the system project (it has no project). `data`: `reason` (`disabled` or `token`), `count`, `endpoint`. A leaked or forgotten token? Also a too large (413) or invalid (422) push of a known project, at once and then at most once a day per endpoint while they continue: `data`: `reason` (`too_large` or the first invalid field), `status`, `endpoint`. |
| `project.token_changed`                                  | `info`                       | A push token was rotated or revoked.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| `project.created`, `project.deleted`, `project.disabled` | `info`                       | A project was created, deleted or disabled. `project.deleted` links to the dashboard, and its history goes with the project.                                                                                                                                                                                                                                                                                                                                                                                                                           |

The health, schedule and runtime events are described with their features in the README.

### Webhook payload

A JSON `POST` to the HTTPS URL, retried 3 times with backoff (10, 30, 60 seconds). Redirects are not followed, and hosts that resolve to private addresses are refused. Deliveries use [Standard Webhooks](https://www.standardwebhooks.com/) through `qiick/laravel-outbound`: the signing secret is a `whsec_…` value (Settings → Integrations can generate one).

```json
{
    "type": "finding.new",
    "timestamp": "2026-11-07T12:00:00+00:00",
    "data": {
        "severity": "high",
        "project": { "name": "Shop", "slug": "shop" },
        "occurredAt": "2026-11-07T12:00:00Z",
        "url": "https://excubia.example.com/projects/shop",
        "data": {
            "checkId": "composer-audit",
            "subject": "laravel/framework",
            "severity": "high",
            "message": "…"
        }
    }
}
```

The delivery id is only in the `webhook-id` header (not in the body). `data` holds severity, project, time, URL and the event details (`data.data`); event details are an empty object when there are none. Fields may be added to the envelope and to `data`, never removed or renamed; the webhook stays one request per alert even when the other channels group a report's alerts.

Headers: `webhook-id` (the delivery UUID), `webhook-timestamp` (Unix seconds) and `webhook-signature` (`v1,<base64>`, space-separated when rotating secrets). The signed content is `<webhook-id>.<webhook-timestamp>.<raw body>` with the `whsec_` secret. Verify on the raw body, reject skewed timestamps and deduplicate by `webhook-id`. There are no legacy `X-Excubia-*` headers. The test event is `ping`, with `project: null` inside `data`.

Rotate the `whsec_…` secret in Settings → Integrations. The previous and new keys both sign during the grace period, which defaults to 24 hours. Update the receiver to the new secret before the overlap ends. [Secrets runbook](runbooks/secrets.md#runtime-credentials).

## Sizing

How many projects one instance takes, measured with the ingest load test (#195). Each test project pushes what excubia-core sends with runtime monitoring on: one runtime batch a minute with about 55 series (a busy app: 10 routes, 4 jobs, cache, logs, server, health, `ai`, `octane`, `reverb`, auth, Pennant, Scout…), an exceptions batch in most minutes (1 to 3 groups) and a full report every hour. An app with less traffic sends fewer series and costs less, in proportion.

The test pushes every minute, as projects did before excubia-core 1.0.0-rc.4; they now push every 15 minutes, with 15 minutes of data in one push. All projects push at second 0 of the minute (their schedulers fire together), and excubia-core gives up on a push after 5 seconds without an answer. It keeps the batch and retries on its next run, so nothing is lost, but the next minute then carries twice the load. The limit is therefore the **burst**: how long after second 0 the last push of the minute is answered.

Measured on one machine (Apple M1 Pro, 10 cores, shared with the database and the load generator), 8 PHP workers, real time (one minute every 60 s), 2 minutes per size:

| Database      | Projects | Pushes a minute | p50 / p95 / p99 per push | Last answer after second 0 (p99) | Errors | Queue backlog |
| ------------- | -------- | --------------- | ------------------------ | -------------------------------- | ------ | ------------- |
| SQLite        | 10       | 18              | 140 / 347 / 363 ms       | 0.4 s                            | 0      | 0             |
| SQLite        | 50       | 85              | 412 / 660 / 782 ms       | 0.9 s                            | 0      | 0             |
| SQLite        | 200      | 353             | 451 / 1027 / 1519 ms     | 3.6 s                            | 0      | 0             |
| SQLite        | 500      | 889             | 480 / 1127 / 1876 ms     | 9.8 s (50 % above 5 s)           | 0      | 0             |
| MySQL 8.0     | 10       | 17              | 109 / 183 / 185 ms       | 0.2 s                            | 0      | 0             |
| MySQL 8.0     | 50       | 86              | 218 / 329 / 498 ms       | 0.5 s                            | 0      | 0             |
| MySQL 8.0     | 200      | 349             | 262 / 394 / 437 ms       | 1.7 s                            | 0      | 0             |
| MySQL 8.0     | 500      | 891             | 254 / 414 / 450 ms       | 4.3 s                            | 0      | 0             |
| PostgreSQL 17 | 10       | 19              | 118 / 180 / 188 ms       | 0.2 s                            | 0      | 0             |
| PostgreSQL 17 | 50       | 91              | 258 / 355 / 522 ms       | 0.5 s                            | 0      | 0             |
| PostgreSQL 17 | 200      | 360             | 300 / 531 / 597 ms       | 2.2 s                            | 0      | 0             |
| PostgreSQL 17 | 500      | 877             | 292 / 447 / 495 ms       | 4.6 s                            | 0      | 0             |

The instance answers about 105 pushes a second on SQLite (one writer at a time) and 200 to 225 on MySQL and PostgreSQL (the PHP workers are the limit).

### What to plan for

- **SQLite: up to about 200 projects with runtime.** The app opens SQLite in WAL mode with immediate transactions and a busy timeout (`DB_JOURNAL_MODE=wal`, `DB_TRANSACTION_MODE=IMMEDIATE`, `DB_BUSY_TIMEOUT=10000` ms, `DB_SYNCHRONOUS=normal`), so concurrent pushes queue for the single writer instead of failing. Keep the database file on a local disk (a Docker volume is fine); WAL does not work on NFS or other network file systems.
- **MySQL 8 or PostgreSQL: up to about 500 projects per 8 PHP workers**, more with more workers and cores. Each push costs a worker 20 to 40 ms of CPU (validation and storing). FrankenPHP in the Docker image runs 2 threads per CPU; with PHP-FPM set `pm.max_children` to about twice the cores. Add cores, or a second web container on the same database, before the burst nears 5 seconds. On PostgreSQL 17, run the latest minor release.
- **Reports only, no runtime:** one report push a day per project is negligible; thousands of projects fit on SQLite.
- **The queue stays empty under ingest:** pushes are stored in the request. The queue carries alerts, the system report and the heartbeat.
- The push rate limit (`EXCUBIA_PUSH_REQUESTS_PER_MINUTE`, 30 per project by default) is far above the 2 to 3 pushes a minute a project sends.

### Disk

Runtime minutes take nearly all the space while they are minutes: at the test's 55 series a minute a project writes about 77,000 rows a day. Excubia keeps them per minute for 48 hours only (`EXCUBIA_RUNTIME_MINUTE_HOURS`, at least 24); every hour `excubia:downsample-runtime` folds older minutes into one row per series and hour (#212), with the same dimensions, counts, totals, maxima, histograms and health status, so the 24 h, 7 d and 14 d ranges, percentiles and charts show the same numbers as before the fold. The hourly rows stay for `EXCUBIA_RUNTIME_RETENTION_DAYS` (14 by default, the longest time range; `excubia:prune-telemetry` deletes older ones every day).

Measured with `scripts/load/ingest-load.php --fold` (50 busy projects, 120 minutes; `runtime_aggregates` with its indexes, compacted):

| Per busy project (55 series) | SQLite | PostgreSQL 17 | MySQL 8.0 |
| ---------------------------- | ------ | ------------- | --------- |
| One day in minutes           | 34 MB  | 39 MB         | 43 MB     |
| One day in hours             | 0.6 MB | 0.7 MB        | 1.8 MB    |
| Held with the defaults       | 75 MB  | 88 MB         | 108 MB    |
| Held before #212 (14 days)   | 473 MB | 553 MB        | 605 MB    |

"Held with the defaults" is 2 days of minutes and 12 days of hours, the size once the retention is reached; it then stays flat, as the daily prune frees as much as a day adds and the databases reuse the freed pages (`VACUUM` gives SQLite's free pages back to the disk). Next to it come the batch ids of the last 14 days (about 0.4 MB a day per project, 6 MB in all), exception occurrences (below, 1 to 2 MB) and the latest 30 reports per project (about 1 MB). So plan for:

| Projects (busy, 55 series) | SQLite | PostgreSQL | MySQL  |
| -------------------------- | ------ | ---------- | ------ |
| 10                         | 0.9 GB | 1 GB       | 1.2 GB |
| 50                         | 4.2 GB | 4.8 GB     | 5.9 GB |
| 200                        | 17 GB  | 19 GB      | 24 GB  |

Exception occurrences (the per-minute counts behind the Exceptions tab's "In range" column and each group's chart) follow the runtime minutes (#214): the same hourly run folds those older than `EXCUBIA_RUNTIME_MINUTE_HOURS` into one row per group and hour, and the daily prune deletes them after `EXCUBIA_EXCEPTION_OCCURRENCE_DAYS` (14 by default, at least 14, the longest range; never longer than the exceptions retention). The exception groups themselves stay for `EXCUBIA_EXCEPTIONS_RETENTION_DAYS` (90) with their totals, first and last seen and releases, which the overview, the digest and the 90-day list read. Measured the same way (`exception_occurrences` with its indexes, the test's one to three of 15 groups a minute; MySQL over 480 minutes, as InnoDB grows a small table's file in large steps):

| Per busy project (15 groups) | SQLite  | PostgreSQL 17 | MySQL 8.0 |
| ---------------------------- | ------- | ------------- | --------- |
| One day in minutes           | 0.24 MB | 0.32 MB       | 0.78 MB   |
| One day in hours             | 0.04 MB | 0.06 MB       | 0.05 MB   |
| Held with the defaults       | 1 MB    | 1.4 MB        | 2.2 MB    |
| Held before #214 (90 days)   | 22 MB   | 29 MB         | 70 MB     |

Scale by your series: an app with 10 series a minute needs a fifth of the runtime part. The per-minute window costs the most: 24 hours instead of 48 saves a day of minutes per project, at the price of 1 h and 6 h ranges that cannot look back further than a day. A longer `EXCUBIA_RUNTIME_RETENTION_DAYS` adds one day of hours per day (and lets the Pennant stale flags look back further).

### Run the load test

`scripts/load/ingest-load.php` (PHP and curl only; manual, not part of CI) creates N projects with push tokens in the app's database and pushes from them every simulated minute against a running app. It prints p50 / p95 / p99 per endpoint, the error rate, the burst (when each push got its answer after second 0, and the share above 5 s), the queue backlog and the database growth per simulated day; with `--fold`, on a fresh database, it then folds the minutes into hours and prints the size of the runtime and exception occurrence tables per project and day in minutes and in hours. Run it against a test install, never production: it adds projects and data (`--cleanup` deletes the projects again).

```bash
# In the app directory, with the same .env as the server, and a queue worker running.
EXCUBIA_PUSH_REQUESTS_PER_MINUTE=100000 PHP_CLI_SERVER_WORKERS=8 php artisan serve --no-reload &   # or the Docker stack
php artisan queue:work &

php scripts/load/ingest-load.php --url=http://127.0.0.1:8000 --projects=200 --minutes=3                # real time: a minute every 60 s
php scripts/load/ingest-load.php --url=http://127.0.0.1:8000 --projects=20 --minutes=120 --interval=0  # back to back: ceiling and growth
php scripts/load/ingest-load.php --cleanup
```

Options: `--interval` (real seconds per simulated minute; `0` plays them back to back, which needs the high rate limit above), `--concurrency` (requests open at once, 64 by default, like a proxy in front of the workers), `--report-every` (minutes between a project's reports, 60), `--json`.

## Health probes

Two endpoints answer without signing in, for load balancers, Docker and uptime monitors (as in externa-core):

- `GET /health/live`: `{"status":"ok"}` while PHP answers. No dependency is checked.
- `GET /health/ready`: `{"status":"ok","checks":{"database":"ok"}}` with 200 when the database answers (and Redis, when the queue, cache, session or broadcast driver uses it); `"status":"fail"` with 503 otherwise. The Docker image uses it as its `HEALTHCHECK`.

Laravel's `/up` still answers too. The scheduler, the queue worker and the pushes are on the [System page](#system-page).

## Backups

Back up the database, the uploaded files (`storage/app/public/project-logos/` and `storage/app/private/branding/`, unless `EXCUBIA_FILES_DISK` points at a bucket) and, with Docker, the application key. Everything else (code, vendor, built assets) comes back from the repository.

### SQLite

Copy the database with SQLite's online backup, which is safe while the app writes:

```bash
# Docker
docker compose exec app php -r '$db = new SQLite3("/app/storage/database.sqlite"); $db->exec("VACUUM INTO \"/app/storage/backup.sqlite\"");'
docker compose cp app:/app/storage/backup.sqlite ./excubia-$(date +%F).sqlite
docker compose cp app:/app/storage/app.key ./excubia-app.key   # only when APP_KEY is generated
docker compose exec app rm /app/storage/backup.sqlite

# Server
sqlite3 /path/to/database.sqlite ".backup '/backups/excubia-$(date +%F).sqlite'"
```

Do not copy the `.sqlite` file with `cp` while the app runs: a write in progress can leave a broken copy, and the latest writes may still sit in `database.sqlite-wal` (the app opens SQLite in WAL mode, see [Sizing](#sizing)). To back up the whole Docker volume instead, stop the containers first (`docker compose stop`) and archive the volume.

### MySQL, MariaDB, PostgreSQL

```bash
mysqldump --single-transaction --routines excubia > excubia-$(date +%F).sql
pg_dump --format=custom excubia > excubia-$(date +%F).dump
```

### Restore

Stop the app (`docker compose stop` or `php artisan down`), put the database file back (or load the dump; for SQLite, delete any `database.sqlite-wal` and `database.sqlite-shm` left next to it first), restore the same `APP_KEY`, start again. The entrypoint and the deploy script run any pending migration.

Keep the `APP_KEY` with the backups: without it, the OIDC client secret and the two-factor secrets cannot be read, and every user is logged out. Push tokens are stored as hashes and do not depend on the key.

## Upgrades

Read the [changelog](../CHANGELOG.md) first: every version has **Upgrade notes** (breaking changes, new settings, steps). Then back up the database, `.env` and `storage/` ([Backups](#backups)).

### How updates reach you

| Fact                          | Meaning                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| ----------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `composer create-project`     | **Install once.** It copies the app into a new directory. It is not how later releases reach you.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |
| Your git remote               | Once you push that tree to **your** repository, it tracks your commits. It does not follow `qiick-io/excubia-app` by itself.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| Recommended update channel    | **Git:** check out or merge a release tag `vX.Y.Z` (Path A).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| `php artisan excubia:upgrade` | Runs after the code is on the new release: clears any on-disk config cache first, then `migrate --force` (which writes `legacy_chain_checkpoint` when clearing pre-rc.1 seals), preserves legacy MCP OAuth env opt-outs into Settings, runs `settings:reencrypt`, `audit:seal` / `audit:verify`, the permission and system project sync, and the package checks. `excubia:upgrade-outbound` runs `outbound:reencrypt` and `outbound:check` together before `optimize:clear` and `queue:restart`. The deploy pipeline rebuilds caches and runs Composer and npm separately. `--sync-upstream=vX.Y.Z` merges the official tag first. |
| Docker                        | Pull a newer GHCR image tag and keep the volume (Path C). The container migrates on start.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |

### Laravel Cloud environment cleanup (qiick package RCs)

Save any MCP OAuth or CIMD opt-outs in Settings → Integrations before deploying, or run `php artisan excubia:upgrade --force` with the retired MCP switches still set to preserve their off values. MCP OAuth rc.2 allows Composer and other build and upgrade commands to run with those switches present. It keeps OAuth off and refuses ordinary boots while a retired switch or its cached marker remains.

Remove the retired MCP switches from the Laravel Cloud environment and any `.env`, then clear and rebuild any configuration and route caches built with them before serving traffic.

**Retired variables** (save any off choices in Settings first):

| Variable                                                                                                                                                                                                                                                                                                                                                                           | Replacement                                                                                                                                                                                                    |
| ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `MCP_OAUTH_ENABLED`                                                                                                                                                                                                                                                                                                                                                                | Settings → Integrations → Allow AI clients to connect with OAuth (`excubia:upgrade` carries a `false` opt-out into Settings and audits it when the upgrade command itself can run with the variable still set) |
| `MCP_OAUTH_CIMD_ENABLED`                                                                                                                                                                                                                                                                                                                                                           | Settings → Integrations → Allow Client ID Metadata Documents (same upgrade path)                                                                                                                               |
| `MCP_OAUTH_MIGRATIONS_CLIENT_ORGANISATION_TRIGGER`                                                                                                                                                                                                                                                                                                                                 | `mcp-oauth.migrations.client_organisation_trigger` in product config (only if you published a non-default)                                                                                                     |
| `OIDC_ALLOW_PRIVATE_HOSTS`                                                                                                                                                                                                                                                                                                                                                         | `oidc.http.allow_private_hosts` in `config/oidc.php` (lab / private IdP only)                                                                                                                                  |
| `OIDC_ONLY`, `OIDC_JIT`, `OIDC_SSO_ONLY`, `OIDC_FRONTCHANNEL_LOGOUT`                                                                                                                                                                                                                                                                                                               | Settings → Application / the published `config/oidc.php` literals (package RC no longer reads these env keys)                                                                                                  |
| `OUTBOUND_WEBHOOK_AUTO_DISABLE`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_NO_SUCCESS_DAYS`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_MIN_CONSECUTIVE_FAILURES`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_NOTIFY_OWNER`, `OUTBOUND_WEBHOOK_RESPECT_RETRY_AFTER`, `OUTBOUND_WEBHOOK_RETRY_PRESET`, `OUTBOUND_WEBHOOK_RETRY_JITTER`, `OUTBOUND_WEBHOOK_TIMEOUT_SECONDS`, `OUTBOUND_WEBHOOK_DEFAULT_MAX_CONCURRENCY` | Literals in `config/outbound.php`                                                                                                                                                                              |

**No longer read** (safe to delete; they do nothing or are ignored):

| Variable                                                                                                                                                                | Replacement                                                                                       |
| ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------- |
| `HTTP_BASICS_HSTS_MAX_AGE_SECONDS`, `HTTP_BASICS_CSP_PROFILE`, `HTTP_BASICS_CSP`, `HTTP_BASICS_CSP_REPORT_ONLY`, `HTTP_BASICS_CSP_MODE`, `HTTP_BASICS_SECURITY_ENABLED` | Literals in `config/http-basics.php` (HSTS default `31536000`; set `0` when the proxy sends HSTS) |
| `EXCUBIA_HSTS_MAX_AGE`, `EXCUBIA_MCP_ENABLED`                                                                                                                           | HSTS in `config/http-basics.php`; MCP availability through Settings / routes                      |

Before upgrading a database that already sealed activity rows on develop, run `php artisan audit:verify` on that build and keep the output. The rc.1 migration clears incomplete pre-rc.1 seals and writes a `legacy_chain_checkpoint` audit row with those head hashes (so a migrate-only path such as the Docker entrypoint keeps them). `excubia:upgrade` then reseals under the keyed chain (`audit.chain.keyed` package default) and fails if `audit:verify` does not pass. Confirm production has no anonymised / erasure activity rows that would need separate digest handling, and no `webhook_endpoint_secrets.is_legacy_raw = 1` rows (rc.1 expects `whsec_` secrets).

After upgrade, run `php artisan mcp-oauth:check`, `php artisan audit:check`, `php artisan audit:verify` and `php artisan settings:verify`.

### Database migrations

**Before `1.0.0`** (the betas) a release may edit a table's `create_` migration instead of adding a new one (qiick decision of 2026-11-20). Its release notes say so, and such a release cannot upgrade the database of the one before: `excubia:upgrade` and the Docker start stop at the first changed table ("table already exists"). Adopting `qiick/laravel-settings` is the same class of change (**requires a fresh database**): there is no converter from the previous `settings` shape, and `excubia:upgrade` refuses with a clear error when it finds the old table with rows. For that release, back up, note the settings you will re-enter (SSO, Slack, Telegram, alert webhook), and start on a new empty database (SQLite: move the old file away; MySQL or PostgreSQL: a new database). `migrate:fresh` refuses to run with `APP_ENV=production`.

From **`1.0.0`** on, migrations are **forward-only**: a released migration is never edited, renamed or deleted, and every schema change ships as a new migration. Every release then upgrades the database of the one before in place, with your data:

1. **Back up first** ([Backups](#backups)): the database and the `APP_KEY`. A migration cannot be rolled back on a production database without that backup.
2. Run the migrations: `php artisan excubia:upgrade --force` runs `php artisan migrate --force` for you (`--force` because `APP_ENV` is `production`). Docker runs them when the `app` container starts. Never `migrate:fresh` or `migrate:refresh` on an install you keep: they drop every table.
3. Check that nothing is left: `php artisan migrate:status` lists no `Pending` migration. `excubia:upgrade` runs the qiick packages' deploy checks (`access:check`, `api-keys:check`, `oidc:check`, `http-basics:check`, `audit:check`, `settings:check`, `ai-conversations:check`, `mcp-oauth:check`) and then `excubia:upgrade-outbound`. A custom deploy pipeline runs the same commands in that order after `migrate`. Follow the [outbound cutover steps](../UPGRADING.md#webhook-encryption) when upgrading from Outbound rc.5.

Upgrading one release at a time, in order, is the safest path. CI fails a pull request that changes a released migration (the `migrations-frozen` check), and the `Install and upgrade` job upgrades the previous release's database to the new code.

### Path A: Git tag (recommended)

**You cloned `qiick-io/excubia-app`:**

```bash
php artisan down
git fetch --tags origin
git checkout v1.0.1   # the release you want
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan excubia:upgrade --force
# Deploy pipeline only: rebuild caches with the same process APP_ENV as runtime (see docs/runbooks/deploy.md).
php artisan optimize
php artisan up
```

**Your own repository (recommended when you customise the app or deploy from your own repo):** start from a **clone at a release tag** and push it to your own private repository. Keep `qiick-io/excubia-app` as `upstream`, so every release is a normal merge. A GitHub fork of a public repository can't be private, so clone and push instead of forking:

```bash
git clone --branch v1.0.0 https://github.com/qiick-io/excubia-app.git excubia
cd excubia
git switch -c main
git remote rename origin upstream
git remote add origin git@github.com:you/excubia.git   # your private repository
git push -u origin main
```

To upgrade, merge the release tag, then run the same `composer`, `npm` and `excubia:upgrade` steps:

```bash
git fetch --tags upstream
git merge v1.0.1   # resolve conflicts if you changed app code
```

**You used create-project and pushed to your own repository:** that tree is a new root commit that shares no history with upstream, so a plain `git merge` stops with `refusing to merge unrelated histories` (and `--allow-unrelated-histories` alone turns every file both sides changed into a conflict). Link the histories once at the release you installed, which changes no file, then merge as above. [Assisted sync](#assisted-sync---sync-upstream) does this for you on the first sync.

```bash
git remote add upstream https://github.com/qiick-io/excubia-app.git   # once
git fetch --tags upstream
git merge -s ours --allow-unrelated-histories -m "chore: link upstream history at v1.0.0" v1.0.0   # once: the version you installed
git merge v1.0.1
```

### Assisted sync (`--sync-upstream`)

Opt-in: plain `excubia:upgrade` never pulls code. With `--sync-upstream=vX.Y.Z` the command:

1. needs a git working tree, clean unless `--force`;
2. adds the remote `upstream` → `https://github.com/qiick-io/excubia-app.git` if missing, fetches the tags and checks the tag exists;
3. on the first sync of a create-project install, when `HEAD` and the tag share no history (`git merge-base` finds nothing), it links the histories at the tag of the installed version (`version` in `composer.json`, as **Settings → System** shows it) with `git merge -s ours --allow-unrelated-histories -m "chore: link upstream history at vA.B.C" vA.B.C`. That commit changes no file and records the release your tree came from as the common ancestor, so this merge and every later one is a normal three-way merge. When the installed version can't be read or has no upstream tag, it stops before merging and tells you to run that command by hand with the release you installed, or to start from a clone (Path A);
4. lists the files that change (`git diff --name-status HEAD vX.Y.Z`, or from the installed tag when it links); with `--dry-run` it shows the linking step and that list and stops here, linking and merging nothing;
5. asks for confirmation (skip it with `--yes`), links the histories if needed, merges the tag (`git merge --no-edit`) and stops on a conflict, before migrating;
6. then runs the usual upgrade steps.

```bash
php artisan excubia:upgrade --sync-upstream=v1.0.1 --dry-run   # preview only
php artisan excubia:upgrade --sync-upstream=v1.0.1             # merge, then upgrade
```

It may overwrite files you changed: on a heavily customised tree, merge by hand (Path A). It still runs no `composer` or `npm`: install the dependencies after the merge, before `excubia:upgrade`.

### Path B: replace the tree

If the site is not under git: back up, `composer create-project --no-dev qiick/excubia-app:1.0.1 /tmp/excubia-new`, copy `.env` (and `storage/` if it is not on a shared path) into it, run `php artisan excubia:upgrade --force` there with the same database, then switch the web root. `composer update` never refreshes the application code.

### Path C: Docker

Keep the volume, pin the new tag and recreate the containers:

```bash
docker pull ghcr.io/qiick-io/excubia-app:1.0.1
docker compose up -d   # with the image set to ghcr.io/qiick-io/excubia-app:1.0.1
```

The `app` container migrates and seeds on start. Building from source instead: `git checkout v1.0.1 && docker compose up -d --build`.

### Smoke checklist

- [ ] `GET /health/ready` answers 200
- [ ] Sign in and open the dashboard and one project
- [ ] Settings → System: the scheduler and the queue worker beat, the last pushes are recent

### Good to know

- **Monitored projects** do not need to upgrade with the app: it accepts reports, runtime and exception pushes from every excubia-core 1.x and stores runtime types it does not know yet (see [compatibility.md](./compatibility.md)). Upgrade excubia-core in the projects when you want the newer checks.
- **Rollback:** restore the backup taken before the upgrade and run the previous version.

## Excubia watches itself

The **Excubia** system project runs the `qiick/excubia-core` checks on this install every day, with no push token: the report is built and stored locally. Only package names and versions leave the server, as for any project. It cannot be deleted or renamed. Disable it in its drawer to stop the checks. Everyone with access to projects sees it; an admin can set its **Visibility** to _Admins only_, since the instance's own findings can be sensitive.

It also records this install's own runtime and exceptions: excubia-core's collectors run on the app, and `excubia:system-telemetry` moves them to the system project, with no push token or HTTP call. It is on by default; an administrator turns it off in **Settings → Performance → Self-monitoring** (`can-manage-project-settings`, recorded in the activity log). Saving restarts the queue workers, so they follow the switch.

**Runtime types.** By default the system project records every runtime type the installed `qiick/excubia-core` collects and this app stores (requests, slow queries, jobs, scheduled tasks, outgoing HTTP, memory, queue wait, mail, notifications, log levels, deprecations, duplicate queries, Artisan commands, server, live health and the newer types of the core), with `cache` sampled at one event in ten. Types of packages this install does not use (Octane, Reverb, Cashier, Scout, Pennant) simply stay empty. To choose them, list their `excubia.json` keys in `.env`, for example:

```dotenv
EXCUBIA_SELF_MONITORING_TYPES=requests,slowQueries,jobs,scheduler,outgoingHttp,queueWait,server,health
```

`all` turns on every available type. The setting lives in `.env`, not in the shipped `resources/excubia/self-monitoring.json`, so `git pull`, `excubia:upgrade --sync-upstream` and a new Docker image keep it; run `php artisan config:clear` (or `optimize`) after a change when the config is cached. **Settings → System → [Self-monitoring](#self-monitoring)** shows which types are on.

Every 15 minutes (`EXCUBIA_BACKGROUND_INTERVAL_MINUTES`) `excubia:system-telemetry` also takes this machine's `server` sample (CPU, memory, disk) and, at most once a minute, the `health` samples of the core's local checks (database, cache, storage, disk, queue, scheduler, Redis), as `excubia:push-runtime` does in a monitored project, so the system project has a **Servers** row and the **Live health** card. The server is named by `EXCUBIA_SERVER_NAME`, else a hashed id.

## Version and build ID

The sidebar shows the installed version and, after it, the build ID: `v1.0.0 · 3f9c2ab`. A commit SHA is shortened to seven characters and links to the commit on GitHub. The build ID comes from the first of these that has one; it never depends on a hosting platform:

1. **`APP_BUILD`**, set by whatever deploys the app: a commit SHA or any build label. Run `php artisan config:cache` after changing it, as for any setting. Examples:
    - GitHub Actions or any CI: export `APP_BUILD=${{ github.sha }}` (or `$CI_COMMIT_SHA`) into the environment the app runs with.
    - Docker: the image declares `ARG APP_BUILD`, and the published images get the commit they were built from; build with `docker build --build-arg APP_BUILD=$(git rev-parse HEAD) .`.
    - Forge, Ploi or Envoyer deploy script, before `php artisan config:cache`: `sed -i '/^APP_BUILD=/d' .env && echo "APP_BUILD=$(git rev-parse HEAD)" >> .env` (replaces the value of the previous deploy instead of adding a line each time).
2. **The commit recorded at build time.** After every `composer install` (and `composer dump-autoload`) with scripts enabled, Composer runs `php artisan excubia:record-build`, which writes the commit and the build time to `bootstrap/cache/build.json` when the app is the root of a git checkout and the `git` binary is available during the build. A host that builds from the repository (Laravel Cloud, Forge, a server with `git pull`) then shows it with no extra step, even when it removes `.git` before the app runs. Outside a git checkout it records nothing and tries to remove a stamp from an earlier build (it warns if it cannot); on any other git error it keeps the existing stamp. It never fails the install.

Hosting platforms' own variables are never required. With neither source (for example a Docker image built without `--build-arg APP_BUILD`), the sidebar shows only the version. A SHA links to the commit in `qiick-io/excubia-app`; on a fork, set `APP_BUILD` to a label if that link would be wrong.

The version itself is the `version` of `composer.json`, set by the release.

## System page

**Settings → System** shows the health of this install. Super-admins see it; give other roles the `can-show-system` permission. Each item links to its section below.

### Scheduler heartbeat

The scheduler runs `excubia:heartbeat` every `EXCUBIA_BACKGROUND_INTERVAL_MINUTES` (15). No run in that interval plus 4 minutes means the scheduler stopped: check the cron entry or `php artisan schedule:work` (Docker: the `scheduler` service, `docker compose ps`). See [Scheduler and queue](#scheduler-and-queue).

### Queue worker

The scheduler queues a heartbeat job every `EXCUBIA_BACKGROUND_INTERVAL_MINUTES` (15); a worker that runs it is alive. No run in that interval plus 4 minutes while the scheduler runs means no worker: start `php artisan queue:work` (Docker: the `queue` service), or set `EXCUBIA_QUEUE_RUNNER=scheduler` or `QUEUE_CONNECTION=sync`. The status is unknown while the scheduler is down. After a deploy, `php artisan queue:restart`. Pending jobs are the default queue's backlog; failed jobs are retried or deleted under **Settings → Jobs**.

### Pushes per project

The last report, runtime and exceptions push of each enabled project; the item's status covers every project you may see. The project lists of this page load 25 at a time: the load button in the header shows how many are loaded and loads the rest. A report older than **Stale after** (**Settings → Project**) or runtime older than two push intervals (`EXCUBIA_PUSH_INTERVAL_MINUTES`, so 30 minutes) is highlighted. In the project, check that its scheduler runs `excubia:push` (daily) and, for runtime, `excubia:push-runtime` (scheduled by excubia-core), and that `EXCUBIA_APP_URL` and `EXCUBIA_APP_TOKEN` are set. Exceptions are only pushed when there are some.

If the push exits with status `2` and `EXCUBIA_APP_TOKEN` is set, check that `EXCUBIA_APP_URL` is non-blank in the same environment as the token. Check the CI job or scheduler environment if that is where the push runs.

### Ingest rejections

Pushes the app answered with a 4xx in the last 24 hours, per endpoint and reason, and below them the projects whose accepted token sent them. Only the endpoint, the status, the reason and, once the token is known, the project are kept, never the body, the token or a value. The project page shows its own rejections of the last 24 hours on the overview.

- `token` (401): missing, unknown or revoked token. Rotate the token in the project's drawer and update `EXCUBIA_APP_TOKEN` in the project.
- `disabled` (403): the project is disabled in Excubia. Enable it in its drawer.
- `too_large` (413): the body is above `EXCUBIA_PUSH_MAX_KILOBYTES`. Raise it, or push runtime more often.
- `throttled` (429): more than `EXCUBIA_PUSH_REQUESTS_PER_MINUTE` pushes per minute for one token.
- A field name (422): the push does not match the schema, usually a core that is too old or too new. See [compatibility.md](./compatibility.md).

Below the table, apart from the rejections, the System page lists projects whose last applied schedule has ambiguous task ids: the report was accepted, but its schedule lists different tasks under the same task id (the same name and expression, such as two unnamed `Schedule::call` closures with different timezones or environments). Excubia does not judge those tasks as late or failed until each one has an explicit name (`->name()` or `->description()`). Identical repeats are one task and raise no warning. The project overview shows the same warning, as long as the last report with a schedule has the ambiguity.

### Unknown runtime types

Runtime entries of types this app does not know yet, sent by a newer excubia-core, are skipped on store (the rest of the push is kept). Upgrade the app to see them, or turn the type off in the project's `excubia.json`.

### Alert delivery failures

Alerts of the last 24 hours that a channel failed to deliver. Check the channel under **Settings → Integrations** with **Send test**, and that a queue worker runs. The project's **Alerts** tab has the full history.

### Runtime rollups

The dashboard totals read hourly rollups. When runtime from before the rollups is stored, run `php artisan excubia:backfill-runtime-rollups` once (Docker: `docker compose exec app php artisan excubia:backfill-runtime-rollups`).

### Self-monitoring

The runtime types the system project records ([Excubia watches itself](#excubia-watches-itself)): the defaults of the installed excubia-core, or the list in `EXCUBIA_SELF_MONITORING_TYPES`. A name in that variable that matches no type is a warning: check its spelling against the `excubia.json` keys (`queueWait`, `notifications`, `logLevels`), or upgrade the app when the type is newer than it.

### Example admin account

Outside `local` and `testing`, an error when the user `superadmin@example.com` exists with the password `password` (the development seeder's account of earlier `.env.example` files, for example after `migrate --seed` on a server), a warning when that user exists with another password. Log in as another super-admin and delete it under **Users**, or sign in to the existing account and change its email and password under **Settings → Profile** and **Settings → Security**. If no super-admin can sign in, follow [Recover super-admin access](#recover-super-admin-access).

### Version and compatibility

The app version, the excubia-core installed in the app, and the core constraint and protocol version the app accepts from projects. See [compatibility.md](./compatibility.md) and [Upgrades](#upgrades).

## MCP server (optional)

Remote MCP OAuth is on by default. Copy the MCP URL in **Settings → Integrations → AI clients**. Clients can also use an owned personal API key with the appropriate tool scopes. See [MCP setup, tools and limits](mcp.md).

## AI assistant (optional)

Off by default. To turn it on, run a model with [Ollama](https://ollama.com), add it to `.env`, then switch on **Turn on the AI assistant** in **Settings → AI → Models** (`can-manage-project-settings`, recorded in the activity log):

```dotenv
OLLAMA_URL=http://localhost:11434
OLLAMA_MODEL=qwen3.5:4b
```

Pick a model that supports tool calling. For an OpenAI-compatible local server such as LM Studio, set `AI_DEFAULT_PROVIDER=local`, `LOCAL_AI_URL` and `LOCAL_AI_MODEL` instead. Users with the `can-use-ai` permission (admin and super-admin by default) see **Assistant** in the sidebar. To use a cloud provider, set `AI_DEFAULT_PROVIDER` and that provider's key (see `config/ai.php`); the questions and the report data its tools read then leave your server (never push tokens, user data or file paths).

### Write tools and Settings → AI

Besides its read tools, the assistant has reversible write tools (#320), **on by default**: it can resolve, ignore or reopen exception groups, assign exceptions and findings, dismiss, snooze or restore findings, mute or unmute alert events, open or close maintenance windows (also those opened by others), and refresh the system report. It never deletes anything and never touches tokens, users, roles or settings. Each tool acts with the asking user's permissions and projects, exactly as the buttons in the UI do.

- **Approval:** every write call waits under the answer for **Approve** or **Reject**. Ticking "Don't ask again for these tools in this chat" before approving lets those tools run without asking for the rest of that conversation.
- **No global write switch:** in the assistant every write waits for the user's approval; over MCP it needs a key with the tool's resource write scope, which only a creator whose role allows that write can grant. To keep writes off, untick the write tools in Settings → AI → Tools.
- **Settings → AI → Tools** (`can-manage-project-settings`) lists every tool with its kind (read or write); untick a tool to turn it off for the assistant and MCP. A tool added by an upgrade is on until you untick it.
- **Audit:** every tool call is in the activity log (`ai`, "AI tool", with `surface: assistant` or `mcp`, the tool, the arguments and the outcome), every approval decision as "AI tool approval", and the change itself as if it was made in the UI.
