# IaCMan CE: application image (FrankenPHP serves Laravel from public/).
#
# Stage `base` carries the PHP extensions and composer; the dev compose targets it and
# bind-mounts the source over /app.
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

WORKDIR /app
