#!/usr/bin/env bash
# WooCommerce speed check (spec §7): SQL queries and server time of the shop pages, before (a git
# ref, e.g. the v0.6.0 tag) and after (this checkout), on the latest end-to-end site with
# WooCommerce (bin/e2e-site.sh, content of tests/e2e/setup.php), object cache off.
#   bin/woo-perf.sh [<ref>] [--runs N] [--switch off]
# Without <ref> it measures this checkout; with one it measures that ref (a git worktree in
# .dev/perf-<ref>, created once) and this checkout, then prints both side by side. Each version
# gets a freshly seeded site (the content is always made by this checkout's setup), with the
# product types set translatable in the settings so the older version treats them the same.
# This checkout runs with the WooCommerce switch on (0.8.0; bin/e2e-site.sh turns it on); with
# --switch off it is measured with the switch off instead (label branch-off): the shop in one
# language, as a site that never turned shop translation on.
#
# Pages, each in ro and en, requested once to warm up, then N times (5 by default):
#   shop, category, simple product, variable product, cart and checkout (2 items in the cart),
#   cart with a coupon restricted to a product and a category,
#   shop, category and simple product in en and ru with a cart of 2 ro items, each request after
#   a ro page with that cart (the cart always in another language: the worst case of mapping),
#   admin orders list with 25 orders (WooCommerce order tables on and off).
# Each request logs its query count ($wpdb->num_queries) and its time from the request start to
# shutdown (a test mu-plugin). The medians go to .dev/perf-<label>.json and to the table.
# Uses port 8898 (the latest e2e site): stop Playwright first. Never touches MAMP's sites.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$(pwd)"
REF=""
RUNS=5
SWITCH=on
while [ $# -gt 0 ]; do
	case "$1" in
		--runs) RUNS="$2"; shift 2 ;;
		--switch) SWITCH="$2"; shift 2 ;;
		-*) echo "Usage: bin/woo-perf.sh [<ref>] [--runs N] [--switch off]" >&2; exit 1 ;;
		*) REF="$1"; shift ;;
	esac
done
WP_PATH="$ROOT/.dev/e2e"
BASE="http://127.0.0.1:8898"
PHP_BIN="${DEVORBA_PHP:-php}"
LOG="$WP_PATH/wp-content/perf.log"
LINK="$WP_PATH/wp-content/plugins/devorbawp"
MU="$WP_PATH/wp-content/mu-plugins/devorba-perf.php"
TMP="$(mktemp -d)"
SERVER_PID=""

wpc() { "$PHP_BIN" "$(command -v wp)" --path="$WP_PATH" "$@"; }

cleanup() {
	[ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true
	rm -f "$MU"
	# The switch on again (the end-to-end tests need it on).
	[ "$SWITCH" = off ] && { wpc devorba integration woocommerce on >/dev/null 2>&1 || true; }
	# The site always ends up on this checkout again.
	if [ -L "$LINK" ] && [ "$(readlink "$LINK")" != "$ROOT" ]; then
		rm "$LINK" && ln -s "$ROOT" "$LINK"
	fi
	rm -rf "$TMP"
}
trap cleanup EXIT

if curl -s -o /dev/null "$BASE/" 2>/dev/null; then
	echo "Port 8898 is in use (Playwright?): stop it first." >&2
	exit 1
fi

# One measured version: $1 label, $2 plugin folder.
measure() {
	local label="$1" plugin="$2"
	echo "== $label ($plugin)" >&2
	bash bin/e2e-site.sh setup latest >/dev/null
	# The same translatable types for both versions (the older one has no WooCommerce config),
	# and 25 orders kept in both order stores (the list is measured with the order tables on
	# and off).
	wpc eval '
		$s = \DeVorba\Core\Settings::get();
		foreach ( array( "product" ) as $t ) { $s["post_types"][ $t ] = 1; }
		foreach ( array( "product_cat", "product_tag", "pa_marime" ) as $t ) { $s["taxonomies"][ $t ] = 1; }
		\DeVorba\Core\Settings::update( $s );
		update_option( "woocommerce_custom_orders_table_data_sync_enabled", "yes" );
		$product = wc_get_product( get_page_by_path( "cana", OBJECT, "product" )->ID );
		foreach ( range( 1, 25 ) as $i ) {
			$order = wc_create_order();
			$order->add_product( $product, 1 );
			$order->set_billing_email( "perf" . $i . "@example.test" );
			$order->update_meta_data( "_devorba_language", array( "ro", "en", "ru" )[ $i % 3 ] );
			$order->calculate_totals();
			$order->set_status( "processing" );
			$order->save();
		}
	' >/dev/null
	if [ "$plugin" != "$ROOT" ]; then
		rm "$LINK" && ln -s "$plugin" "$LINK"
	elif [ "$SWITCH" = off ]; then
		wpc devorba integration woocommerce off --yes >/dev/null
	fi
	cat > "$MU" <<'PHP'
<?php
// bin/woo-perf.sh: query count and server time of every request, at the very end of it.
add_action(
	'shutdown',
	static function () {
		global $wpdb;
		$line = wp_json_encode(
			array(
				'uri' => isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '',
				'q'   => (int) $wpdb->num_queries,
				'ms'  => round( ( microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000, 2 ),
			)
		);
		file_put_contents( WP_CONTENT_DIR . '/perf.log', $line . "\n", FILE_APPEND | LOCK_EX );
	},
	PHP_INT_MAX
);
PHP
	"$PHP_BIN" -S 127.0.0.1:8898 -t "$WP_PATH" bin/router.php >/dev/null 2>&1 &
	SERVER_PID=$!
	for _ in $(seq 1 50); do curl -s -o /dev/null "$BASE/wp-login.php" && break; sleep 0.2; done

	# Shopper sessions: two items (ro mug, ro large t-shirt) in a cart; the same plus the coupon.
	local ids
	ids="$(wpc eval '
		$tricou = wc_get_product( get_page_by_path( "tricou", OBJECT, "product" )->ID );
		$large  = 0;
		foreach ( $tricou->get_children() as $v ) { if ( "mare" === get_post_meta( $v, "attribute_pa_marime", true ) ) { $large = $v; } }
		echo get_page_by_path( "cana", OBJECT, "product" )->ID, " ", $large;
	')"
	local mug="${ids% *}" large="${ids#* }"
	for jar in cart coupon switch; do
		local nonce
		nonce="$(curl -s -c "$TMP/$jar" -b "$TMP/$jar" -D - -o /dev/null "$BASE/wp-json/wc/store/v1/cart" | tr -d '\r' | awk -F': ' 'tolower($1)=="nonce"{print $2}')"
		for item in "$mug" "$large"; do
			curl -s -c "$TMP/$jar" -b "$TMP/$jar" -o /dev/null -H "Nonce: $nonce" -H 'Content-Type: application/json' -d "{\"id\":$item,\"quantity\":1}" "$BASE/wp-json/wc/store/v1/cart/add-item"
		done
		if [ "$jar" = coupon ]; then
			curl -s -c "$TMP/$jar" -b "$TMP/$jar" -H "Nonce: $nonce" -H 'Content-Type: application/json' -d '{"code":"cadou10"}' "$BASE/wp-json/wc/store/v1/cart/apply-coupon" | grep -q '"coupons":\[{"code":"cadou10"' || { echo "The coupon was not applied." >&2; exit 1; }
		fi
	done
	# The admin, by cookie (no password involved).
	wpc eval '
		$exp = time() + HOUR_IN_SECONDS;
		echo "127.0.0.1\tFALSE\t/\tFALSE\t0\t" . AUTH_COOKIE . "\t" . wp_generate_auth_cookie( 1, $exp, "auth" ) . "\n";
		echo "127.0.0.1\tFALSE\t/\tFALSE\t0\t" . LOGGED_IN_COOKIE . "\t" . wp_generate_auth_cookie( 1, $exp, "logged_in" ) . "\n";
	' > "$TMP/admin"

	# name|jar|path
	local pages=(
		"shop ro||/magazin/"
		"shop en||/en/shop/"
		"category ro||/product-category/cadouri/"
		"category en||/en/product-category/gifts/"
		"simple product ro||/product/cana/"
		"simple product en||/en/product/mug/"
		"variable product ro||/product/tricou/"
		"variable product en||/en/product/t-shirt/"
		"cart ro|cart|/cos/"
		"cart en|cart|/en/cart/"
		"checkout ro|cart|/finalizare/"
		"checkout en|cart|/en/checkout/"
		"cart + coupon ro|coupon|/cos/"
		"cart + coupon en|coupon|/en/cart/"
		"shop en + cart|switch|/en/shop/"
		"shop ru + cart|switch|/ru/katalog/"
		"category en + cart|switch|/en/product-category/gifts/"
		"category ru + cart|switch|/ru/product-category/podarki/"
		"simple product en + cart|switch|/en/product/mug/"
		"simple product ru + cart|switch|/ru/product/kruzhka/"
		"orders, HPOS on|admin|/wp-admin/admin.php?page=wc-orders"
	)
	local legacy="orders, HPOS off|admin|/wp-admin/edit.php?post_type=shop_order"
	local results="$TMP/$label.tsv"
	: > "$results"
	run_page() {
		local name="$1" jar="$2" path="$3" i code
		for i in $(seq 0 "$RUNS"); do
			if [ "$jar" = switch ]; then
				# The cart back in ro (unmeasured), so the measured page has to map it.
				curl -s -o /dev/null -b "$TMP/$jar" "$BASE/magazin/"
			fi
			rm -f "$LOG"
			if [ -n "$jar" ]; then
				code="$(curl -s -o /dev/null -w '%{http_code}' -b "$TMP/$jar" "$BASE$path")"
			else
				code="$(curl -s -o /dev/null -w '%{http_code}' "$BASE$path")"
			fi
			[ "$code" = 200 ] || { echo "$name: HTTP $code for $path" >&2; exit 1; }
			# Run 0 warms up (first request after a version change, cold rewrite rules).
			[ "$i" = 0 ] && continue
			printf '%s\t%s\n' "$name" "$(tail -n 1 "$LOG")" >> "$results"
		done
	}
	for entry in "${pages[@]}"; do
		IFS='|' read -r name jar path <<< "$entry"
		run_page "$name" "$jar" "$path"
	done
	wpc option update woocommerce_custom_orders_table_enabled no >/dev/null
	IFS='|' read -r name jar path <<< "$legacy"
	run_page "$name" "$jar" "$path"

	kill "$SERVER_PID" 2>/dev/null || true
	wait "$SERVER_PID" 2>/dev/null || true
	SERVER_PID=""
	rm -f "$MU" "$LOG"
	if [ "$plugin" != "$ROOT" ]; then
		rm "$LINK" && ln -s "$ROOT" "$LINK"
	fi
	# Medians per page: name => [ queries, ms ].
	"$PHP_BIN" -r '
		$rows = array();
		foreach ( file( $argv[1], FILE_IGNORE_NEW_LINES ) as $line ) {
			list( $name, $json ) = explode( "\t", $line, 2 );
			$d = json_decode( $json, true );
			$rows[ $name ]["q"][]  = $d["q"];
			$rows[ $name ]["ms"][] = $d["ms"];
		}
		$median = function ( array $v ) { sort( $v ); $n = count( $v ); return $n % 2 ? $v[ intdiv( $n, 2 ) ] : ( $v[ $n / 2 - 1 ] + $v[ $n / 2 ] ) / 2; };
		$out = array();
		foreach ( $rows as $name => $r ) { $out[ $name ] = array( $median( $r["q"] ), $median( $r["ms"] ) ); }
		file_put_contents( $argv[2], json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	' "$results" "$ROOT/.dev/perf-$label.json"
}

labels=()
if [ -n "$REF" ]; then
	WORKTREE="$ROOT/.dev/perf-$REF"
	[ -d "$WORKTREE" ] || git worktree add --detach "$WORKTREE" "$REF" >/dev/null
	measure "$REF" "$WORKTREE"
	labels+=( "$REF" )
fi
BRANCH=branch
[ "$SWITCH" = off ] && BRANCH=branch-off
measure "$BRANCH" "$ROOT"
labels+=( "$BRANCH" )

# The table (Markdown): queries and median server time per page, and the difference.
"$PHP_BIN" -r '
	$files = array_slice( $argv, 1 );
	$data  = array();
	foreach ( $files as $f ) { $data[ basename( $f, ".json" ) ] = json_decode( file_get_contents( $f ), true ); }
	$labels = array_keys( $data );
	$head   = "| Page |";
	$sep    = "|---|";
	foreach ( $labels as $l ) { $head .= " " . substr( $l, 5 ) . " queries | " . substr( $l, 5 ) . " ms |"; $sep .= "---:|---:|"; }
	if ( 2 === count( $labels ) ) { $head .= " Δ queries | Δ time |"; $sep .= "---:|---:|"; }
	echo $head, "\n", $sep, "\n";
	foreach ( array_keys( $data[ end( $labels ) ] ) as $page ) {
		$line = "| " . $page . " |";
		foreach ( $labels as $l ) { $line .= " " . ( $data[ $l ][ $page ][0] ?? "-" ) . " | " . ( $data[ $l ][ $page ][1] ?? "-" ) . " |"; }
		if ( 2 === count( $labels ) && isset( $data[ $labels[0] ][ $page ] ) ) {
			list( $q0, $t0 ) = $data[ $labels[0] ][ $page ];
			list( $q1, $t1 ) = $data[ $labels[1] ][ $page ];
			$line .= sprintf( " %+d | %+.1f%% |", $q1 - $q0, $t0 > 0 ? ( $t1 - $t0 ) / $t0 * 100 : 0 );
		}
		echo $line, "\n";
	}
' $(for l in "${labels[@]}"; do printf '%s ' "$ROOT/.dev/perf-$l.json"; done)
