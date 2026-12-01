#!/usr/bin/env bash
# Build the archive GitHub serves for a release (git archive of HEAD, honouring export-ignore),
# then install it into the Vito checkout the way Vito's plugin manager does.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/env.sh"
require_php84

if [ -n "$(git -C "$ROOT" status --porcelain -- "${PLUGIN_SOURCES[@]}" README.md CHANGELOG.md composer.json LICENSE assets .gitattributes)" ]; then
  echo "Commit the plugin files first: the archive is built from HEAD." >&2
  exit 1
fi

mkdir -p "$VITO_DIR/storage/app/release-check"
git -C "$ROOT" archive --format=zip --prefix="ovh-dns-plugin-$(git -C "$ROOT" rev-parse --short HEAD)/" \
  -o "$VITO_DIR/storage/app/release-check/ovh-dns-plugin.zip" HEAD
if command -v python3 >/dev/null; then
  # Only used when the PHP runner lacks the zip extension (see ReleaseArchiveTest.php).
  python3 -I -m zipfile -e "$VITO_DIR/storage/app/release-check/ovh-dns-plugin.zip" "$VITO_DIR/storage/app/release-check/extracted"
fi
cp "$ROOT/scripts/release-check/ReleaseArchiveTest.php" "$VITO_DIR/tests/Feature/OvhDnsReleaseArchiveTest.php"

status=0
(cd "$VITO_DIR" && $PHP_RUN vendor/bin/pest tests/Feature/OvhDnsReleaseArchiveTest.php) || status=$?

rm -f "$VITO_DIR/tests/Feature/OvhDnsReleaseArchiveTest.php"
rm -rf "$VITO_DIR/storage/app/release-check"
"$ROOT/scripts/sync.sh"
exit $status
