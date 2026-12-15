# Tooling image for local commands and CI: PHP CLI, Composer, Node.
FROM php:8.5-cli-trixie
COPY --from=ghcr.io/mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis intl zip bcmath pcntl gd exif opcache pcov sockets \
 && apt-get update && apt-get install -y --no-install-recommends git unzip curl ca-certificates default-mysql-client \
 && curl -fsSL https://deb.nodesource.com/setup_24.x | bash - && apt-get install -y nodejs \
 && rm -rf /var/lib/apt/lists/*
RUN echo "memory_limit=1G" > "$PHP_INI_DIR/conf.d/zz-dev.ini"
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app
