#!/bin/sh
# supplier-ingestion entrypoint: apply migrations, then run the worker.
set -eu

php /app/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration

exec php /app/bin/console messenger:consume ingestion -vv
