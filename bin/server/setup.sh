#!/usr/bin/env bash
# Sets up Wais Ticket on a fresh Ubuntu 24.04 server. Run it once.
#
#   1. Point your domain at the server.
#   2. Copy this project to /var/www/wais-ticket on it (leave out .env, vendor and storage).
#   3. sudo /var/www/wais-ticket/bin/server/setup.sh tickets.example.com you@example.com
#
# The email address is for Let's Encrypt, which warns you if the certificate can't renew.
set -euo pipefail

DOMAIN="${1:-}"
EMAIL="${2:-}"
APP=/var/www/wais-ticket

[[ $EUID -eq 0 ]] || { echo "Run this with sudo."; exit 1; }
[[ $DOMAIN =~ ^[a-z0-9.-]+\.[a-z]{2,}$ && $EMAIL == *@* ]] || { echo "Usage: sudo $0 tickets.example.com you@example.com"; exit 1; }
[[ -f $APP/artisan ]] || { echo "Copy the project to $APP first."; exit 1; }
[[ ! -f $APP/.env ]] || { echo "$APP/.env already exists, so this server looks set up. Use update.sh instead."; exit 1; }

as_app() { sudo -u www-data -H env HOME=/tmp "$@"; }

echo "== Installing software"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -yq nginx mysql-server composer unzip certbot python3-certbot-nginx ufw \
    php8.3-{fpm,cli,mysql,mbstring,xml,curl,zip,intl,bcmath}

echo "== Firewall"
ufw allow OpenSSH
ufw allow 'Nginx Full'
ufw --force enable

echo "== Database"
DB_PASSWORD=$(openssl rand -hex 24)
mysql <<SQL
CREATE DATABASE IF NOT EXISTS wais_ticket CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'wais'@'localhost';
ALTER USER 'wais'@'localhost' IDENTIFIED BY '$DB_PASSWORD';
GRANT ALL ON wais_ticket.* TO 'wais'@'localhost';
SQL

echo "== Application"
install -d -o www-data -g www-data -m 700 /var/backups/wais-ticket
cp "$APP/.env.example" "$APP/.env"
set_env() {
    sed -i -E "/^#? ?$1=/d" "$APP/.env"
    printf '%s=%s\n' "$1" "$2" >> "$APP/.env"
}
set_env APP_ENV production
set_env APP_DEBUG false
set_env APP_URL "https://$DOMAIN"
set_env LOG_STACK daily
set_env LOG_LEVEL warning
set_env SESSION_SECURE_COOKIE true
set_env DB_CONNECTION mysql
set_env DB_HOST localhost
set_env DB_DATABASE wais_ticket
set_env DB_USERNAME wais
set_env DB_PASSWORD "$DB_PASSWORD"
set_env BROADCAST_CONNECTION reverb
set_env REVERB_APP_ID wais-ticket
set_env REVERB_APP_KEY "$(openssl rand -hex 12)"
set_env REVERB_APP_SECRET "$(openssl rand -hex 24)"
set_env BACKUP_PATH /var/backups/wais-ticket
set_env BACKUP_PASSWORD "$(openssl rand -hex 24)"
mkdir -p "$APP"/storage/{app/private,app/public,framework/{cache/data,sessions,views},logs} "$APP/bootstrap/cache"
chown -R www-data:www-data "$APP"
chmod 600 "$APP/.env"
cd "$APP"
as_app composer install --no-dev --optimize-autoloader --no-interaction
as_app php artisan key:generate --force
as_app php artisan migrate --force
as_app php artisan db:seed --class=BaseSeeder --force
as_app php artisan storage:link
as_app php artisan optimize

echo "== Web server"
printf 'upload_max_filesize=12M\npost_max_size=130M\nmemory_limit=256M\nexpose_php=0\n' > /etc/php/8.3/fpm/conf.d/99-wais.ini
cat > /etc/nginx/sites-available/wais-ticket <<NGINX
server {
    listen 80;
    server_name $DOMAIN;
    root $APP/public;
    index index.php;
    charset utf-8;
    client_max_body_size 130M;
    server_tokens off;

    add_header X-Frame-Options SAMEORIGIN always;
    add_header X-Content-Type-Options nosniff always;
    add_header Referrer-Policy same-origin always;

    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    # Live messages.
    location /app/ {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Host \$http_host;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "Upgrade";
        proxy_read_timeout 120s;
    }
    location ~ ^/index\.php(/|\$) {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_read_timeout 120;
    }
    location ~ \.php\$ { return 404; }
    location ~ /\.(?!well-known) { deny all; }
}
NGINX
ln -sf /etc/nginx/sites-available/wais-ticket /etc/nginx/sites-enabled/wais-ticket
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl restart php8.3-fpm
systemctl reload nginx

echo "== Background work"
service() {
    cat > "/etc/systemd/system/$1.service" <<UNIT
[Unit]
Description=$2
After=network-online.target mysql.service

[Service]
User=www-data
WorkingDirectory=$APP
ExecStart=/usr/bin/php artisan $3
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
UNIT
}
service wais-queue "Wais Ticket background work (emails, LibreNMS)" "queue:work --queue=alerts,default --sleep=2 --timeout=88 --max-time=3600"
# Alerts get their own worker, so a slow LibreNMS server never holds up a message.
service wais-alerts "Wais Ticket alerts" "queue:work --queue=alerts --sleep=1 --timeout=30 --max-time=3600"
service wais-live "Wais Ticket live messages" "reverb:start"
echo "* * * * * www-data cd $APP && /usr/bin/php artisan schedule:run >/dev/null 2>&1" > /etc/cron.d/wais-ticket
systemctl daemon-reload
systemctl enable --now wais-queue wais-alerts wais-live

echo "== HTTPS certificate"
certbot --nginx -d "$DOMAIN" -m "$EMAIL" --agree-tos --non-interactive --redirect --hsts

cat <<DONE

Done. Three things left:

1. Create your admin account:
     cd $APP && sudo -u www-data php artisan people:create-admin

2. Save APP_KEY and BACKUP_PASSWORD from $APP/.env in your password vault.
   Without them, a backup can't be opened and saved LibreNMS tokens can't be read.

3. Add your email settings (MAIL_ and IMAP_) to $APP/.env, then run:
     cd $APP && sudo -u www-data php artisan optimize && sudo systemctl restart wais-queue wais-alerts wais-live

Backups go to /var/backups/wais-ticket every night. Copy them to another machine too.
DONE
