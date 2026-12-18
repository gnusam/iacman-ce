# syntax=docker/dockerfile:1
# A derived image: IaCMan CE plus one extension package, the way a package that is not part of
# the public repository ships. Build it from this folder:
#
#   docker build --build-arg BASE_IMAGE=<your CE image> --tag iacman-extended .
#
# The package here is acme-sample, next to this file and added through a `path` repository.
ARG BASE_IMAGE=iacman:latest
FROM ${BASE_IMAGE}

# The CE image runs as iacman and the code belongs to root: the build steps run as root, and
# the last line hands the image back to iacman.
USER root

# A package that needs a PHP extension installs it first, in its own layer:
#   RUN install-php-extensions sqlsrv pdo_sqlsrv

COPY acme-sample /usr/src/acme-sample

# `composer` stays in the CE image and root may write /app/vendor, so this is a plain composer
# require. The Composer credentials are a BuildKit secret: mounted for this one RUN, never in
# a layer, never in `docker history`. The mount is optional, a public package needs none. The
# cache is switched off so that nothing is left under COMPOSER_HOME either.
#
# A package from a private Composer registry works the same way. Replace the `path`
# repository by the registry and pass the credentials as an auth.json at build time:
#
#   RUN --mount=type=secret,id=composer_auth,target=/run/composer/auth.json \
#       COMPOSER_HOME=/run/composer COMPOSER_CACHE_DIR=/dev/null \
#       composer config repositories.vendor composer https://packages.example.com \
#       && composer require --no-interaction --update-no-dev vendor/iacman-extension
#
#   docker build --secret id=composer_auth,src=auth.json ...
RUN --mount=type=secret,id=composer_auth,required=false,target=/run/composer/auth.json \
    COMPOSER_HOME=/run/composer COMPOSER_CACHE_DIR=/dev/null \
    composer config repositories.acme-sample '{"type": "path", "url": "/usr/src/acme-sample", "options": {"symlink": false}}' \
    && composer require --no-interaction --no-progress --update-no-dev --optimize-autoloader acme/iacman-sample:@dev

# What the steps above wrote into the caches must stay writable by the application.
RUN chown -R iacman:iacman /app/storage /app/bootstrap/cache
USER iacman
