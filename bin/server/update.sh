#!/usr/bin/env bash
# Run on the server after copying a new version of the code over the old one.
set -euo pipefail

APP=/var/www/wais-ticket
[[ $EUID -eq 0 ]] || { echo "Run this with sudo."; exit 1; }
cd "$APP"
as_app() { sudo -u www-data -H env HOME=/tmp "$@"; }

chown -R www-data:www-data "$APP"
as_app php artisan down --retry=30
trap 'as_app php artisan up' EXIT
as_app composer install --no-dev --optimize-autoloader --no-interaction
# The last point to turn back to if the new version goes wrong.
as_app php artisan backup:run
as_app php artisan migrate --force
as_app php artisan optimize
as_app php artisan filament:upgrade
systemctl restart php8.3-fpm wais-queue wais-alerts wais-live
