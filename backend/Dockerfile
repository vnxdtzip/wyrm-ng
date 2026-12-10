#
# Residential Gateway — backend (Laravel, PHP-FPM) + admin panel assets
#
#   docker build --target app  -t rg-backend .       # PHP-FPM (API, panel, scheduler)
#   docker build --target web  -t rg-backend-web .   # nginx with the public files
#   docker build --target test -t rg-backend-test .  # PHPUnit suite

# ---------------------------------------------------------------------------
# assets: compiles the admin panel (Vue + Tailwind) into public/build
# ---------------------------------------------------------------------------
FROM node:24-alpine AS assets

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
RUN npm run build

# ---------------------------------------------------------------------------
# base: PHP-FPM + extensions + Composer
# ---------------------------------------------------------------------------
FROM php:8.4-fpm-alpine AS base

RUN apk add --no-cache postgresql-libs icu-libs \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev icu-dev linux-headers \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl opcache pcntl \
 && pecl install redis \
 && docker-php-ext-enable redis \
 && apk del .build-deps \
 && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /var/www/html

# ---------------------------------------------------------------------------
# test: dev dependencies, runs the PHPUnit suite (used to check PostgreSQL)
# ---------------------------------------------------------------------------
FROM base AS test

COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY . .
RUN composer dump-autoload --optimize \
 && cp -n .env.example .env \
 && php artisan key:generate --force

CMD ["php", "artisan", "test"]

# ---------------------------------------------------------------------------
# app: production image (PHP-FPM)
# ---------------------------------------------------------------------------
FROM base AS app

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY . .
# The Vite manifest is read by PHP (@vite) to emit the asset URLs.
COPY --from=assets /app/public/build ./public/build
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
 && php artisan package:discover --ansi \
 && chown -R www-data:www-data storage bootstrap/cache

USER www-data

EXPOSE 9000
CMD ["php-fpm"]

# ---------------------------------------------------------------------------
# web: nginx serving public/ (compiled panel assets) and proxying PHP to "app"
# ---------------------------------------------------------------------------
FROM nginx:1.27-alpine AS web

COPY --from=app /var/www/html/public /var/www/html/public
