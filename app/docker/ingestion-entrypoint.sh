#!/bin/sh
# supplier-ingestion entrypoint: apply migrations, then run the outbox relay
# (moves outbox rows to RabbitMQ). The pull remains a one-shot command.
set -eu

php /app/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

exec php /app/bin/console ingestion:relay -vv
