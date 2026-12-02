FROM dunglas/frankenphp:1-php8.5

WORKDIR /app

RUN install-php-extensions pdo_pgsql intl amqp pcntl zstd @composer
RUN php -m | grep -q pcntl || (echo "pcntl is required for graceful shutdown" && exit 1)

# Ingestion deliberately reads big pages (S4: ~32 MiB sub-pages, held as raw
# line + decoded array + JSON-parser/zstd transients — measured pull peak
# ≈ 206 MiB). 128M OOMs; 256M holds the measured peak with ~25% headroom.
# The page is BOUNDED by the adapter's byte budget — this limit is a
# tripwire, not a budget.
RUN echo "memory_limit=256M" > /usr/local/etc/php/conf.d/memory.ini

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts

COPY . /app
RUN composer dump-autoload --no-dev --no-interaction

EXPOSE 80

CMD ["frankenphp", "run", "--config", "/app/Caddyfile"]
