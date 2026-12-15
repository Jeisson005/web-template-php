FROM php:8.3-apache

# Install system dependencies for SQLite, MySQL, PostgreSQL, GD, cURL, FTP, and Mbstring
RUN apt-get update && apt-get install -y --no-install-recommends \
    libsqlite3-dev \
    libpq-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libfreetype6-dev \
    libonig-dev \
    libssl-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) pdo pdo_sqlite pdo_mysql pdo_pgsql gd mbstring ftp \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Serve public/ on port 3000 (matching web-template's CMS port)
ENV APACHE_DOCUMENT_ROOT=/app/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && sed -ri -e 's!Listen 80!Listen 3000!g' /etc/apache2/ports.conf \
    && sed -ri -e 's!<VirtualHost \*:80>!<VirtualHost *:3000>!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /app/public>\n  AllowOverride All\n  Require all granted\n</Directory>\n' > /etc/apache2/conf-available/microcms.conf \
    && a2enconf microcms

WORKDIR /app
COPY . /app

RUN mkdir -p /app/data /app/media \
    && chown -R www-data:www-data /app/data /app/media

EXPOSE 3000

CMD ["apache2-foreground"]
