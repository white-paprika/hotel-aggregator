#!/bin/sh
# Health probe for the aggregator web runtime: checks /health reports db ok.
set -eu

php -r 'exit(str_contains(@file_get_contents("http://localhost/health") ?: "", "\"db\":\"ok\"") ? 0 : 1);'
