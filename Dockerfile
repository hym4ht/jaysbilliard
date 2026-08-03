FROM php:8.2-cli-alpine

WORKDIR /var/www/html

# Install dependensi sistem & ekstensi PHP yang dibutuhkan Laravel & MySQL
RUN apk add --no-cache \
    curl \
    libpng-dev \
    libxml2-dev \
    zip \
    libzip-dev \
    unzip \
    oniguruma-dev \
    freetype-dev \
    libjpeg-turbo-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo pdo_mysql mbstring exif pcntl bcmath gd zip opcache

# Copy Composer dari image resmi
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Copy kode aplikasi Laravel
COPY . /var/www/html

# Install dependensi PHP & atur permission storage
RUN composer install --no-dev --optimize-autoloader --no-interaction \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

EXPOSE 8007

CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8007"]
