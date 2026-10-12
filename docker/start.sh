#!/bin/sh
# Container start-up for Render. Runs every time the service starts or wakes up.
set -e
cd /var/www/html

export PORT="${PORT:-10000}"

if [ -z "${APP_KEY:-}" ]; then
    echo "APP_KEY is not set. Generate one with: php artisan key:generate --show" >&2
    exit 1
fi

# Managed MySQL (Aiven, ...) requires an encrypted connection. Paste the
# provider's CA certificate (PEM text) into DB_SSL_CA_PEM and it is written to a
# file for PHP. "%b" also accepts a PEM pasted on one line with literal \n.
if [ -n "${DB_SSL_CA_PEM:-}" ]; then
    printf '%b\n' "$DB_SSL_CA_PEM" > /etc/ssl/db-ca.pem
    export MYSQL_ATTR_SSL_CA=/etc/ssl/db-ca.pem
fi

# Build the caches now, while this container can see the real environment
php artisan config:cache
php artisan route:cache
php artisan event:cache
php artisan view:cache

# Create/upgrade the database tables. A sleeping managed database may need a
# moment to wake up, so try a few times before giving up.
attempt=0
until php artisan migrate --force; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 5 ]; then
        echo "Database not reachable after ${attempt} attempts - giving up" >&2
        exit 1
    fi
    echo "Database not ready (attempt ${attempt}/5), retrying in 10 seconds..." >&2
    sleep 10
done

# artisan ran as root; the web server runs as www-data
chown -R www-data:www-data storage bootstrap/cache

exec apache2-foreground
