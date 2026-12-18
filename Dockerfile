FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends cron libcurl4-openssl-dev libonig-dev \
    && docker-php-ext-install curl mbstring pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

RUN printf 'upload_max_filesize=10M\npost_max_size=50M\nmax_file_uploads=20\n' > /usr/local/etc/php/conf.d/uploads.ini
RUN sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf
WORKDIR /var/www/html
COPY . .
RUN mkdir -p /var/www/html/storage/employee-documents && chown -R www-data:www-data /var/www/html/storage
COPY --chmod=755 docker-entrypoint.sh /usr/local/bin/ponto-entrypoint

EXPOSE 80
ENTRYPOINT ["ponto-entrypoint"]
CMD ["apache2-foreground"]
