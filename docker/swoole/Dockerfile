FROM php:8.3-alpine

# Install system dependencies
RUN apk add --no-cache \
    bash \
    freetype-dev \
    libjpeg-turbo-dev \
    libpng-dev \
    libzip-dev \
    icu-dev \
    libxml2-dev \
    oniguruma-dev \
    postgresql-dev \
    mariadb-dev \
    curl \
    git \
    unzip \
    libstdc++

# Install PHP extensions required by Moodle
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        gd \
        intl \
        mysqli \
        pdo_mysql \
        pdo_pgsql \
        pgsql \
        zip \
        soap \
        mbstring \
        exif \
        opcache

# Install Swoole via PECL
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS linux-headers \
    && pecl install swoole \
    && docker-php-ext-enable swoole \
    && apk del .build-deps

# Set high-performance PHP settings for Moodle (no restrictive limits)
RUN { \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=1024'; \
        echo 'opcache.max_accelerated_files=20000'; \
        echo 'opcache.revalidate_freq=2'; \
        echo 'max_execution_time=0'; \
        echo 'memory_limit=4G'; \
        echo 'post_max_size=2G'; \
        echo 'upload_max_filesize=2G'; \
        echo 'max_input_vars=10000'; \
    } > /usr/local/etc/php/conf.d/moodle-recommended.ini

WORKDIR /var/www/html

# Copy Moodle files
COPY . /var/www/html

# Adjust permissions
RUN chown -R www-data:www-data /var/www/html

EXPOSE 8080

CMD ["php", "docker/swoole/swoole_server.php"]
