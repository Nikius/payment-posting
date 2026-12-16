ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends unzip \
    && docker-php-ext-install pdo_mysql \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
RUN chown www-data:www-data /app
USER www-data
ENV COMPOSER_HOME=/tmp/composer
COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --prefer-dist --no-interaction --no-progress
COPY --chown=www-data:www-data . .
