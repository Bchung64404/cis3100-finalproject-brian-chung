FROM php:8.2-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_mysql pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www
COPY docker/php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
RUN mkdir -p /var/www/storage/uploads \
    && chown www-data:www-data /var/www/storage/uploads \
    && chmod 0700 /var/www/storage/uploads
COPY www/ /var/www/html/
COPY database/ /var/www/database/
COPY scripts/ /var/www/scripts/

CMD ["sh", "-c", "php /var/www/scripts/migrate.php --check && exec php-fpm"]
