FROM composer:2 AS composer

FROM php:8.5-fpm

# git and unzip are for Composer; libpq-dev is needed to compile pdo_pgsql.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libpq-dev \
    && rm -rf /var/lib/apt/lists/*

# Unlike .NET, PHP ships database drivers and process signals as optional extensions.
# pcntl lets the worker react to SIGTERM. OPcache is already built into PHP 8.5.
RUN docker-php-ext-install pdo_pgsql pcntl

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-app.conf

# The container runs as your host user, which has no home directory inside it.
ENV COMPOSER_HOME=/tmp/composer

WORKDIR /app
