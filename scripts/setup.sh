#!/usr/bin/env bash
# Prepare a Vito checkout in .vito/ to run the plugin's tests and static checks.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
require_php84

if [ ! -d "$VITO_DIR/.git" ]; then
  git init -q "$VITO_DIR"
  git -C "$VITO_DIR" remote add origin "$VITO_REPO"
fi

if [ "$(git -C "$VITO_DIR" rev-parse -q --verify HEAD 2>/dev/null || true)" != "$VITO_REF" ]; then
  git -C "$VITO_DIR" fetch -q --depth 1 origin "$VITO_REF"
  git -C "$VITO_DIR" checkout -q --detach FETCH_HEAD
fi

if [ -z "$PHP_RUN" ]; then
  (cd "$VITO_DIR" && composer install --no-interaction --no-progress --prefer-dist)
else
  # Composer runs locally; Laravel's package discovery needs PHP 8.4, so it runs through PHP_RUN.
  (cd "$VITO_DIR" && composer install --no-interaction --no-progress --prefer-dist --no-scripts --ignore-platform-req=php)
  (cd "$VITO_DIR" && $PHP_RUN php artisan package:discover --no-interaction)
fi

touch "$VITO_DIR/storage/database-test.sqlite"
if [ ! -s "$VITO_DIR/.env" ]; then
  touch "$VITO_DIR/.env"
  (cd "$VITO_DIR" && $PHP_RUN php artisan key:generate --no-interaction)
fi

"$ROOT/scripts/sync.sh"
echo "Vito is ready in $VITO_DIR"
