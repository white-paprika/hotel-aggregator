#!/bin/sh
# Worker entrypoint: apply migrations, then run a messenger consumer.
# Usage: worker-entrypoint.sh [transport] [extra messenger:consume options...]
set -eu

php /app/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

TRANSPORT="${1:-ingestion}"
shift 2>/dev/null || true

exec php /app/bin/console messenger:consume "$TRANSPORT" "$@" -vv
