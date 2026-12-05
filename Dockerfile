FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libwebp-dev \
    ca-certificates \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" mysqli pdo_mysql gd \
    && a2enmod rewrite headers setenvif \
    && rm -rf /var/lib/apt/lists/*

RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf \
    && { \
        echo "UseCanonicalName Off"; \
        echo "UseCanonicalPhysicalPort Off"; \
        echo 'SetEnvIfNoCase X-Forwarded-Proto "https" IS_HTTPS=1'; \
        echo 'Header always edit Location "^http://([^:/]+):[0-9]+(/.*)?$" "https://$1$2" env=IS_HTTPS'; \
        echo 'Header always edit Location "^http://([^:/]+)(/.*)?$" "https://$1$2" env=IS_HTTPS'; \
        echo 'Header always edit Location "^https://([^:/]+):[0-9]+(/.*)?$" "https://$1$2" env=IS_HTTPS'; \
    } > /etc/apache2/conf-enabled/reverse-proxy.conf

RUN { \
    echo "display_errors = Off"; \
    echo "log_errors = On"; \
    echo "error_log = /dev/stderr"; \
    echo "upload_max_filesize = 10M"; \
    echo "post_max_size = 12M"; \
    echo "expose_php = Off"; \
} > /usr/local/etc/php/conf.d/odjms.ini

WORKDIR /var/www/html

COPY odjms/odjms/ /var/www/html/
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

RUN sed -i 's/\r$//' /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh \
    && chown -R www-data:www-data /var/www/html/uploads /var/www/html/welcome.html /var/www/html/about_us.html \
    && chmod -R 755 /var/www/html

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
