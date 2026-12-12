
# Debian release pinned so the qpdf used for AES-256 protected PDFs is a known version.
FROM php:8.3-apache-trixie

RUN apt-get update && apt-get install -y \
    git \
    unzip \
    supervisor \
    clamav-daemon \
    clamav-freshclam \
    clamdscan \
    libicu-dev \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    nodejs \
    npm \
    qpdf \
    && qpdf --version \
    && docker-php-ext-install \
        pdo_mysql \
        intl \
        mbstring \
        bcmath \
        gd \
        zip

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY . .

RUN composer install \
    --no-dev \
    --optimize-autoloader \
    --no-interaction \
    --no-scripts

RUN npm ci
RUN npm run build

RUN mkdir -p \
    storage/framework/cache \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

RUN chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

RUN a2enmod rewrite

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

RUN sed -ri \
    -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
    /etc/apache2/sites-available/*.conf \
    /etc/apache2/apache2.conf \
    /etc/apache2/conf-available/*.conf

COPY docker/supervisord.conf /etc/supervisor/conf.d/fleet.conf
COPY docker/finance-uploads.ini /usr/local/etc/php/conf.d/finance-uploads.ini
COPY docker/finance-clamd.conf docker/finance-freshclam.conf /etc/clamav/
COPY docker/fleet-entrypoint.sh docker/finance-clamav.sh /usr/local/bin/

RUN usermod -a -G clamav www-data \
    && chmod 0755 /usr/local/bin/fleet-entrypoint.sh /usr/local/bin/finance-clamav.sh \
    && install -d -o www-data -g www-data -m 0755 /var/www/html/storage/app \
    && install -d -o www-data -g www-data -m 0700 /var/www/html/storage/app/finance-receipts

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/fleet-entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/fleet.conf"]
