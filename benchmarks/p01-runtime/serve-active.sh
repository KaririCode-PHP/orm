#!/usr/bin/env bash
set -euo pipefail
export ORM_CHECKOUT="$2" LAB_HTTP_PORT="$3" LAB_DSN="$LAB_DSN_OVERRIDE"
exec php -d opcache.enable_cli=1 -d opcache.jit=off "$(dirname "$0")/swoole.php"
