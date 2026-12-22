# syntax=docker/dockerfile:1
FROM php:8.4-apache-bookworm AS php-base
WORKDIR /var/www/html

# The base image already supplies cURL, OpenSSL, mysqlnd and OPcache.
RUN docker-php-ext-install -j"$(nproc)" pdo_mysql \
    && a2enmod rewrite headers \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' 'expose_php=Off' 'opcache.enable=1' 'opcache.validate_timestamps=0' \
       > "$PHP_INI_DIR/conf.d/gateway.ini"

FROM php-base AS dependencies
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN --mount=type=cache,id=ismers-gateway-composer,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
      --no-dev --prefer-dist --no-interaction --no-progress --no-plugins --no-scripts --no-autoloader

# Rebuild the class map for application edits without downloading packages again.
COPY src/ ./src/
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction --no-plugins --no-scripts \
    && composer check-platform-reqs --no-dev --no-plugins

FROM php-base AS runtime
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY public/.htaccess /etc/apache2/gateway-rewrites.conf
COPY --from=dependencies /var/www/html/vendor/ ./vendor/
COPY --from=dependencies /var/www/html/src/ ./src/
COPY config/routes.php config/subsystems.php ./config/
COPY bin/gateway-client.php ./bin/
COPY public/index.php ./public/

# Validate the actual runtime without a database, credentials or external access.
RUN --network=none --mount=type=bind,source=docker/smoke.php,target=/tmp/gateway-smoke.php \
    set -eu; apache2ctl -t; \
    setsid apache2-foreground & pid=$!; \
    trap 'kill "$pid" 2>/dev/null || true; wait "$pid" || true' EXIT; \
    php /tmp/gateway-smoke.php

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD ["curl", "--noproxy", "*", "--max-time", "3", "-fsS", "-o", "/dev/null", "http://127.0.0.1/health"]
