
# docker buildx build --pull --push --platform linux/amd64 -t docker.io/samber/invoice-as-a-service:2024-06-07 .   

# Tag and digest from Docker Hub (library/php, 2026-11-29).
FROM php:8.5.13-fpm@sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9

WORKDIR .

# Install system dependencies
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        zip \
        unzip \
        curl \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Install GD extension
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd

# Composer binary from the official image (Docker Hub, library/composer, 2026-11-29).
COPY --from=composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 /usr/bin/composer /usr/bin/composer

# Copy application files
COPY . .

# Install application dependencies
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction

# Application code stays root-owned; only the runtime write paths belong to the app user.
RUN chown -R www-data:www-data storage bootstrap/cache

# One slow request must not block every client. Delete this line for a single worker.
# artisan serve only honours it together with --no-reload (see CMD).
ENV PHP_CLI_SERVER_WORKERS=4

USER www-data

EXPOSE 8000
CMD ["php", "artisan", "serve", "--host", "0.0.0.0", "--port", "8000", "--no-reload"]
