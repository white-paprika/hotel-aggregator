#!/bin/sh
# Health probe for the aggregator web runtime: healthy iff /health answers 200.
# The status code is the machine contract — the JSON body is for humans, so
# this probe is payload-agnostic and never needs updating when the shape grows.
set -eu

php -r '
    $ctx = stream_context_create(["http" => ["ignore_errors" => true]]);
    @file_get_contents("http://localhost/health", false, $ctx);
    exit(str_starts_with($http_response_header[0] ?? "", "HTTP/1.1 200") ? 0 : 1);
'
