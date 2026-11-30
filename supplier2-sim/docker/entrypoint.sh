#!/bin/sh
# One FrankenPHP worker. Runtime state is process-local; do not scale this service.
set -eu

php /app/bin/migrate

PORT="${SUPPLIER2_PORT:-8080}"
cat > /tmp/Caddyfile <<EOF
{
	frankenphp
	# Exactly one worker. Runtime state is in-process. See README.
}

:${PORT} {
	root * /app/public
	php_server {
		worker {
			file /app/public/index.php
			num 1
		}
	}
}
EOF

exec frankenphp run --config /tmp/Caddyfile
