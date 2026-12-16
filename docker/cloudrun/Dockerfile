FROM composer:2 AS dependencies
WORKDIR /dependencies
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts

FROM php:8.2-apache-bookworm AS extensions
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql bcmath

FROM php:8.2-apache-bookworm AS base
RUN apt-get update && apt-get install -y --no-install-recommends libpq5 \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/* \
    && sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && a2dismod -f autoindex status
COPY --from=extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY --from=dependencies /dependencies/vendor/ /var/www/vendor/
COPY docker/cloudrun/envvars /etc/apache2/envvars
COPY docker/cloudrun/site.conf /etc/apache2/sites-available/000-default.conf
COPY docker/cloudrun/runtime.conf /etc/apache2/conf-enabled/runtime.conf
COPY docker/cloudrun/runtime.ini /usr/local/etc/php/conf.d/runtime.ini
COPY database/ /var/www/database/
COPY scripts/ /var/www/scripts/
WORKDIR /var/www
EXPOSE 8080

FROM base AS web
COPY www/ /var/www/html/
RUN test -s /var/www/html/assets/vendor/bootstrap/bootstrap.min.css \
    && test -s /var/www/html/assets/vendor/bootstrap/bootstrap.bundle.min.js \
    && test -s /var/www/html/assets/app.css
COPY docker/cloudrun/start-web.sh /usr/local/bin/start-web
RUN chmod 0755 /usr/local/bin/start-web
USER www-data
CMD ["start-web"]

FROM base AS worker
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg poppler-utils \
    && rm -rf /var/lib/apt/lists/*
COPY worker/ /var/www/worker/
COPY www/asset_service.php www/asset_storage.php www/gcs_storage.php www/embedding_client.php www/processing_errors.php /var/www/www/
COPY docker/cloudrun/worker-index.php /var/www/html/index.php
COPY docker/cloudrun/start-worker.sh /usr/local/bin/start-worker
RUN chmod 0755 /usr/local/bin/start-worker
USER www-data
CMD ["start-worker"]
