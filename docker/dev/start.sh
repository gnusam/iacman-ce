#!/bin/sh
# Entrypoint command of the development stack. Laravel needs an APP_KEY to encrypt sessions,
# or /admin/login answers 500. The key is generated once, into the .env file that git
# ignores (the source is bind-mounted), so that nothing secret is ever versioned.
set -e

cd /app
touch .env

if ! grep -q '^APP_KEY=.\+' .env; then
    sed -i '/^APP_KEY=/d' .env
    echo "APP_KEY=base64:$(head -c 32 /dev/urandom | base64)" >> .env
fi

# The container runs as root: hand the file to whoever owns the project folder, so that the
# developer can edit it and git never sees a root-owned file.
chown "$(stat -c '%u:%g' /app)" .env

exec frankenphp run --config /etc/frankenphp/Caddyfile --adapter caddyfile
