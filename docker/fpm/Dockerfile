FROM php:8.3-fpm-alpine

# Install system dependencies for Moodle extensions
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
    unzip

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

# Set recommended PHP settings for Moodle
RUN { \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=512'; \
        echo 'opcache.max_accelerated_files=10000'; \
        echo 'opcache.revalidate_freq=2'; \
        echo 'max_execution_time=600'; \
        echo 'memory_limit=512M'; \
        echo 'post_max_size=100M'; \
        echo 'upload_max_filesize=100M'; \
    } > /usr/local/etc/php/conf.d/moodle-recommended.ini

WORKDIR /var/www/html

# Copy Moodle files
COPY . /var/www/html

# Adjust permissions
RUN chown -R www-data:www-data /var/www/html

EXPOSE 9000
