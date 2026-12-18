FROM php:8.2-apache

# Enable Apache mod_rewrite for front-controller routing
RUN a2enmod rewrite

# Configure Apache on port 8080 with DocumentRoot set to /var/www/html/public
RUN sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:8080>/' /etc/apache2/sites-available/000-default.conf \
    && sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public>\n    Options -Indexes +FollowSymLinks\n    AllowOverride All\n    Require all granted\n</Directory>\n' > /etc/apache2/conf-available/dosenest.conf \
    && a2enconf dosenest

WORKDIR /var/www/html

COPY . /var/www/html

RUN chmod +x /var/www/html/docker-entrypoint.sh \
    && mkdir -p /var/www/html/database /var/www/html/storage/logs /var/www/html/storage/ratelimit \
    && chown -R www-data:www-data /var/www/html/database /var/www/html/storage

EXPOSE 8080

ENTRYPOINT ["/var/www/html/docker-entrypoint.sh"]
