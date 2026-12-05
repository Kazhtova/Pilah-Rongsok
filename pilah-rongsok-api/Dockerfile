# syntax=docker/dockerfile:1

############################
# 1. Composer dependencies
############################
FROM composer:2 AS vendor

WORKDIR /app

COPY composer.json composer.lock ./

RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --no-scripts \
        --no-autoloader \
        --ignore-platform-reqs

############################
# 2. Frontend assets (Vite)
############################
FROM node:24-alpine AS assets

WORKDIR /app

COPY package.json ./
RUN npm install --no-audit --no-fund --loglevel=error

COPY vite.config.js ./
COPY resources ./resources

RUN npm run build

############################
# 3. Runtime (Nginx + PHP-FPM)
############################
FROM serversideup/php:8.4-fpm-nginx

USER root

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    PHP_OPCACHE_ENABLE=1 \
    PHP_OPCACHE_ENABLE_CLI=1 \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0 \
    PHP_MEMORY_LIMIT=256M \
    PHP_MAX_EXECUTION_TIME=300 \
    HEALTHCHECK_PATH=/up \
    NGINX_HTTP_PORT=10000

RUN install-php-extensions \
        pdo_pgsql \
        pgsql \
        gd \
        intl \
        zip \
        bcmath \
    && rm -rf /tmp/* /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY --chown=www-data:www-data . .
COPY --from=vendor --chown=www-data:www-data /app/vendor ./vendor
COPY --from=assets --chown=www-data:www-data /app/public/build ./public/build

RUN mkdir -p \
        storage/app/firebase \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && composer check-platform-reqs --no-dev \
    && chown -R www-data:www-data storage bootstrap/cache public/build

COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/app-entrypoint.sh

EXPOSE 10000

ENTRYPOINT ["/usr/local/bin/app-entrypoint.sh"]
CMD ["/init"]