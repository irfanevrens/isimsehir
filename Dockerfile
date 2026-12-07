FROM php:8.4-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev libsqlite3-dev \
    && docker-php-ext-install mbstring pdo_mysql pdo_sqlite \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/* \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/apache.conf /etc/apache2/conf-available/isimsehir.conf
RUN a2enconf isimsehir

COPY docker/entrypoint.sh /usr/local/bin/isimsehir-entrypoint
RUN chmod +x /usr/local/bin/isimsehir-entrypoint

WORKDIR /var/www/html
COPY . /var/www/html

# Dokploy container port: 80
# SQLite kalıcılığı için volume: /var/www/html/data
# MySQL için ortam:
#   ISIMSEHIR_DB=mysql
#   ISIMSEHIR_MYSQL_DSN=mysql:host=HOST;dbname=isimsehir;charset=utf8mb4
#   ISIMSEHIR_MYSQL_USER=
#   ISIMSEHIR_MYSQL_PASSWORD=
EXPOSE 80
ENTRYPOINT ["isimsehir-entrypoint"]
