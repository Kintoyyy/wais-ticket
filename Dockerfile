# Two images from one build: "app" runs PHP, "web" serves the site.
FROM ubuntu:24.04 AS app

ENV DEBIAN_FRONTEND=noninteractive
RUN apt-get update -q \
    && apt-get install -yq --no-install-recommends ca-certificates mysql-client tzdata unzip \
        php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-intl php8.3-bcmath php8.3-opcache \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY bin/docker/php.ini /etc/php/8.3/fpm/conf.d/99-wais.ini
COPY bin/docker/php.ini /etc/php/8.3/cli/conf.d/99-wais.ini
COPY bin/docker/fpm.conf /etc/php/8.3/fpm/pool.d/zz-wais.conf

WORKDIR /app
COPY composer.json composer.lock ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress
COPY . .
RUN mkdir -p storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /backups /updates \
    && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --no-dev --optimize --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache /backups /updates \
    && chmod +x bin/docker/start.sh

ENTRYPOINT ["/app/bin/docker/start.sh"]
CMD ["php-fpm"]

# Only its settings: the site's files come from the running app, so updates never restart it.
FROM caddy:2-alpine AS web
COPY bin/docker/Caddyfile /etc/caddy/Caddyfile
