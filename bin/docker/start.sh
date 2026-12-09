#!/usr/bin/env bash
# Runs when any of the app's containers starts.
set -euo pipefail
cd /app
export HOME=/tmp

# Reads .env, which only root may open, and keeps the settings ready for PHP.
php artisan optimize > /dev/null
chown -R www-data:www-data bootstrap/cache storage/framework storage/logs
chown www-data:www-data storage/app storage/app/private storage/app/public /backups /updates

if [[ ${1:-} == php-fpm ]]; then
    exec php-fpm8.3 --nodaemonize
fi

# Everything else runs without root's powers.
exec setpriv --reuid=www-data --regid=www-data --init-groups "$@"
