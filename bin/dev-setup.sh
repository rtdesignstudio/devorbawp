#!/usr/bin/env bash
# Creates the local WordPress test install in .dev/wp (idempotent).
set -e
cd "$(dirname "$0")/.."
ROOT="$(pwd)"
WP_PATH="$ROOT/.dev/wp"
DB_USER="${DEVORBA_DB_USER:-root}"
DB_PASS="${DEVORBA_DB_PASS:-root}"
DB_HOST="${DEVORBA_DB_HOST:-localhost:/Applications/MAMP/tmp/mysql/mysql.sock}"

mkdir -p "$WP_PATH"
[ -f "$WP_PATH/wp-load.php" ] || wp core download --version=latest --path="$WP_PATH"
[ -f "$WP_PATH/wp-config.php" ] || wp config create --path="$WP_PATH" --dbname=devorba_test --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --extra-php <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', true );
PHP
wp db create --path="$WP_PATH" 2>/dev/null || true
wp core is-installed --path="$WP_PATH" 2>/dev/null || wp core install --path="$WP_PATH" --url=http://127.0.0.1:8899 --title=DeVorbaTest --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email
wp rewrite structure '/%postname%/' --path="$WP_PATH"
mkdir -p "$WP_PATH/wp-content/plugins"
[ -e "$WP_PATH/wp-content/plugins/devorbawp" ] || ln -s "$ROOT" "$WP_PATH/wp-content/plugins/devorbawp"
wp plugin is-active devorbawp --path="$WP_PATH" 2>/dev/null || wp plugin activate devorbawp --path="$WP_PATH"

# Third-party plugins used by the integration tests (SCF and Contact Form 7), copied from a local
# install, never downloaded. Set DEVORBA_PLUGIN_SOURCE (or pass it as the first argument) to a
# wp-content/plugins folder that has both; it is only needed while they are not in .dev/wp yet.
PLUGIN_SOURCE="${1:-${DEVORBA_PLUGIN_SOURCE:-}}"
for PLUGIN in secure-custom-fields contact-form-7; do
	if [ ! -d "$WP_PATH/wp-content/plugins/$PLUGIN" ]; then
		[ -n "$PLUGIN_SOURCE" ] || { echo "Missing $PLUGIN: set DEVORBA_PLUGIN_SOURCE (or pass it as the first argument) to a wp-content/plugins folder that has it." >&2; exit 1; }
		[ -d "$PLUGIN_SOURCE/$PLUGIN" ] || { echo "Missing $PLUGIN_SOURCE/$PLUGIN (set DEVORBA_PLUGIN_SOURCE)." >&2; exit 1; }
		rsync -a "$PLUGIN_SOURCE/$PLUGIN/" "$WP_PATH/wp-content/plugins/$PLUGIN/"
	fi
	wp plugin is-active "$PLUGIN" --path="$WP_PATH" 2>/dev/null || wp plugin activate "$PLUGIN" --path="$WP_PATH"
done

# Empty WPML tables (real schemas) for the import tests, which insert rows inside their
# transaction (CREATE TABLE would commit it, so the tables must exist beforehand).
P="$(wp db prefix --path="$WP_PATH")"
sed "s/{prefix}/${P}/g" tests/fixtures/wpml/schema.sql | wp db query --path="$WP_PATH"
