FROM dunglas/frankenphp:1-php8.5

WORKDIR /app

RUN install-php-extensions pdo_pgsql @composer

# S4's point is huge records: one dump page materializes up to ~64 MiB of
# media before streaming it out — the default 128M limit is too tight.
RUN echo "memory_limit=512M" > /usr/local/etc/php/conf.d/supplier4.ini

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts

COPY . /app
RUN composer dump-autoload --no-dev --no-interaction \
    && chmod +x /app/bin/migrate /app/bin/generate-fixtures /app/docker/entrypoint.sh

ENV SUPPLIER4_PORT=8080 \
    SUPPLIER4_TOKEN=supplier4-dev-token

EXPOSE 8080

ENTRYPOINT ["/app/docker/entrypoint.sh"]
