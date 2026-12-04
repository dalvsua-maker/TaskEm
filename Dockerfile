# PHP + Apache con la extensión de MongoDB y Composer ya instalados.
FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libssl-dev \
    && pecl install mongodb \
    && docker-php-ext-enable mongodb \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# La raíz web es la carpeta public/
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf
# Apache escucha en $PORT (Render pone 10000); en local se queda en 80
ENV PORT=80
RUN sed -ri 's/Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/' /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html

# Dependencias de Composer dentro de la imagen (carpeta vendor/)
COPY composer.json ./
RUN composer install --no-interaction --no-dev --prefer-dist

COPY src ./src
COPY public ./public