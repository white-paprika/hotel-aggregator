#!/bin/sh
# Worker entrypoint: apply migrations, then run a messenger consumer.
# Usage: worker-entrypoint.sh [transport]   (default: ingestion)
set -eu

php /app/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

exec php /app/bin/console messenger:consume "${1:-ingestion}" -vv
