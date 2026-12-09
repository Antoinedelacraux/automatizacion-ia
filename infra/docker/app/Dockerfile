# Contenedor `app`: backend API + panel (Laravel + Filament). ADR-007.
# Apache sirve dos sitios (ver apache-sitios.conf):
#   :80   → panel (publicado en 127.0.0.1:8090); /interno está bloqueado aquí.
#   :8080 → API interna para n8n; NO se publica: solo es accesible desde la red interna de Docker.
ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev libicu-dev libzip-dev unzip git \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql intl zip bcmath opcache \
 && apt-get purge -y --auto-remove \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN a2enmod rewrite headers \
 && a2dissite 000-default \
 && sed -i 's/^Listen 80$/Listen 80\nListen 8080/' /etc/apache2/ports.conf \
 && echo 'ServerTokens Prod\nServerSignature Off' > /etc/apache2/conf-enabled/zz-ocultar-version.conf
COPY apache-sitios.conf /etc/apache2/sites-enabled/app.conf
COPY php.ini /usr/local/etc/php/conf.d/zz-app.ini

ENV TZ=America/Lima
WORKDIR /var/www/html
EXPOSE 80 8080
