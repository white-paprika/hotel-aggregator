FROM dunglas/frankenphp:1-php8.5

WORKDIR /app

RUN install-php-extensions pdo_pgsql intl amqp pcntl zstd @composer
RUN php -m | grep -q pcntl || (echo "pcntl is required for graceful shutdown" && exit 1)

# Ingestion deliberately reads big pages (S4: up to ~64 MiB of media per page,
# held as raw line + decoded array). The page is BOUNDED by the adapter's byte
# budget; the default 128M limit is just too tight for 2x a bounded page.
RUN echo "memory_limit=512M" > /usr/local/etc/php/conf.d/memory.ini

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts

COPY . /app
RUN composer dump-autoload --no-dev --no-interaction

EXPOSE 80

CMD ["frankenphp", "run", "--config", "/app/Caddyfile"]
