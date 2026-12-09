#!/bin/sh
# Start script for the production image (Dockerfile.ci).
#
# The framework caches are built here, not in the Dockerfile, because they bake the environment
# into bootstrap/cache and Render injects its environment variables only when the container starts.
# A change to an environment variable therefore needs a redeploy (a restart is enough).

cd /var/www/html || exit 1

# Without these caches the API still works, only slower, so a failed cache must not keep the
# container from serving requests. The warning goes to the container log.
if ! php artisan optimize || ! php artisan filament:optimize; then
    echo "WARNING: framework caching failed; starting without a complete cache." >&2
fi

# The caches were written as root, but Apache runs as www-data and writes compiled views itself.
chown -R www-data:www-data bootstrap/cache storage/framework/views 2>/dev/null || true

exec apache2-foreground
