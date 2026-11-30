FROM php:8.3-apache

# curl, dom, openssl and pdo_sqlite all ship with this image, so nothing needs compiling.
# Every request goes to index.php except the stylesheet, which Apache serves itself.
RUN a2enmod rewrite headers \
    && sed -i 's#DocumentRoot /var/www/html#DocumentRoot /app/public#' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /app/public>\n    Options -Indexes\n    AllowOverride None\n    Require all granted\n    RewriteEngine On\n    RewriteCond %%{REQUEST_URI} !^/(style\\.css|index\\.php)$\n    RewriteRule ^ index.php [L,QSA]\n</Directory>\nServerTokens Prod\nServerSignature Off\n' >> /etc/apache2/apache2.conf \
    && printf 'expose_php=Off\ndisplay_errors=Off\nfile_uploads=On\nupload_max_filesize=6M\npost_max_size=7M\n' > /usr/local/etc/php/conf.d/fed.ini \
    && mkdir -p /app/data && chown www-data:www-data /app/data && chmod 700 /app/data

COPY src /app/src
COPY public /app/public
COPY bin /app/bin

VOLUME ["/app/data"]
EXPOSE 80
