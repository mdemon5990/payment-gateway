FROM php:8.3-apache
LABEL org.opencontainers.image.title="Payment Gateway" org.opencontainers.image.version="4.8.8"
RUN apt-get update && apt-get install -y --no-install-recommends curl libcurl4-openssl-dev libonig-dev libzip-dev \
    && docker-php-ext-install curl mbstring zip \
    && a2enmod headers rewrite deflate expires \
    && printf '<IfModule mpm_prefork_module>\nStartServers 2\nMinSpareServers 2\nMaxSpareServers 6\nMaxRequestWorkers 12\nMaxConnectionsPerChild 1000\n</IfModule>\n' > /etc/apache2/conf-available/payment-bridge-prefork.conf \
    && a2enconf payment-bridge-prefork \
    && printf 'ServerName localhost\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/payment-bridge-servername.conf \
    && printf 'DeflateCompressionLevel 4\nAddOutputFilterByType DEFLATE text/html text/plain text/css application/javascript application/json application/xml image/svg+xml\n' > /etc/apache2/conf-available/payment-bridge-compression.conf \
    && a2enconf payment-bridge-compression \
    && a2enconf payment-bridge-servername \
    && sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
    && sed -ri 's/Listen 80/Listen 10000/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:10000>/' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's@CustomLog .+ combined@CustomLog /dev/null combined@' /etc/apache2/sites-available/000-default.conf \
    && printf '\nmemory_limit=256M\ndisplay_errors=Off\nlog_errors=On\nerror_log=/proc/self/fd/2\nmax_execution_time=900\nmax_input_time=900\ndefault_socket_timeout=180\nupload_max_filesize=128M\npost_max_size=140M\nmax_file_uploads=2\nexpose_php=Off\noutput_buffering=4096\n' > /usr/local/etc/php/conf.d/payment-bridge.ini \
    && rm -rf /var/lib/apt/lists/*
COPY rate_limit.php /var/www/html/rate_limit.php
COPY transaction_claim.php /var/www/html/transaction_claim.php
COPY index.php /var/www/html/index.php
COPY checkout.php /var/www/html/checkout.php
COPY merchant_webhooks.php /var/www/html/merchant_webhooks.php
COPY geteway.php /var/www/html/geteway.php
COPY htaccess.conf /var/www/html/.htaccess
RUN chown -R www-data:www-data /var/www/html
EXPOSE 10000
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 CMD curl --fail --silent --show-error --connect-timeout 2 --max-time 4 http://127.0.0.1:10000/healthz >/dev/null || exit 1
CMD ["/bin/sh", "-c", "apache2ctl configtest && exec apache2-foreground"]
