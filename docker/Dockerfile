FROM php:8.3-apache

# Install PDO MySQL extension, enable mod_rewrite, and allow .htaccess overrides
RUN docker-php-ext-install pdo pdo_mysql \
    && a2enmod rewrite \
    && sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

WORKDIR /var/www/html

# Copy application source and TiDB Cloud ISRG Root X1 CA certificate
COPY . /var/www/html/
COPY config/isrgrootx1.pem /var/www/html/config/isrgrootx1.pem

RUN rm -f /var/www/html/.env \
    && chmod 644 /var/www/html/config/isrgrootx1.pem \
    && mkdir -p /var/www/html/logs /var/www/html/database/storage \
    && chown -R www-data:www-data /var/www/html/logs /var/www/html/database/storage

EXPOSE 80 10000

# Listen on 0.0.0.0:$PORT for Render (fallback to 80 if PORT is unset)
CMD ["sh", "-c", "PORT=${PORT:-80}; sed -ri \"s/^Listen .*/Listen 0.0.0.0:${PORT}/\" /etc/apache2/ports.conf && sed -ri \"s/<VirtualHost [^>]+>/<VirtualHost 0.0.0.0:${PORT}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
