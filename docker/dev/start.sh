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

exec frankenphp run --config /etc/frankenphp/Caddyfile --adapter caddyfile
