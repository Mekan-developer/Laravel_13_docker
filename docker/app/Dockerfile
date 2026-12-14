# ==========================================
# ЭТАП 1: PHP-зависимости (vendor)
# ==========================================
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts

# ==========================================
# ЭТАП 2: Сборка assets
# PHP + Node: плагин Wayfinder во время `npm run build`
# вызывает `php artisan wayfinder:generate`
# ==========================================
FROM php:8.4-cli-bookworm AS assets

COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

# ==========================================
# ЭТАП 3: PHP-FPM
# ==========================================
FROM php:8.4-fpm-bookworm AS app
WORKDIR /var/www/project

RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libzip-dev \
    libicu-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j$(nproc) \
    pdo_pgsql \
    gd \
    zip \
    intl \
    bcmath \
    opcache \
    pcntl \
 && rm -rf /var/lib/apt/lists/*
RUN pecl install redis && docker-php-ext-enable redis

# Продакшен-настройки PHP (display_errors=Off и т.п.) + OPcache
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && { \
    echo 'opcache.enable=1'; \
    echo 'opcache.memory_consumption=256'; \
    echo 'opcache.interned_strings_buffer=16'; \
    echo 'opcache.max_accelerated_files=20000'; \
    echo 'opcache.validate_timestamps=0'; \
} > "$PHP_INI_DIR/conf.d/opcache-prod.ini"

COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build

RUN chown -R www-data:www-data storage bootstrap/cache \
 && chmod -R 775 storage bootstrap/cache

# sed убирает CRLF, если файл попал в контекст сборки с Windows-переводами строк
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh \
 && chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["entrypoint.sh"]
EXPOSE 9000
CMD ["php-fpm"]

# ==========================================
# ЭТАП 4: Nginx со статикой
# ==========================================
FROM nginx:alpine AS nginx
COPY docker/nginx/conf.d/default.conf /etc/nginx/conf.d/default.conf
COPY --from=assets /app/public /var/www/project/public
RUN ln -sfn /var/www/project/storage/app/public /var/www/project/public/storage
