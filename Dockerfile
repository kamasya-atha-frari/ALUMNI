FROM php:8.2-apache

# Install system dependencies (CA certs for TiDB Cloud TLS, Composer tools, PDO MySQL)
RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    curl \
    git \
    unzip \
    libzip-dev \
    && update-ca-certificates \
    && docker-php-ext-install pdo pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

# Install Composer from official image
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1

# Enable Apache mod_rewrite and headers
RUN a2enmod rewrite headers

# Configure Apache DocumentRoot to point to /public and allow .htaccess overrides
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && printf "ServerName localhost\n<Directory /var/www/html/public>\n    Options -Indexes +FollowSymLinks\n    AllowOverride All\n    Require all granted\n</Directory>\n" > /etc/apache2/conf-available/alumni-istu.conf \
    && a2enconf alumni-istu

WORKDIR /var/www/html

COPY composer.json /var/www/html/composer.json
RUN composer config --global audit.block-insecure false
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --no-audit

COPY . /var/www/html/
RUN composer dump-autoload --optimize --no-interaction \
    && cp /var/www/html/docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh \
    && mkdir -p /var/www/html/logs \
    && chown -R www-data:www-data /var/www/html

# Default port for local Docker Compose; Render overrides PORT dynamically (e.g. 10000)
ENV PORT=80
EXPOSE 80 10000

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
CMD ["apache2-foreground"]
