# Shared settings for the development scripts. Source it, do not run it.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VITO_DIR="${VITO_DIR:-$ROOT/.vito}"
VITO_REPO="${VITO_REPO:-https://github.com/vitodeploy/vito.git}"
# Vito 4.x commit the plugin is developed and tested against.
VITO_REF="${VITO_REF:-c8de1e5a884f3b6c204f963e223d31e90bdc370f}"
PLUGIN_REL="app/Vito/Plugins/Francescomalatesta/OvhDnsPlugin"
PLUGIN_DIR="$VITO_DIR/$PLUGIN_REL"
# Files that make up the plugin, copied into the Vito checkout before every run.
PLUGIN_SOURCES=(Plugin.php DNSProviders Support tests)
# Prefix that runs a command with PHP 8.4 inside the Vito checkout. Empty means the local PHP.
# Example: PHP_RUN="docker run --rm -v $VITO_DIR:/app -w /app php:8.4-cli"
# (Vito's test case also needs ssh-keygen inside that image).
PHP_RUN="${PHP_RUN:-}"

require_php84() {
  if [ -z "$PHP_RUN" ] && ! php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);'; then
    echo "Vito needs PHP 8.4, found $(php -r 'echo PHP_VERSION;'). Set PHP_RUN to a PHP 8.4 runner (see scripts/env.sh)." >&2
    exit 1
  fi
}
