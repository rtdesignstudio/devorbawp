#!/usr/bin/env bash
# WordPress sites of the end-to-end tests (Playwright, playwright.config.js), rebuilt from scratch
# on every run so each run starts from the same content:
#   latest  .dev/e2e   database devorba_e2e   port 8898  latest WordPress (core copied from .dev/wp)
#   wp65    .dev/wp65  database devorba_wp65  port 8897  WordPress 6.5 (downloaded once) on PHP 7.4,
#                                                        the minimum versions (Review Focus 4)
# Usage:
#   bin/e2e-site.sh setup <site>   reset and seed the site
#   bin/e2e-site.sh serve <site>   setup, then serve it with PHP's built-in server (foreground)
#
# Users (generated passwords, written to .dev/e2e-<site>-users.json, git-ignored, never printed):
# admin (administrator), editor (editor, admin in Romanian) and translator (author: no
# unfiltered_html; tests/e2e/mu-plugin.php gives authors the strings capability).
# Needs bin/dev-setup.sh to have run (.dev/wp), WP-CLI and MAMP's MySQL.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$(pwd)"
ACTION="${1:-}"
SITE="${2:-}"
DB_USER="${DEVORBA_DB_USER:-root}"
DB_PASS="${DEVORBA_DB_PASS:-root}"
DB_HOST="localhost:/Applications/MAMP/tmp/mysql/mysql.sock"
WP65_VERSION=6.5.15

case "$SITE" in
	latest)
		WP_PATH="$ROOT/.dev/e2e"
		DB_NAME=devorba_e2e
		PORT=8898
		PHP_BIN="${DEVORBA_PHP:-php}"
		;;
	wp65)
		WP_PATH="$ROOT/.dev/wp65"
		DB_NAME=devorba_wp65
		PORT=8897
		PHP_BIN="${DEVORBA_PHP74:-/Applications/MAMP/bin/php/php7.4.33/bin/php}"
		;;
	*)
		echo "Usage: bin/e2e-site.sh setup|serve latest|wp65" >&2
		exit 1
		;;
esac
case "$ACTION" in
	setup | serve) ;;
	*)
		echo "Usage: bin/e2e-site.sh setup|serve latest|wp65" >&2
		exit 1
		;;
esac
command -v "$PHP_BIN" >/dev/null || { echo "Missing PHP: $PHP_BIN (set DEVORBA_PHP / DEVORBA_PHP74)." >&2; exit 1; }
WP_CLI="$(command -v wp)"
BASE="http://127.0.0.1:${PORT}"
USERS_FILE="$ROOT/.dev/e2e-${SITE}-users.json"

# WP-CLI runs on the site's own PHP (7.4 for wp65).
wpc() { "$PHP_BIN" "$WP_CLI" --path="$WP_PATH" "$@"; }

[ -f build/admin/index.asset.php ] || bash bin/build.sh

# 1. WordPress core (once), config, the plugin and the test mu-plugin.
if [ ! -f "$WP_PATH/wp-load.php" ]; then
	mkdir -p "$WP_PATH"
	if [ "$SITE" = "wp65" ]; then
		# With its default themes (Twenty Twenty-Four is the default of 6.5).
		wpc core download --version="$WP65_VERSION" >/dev/null
	else
		[ -f "$ROOT/.dev/wp/wp-load.php" ] || { echo "Run bin/dev-setup.sh first." >&2; exit 1; }
		rsync -a --exclude=wp-config.php --exclude=wp-content/plugins --exclude=wp-content/uploads "$ROOT/.dev/wp/" "$WP_PATH/"
	fi
fi
mkdir -p "$WP_PATH/wp-content/plugins" "$WP_PATH/wp-content/mu-plugins"
[ -f "$WP_PATH/wp-config.php" ] || wpc config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --extra-php >/dev/null <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', true );
define( 'DISABLE_WP_CRON', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
PHP
[ -e "$WP_PATH/wp-content/plugins/devorbawp" ] || ln -s "$ROOT" "$WP_PATH/wp-content/plugins/devorbawp"
cp tests/e2e/mu-plugin.php "$WP_PATH/wp-content/mu-plugins/devorba-e2e.php"

# Guard: this script resets its whole database, and real sites share the MySQL server.
CONFIGURED_DB="$(wpc config get DB_NAME)"
if [ "$CONFIGURED_DB" != "$DB_NAME" ] || ! php -r 'require $argv[1]; exit( devorba_test_db_allowed( $argv[2] ) ? 0 : 1 );' "$ROOT/tests/db-guard.php" "$CONFIGURED_DB"; then
	echo "Refusing to run: $WP_PATH/wp-config.php points to database \"$CONFIGURED_DB\", not $DB_NAME (this script resets it)." >&2
	exit 1
fi

# 2. Fresh database, install, users, content.
rm -f "$WP_PATH/wp-content/debug.log"
wpc db reset --yes >/dev/null 2>&1 || wpc db create >/dev/null
password() { openssl rand -hex 16; }
ADMIN_PASS="$(password)"
EDITOR_PASS="$(password)"
TRANSLATOR_PASS="$(password)"
wpc core install --url="$BASE" --title=DeVorbaE2E --admin_user=admin --admin_password="$ADMIN_PASS" --admin_email=admin@example.test --skip-email >/dev/null
wpc user create editor editor@example.test --role=editor --user_pass="$EDITOR_PASS" >/dev/null
wpc user meta update editor locale ro_RO >/dev/null
wpc user create translator translator@example.test --role=author --user_pass="$TRANSLATOR_PASS" >/dev/null
umask 077
cat > "$USERS_FILE" <<JSON
{
	"baseURL": "$BASE",
	"admin": { "user": "admin", "password": "$ADMIN_PASS" },
	"editor": { "user": "editor", "password": "$EDITOR_PASS" },
	"translator": { "user": "translator", "password": "$TRANSLATOR_PASS" }
}
JSON
umask 022
wpc rewrite structure '/%postname%/' >/dev/null
wpc plugin activate devorbawp >/dev/null
wpc eval-file tests/e2e/setup.php >/dev/null
# Activation and seeding must log nothing (each test checks the log again).
if [ -s "$WP_PATH/wp-content/debug.log" ]; then
	echo "PHP notices/warnings logged while setting up the $SITE site:" >&2
	cat "$WP_PATH/wp-content/debug.log" >&2
	exit 1
fi

[ "$ACTION" = "serve" ] || exit 0

# 3. Serve (Playwright stops the process at the end of the run).
if curl -s -o /dev/null "$BASE/" 2>/dev/null; then
	echo "Port ${PORT} is already in use; stop the other server first." >&2
	exit 1
fi
# The access log of the built-in server is not kept; PHP notices go to wp-content/debug.log.
exec "$PHP_BIN" -S "127.0.0.1:${PORT}" -t "$WP_PATH" bin/router.php >/dev/null 2>&1
