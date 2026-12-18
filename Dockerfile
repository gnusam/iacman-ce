# IaCMan CE: application image (FrankenPHP serves Laravel from public/).
#
# Stages: `base` carries the PHP extensions and composer (the dev compose targets it and
# bind-mounts the source over /app); `build` installs the dependencies; `production` is
# the image to ship, and the last stage so that a plain `docker build` produces it.
FROM dunglas/frankenphp:1-php8.4-bookworm AS base

# intl is required by Filament v5; pdo_pgsql/pgsql for PostgreSQL; gd for image handling.
# No sqlsrv and no pdo_mysql: an extension that needs them ships its own derived image.
RUN install-php-extensions \
    intl \
    pdo_pgsql \
    pgsql \
    gd \
    zip \
    bcmath \
    opcache \
    pcntl

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Shared by the dev and production images: no call arguments in stack traces.
COPY docker/php/iacman.ini /usr/local/etc/php/conf.d/zz-iacman.ini

WORKDIR /app

# Dependencies first so a source change does not reinstall them. Nothing on this path may
# swallow an error (no `|| true`): a failed `composer install` must fail the build, never
# yield an image without vendor/ that still answers HTTP 200 with a fatal error in the body.
FROM base AS build
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader \
    && test -f vendor/laravel/framework/composer.json
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-interaction \
    && test -f vendor/autoload.php \
    && mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache

# composer stays in the final image: a derived image adds a package with `composer require`.
FROM base AS production
ENV APP_ENV=production \
    APP_DEBUG=false \
    SERVER_NAME=:80 \
    LOG_STACK=daily,stderr
COPY --from=build /app /app
COPY docker/entrypoint.sh /usr/local/bin/iacman-entrypoint
# The application runs as iacman, who can write only its storage, its caches and Caddy's state;
# the code stays root's. The frankenphp binary of the base image can bind port 80 without root.
# A derived image switches to root for its own steps and back to iacman (examples/extend).
RUN chmod +x /usr/local/bin/iacman-entrypoint \
    && useradd --system --user-group --uid 1000 --home-dir /app --no-create-home --shell /usr/sbin/nologin iacman \
    && chown -R iacman:iacman /app/storage /app/bootstrap/cache /data/caddy /config/caddy
USER iacman
HEALTHCHECK --interval=10s --timeout=5s --start-period=60s --retries=6 \
    CMD curl -fsS http://localhost/up > /dev/null || exit 1
ENTRYPOINT ["iacman-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
