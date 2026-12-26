# Stage 1: Build Vite + Tailwind v4 frontend assets
FROM node:22-slim AS assets
WORKDIR /app
COPY package.json package-lock.json* ./
RUN npm install --ignore-scripts
COPY resources ./resources
COPY public ./public
COPY vite.config.js ./
RUN npm run build

# Stage 2: PHP 8.3 + Apache for Laravel 13
FROM php:8.4-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    libicu-dev libpq-dev libsqlite3-dev libonig-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
       pdo pdo_sqlite pdo_mysql pdo_pgsql mbstring bcmath gd intl zip opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Point Apache to Laravel's /public folder & honor Render's HTTPS proxy header
RUN sed -ri -e 's!/var/www/html!/var/www/html/public!g' \
      /etc/apache2/sites-available/000-default.conf \
      /etc/apache2/apache2.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n    Require all granted\n</Directory>\nSetEnvIf X-Forwarded-Proto "https" HTTPS=on\n' \
      > /etc/apache2/conf-available/laravel.conf \
    && a2enconf laravel

WORKDIR /var/www/html

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY . .
COPY --from=assets /app/public/build ./public/build

RUN composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache database \
    && chown -R www-data:www-data storage bootstrap/cache database

RUN cat <<'EOF' > /usr/local/bin/start-render.sh
#!/usr/bin/env bash
set -e

PORT="${PORT:-10000}"
sed -i "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -i "s/:80/:${PORT}/g" /etc/apache2/sites-available/000-default.conf

if [ -z "${APP_KEY:-}" ]; then
  export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
fi

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
  mkdir -p database
  touch database/database.sqlite
  chown -R www-data:www-data database
fi

php artisan storage:link || true
php artisan migrate --force
php artisan db:seed --force || true
php artisan config:cache
php artisan view:cache

chown -R www-data:www-data storage bootstrap/cache database
exec apache2-foreground
EOF
RUN chmod +x /usr/local/bin/start-render.sh

EXPOSE 10000
CMD ["/usr/local/bin/start-render.sh"]
