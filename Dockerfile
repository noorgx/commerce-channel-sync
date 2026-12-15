# syntax=docker/dockerfile:1.7
# One image, three roles: web (Octane on FrankenPHP), worker (Horizon), scheduler.
ARG PHP_IMAGE=dunglas/frankenphp:1-php8.5-trixie

FROM ${PHP_IMAGE} AS base
RUN install-php-extensions pdo_mysql redis intl zip bcmath pcntl opcache sockets
WORKDIR /app

FROM base AS build
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip git && rm -rf /var/lib/apt/lists/*
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
RUN rm -rf sim tests docs loadtest deploy \
 && composer dump-autoload --optimize --classmap-authoritative --no-dev \
 && APP_KEY=base64:$(head -c32 /dev/urandom | base64) php artisan filament:assets

FROM base AS runtime
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr OCTANE_SERVER=frankenphp
RUN apt-get update && apt-get upgrade -y && apt-get install -y --no-install-recommends curl && rm -rf /var/lib/apt/lists/* \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'opcache.enable_cli=1\nopcache.validate_timestamps=0\nmemory_limit=256M\nexpose_php=0\n' > "$PHP_INI_DIR/conf.d/zz-app.ini" \
 && useradd --uid 10001 --create-home app
COPY --from=build --chown=app:app /app /app
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && chown -R app:app storage bootstrap/cache /data /config \
 && (setcap -r /usr/local/bin/frankenphp 2>/dev/null || true)
USER app
EXPOSE 8000
HEALTHCHECK --interval=10s --timeout=3s --start-period=20s CMD curl -fsS http://127.0.0.1:8000/up || exit 1
CMD ["php", "artisan", "octane:frankenphp", "--host=0.0.0.0", "--port=8000", "--workers=auto", "--max-requests=1000"]
