# syntax=docker/dockerfile:1.7
# =====================================================================
# app-processor — PHP 8.3 + Apache web tier
# Multi-stage build:
#   1. vendor      : Composer resolves PHP deps (Composer never ships)
#   2. ext-builder : compiles pdo_pgsql with -dev headers (headers never ship)
#   3. runtime     : slim final image, runs as www-data on port 8080
# =====================================================================

# ---------- Stage 1: PHP dependencies ----------
FROM composer:2 AS vendor
WORKDIR /build
COPY composer.json ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
        --optimize-autoloader --no-scripts --ignore-platform-reqs

# ---------- Stage 2: compile native extensions ----------
FROM php:8.3-apache AS ext-builder
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install pdo_pgsql

# ---------- Stage 3: runtime ----------
FROM php:8.3-apache AS runtime

# Only the runtime client library, not the -dev headers / compilers
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq5 \
 && rm -rf /var/lib/apt/lists/*

COPY --from=ext-builder /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=ext-builder /usr/local/etc/php/conf.d/docker-php-ext-pdo_pgsql.ini /usr/local/etc/php/conf.d/

ENV PORT=8080 \
    APACHE_DOCUMENT_ROOT=/var/www/html/public

COPY docker/php.ini           /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/apache-ports.conf /etc/apache2/ports.conf
COPY docker/apache-site.conf  /etc/apache2/sites-available/000-default.conf

RUN a2enmod headers >/dev/null \
 && mkdir -p /var/www/html/storage/uploads \
 && chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2 /var/www/html/storage

WORKDIR /var/www/html
COPY --from=vendor --chown=root:root /build/vendor ./vendor
COPY --chown=root:root src/ ./

# Secure execution context: unprivileged user, unprivileged port.
# Code is owned by root (read-only to the app); only storage/ is writable.
USER www-data
EXPOSE 8080
