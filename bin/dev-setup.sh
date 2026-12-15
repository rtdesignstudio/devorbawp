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

# Third-party plugins used by the integration tests (SCF, Contact Form 7 and WooCommerce), copied
# from a local install, never downloaded. Set DEVORBA_PLUGIN_SOURCE (or pass it as the first
# argument) to a wp-content/plugins folder that has them; it is only needed while they are not in
# .dev/wp yet.
PLUGIN_SOURCE="${1:-${DEVORBA_PLUGIN_SOURCE:-}}"
for PLUGIN in secure-custom-fields contact-form-7 woocommerce; do
	if [ ! -d "$WP_PATH/wp-content/plugins/$PLUGIN" ]; then
		[ -n "$PLUGIN_SOURCE" ] || { echo "Missing $PLUGIN: set DEVORBA_PLUGIN_SOURCE (or pass it as the first argument) to a wp-content/plugins folder that has it." >&2; exit 1; }
		[ -d "$PLUGIN_SOURCE/$PLUGIN" ] || { echo "Missing $PLUGIN_SOURCE/$PLUGIN (set DEVORBA_PLUGIN_SOURCE)." >&2; exit 1; }
		rsync -a "$PLUGIN_SOURCE/$PLUGIN/" "$WP_PATH/wp-content/plugins/$PLUGIN/"
	fi
	if wp plugin is-active "$PLUGIN" --path="$WP_PATH" 2>/dev/null; then
		continue
	elif [ "$PLUGIN" = "woocommerce" ]; then
		# Installed in the activating request: the site lives inside the plugin's (symlinked) folder,
		# so WordPress files WooCommerce's activation hook under a devorbawp/... basename and it never
		# runs; the next request would install it on init, after WooCommerce already queried its tables.
		wp eval '$r = activate_plugin( "woocommerce/woocommerce.php" ); if ( is_wp_error( $r ) ) { WP_CLI::error( $r ); } WC_Install::install();' --path="$WP_PATH"
	else
		wp plugin activate "$PLUGIN" --path="$WP_PATH"
	fi
done

# WooCommerce: its Russian translations (the language tests check WooCommerce texts in Russian),
# copied from the languages folder next to the plugin source when it has them; order tables
# (HPOS) on; the shop pages (Shop, Cart, Checkout, My account).
if [ -n "$PLUGIN_SOURCE" ] && [ -d "$PLUGIN_SOURCE/../languages/plugins" ]; then
	mkdir -p "$WP_PATH/wp-content/languages/plugins"
	find "$PLUGIN_SOURCE/../languages/plugins" -maxdepth 1 -name 'woocommerce-ru_RU*' \( -name '*.mo' -o -name '*.json' -o -name '*.l10n.php' \) -exec cp {} "$WP_PATH/wp-content/languages/plugins/" \;
fi
wp wc hpos status --path="$WP_PATH" 2>/dev/null | grep -qiE 'HPOS enabled\??: *yes' || wp wc hpos enable --path="$WP_PATH"
wp wc tool run install_pages --user=admin --path="$WP_PATH" >/dev/null
# The shop translation (off by default since 0.8.0): the WooCommerce tests need the module loaded
# at boot (bin/test.sh turns it on again before every run).
wp devorba integration woocommerce on --path="$WP_PATH" >/dev/null

# Empty WPML tables (real schemas) for the import tests, which insert rows inside their
# transaction (CREATE TABLE would commit it, so the tables must exist beforehand).
P="$(wp db prefix --path="$WP_PATH")"
sed "s/{prefix}/${P}/g" tests/fixtures/wpml/schema.sql | wp db query --path="$WP_PATH"
