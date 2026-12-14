FROM php:8.3-apache

RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite

WORKDIR /var/www/html
COPY config.php functions.php index.php /var/www/html/
COPY assets/ /var/www/html/assets/
COPY partials/ /var/www/html/partials/
COPY docker-entrypoint.sh /usr/local/bin/railway-entrypoint
RUN chmod +x /usr/local/bin/railway-entrypoint

EXPOSE 8080
ENTRYPOINT ["railway-entrypoint"]
