FROM php:8.3-apache
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends \
      ca-certificates git libfreetype6-dev libicu-dev libjpeg62-turbo-dev \
      libpng-dev libzip-dev unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" bcmath gd intl mysqli zip \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /srv/raff
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress
COPY deploy/ion-auth/ vendor/benedmunds/codeigniter-ion-auth/
COPY app app
COPY public public
COPY index.php index.php
COPY deploy/apache.conf /etc/apache2/sites-available/000-default.conf
COPY deploy/web-entry.php /var/www/html/index.php
RUN mkdir -p writable/cache writable/logs writable/session writable/uploads \
    && chown -R www-data:www-data writable public/uploads
RUN printf 'log_errors=On\nerror_log=/dev/stderr\nzend.exception_ignore_args=On\n' > /usr/local/etc/php/conf.d/raff-logging.ini
ENV CI_ENVIRONMENT=production
EXPOSE 80
