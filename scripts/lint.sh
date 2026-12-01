#!/usr/bin/env bash
# Check formatting with Vito's Pint rules and run PHPStan (level 8) on the plugin.
# Pass --fix to let Pint rewrite the files, then copy them back into this repository.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
require_php84

"$ROOT/scripts/sync.sh"
cd "$VITO_DIR"

if [ "${1:-}" = "--fix" ]; then
  $PHP_RUN vendor/bin/pint "$PLUGIN_REL"
  for source in "${PLUGIN_SOURCES[@]}"; do
    rm -rf "${ROOT:?}/$source"
    cp -R "$PLUGIN_DIR/$source" "$ROOT/$source"
  done
else
  $PHP_RUN vendor/bin/pint --test "$PLUGIN_REL"
fi

$PHP_RUN vendor/bin/phpstan analyse --no-progress --memory-limit=1G --level=8 \
  "$PLUGIN_REL/Plugin.php" "$PLUGIN_REL/DNSProviders" "$PLUGIN_REL/Support"
