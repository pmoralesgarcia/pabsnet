FROM php:8.3-apache

# curl, openssl and mbstring ship with this image, so nothing needs compiling.
# Every request goes to index.php except the stylesheet.
RUN a2enmod rewrite headers \
    && sed -i 's#DocumentRoot /var/www/html#DocumentRoot /app/public#' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /app/public>\n    Options -Indexes\n    AllowOverride None\n    Require all granted\n    RewriteEngine On\n    RewriteRule ^style\\.css$ - [L]\n    RewriteRule ^ index.php [L,QSA]\n</Directory>\nServerName localhost\nServerTokens Prod\nServerSignature Off\n' >> /etc/apache2/apache2.conf \
    && printf 'expose_php=Off\ndisplay_errors=Off\nlog_errors=On\nfile_uploads=Off\npost_max_size=256K\nvariables_order=EGPCS\n' > /usr/local/etc/php/conf.d/librarian.ini \
    && mkdir -p /app/data && chown www-data:www-data /app/data

COPY src /app/src
COPY public /app/public

ENV LIBRARIAN_DATA_DIR=/app/data
HEALTHCHECK --interval=60s --timeout=5s CMD curl -fs http://localhost/healthz || exit 1
EXPOSE 80
