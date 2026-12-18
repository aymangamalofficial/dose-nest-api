#!/usr/bin/env bash
set -euo pipefail

mkdir -p /var/www/html/database /var/www/html/storage/logs /var/www/html/storage/ratelimit
chown -R www-data:www-data /var/www/html/database /var/www/html/storage

# Idempotently initialize SQLite schema and seed 3 boxes + 1 device_status row
su -s /bin/sh www-data -c "php /var/www/html/database/init.php"

exec apache2-foreground
