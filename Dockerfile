# The web server and every worker run from this image.

FROM dunglas/frankenphp:1.14.2-php8.5 AS base

RUN install-php-extensions pcntl pdo_pgsql rdkafka redis
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/app/php.ini "$PHP_INI_DIR/conf.d/99-app.ini"
WORKDIR /app

FROM base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY composer.json composer.lock ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader
COPY . .
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --no-dev --optimize --no-interaction --no-scripts \
    && php artisan package:discover \
    && cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/

# The assets need PHP too: Wayfinder generates TypeScript from the routes.
FROM vendor AS assets

COPY --from=node:22-trixie-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-trixie-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
RUN npm run build

FROM base

RUN useradd --uid 1000 --create-home app && chown -R app:app /config /data
COPY --from=vendor --chown=app:app /app /app
COPY --from=assets --chown=app:app /app/public/build /app/public/build
USER app

EXPOSE 8000
HEALTHCHECK --interval=5s --timeout=3s --start-period=20s --retries=5 CMD ["curl", "-fsS", "-o", "/dev/null", "http://127.0.0.1:8000/up"]
ENTRYPOINT ["/app/docker/app/start.sh"]
