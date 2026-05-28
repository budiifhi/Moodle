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
    unzip

# Install PHP extensions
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

# Set working directory
WORKDIR /var/www/html

# Copy Moodle files
COPY . /var/www/html

# Adjust permissions
RUN chown -R www-data:www-data /var/www/html

# Expose port
EXPOSE 8080

# Command to run Swoole server
CMD ["php", "swoole_server.php"]
