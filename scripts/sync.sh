#!/usr/bin/env bash
# Copy the plugin into the Vito checkout, where Vito autoloads and discovers it.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"

if [ ! -d "$VITO_DIR/vendor" ]; then
  echo "No Vito checkout in $VITO_DIR: run scripts/setup.sh first." >&2
  exit 1
fi

rm -rf "$PLUGIN_DIR"
mkdir -p "$PLUGIN_DIR"
for source in "${PLUGIN_SOURCES[@]}"; do
  cp -R "$ROOT/$source" "$PLUGIN_DIR/"
done
