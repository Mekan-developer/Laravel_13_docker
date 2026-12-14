#!/bin/sh
set -e

# .env монтируется при запуске, поэтому кэши собираются здесь, а не при сборке образа
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

# app стартует от root (php-fpm сам переключает воркеры на www-data),
# queue и scheduler — сразу от www-data, им chown не нужен и недоступен
if [ "$(id -u)" = "0" ]; then
    chown -R www-data:www-data storage bootstrap/cache
fi

exec "$@"
