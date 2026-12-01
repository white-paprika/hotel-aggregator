FROM dunglas/frankenphp:1-php8.5

WORKDIR /app

RUN install-php-extensions pdo_pgsql @composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts

COPY . /app
RUN composer dump-autoload --no-dev --no-interaction \
    && chmod +x /app/bin/migrate /app/bin/generate-fixtures /app/docker/entrypoint.sh

ENV SUPPLIER2_PORT=8080 \
    SUPPLIER2_TOKEN=supplier2-dev-token

EXPOSE 8080

ENTRYPOINT ["/app/docker/entrypoint.sh"]
