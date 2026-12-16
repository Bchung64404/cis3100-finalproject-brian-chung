FROM composer:2 AS dependencies
WORKDIR /dependencies
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts

FROM php:8.2-fpm-bookworm AS extensions

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_mysql pdo_pgsql bcmath

FROM php:8.2-fpm-bookworm AS runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq5 \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/*
COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

WORKDIR /var/www
COPY --from=dependencies /dependencies/vendor/ /var/www/vendor/
COPY docker/php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
COPY docker/php/fpm.conf /usr/local/etc/php-fpm-rootless.conf
RUN mkdir -p /var/www/storage/uploads \
    && chown www-data:www-data /var/www/storage/uploads \
    && chmod 0700 /var/www/storage/uploads
COPY www/ /var/www/html/
COPY database/ /var/www/database/
COPY scripts/ /var/www/scripts/
USER www-data

CMD ["sh", "-c", "php /var/www/scripts/migrate.php --check && exec php-fpm --fpm-config /usr/local/etc/php-fpm-rootless.conf"]
