# syntax=docker/dockerfile:1

# ---------- Application (PHP-FPM, file d'attente et planificateur) ----------
FROM php:8.4-fpm-alpine AS app

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apk add --no-cache tzdata \
 && install-php-extensions pdo_mysql gd zip opcache pcntl

WORKDIR /var/www/html

# Dépendances d'abord : cette couche n'est reconstruite que si composer.json ou composer.lock changent
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .

RUN composer dump-autoload --optimize --no-dev \
 && php artisan package:discover --ansi \
 && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/dompdf bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-eden.ini
COPY docker/php/fpm.conf /usr/local/etc/php-fpm.d/zz-eden.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh

# Évite qu'un fichier enregistré sous Windows (fins de ligne CRLF) empêche le script de démarrer
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh && chmod +x /usr/local/bin/entrypoint.sh

USER www-data
ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]

# ---------- Serveur web ----------
FROM nginx:alpine AS web

COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html/public /var/www/html/public