#!/bin/sh
# IaCMan CE entrypoint. Every step must succeed: there is no `|| true` here, a failed
# step stops the container instead of starting an application in a half-prepared state.
set -e

cd /app

if [ -z "${APP_KEY:-}" ]; then
    echo "APP_KEY is not set: the application cannot encrypt sessions without it." >&2
    echo "Generate one and put it in your .env:" >&2
    echo "    echo \"APP_KEY=base64:\$(openssl rand -base64 32)\"" >&2
    exit 1
fi

# Only the web process prepares the application; the scheduler and one-off commands reuse
# the same image and must not race the migrations.
if [ "$1" = "frankenphp" ]; then
    attempt=0
    until php -r 'new PDO("pgsql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT") ?: "5432").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));' 2> /dev/null; do
        attempt=$((attempt + 1))
        if [ "$attempt" -ge 30 ]; then
            echo "The database is unreachable (DB_HOST=${DB_HOST:-unset}) after 60 seconds." >&2
            exit 1
        fi
        sleep 2
    done

    php artisan migrate --force

    # No config:cache: integration secrets are read from the environment at run time and
    # must never land in bootstrap/cache/config.php.
    php artisan route:cache
    php artisan view:cache
    php artisan filament:optimize
fi

exec "$@"
