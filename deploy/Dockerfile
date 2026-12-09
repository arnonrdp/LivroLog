# PHP-FPM for the API. The host nginx serves the static files and sends PHP here over FastCGI
# (127.0.0.1:18081, see nginx.conf). The code is bind-mounted, not baked in: a deploy is an
# rsync, and this image only rebuilds when this file changes.
FROM php:8.4-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libfreetype6-dev libicu-dev libjpeg62-turbo-dev libpng-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" bcmath exif gd intl opcache pcntl pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/*

# GoodReads CSV imports go up to 10 MB and can run long
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'memory_limit=512M\nupload_max_filesize=20M\npost_max_size=20M\nmax_execution_time=300\n' > "$PHP_INI_DIR/conf.d/livrolog.ini"
