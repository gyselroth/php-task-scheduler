# PHP-Image für die Tests (lokal und als Basis für CircleCI verwendbar).
#
# Lokal ausführen (zusammen mit MongoDB):
#   docker compose run --rm php
FROM php:8.3-cli

# System-Pakete für Composer (git/unzip) und den Build der MongoDB-Extension
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libssl-dev \
    && rm -rf /var/lib/apt/lists/*

# PHP-Extensions, die der Scheduler braucht (posix ist im offiziellen Image bereits aktiv)
RUN docker-php-ext-install pcntl sysvmsg \
    && pecl install mongodb pcov \
    && docker-php-ext-enable mongodb pcov

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
