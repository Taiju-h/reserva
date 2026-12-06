# Isolated PHP runtime for hanamaru; host Apache and other PHP sites remain unchanged.
FROM php:8.3-apache-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libsqlite3-dev libonig-dev socat \
    && if ! php -r 'exit(extension_loaded("mbstring") ? 0 : 1);'; then docker-php-ext-install mbstring; fi \
    && if ! php -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);'; then docker-php-ext-install pdo_mysql; fi \
    && php -r 'foreach (["pdo_mysql","mbstring","curl"] as $ext) { if (!extension_loaded($ext)) {fwrite(STDERR, "Missing PHP extension: $ext\\n"); exit(1);} }' \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers setenvif \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '%s\n' 'SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on' > /etc/apache2/conf-available/hanamaru-proxy-https.conf \
    && a2enconf hanamaru-proxy-https \
    && printf '%s\n' 'upload_max_filesize=5M' 'post_max_size=8M' > /usr/local/etc/php/conf.d/hanamaru-uploads.ini

WORKDIR /var/www/html
