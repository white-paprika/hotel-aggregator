FROM dunglas/frankenphp:1-php8.3

WORKDIR /app

RUN install-php-extensions pdo_pgsql @composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts

COPY . /app
RUN composer dump-autoload --no-dev --no-interaction \
    && chmod +x /app/bin/migrate /app/bin/generate-fixtures /app/docker/entrypoint.sh

ENV SUPPLIER1_PORT=8080 \
    SUPPLIER1_TOKEN=supplier1-dev-token

EXPOSE 8080

ENTRYPOINT ["/app/docker/entrypoint.sh"]
