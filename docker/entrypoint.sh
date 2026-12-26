#!/bin/sh
# Entrypoint of the Excubia image (#116). Prepares /app/storage, generates and keeps an APP_KEY
# when none is set, migrates the database (only where EXCUBIA_RUN_MIGRATIONS is not "false"),
# removes legacy vector branding, seeds the permissions and the system project, re-encrypts
# webhook data, caches the config and runs the command (the web server by default).
set -eu

cd /app

mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
    storage/framework/views storage/logs

if [ -z "${APP_KEY:-}" ]; then
    # Kept on the volume, so every container and restart uses the same key.
    if [ ! -s storage/app.key ]; then
        php -r 'echo "base64:".base64_encode(random_bytes(32));' > storage/app.key
        chmod 600 storage/app.key
        echo "excubia: generated APP_KEY in storage/app.key (back it up with the database)"
    fi

    APP_KEY="$(cat storage/app.key)"
    export APP_KEY
fi

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ] && [ ! -e "${DB_DATABASE:-/app/storage/database.sqlite}" ]; then
    touch "${DB_DATABASE:-/app/storage/database.sqlite}"
fi

if [ "${EXCUBIA_RUN_MIGRATIONS:-true}" != "false" ]; then
    php artisan config:clear --no-interaction
    php artisan migrate --force --no-interaction
    php artisan excubia:purge-legacy-branding --no-interaction
    php artisan db:seed --class='Database\Seeders\PermissionSeeder' --force --no-interaction
    php artisan db:seed --class='Database\Seeders\SystemProjectSeeder' --force --no-interaction
    # Keep the compatibility setting out of the config cache and running services.
    OUTBOUND_ACCEPT_LEGACY_ENCRYPTION=true php artisan outbound:reencrypt --no-interaction
fi

php artisan optimize --no-interaction > /dev/null

if [ "${1:-}" = "frankenphp" ]; then
    php artisan excubia:check-trusted-proxies --no-interaction || true
fi

if [ "${EXCUBIA_RUN_MIGRATIONS:-true}" != "false" ]; then
    # The qiick packages' deploy checks (UpgradeCommand::PACKAGE_CHECKS), against the config just
    # cached and the migrated schema: a broken config or schema stops the container before it serves.
    php artisan access:check --no-interaction
    php artisan api-keys:check --no-interaction
    php artisan outbound:check --no-interaction
    php artisan oidc:check --no-interaction
    php artisan http-basics:check --no-interaction
    php artisan audit:check --no-interaction
    php artisan settings:check --no-interaction
    php artisan ai-conversations:check --no-interaction
    php artisan mcp-oauth:check --no-interaction
fi

exec "$@"
