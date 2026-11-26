FROM dunglas/frankenphp:1-php8.3

WORKDIR /app

RUN install-php-extensions pdo_pgsql intl amqp pcntl @composer
RUN php -m | grep -q pcntl || (echo "pcntl is required for graceful shutdown" && exit 1)

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts

COPY . /app
RUN composer dump-autoload --no-dev --no-interaction

EXPOSE 80

CMD ["frankenphp", "run", "--config", "/app/Caddyfile"]
