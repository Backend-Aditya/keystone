#!/bin/sh
# Starts the web server, or the Artisan command given as arguments: "events:relay", for example.
set -e

# Passport refuses keys that others can read, and a mounted file cannot always have the right permissions.
for key in oauth-private.key oauth-public.key; do
    if [ -f "/run/secrets/$key" ]; then
        install -m 600 "/run/secrets/$key" "storage/$key"
    fi
done

# Cached here and not in the image, because the configuration comes from the environment.
php artisan optimize

if [ $# -gt 0 ]; then
    exec php artisan "$@"
fi

exec php artisan octane:frankenphp \
    --host=0.0.0.0 \
    --port=8000 \
    --workers="${OCTANE_WORKERS:-auto}" \
    --max-requests="${OCTANE_MAX_REQUESTS:-500}"
