# CommerceFlow API - production image (used by Render; see DEPLOY.md)
#
# Apache + mod_php: one simple process that serves several requests at once,
# unlike PHP's built-in dev server. Sized for a small instance (512 MB RAM).

FROM php:8.3-apache

# unzip: Composer unpacks packages with it. pdo_mysql: the database driver.
# opcache: keeps compiled PHP in memory - matters on a 0.1 CPU instance.
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql opcache \
    && a2enmod rewrite headers

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1

WORKDIR /var/www/html

# Dependencies first: this layer is rebuilt only when composer.json/lock change
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-scripts --no-autoloader

# Application code (.dockerignore keeps .env, vendor and tests out)
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts \
    && mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions \
                storage/framework/views bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

# Web server + PHP settings. Apache reads ${PORT} from the environment
# (Render sets it; docker/start.sh defaults it to 10000).
COPY docker/ports.conf /etc/apache2/ports.conf
COPY docker/vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache.conf /etc/apache2/conf-available/commerceflow.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-commerceflow.ini
RUN a2enconf commerceflow

COPY docker/start.sh /usr/local/bin/commerceflow-start
RUN chmod +x /usr/local/bin/commerceflow-start

EXPOSE 10000
CMD ["/usr/local/bin/commerceflow-start"]
