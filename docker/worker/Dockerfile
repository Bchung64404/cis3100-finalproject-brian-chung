FROM composer:2 AS dependencies
WORKDIR /dependencies
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts

FROM php:8.2-cli-bookworm AS extensions
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql pcntl bcmath

FROM php:8.2-cli-bookworm AS runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq5 poppler-utils ffmpeg \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/*
COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
WORKDIR /app
COPY --from=dependencies /dependencies/vendor/ /app/vendor/
COPY database/ /app/database/
COPY worker/ /app/worker/
COPY www/asset_service.php /app/www/asset_service.php
COPY www/asset_storage.php /app/www/asset_storage.php
COPY www/gcs_storage.php /app/www/gcs_storage.php
COPY www/embedding_client.php www/processing_errors.php /app/www/
RUN mkdir -p /app/storage/uploads \
    && chown www-data:www-data /app/storage/uploads \
    && chmod 0700 /app/storage/uploads
USER www-data
CMD ["php", "/app/worker/run.php"]
