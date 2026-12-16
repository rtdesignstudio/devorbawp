#!/usr/bin/env bash
# HTTP smoke test. Runs against a separate WordPress install (.dev/smoke, database
# devorba_smoke) that is rebuilt from scratch on every run, so it is idempotent and
# never touches the content that bin/test.sh works on in .dev/wp.
# Needs bin/dev-setup.sh to have run (the core files are copied from .dev/wp).
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$(pwd)"
SRC="$ROOT/.dev/wp"
WP_PATH="$ROOT/.dev/smoke"
DB_USER="${DEVORBA_DB_USER:-root}"
DB_PASS="${DEVORBA_DB_PASS:-root}"
DB_HOST="localhost:/Applications/MAMP/tmp/mysql/mysql.sock"
PORT=8899
BASE="http://127.0.0.1:${PORT}"

[ -f "$SRC/wp-load.php" ] || { echo "Run bin/dev-setup.sh first." >&2; exit 1; }
# The admin app bundle (build/ is not committed).
[ -f build/admin/index.asset.php ] || bash bin/build.sh

# 1. WordPress copy (core, themes; own config and database).
if [ ! -f "$WP_PATH/wp-load.php" ]; then
	mkdir -p "$WP_PATH"
	rsync -a --exclude=wp-config.php --exclude=wp-content/plugins --exclude=wp-content/uploads "$SRC/" "$WP_PATH/"
fi
mkdir -p "$WP_PATH/wp-content/plugins" "$WP_PATH/wp-content/mu-plugins"
[ -f "$WP_PATH/wp-config.php" ] || wp config create --path="$WP_PATH" --dbname=devorba_smoke --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --extra-php <<'PHP'
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', true );
PHP
[ -e "$WP_PATH/wp-content/plugins/devorbawp" ] || ln -s "$ROOT" "$WP_PATH/wp-content/plugins/devorbawp"
cat > "$WP_PATH/wp-content/mu-plugins/smoke-cpt.php" <<'PHP'
<?php
add_action( 'init', static function () {
	register_post_type( 'proiect', array( 'label' => 'Proiecte', 'public' => true, 'rewrite' => array( 'slug' => 'proiect' ) ) );
} );
PHP
cp tests/smoke/mu-integrations.php "$WP_PATH/wp-content/mu-plugins/smoke-integrations.php"
rm -f "$WP_PATH/wp-content/debug.log"

# Guard: this script resets its whole database, and real sites share the MySQL server.
SMOKE_DB="$(wp config get DB_NAME --path="$WP_PATH")"
if [ "$SMOKE_DB" != "devorba_smoke" ]; then
	echo "Refusing to run: $WP_PATH/wp-config.php points to database \"$SMOKE_DB\", not devorba_smoke (this script resets it)." >&2
	exit 1
fi

# 2. Fresh database, install, content.
wp db reset --yes --path="$WP_PATH" >/dev/null 2>&1 || { wp db create --path="$WP_PATH" >/dev/null; }
wp core install --path="$WP_PATH" --url="$BASE" --title=DeVorbaSmoke --admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email >/dev/null
wp rewrite structure '/%postname%/' --path="$WP_PATH" >/dev/null
wp plugin activate devorbawp --path="$WP_PATH" >/dev/null
# SCF and Contact Form 7 come from the plugins that bin/dev-setup.sh copied into .dev/wp.
for PLUGIN in secure-custom-fields contact-form-7; do
	[ -d "$WP_PATH/wp-content/plugins/$PLUGIN" ] || rsync -a "$SRC/wp-content/plugins/$PLUGIN/" "$WP_PATH/wp-content/plugins/$PLUGIN/"
	wp plugin activate "$PLUGIN" --path="$WP_PATH" >/dev/null
done
wp --path="$WP_PATH" eval-file tests/smoke/setup.php

# 3. Server (always stopped on exit).
if curl -s -o /dev/null "$BASE/" 2>/dev/null; then
	echo "Port ${PORT} is already in use; stop the other server first." >&2
	exit 1
fi
php -S "127.0.0.1:${PORT}" -t "$WP_PATH" bin/router.php >/dev/null 2>&1 &
SERVER_PID=$!
trap 'kill "$SERVER_PID" 2>/dev/null || true' EXIT
for _ in $(seq 1 50); do
	curl -s -o /dev/null "$BASE/wp-login.php" && break
	sleep 0.1
done

FAILED=0
ok()   { echo "OK:   $1"; }
fail() { echo "FAIL: $1"; FAILED=1; }

# check <path> <expected status> <description> [grep -E pattern that must match] [pattern that must NOT match]
check() {
	local path="$1" status="$2" desc="$3" must="${4:-}" mustnot="${5:-}" body code
	body="$(mktemp)"
	code="$(curl -s -o "$body" -w '%{http_code}' "$BASE$path")"
	if [ "$code" != "$status" ]; then
		fail "$desc ($path: expected HTTP $status, got $code)"
	elif [ -n "$must" ] && ! grep -qE "$must" "$body"; then
		fail "$desc ($path: missing /$must/)"
	elif [ -n "$mustnot" ] && grep -qE "$mustnot" "$body"; then
		fail "$desc ($path: unexpected /$mustnot/)"
	else
		ok "$desc"
	fi
	rm -f "$body"
}

check "/"                  200 "default language home"        'lang="ro-RO"'
check "/en/"               200 "en home (all languages)"      'lang="en-US"'
check "/en/"               200 "en home alternate for ru"     '<link rel="alternate" hreflang="ru"'
check "/despre/"           200 "ro page (slug shared with en)"  '<title>Despre'
check "/en/despre/"        200 "en page with the shared slug"  '<title>About'
check "/en/despre/"        200 "en page without ru alternate" 'lang="en-US"' '<link rel="alternate" hreflang="ru"'
check "/en/despre/"        200 "switcher links missing ru to its home" 'href="[^"]*/ru/"'
check "/ru/despre/"        404 "shared slug missing in ru is 404"
check "/ru/"               200 "ru home"
check "/proiect/x/"        200 "ro CPT item (slug shared with en)" '<title>Proiect X'
check "/en/project/x/"     200 "translated CPT slug, shared item slug" '<title>Project X'
check "/en/proiect/x/"     404 "untranslated CPT slug under /en/ is 404"
check "/"                  200 "options page: ro value on the default language" '\[phone:\+373 111 111\]'
check "/en/"               200 "options page: en value under /en/" '\[phone:\+44 222 222\]' '\[phone:\+373'
check "/despre/"           200 "CF7: ro form on the ro page"  'Nume RO' 'Name EN'
check "/en/despre/"        200 "CF7: en form on the en page"  'Name EN' 'Nume RO|Formular contact'
check "/"                  200 "strings: original gettext text on the default language" '\[gettext:Hello from theme\]' 'Smoke Title EN'
check "/en/"               200 "strings: translated gettext text under /en/" '\[gettext:Hello EN from theme\]' '\[gettext:Hello from theme\]'
check "/en/"               200 "strings: translated site title in <title>" '<title>[^<]*Smoke Title EN'
check "/"                  200 "strings: original site title in <title>" '<title>[^<]*DeVorbaSmoke' '<title>[^<]*Smoke Title EN'
check "/en/wp-json/"       200 "REST index under /en/"        '"namespaces"'
check "/wp-json/devorba/v1/import/state" 401 "import REST routes refuse visitors" '"rest_forbidden"'

# Import maintenance (V6): visitors get 503 + Retry-After while the option is set (with recent
# import activity); the site is back as soon as it is removed.
wp --path="$WP_PATH" eval 'update_option( "devorba_import_maintenance", time(), true ); update_option( "devorba_import_state", array( "step" => "strings", "updated" => time() ), false );' >/dev/null
HEADERS="$(curl -s -D - -o /dev/null "$BASE/en/")"
if echo "$HEADERS" | grep -q "^HTTP/[0-9.]* 503" && echo "$HEADERS" | grep -qi "^Retry-After: 300"; then
	ok "import maintenance: 503 with Retry-After: 300 for visitors"
else
	fail "import maintenance: expected 503 with Retry-After: 300, got: $(echo "$HEADERS" | head -1)"
fi
wp --path="$WP_PATH" eval 'delete_option( "devorba_import_maintenance" ); delete_option( "devorba_import_state" );' >/dev/null
check "/en/"               200 "import maintenance off: the site is back"
check "/en/despre/"        200 "WPML theme switcher: legacy list before the import" 'wpml-ls-legacy-list-horizontal'

# 4. WPML import, end to end (tests/smoke/seed-wpml.php). The site becomes the stand-in for a
# two-language WPML site, its URLs are captured, then the WPML data (tables and options only, no
# WPML code) replaces the DeVorbaWP settings, links and strings through the importer.
WORK="$(mktemp -d)"
trap 'kill "$SERVER_PID" 2>/dev/null || true; rm -rf "$WORK"' EXIT
wp --path="$WP_PATH" eval-file tests/smoke/seed-wpml.php site >/dev/null
if wp devorba capture-urls --file="$WORK/urls-before.txt" --path="$WP_PATH" >/dev/null 2>&1 && [ -s "$WORK/urls-before.txt" ]; then
	ok "capture-urls: $(grep -vc '^#' "$WORK/urls-before.txt") URLs from the sitemap before the import"
else
	fail "capture-urls wrote no URLs"
fi
P="$(wp db prefix --path="$WP_PATH")"
sed "s/{prefix}/${P}/g" tests/fixtures/wpml/schema.sql | wp db query --path="$WP_PATH"
wp --path="$WP_PATH" eval-file tests/smoke/seed-wpml.php data >/dev/null

IMPORT_EXIT=0
IMPORT_OUT="$(wp devorba import-wpml --yes --no-maintenance --compare-urls="$WORK/urls-before.txt" --path="$WP_PATH" 2>&1)" || IMPORT_EXIT=$?
URL_COUNT="$(grep -vc '^#' "$WORK/urls-before.txt")"
expect_report() {
	if echo "$IMPORT_OUT" | grep -qE "$1"; then ok "import report: $2"; else fail "import report: $2 (missing /$1/)"; fi
}
if [ "$IMPORT_EXIT" -eq 0 ]; then
	ok "import-wpml exits 0 (finished and verified)"
else
	fail "import-wpml exited $IMPORT_EXIT:"
	echo "$IMPORT_OUT"
fi
expect_report '^Verification: passed\.$'                                  "verification passed"
expect_report "URLs captured before the migration: ${URL_COUNT} of ${URL_COUNT} answer 200" "every captured URL answers 200"
expect_report '^Missing \(404/410\): 0$'                                   "no captured URL is missing"
expect_report '^  post_page en: [1-9][0-9]* / [1-9][0-9]*$'                "page links counted"
expect_report '^  tax_nav_menu en: 1 / 1$'                                "menu translation imported"
expect_report '^  missing: 1$'                                             "orphan row skipped and reported"
expect_report '^Translated slugs \(WPML / imported\): 1 / 1$'              "translated CPT slug imported"

check "/despre/"           200 "after import: ro page"                    '<title>Despre'
check "/en/despre/"        200 "after import: en page with the shared slug" '<title>About'
check "/en/project/x/"     200 "after import: translated CPT slug from WPML" '<title>Project X'
check "/en/"               200 "after import: WPML string translation"   '\[gettext:Hello EN from WPML\]'
check "/en/"               200 "after import: WPML site title translation" '<title>[^<]*WPML Title EN'
check "/"                  200 "after import: original string on the default language" '\[gettext:Hello from theme\]' 'WPML Title EN'
check "/en/despre/"        200 "after import: WPML dropdown switcher template" 'class="wpml-ls-statics-shortcode_actions wpml-ls wpml-ls-legacy-dropdown"'

# 0.9.0, the WPML compatibility gaps: ru (active and hidden in WPML) sends visitors to the default
# language and is out of hreflang; the WPML switcher slot of the ro menu is a DeVorbaWP switcher
# item in the menu and its translation (the menu is asked by name); theme code asking for the
# category by its ro slug lists the en posts under /en/ (migrated site); the string of a plugin
# that is not installed (wordfence) is skipped and counted in the report.
RU="$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$BASE/ru/")"
if [ "$RU" = "302 $BASE/" ]; then
	ok "after import: hidden ru, /ru/ sends visitors to / (302)"
else
	fail "after import: hidden ru, /ru/ expected 302 to $BASE/, got $RU"
fi
check "/en/"               200 "after import: hidden ru is out of hreflang" 'hreflang="en"' 'hreflang="ru"'
check "/en/"               200 "after import: WPML menu slot converted, switcher item in the en menu" 'devorba-menu-switcher'
check "/"                  200 "after import: WPML menu slot converted, switcher item in the ro menu" 'devorba-menu-switcher'
check "/en/"               200 "after import: the category asked by its ro slug lists the en posts" '\[news:News EN\]' '\[news:Stire RO\]'
check "/"                  200 "after import: the category asked by its ro slug lists the ro posts" '\[news:Stire RO\]' '\[news:News EN\]'
expect_report '^Strings skipped, their text domain matches no installed plugin or theme: 1\.' "the string of a missing plugin is skipped: 1"
expect_report '^  wordfence: 1$'                                           "the skipped domain is listed with its count"
expect_report '^Hidden languages \(.*\): ru$'                              "hidden ru listed"

# Delete the WPML data: the icl_* tables and WPML options go, the pages stay byte for byte the same.
PAGES="/ /en/ /despre/ /en/despre/ /proiect/x/ /en/project/x/"
snapshot() {
	local i=0 p
	for p in $PAGES; do
		i=$((i + 1))
		curl -s -o "$WORK/$1-$i.html" -w '%{http_code}\n' "$BASE$p" > "$WORK/$1-$i.code"
	done
}
snapshot before
ICL_TABLES="$(wp db query "SHOW TABLES LIKE '${P//_/\\_}icl\\_%'" --skip-column-names --path="$WP_PATH" | wc -l | tr -d ' ')"
if [ "$ICL_TABLES" -ge 4 ]; then ok "before cleanup-wpml: $ICL_TABLES icl_* tables"; else fail "before cleanup-wpml: expected the icl_* tables, found $ICL_TABLES"; fi
CLEANUP_EXIT=0
CLEANUP_OUT="$(wp devorba cleanup-wpml --yes --path="$WP_PATH" 2>&1)" || CLEANUP_EXIT=$?
if [ "$CLEANUP_EXIT" -eq 0 ]; then
	ok "cleanup-wpml exits 0"
else
	fail "cleanup-wpml exited $CLEANUP_EXIT:"
	echo "$CLEANUP_OUT"
fi
LEFT="$(wp --path="$WP_PATH" eval '
global $wpdb;
$left = $wpdb->get_col( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $wpdb->prefix . "icl_" ) . "%" ) );
foreach ( array( "icl_sitepress_settings", "icl_sitepress_version", "wpml_language_switcher" ) as $o ) {
	if ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $o ) ) ) { $left[] = $o; }
}
echo $left ? implode( ",", $left ) : "NONE";
')"
if [ "$LEFT" = "NONE" ]; then
	ok "cleanup-wpml removed the icl_* tables and the WPML options"
else
	fail "cleanup-wpml left WPML data behind ($LEFT)"
fi
snapshot after
i=0
SAME=1
for p in $PAGES; do
	i=$((i + 1))
	if [ "$(cat "$WORK/before-$i.code")" != "200" ] || ! cmp -s "$WORK/before-$i.html" "$WORK/after-$i.html" || ! cmp -s "$WORK/before-$i.code" "$WORK/after-$i.code"; then
		fail "after cleanup-wpml $p changed (or is not 200)"
		SAME=0
	fi
done
[ "$SAME" -eq 1 ] && ok "after cleanup-wpml every checked page answers 200 with the same content"

# 5. Uninstall with DEVORBA_REMOVE_DATA (runs uninstall.php directly: no plugin files are deleted).
kill "$SERVER_PID" 2>/dev/null || true
wait "$SERVER_PID" 2>/dev/null || true
wp --path="$WP_PATH" eval '
update_user_meta( 1, "devorba_admin_lang", "en" );
set_transient( "devorba_smoke", 1, 3600 );
set_site_transient( "devorba_smoke", 1, 3600 );
update_site_option( "devorba_manifest_issued", array( "stable" => 1 ) );
update_site_option( "devorba_update_state", array( "expired" => true ) );
set_site_transient( "devorba_update_manifest_" . md5( "x" ), array( "fail" => true ), 3600 );
' >/dev/null
wp plugin deactivate devorbawp --path="$WP_PATH" >/dev/null
UNINSTALL="$(wp --path="$WP_PATH" eval '
define( "WP_UNINSTALL_PLUGIN", "devorbawp/devorbawp.php" );
define( "DEVORBA_REMOVE_DATA", true );
include "'"$ROOT"'/uninstall.php";
global $wpdb;
$left = array();
foreach ( array( "translations", "strings", "string_translations", "string_locations", "import_log" ) as $t ) { if ( $wpdb->get_var( "SHOW TABLES LIKE \"{$wpdb->prefix}devorba_{$t}\"" ) ) { $left[] = "table " . $t; } }
if ( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE \"%devorba\\_%\" AND option_name <> \"devorba_manifest_issued\"" ) ) { $left[] = "options"; }
if ( 1 !== (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = \"devorba_manifest_issued\"" ) ) { $left[] = "anti-rollback counter not kept"; }
if ( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = \"devorba_admin_lang\"" ) ) { $left[] = "usermeta"; }
$rules = get_option( "rewrite_rules" );
if ( is_array( $rules ) ) { foreach ( array_keys( $rules ) as $r ) { if ( 0 === strpos( $r, "(en" ) || 0 === strpos( $r, "(ru" ) ) { $left[] = "rewrite"; break; } } }
echo $left ? "LEFT:" . implode( ",", $left ) : "CLEAN";
')"
if [ "$UNINSTALL" = "CLEAN" ]; then
	ok "uninstall removes the tables, options, transients, user meta and language rewrite rules (keeps the anti-rollback counter)"
else
	fail "uninstall left data behind ($UNINSTALL)"
fi

# 6. WordPress 6.5 on PHP 7.4, the minimum versions (Review Focus 4): a separate site, downloaded
# once (bin/e2e-site.sh; its admin screens are opened by the Playwright tests). The plugin
# activates and seeds without a notice, and Slugs::truncate() matches core's _truncate_post_slug(),
# which 6.5 still has.
WP65="$ROOT/.dev/wp65"
PHP74="${DEVORBA_PHP74:-/Applications/MAMP/bin/php/php7.4.33/bin/php}"
if WP65_OUT="$(bash bin/e2e-site.sh setup wp65 2>&1)"; then
	ok "WordPress $("$PHP74" "$(command -v wp)" core version --path="$WP65") on PHP $("$PHP74" -r 'echo PHP_VERSION;'): the plugin activates and seeds without notices"
else
	fail "WordPress 6.5 site setup failed:"
	echo "$WP65_OUT"
fi
if PARITY="$("$PHP74" "$(command -v wp)" --path="$WP65" eval-file tests/smoke/slug-parity.php 2>&1)"; then
	ok "WordPress 6.5: Slugs::truncate() is byte-identical to _truncate_post_slug() ($PARITY)"
else
	fail "WordPress 6.5: $PARITY"
fi

if [ -s "$WP_PATH/wp-content/debug.log" ]; then
	fail "PHP notices/warnings logged:"
	cat "$WP_PATH/wp-content/debug.log"
fi

if [ "$FAILED" -ne 0 ]; then
	echo "Smoke test FAILED." >&2
	exit 1
fi
echo "Smoke test passed."
