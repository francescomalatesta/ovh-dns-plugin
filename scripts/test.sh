#!/usr/bin/env bash
# Run the plugin's tests inside the Vito checkout. Extra arguments go to Pest (e.g. --filter=...).
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
require_php84

"$ROOT/scripts/sync.sh"
cd "$VITO_DIR"
$PHP_RUN vendor/bin/pest "$PLUGIN_REL/tests" "$@"
