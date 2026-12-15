<?php
/**
 * The cart follows the current language (spec §5.10): items show as the product or variation of
 * the current language, lines that are the same product in different languages merge, prices do
 * not change, an item without a translation becomes the original. The cart is rebuilt only when
 * its language (kept in the WooCommerce session) differs from the current one.
 */

use DeVorba\Core\Context;
use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Cart;
use DeVorba\Integrations\Woocommerce\Variations;

require_once __DIR__ . '/lib-woo.php';
require_once __DIR__ . '/test-woo-variations.php';
require_once __DIR__ . '/test-woo-stock.php';

/**
 * A fresh cart for the test, filled during a request for $url.
 */
function devorba_test_cart_start( string $url ): void {
	devorba_test_request( $url );
	wc_load_cart();
	WC()->cart->empty_cart();
	WC()->session->set( Cart::SESSION_KEY, null );
}

/**
 * Load the cart from the session in a new request for $url, as WooCommerce does on wp_loaded
 * (the request that filled it left its contents in the session).
 */
function devorba_test_cart_load( string $url ): void {
	WC()->cart->calculate_totals();
	devorba_test_cart_request_end();
	devorba_test_request( $url );
	global $wp_actions;
	unset( $wp_actions['woocommerce_load_cart_from_session'] );
	WC()->cart->set_cart_contents( array() );
	WC()->cart->get_cart();
	// The items are mapped on their first real need (shown, totals): the tests look at them. A
	// 404 main query left by an earlier simulated request would skip it (no mapping on a 404).
	if ( is_404() ) {
		$GLOBALS['wp_query']->init();
	}
	Cart::ensure_localized();
}

function devorba_test_cart_end(): void {
	if ( function_exists( 'WC' ) && WC()->cart ) {
		WC()->cart->empty_cart();
		WC()->session->set( Cart::SESSION_KEY, null );
	}
	unset( $_SERVER['HTTP_X_DEVORBA_LANG'] );
}

/**
 * The only cart line (fails loudly when the cart holds another number of lines).
 */
function devorba_test_cart_line( int $count = 1 ): array {
	$items = WC()->cart->get_cart_contents();
	devorba_assert_eq( count( $items ), $count, 'the cart holds ' . $count . ' line(s)' );
	return $items ? reset( $items ) : array();
}

function test_woo_cart_items_follow_language() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'Mug' ) );
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $ro, 1 );
		devorba_test_cart_load( home_url_raw( '/en/' ) );
		$line = devorba_test_cart_line();
		devorba_assert_eq( $line['product_id'] ?? null, $en, 'en: the item is the en product' );
		devorba_assert_eq( isset( $line['data'] ) ? $line['data']->get_name() : null, 'Mug', 'en: the item has the en name' );
		devorba_assert_eq( WC()->session->get( 'cart' )[ WC()->cart->generate_cart_id( $ro ) ]['product_id'] ?? null, $ro, 'until WooCommerce saves the cart, the session keeps the ro item' );
		WC()->cart->calculate_totals(); // The cart page: totals, WooCommerce saves the cart.
		WC()->cart->set_quantity( $line['key'], 1 ); // A change of the cart on /en/.
		devorba_test_cart_request_end();
		devorba_assert_eq( WC()->session->get( Cart::SESSION_KEY ), 'en', 'a change stores the cart language' );
		devorba_assert_eq( WC()->session->get( 'cart' )[ $line['key'] ]['product_id'] ?? null, $en, 'the session cart holds the en item' );

		devorba_test_cart_load( home_url_raw( '/' ) );
		$line = devorba_test_cart_line();
		devorba_assert_eq( $line['product_id'] ?? null, $ro, 'back on ro: the ro product' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_cart_merges_same_product() {
	list( $ro, $en, $ru ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	try {
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en, 1 );
		devorba_test_request( home_url_raw( '/ru/' ) );
		WC()->cart->add_to_cart( $ru, 2 );
		devorba_assert_eq( count( WC()->cart->get_cart_contents() ), 2, 'two lines before the language change' );
		devorba_test_cart_load( home_url_raw( '/' ) );
		$line = devorba_test_cart_line();
		devorba_assert_eq( $line['product_id'] ?? null, $ro, 'ro: the merged line is the ro product' );
		devorba_assert_eq( $line['quantity'] ?? null, 3, 'ro: the quantities are added' );
		devorba_assert_eq( (float) WC()->cart->get_subtotal(), 30.0, 'the subtotal covers the 3 items' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_cart_variation_mapped() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro = devorba_test_woo_sized_product();
	$en = (int) devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish', 'post_title' => 'T-shirt' ) );
	$mare  = devorba_test_woo_variation_by( $ro, 'mare' );
	$large = (int) Variations::translated_variation( $mare, 'en' );
	devorba_assert( $large > 0, 'Mare has an en translation' );
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $ro, 1, $mare, array( 'attribute_pa_marime' => 'mare' ) );
		devorba_test_cart_load( home_url_raw( '/en/' ) );
		$line = devorba_test_cart_line();
		devorba_assert_eq( $line['product_id'] ?? null, $en, 'en: the en parent' );
		devorba_assert_eq( $line['variation_id'] ?? null, $large, 'en: the en variation' );
		devorba_assert( ( $line['variation']['attribute_pa_marime'] ?? null ) === 'large', 'en: the attribute is the en term' );
		devorba_assert_eq( $line['key'] ?? null, WC()->cart->generate_cart_id( $en, $large, array( 'attribute_pa_marime' => 'large' ) ), 'en: the line key is the en one (adding the en variation again merges)' );
		WC()->cart->add_to_cart( $en, 1, $large, array( 'attribute_pa_marime' => 'large' ) );
		devorba_assert_eq( devorba_test_cart_line()['quantity'] ?? null, 2, 'adding the en variation again adds to the same line' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_cart_missing_translation_keeps_item() {
	devorba_test_langs();
	$ro = devorba_woo_simple( 'Farfurie', 'ro' );
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		$key = WC()->cart->add_to_cart( $ro, 2 );
		devorba_test_cart_load( home_url_raw( '/ru/' ) );
		$line = devorba_test_cart_line();
		devorba_assert_eq( $line['key'] ?? null, $key, 'ru without a translation: the same line' );
		devorba_assert_eq( $line['product_id'] ?? null, $ro, 'ru without a translation: the ro product' );
		devorba_assert_eq( $line['quantity'] ?? null, 2, 'ru without a translation: the same quantity' );
	} finally {
		devorba_test_cart_end();
	}
}

/**
 * ro + ru, no en: an item added on /ru/ shows on /en/ as the original (ro) product, not in
 * Russian, and merges with a line of the original.
 */
function test_woo_cart_missing_translation_falls_back_to_original() {
	devorba_test_langs();
	$ro = devorba_woo_simple( 'Farfurie', 'ro' );
	$ru = (int) devorba_duplicate_post( $ro, 'ru' );
	wp_update_post( array( 'ID' => $ru, 'post_status' => 'publish', 'post_title' => 'Тарелка' ) );
	try {
		devorba_test_cart_start( home_url_raw( '/ru/' ) );
		WC()->cart->add_to_cart( $ru, 2 );
		devorba_test_cart_load( home_url_raw( '/en/' ) );
		$line = devorba_test_cart_line();
		devorba_assert_eq( $line['product_id'] ?? null, $ro, 'en without a translation: the original (ro) product' );
		devorba_assert_eq( isset( $line['data'] ) ? $line['data']->get_name() : null, 'Farfurie', 'en without a translation: the original name' );
		devorba_assert_eq( $line['quantity'] ?? null, 2, 'the same quantity' );
		devorba_assert_eq( $line['key'] ?? null, WC()->cart->generate_cart_id( $ro ), 'the line key is the original one' );
		WC()->cart->add_to_cart( $ro, 1 );
		devorba_assert_eq( devorba_test_cart_line()['quantity'] ?? null, 3, 'adding the original again adds to the same line' );
		WC()->cart->calculate_totals();
		devorba_assert_eq( (float) WC()->cart->get_subtotal(), 30.0, 'the subtotal covers the 3 items' );

		devorba_test_cart_load( home_url_raw( '/ru/' ) );
		devorba_assert_eq( devorba_test_cart_line()['product_id'] ?? null, $ru, 'back on ru: the ru product' );
	} finally {
		devorba_test_cart_end();
	}
}

/**
 * ro + en variable product, no ru: the en variation added on /en/ shows on /ru/ as the ro
 * variation, with the ro term.
 */
function test_woo_cart_missing_variation_translation_falls_back_to_original() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro = devorba_test_woo_sized_product();
	$en = (int) devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish', 'post_title' => 'T-shirt' ) );
	$mare  = devorba_test_woo_variation_by( $ro, 'mare' );
	$large = (int) Variations::translated_variation( $mare, 'en' );
	devorba_assert( $large > 0, 'Mare has an en translation' );
	try {
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en, 1, $large, array( 'attribute_pa_marime' => 'large' ) );
		devorba_test_cart_load( home_url_raw( '/ru/' ) );
		$line = devorba_test_cart_line();
		devorba_assert_eq( $line['product_id'] ?? null, $ro, 'ru without a translation: the ro parent' );
		devorba_assert_eq( $line['variation_id'] ?? null, $mare, 'ru without a translation: the ro variation' );
		devorba_assert( ( $line['variation']['attribute_pa_marime'] ?? null ) === 'mare', 'ru: the attribute is the ro term' );
		devorba_assert_eq( $line['key'] ?? null, WC()->cart->generate_cart_id( $ro, $mare, array( 'attribute_pa_marime' => 'mare' ) ), 'ru: the line key is the ro one' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_cart_totals_unchanged() {
	list( $ro ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro', array( 'regular_price' => '17.50' ) ) );
	$plate = devorba_woo_simple( 'Farfurie', 'ro', array( 'regular_price' => '4' ) );
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $ro, 2 );
		WC()->cart->add_to_cart( $plate, 3 );
		WC()->cart->calculate_totals();
		$before = WC()->cart->get_total( 'edit' );
		devorba_test_cart_load( home_url_raw( '/en/' ) );
		WC()->cart->calculate_totals();
		devorba_assert_eq( WC()->cart->get_total( 'edit' ), $before, 'the total is the same in en' );
		devorba_assert_eq( (float) $before, 47.0, 'the total is 2 x 17.50 + 3 x 4' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_cart_rebuilt_only_on_language_change() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	try {
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en, 1 );
		devorba_test_cart_load( home_url_raw( '/en/' ) );
		devorba_assert_eq( WC()->session->get( Cart::SESSION_KEY ), 'en', 'the cart language is stored' );

		// The cart language matches the request: the session is trusted, nothing is looked up.
		global $wpdb;
		devorba_test_request( home_url_raw( '/en/' ) );
		$queries = $wpdb->num_queries;
		Cart::on_loaded( WC()->cart );
		devorba_assert_eq( $wpdb->num_queries, $queries, 'same language: no query' );

		// An item of another language added: the next load maps it.
		devorba_test_request( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $ro, 1 );
		devorba_test_cart_load( home_url_raw( '/en/' ) );
		$line = devorba_test_cart_line();
		devorba_assert_eq( $line['product_id'] ?? null, $en, 'the ro item added later is mapped to en' );
		devorba_assert_eq( $line['quantity'] ?? null, 2, 'and merged with the en line' );
	} finally {
		devorba_test_cart_end();
	}
}

/**
 * An empty cart writes nothing when loaded; the first item added in the page language stores the
 * cart language with the cart (no rebuild on the next page), an item of another language does not.
 */
function test_woo_cart_language_saved_with_the_first_item() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	try {
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		Cart::on_loaded( WC()->cart );
		devorba_assert( null === WC()->session->get( Cart::SESSION_KEY ), 'an empty cart: nothing stored' );
		WC()->cart->add_to_cart( $en, 1 );
		devorba_test_cart_request_end();
		devorba_assert_eq( WC()->session->get( Cart::SESSION_KEY ), 'en', 'the en item added on /en/: the cart language is stored with it' );

		devorba_test_cart_start( home_url_raw( '/en/' ) );
		Cart::on_loaded( WC()->cart );
		WC()->cart->add_to_cart( $ro, 1 );
		devorba_test_cart_request_end();
		devorba_assert( null === WC()->session->get( Cart::SESSION_KEY ), 'a ro item added on /en/: no cart language (the next load maps it)' );
	} finally {
		devorba_test_cart_end();
	}
}

/**
 * A ro cart of two lines (simple + variation, translated into en) loaded in a new request for
 * $url, without its first real need yet. Returns [ ro simple, en simple ].
 */
function devorba_test_cart_two_lines_loaded( string $url ): array {
	devorba_test_langs();
	devorba_test_woo_sizes();
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	list( $var )     = devorba_woo_trio( devorba_test_woo_sized_product() );
	$mare            = devorba_test_woo_variation_by( $var, 'mare' );
	devorba_test_cart_start( home_url_raw( '/' ) );
	WC()->cart->add_to_cart( $ro, 1 );
	WC()->cart->add_to_cart( $var, 1, $mare, array( 'attribute_pa_marime' => 'mare' ) );
	WC()->cart->calculate_totals();
	devorba_test_request( $url );
	global $wp_actions;
	unset( $wp_actions['woocommerce_load_cart_from_session'] );
	WC()->cart->set_cart_contents( array() );
	return array( $ro, $en );
}

/**
 * The product ids of the cart lines, sorted.
 */
function devorba_test_cart_product_ids(): array {
	$ids = array_map( 'intval', array_column( WC()->cart->get_cart_contents(), 'product_id' ) );
	sort( $ids );
	return $ids;
}

/**
 * Performance: a page that does not use the cart (a classic-theme product or category page)
 * maps nothing; the cart is mapped once, on its first real need (totals calculated).
 */
function test_woo_cart_mapped_lazily_on_first_need() {
	list( $ro, $en ) = devorba_test_cart_two_lines_loaded( home_url_raw( '/en/' ) );
	try {
		$queries = array();
		$spy     = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		WC()->cart->get_cart_from_session();
		$before = devorba_test_cart_product_ids();
		add_filter( 'query', $spy );
		Cart::on_loaded( WC()->cart );
		do_action( 'wp' );
		remove_filter( 'query', $spy );
		devorba_assert_eq( $queries, array(), 'loading the cart on an en page: no mapping query' );
		devorba_assert_eq( devorba_test_cart_product_ids(), $before, 'the items are not mapped yet' );
		devorba_assert( in_array( $ro, $before, true ), 'the cart still holds the ro product' );

		WC()->cart->calculate_totals();
		devorba_assert( in_array( $en, devorba_test_cart_product_ids(), true ), 'totals calculated: the cart is mapped to en' );
	} finally {
		devorba_test_cart_end();
	}
}

/**
 * Admin screens, the heartbeat and a 404 (a missing file served by WordPress) never map the
 * cart, even when WooCommerce calculates its totals there (the Mini-Cart block on a 404 page).
 */
function test_woo_cart_not_mapped_in_admin_heartbeat_or_404() {
	list( $ro, $en ) = devorba_test_cart_two_lines_loaded( home_url_raw( '/en/' ) );
	try {
		WC()->cart->get_cart_from_session();
		$stored = WC()->session->get( 'cart' );

		// A 404 in en.
		devorba_test_go( home_url_raw( '/en/no-such-file.png' ) );
		devorba_assert( is_404(), 'the missing file is a 404' );
		WC()->cart->calculate_totals();
		devorba_assert( ! in_array( $en, devorba_test_cart_product_ids(), true ), '404: the cart is not mapped' );
		devorba_assert_eq( WC()->session->get( 'cart' ), $stored, '404: the session cart is unchanged' );
		$GLOBALS['wp_query']->init();

		// The heartbeat (admin-ajax, the language of the edited post / referer).
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_POST['action'] = 'heartbeat';
		Cart::on_loaded( WC()->cart );
		WC()->cart->calculate_totals();
		devorba_assert( ! in_array( $en, devorba_test_cart_product_ids(), true ), 'heartbeat: the cart is not mapped' );
		unset( $_POST['action'] );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		// An admin screen.
		set_current_screen( 'dashboard' );
		Cart::on_loaded( WC()->cart );
		WC()->cart->calculate_totals();
		devorba_assert( ! in_array( $en, devorba_test_cart_product_ids(), true ), 'admin: the cart is not mapped' );
		devorba_assert( in_array( $ro, devorba_test_cart_product_ids(), true ), 'the cart keeps the ro product' );
	} finally {
		unset( $_POST['action'] );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		$GLOBALS['current_screen'] = null;
		$GLOBALS['wp_query']->init();
		devorba_test_cart_end();
	}
}

/**
 * A request that names cart lines by key (here the mini cart's remove link) maps the cart at
 * load: the keys it names are those of the localized cart.
 */
function test_woo_cart_mapped_at_load_when_a_line_is_named() {
	list( , $en ) = devorba_test_cart_two_lines_loaded( home_url_raw( '/en/?remove_item=x' ) );
	try {
		$_REQUEST['remove_item'] = 'x';
		WC()->cart->get_cart_from_session();
		devorba_assert( in_array( $en, devorba_test_cart_product_ids(), true ), 'remove_item in the request: mapped at load' );
	} finally {
		unset( $_GET['remove_item'], $_REQUEST['remove_item'] );
		devorba_test_cart_end();
	}
}

/**
 * A cart holding $quantity of the ro product $ro, saved on /, then loaded (not used yet) in a new
 * request for $url; $add_param puts ?add-to-cart= in the request as the classic add does.
 */
function devorba_test_cart_ro_loaded_for_add( int $ro, int $quantity, string $url, ?int $add_param = null ): void {
	devorba_test_cart_start( home_url_raw( '/' ) );
	WC()->cart->add_to_cart( $ro, $quantity );
	WC()->cart->calculate_totals();
	devorba_test_request( $url );
	if ( null !== $add_param ) {
		$_REQUEST['add-to-cart'] = (string) $add_param;
	}
	global $wp_actions;
	unset( $wp_actions['woocommerce_load_cart_from_session'] );
	WC()->cart->set_cart_contents( array() );
	WC()->cart->get_cart_from_session();
	wc_clear_notices();
}

/**
 * Sold individually: ro X in the cart, en X added on /en/ (the classic ?add-to-cart= request and
 * a direct WC_Cart::add_to_cart() call): refused, the cart keeps one line of 1, as in 0.7.2.
 */
function test_woo_cart_add_validated_against_the_mapped_cart_sold_individually() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro', array( 'sold_individually' => true ) ) );
	devorba_assert( wc_get_product( $en )->is_sold_individually(), 'the en product is sold individually too' );
	try {
		foreach ( array( 'classic ?add-to-cart=' => $en, 'direct add_to_cart()' => null ) as $how => $param ) {
			devorba_test_cart_ro_loaded_for_add( $ro, 1, home_url_raw( '/en/' . ( $param ? '?add-to-cart=' . $param : '' ) ), $param );
			$key  = WC()->cart->add_to_cart( $en, 1 );
			$line = devorba_test_cart_line();
			devorba_assert( false === $key, $how . ': adding the en product again is refused' );
			devorba_assert_eq( array( $line['product_id'] ?? null, $line['quantity'] ?? null ), array( $en, 1 ), $how . ': one en line of 1' );
			unset( $_REQUEST['add-to-cart'] );
		}
	} finally {
		unset( $_REQUEST['add-to-cart'] );
		wc_clear_notices();
		devorba_test_cart_end();
	}
}

/**
 * Stock: 2 left, 2 ro X in the cart; one en X more is refused (the cart counts the 2 as en X).
 */
function test_woo_cart_add_validated_against_the_mapped_cart_stock() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro', array( 'manage_stock' => true, 'stock_quantity' => 2 ) ) );
	devorba_assert_eq( wc_get_product( $en )->get_stock_quantity(), 2, 'the en product has the shared stock of 2' );
	try {
		devorba_test_cart_ro_loaded_for_add( $ro, 2, home_url_raw( '/en/' ) );
		$key  = WC()->cart->add_to_cart( $en, 1 );
		$line = devorba_test_cart_line();
		devorba_assert( false === $key, 'a third item over a stock of 2 is refused' );
		devorba_assert_eq( array( $line['product_id'] ?? null, $line['quantity'] ?? null ), array( $en, 2 ), 'the cart keeps 2 en items' );
	} finally {
		wc_clear_notices();
		devorba_test_cart_end();
	}
}

/**
 * The key add_to_cart() returns is the key of the line in the cart (extensions hang child lines
 * off it): an item added in another language is not re-keyed during the add, and the cart is
 * mapped once per request, not again on each add.
 */
function test_woo_cart_added_key_kept_and_no_mapping_per_add() {
	list( $ro_x )      = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	list( $ro_y )      = devorba_woo_trio( devorba_woo_simple( 'Farfurie', 'ro' ) );
	list( $ro_z, $en_z ) = devorba_woo_trio( devorba_woo_simple( 'Lingura', 'ro' ) );
	try {
		devorba_test_cart_ro_loaded_for_add( $ro_x, 1, home_url_raw( '/en/' ) );
		$key = WC()->cart->add_to_cart( $ro_y, 1 );
		devorba_assert( is_string( $key ) && isset( WC()->cart->get_cart_contents()[ $key ] ), 'the returned key is the key of the line in the cart' );
		devorba_assert_eq( WC()->cart->get_cart_contents()[ $key ]['product_id'] ?? null, $ro_y, 'the ro item added on /en/ stays as added until the next load' );

		$calls = 0;
		$spy   = static function ( $sql ) use ( &$calls ) {
			if ( false !== strpos( (string) $sql, 'devorba_translations' ) ) {
				++$calls;
			}
			return $sql;
		};
		// Cold caches: a mapping of the cart would read the rows of its lines again.
		wp_cache_flush();
		wc_get_product( $en_z );
		add_filter( 'query', $spy );
		$key = WC()->cart->add_to_cart( $en_z, 1 );
		remove_filter( 'query', $spy );
		devorba_assert( isset( WC()->cart->get_cart_contents()[ $key ] ), 'the en item: its key is in the cart' );
		devorba_assert( $calls <= 1, 'a second add does not map the cart again (' . $calls . ' queries of the translations table)' );
	} finally {
		wc_clear_notices();
		devorba_test_cart_end();
	}
}

/**
 * The cart session of a logged-in customer, as a request of $user reads it from storage (a new
 * WC_Session_Handler: every request has its own copy of the session data).
 */
function devorba_test_cart_user_session(): \WC_Session_Handler {
	$session = new \WC_Session_Handler();
	$session->init_session_cookie();
	return $session;
}

/**
 * Pilot 0.7.2 (update072-06): ro + ru wipers (no en) and a ru tyre variation in the cart of a new
 * customer; the /ru/ cart showed both lines, the /en/ cart only the wipers. The session cart had
 * lost the variation, the saved (persistent) cart still had both ru lines; no notice.
 *
 * Cause: WooCommerce saves the whole session at the end of each request, so a request that writes
 * the session overwrites what a concurrent request saved meanwhile. A request that only reads the
 * cart (an admin screen, the heartbeat, a default-language request such as /favicon.ico) wrote it
 * because the cart was localized there: the cart of the slow request, read before the variation
 * was added and saved after it, replaced the session cart. Localizing a cart that WooCommerce does
 * not save in that request must write nothing (session or saved cart).
 */
function test_woo_cart_read_in_another_language_does_not_undo_a_concurrent_add() {
	devorba_test_cart_race( home_url_raw( '/' ), false );
}

/**
 * The end of a simulated request: what runs at shutdown before WooCommerce saves the session.
 */
function devorba_test_cart_request_end(): void {
	if ( method_exists( Cart::class, 'before_session_save' ) ) {
		Cart::before_session_save();
	}
}

/**
 * Pilot 0.7.3: the CART or CHECKOUT PAGE opened in another language than the cart's while an
 * item is added (cart page ~0.8 s, add ~0.65 s): the add was lost, 10 of 10 (guest and logged in).
 * The page maps the cart and WooCommerce saves the mapped copy (calculate_totals -> set_session):
 * a pure view wrote the session. It must leave the cart added meanwhile, in any language.
 */
/**
 * Pilot 0.7.4: a cart holding an item without a translation in some languages (ru + ro wipers,
 * no en) stored in en (as the ro original); the ro cart page maps nothing (the line is already
 * the ro product), yet WooCommerce saves the session: the shipping packages carry the page
 * language (Texts::tag_packages), so the rates cached in the session are worked out again for
 * ro. An add made meanwhile was lost (5/5, ro <-> en), the saved cart kept it. Any view that
 * changes the session must keep the cart stored meanwhile.
 */
function test_woo_cart_view_that_maps_nothing_does_not_undo_a_concurrent_add() {
	devorba_test_langs();
	$ro = devorba_woo_simple( 'Ștergătoare', 'ro', array( 'regular_price' => '389' ) );
	$ru = (int) devorba_duplicate_post( $ro, 'ru' );
	wp_update_post( array( 'ID' => $ru, 'post_status' => 'publish', 'post_title' => 'Дворники' ) );
	update_option( 'woocommerce_ship_to_countries', '' );
	update_option( 'woocommerce_specific_allowed_countries', array( 'GB' ) );
	update_option( 'woocommerce_allowed_countries', 'specific' );
	update_option( 'woocommerce_default_country', 'GB' );
	$zone = new \WC_Shipping_Zone();
	$zone->set_zone_name( 'GB' );
	$zone->add_location( 'GB', 'country' );
	$zone->save();
	$zone->add_shipping_method( 'free_shipping' );
	\WC_Cache_Helper::get_transient_version( 'shipping', true );

	$user    = (int) wp_insert_user( array( 'user_login' => 'devorba_cart_ship', 'user_pass' => wp_generate_password(), 'role' => 'customer' ) );
	$session = WC()->session;
	$ship    = get_option( 'woocommerce_ship_to_countries' );
	wp_set_current_user( $user );
	try {
		// The ru wipers added on /ru/, then the en cart page (the cart stored in en, as the ro line).
		WC()->session = devorba_test_cart_user_session();
		devorba_test_cart_start( home_url_raw( '/ru/' ) );
		WC()->customer->set_shipping_country( 'GB' );
		WC()->cart->add_to_cart( $ru, 1 );
		WC()->cart->calculate_totals();
		devorba_test_cart_request_end();
		WC()->session->save_data();
		devorba_test_cart_user_request( home_url_raw( '/en/cart/' ) );
		WC()->cart->calculate_totals();
		devorba_test_cart_request_end();
		WC()->session->save_data();
		$stored = devorba_test_cart_user_session();
		devorba_assert_eq( array( (int) ( current( (array) $stored->get( 'cart' ) )['product_id'] ?? 0 ), $stored->get( Cart::SESSION_KEY ) ), array( $ro, 'en' ), 'stored in en, as the ro wipers' );
		devorba_assert( null !== $stored->get( 'shipping_for_package_0' ), 'the en rates are in the session' );

		// The ro cart page (slow) ...
		devorba_test_cart_user_request( home_url_raw( '/cos/' ) );
		WC()->cart->calculate_totals();
		devorba_assert_eq( (int) ( devorba_test_cart_line()['product_id'] ?? 0 ), $ro, 'the ro page shows the same ro line' );
		$view = WC()->session;

		// ... while another request adds the wipers again (quantity 2) and saves.
		$other = devorba_test_cart_user_session();
		$cart  = (array) $other->get( 'cart' );
		$key   = key( $cart );
		$cart[ $key ]['quantity'] = 2;
		$other->set( 'cart', $cart );
		$other->save_data();

		WC()->session = $view;
		devorba_test_cart_request_end();
		$view->save_data();
		$line = current( (array) devorba_test_cart_user_session()->get( 'cart' ) );
		devorba_assert_eq( (int) ( $line['quantity'] ?? 0 ), 2, 'the session cart keeps the quantity added meanwhile' );
	} finally {
		update_option( 'woocommerce_ship_to_countries', $ship );
		devorba_test_cart_end();
		WC()->session = $session;
		wp_set_current_user( 0 );
	}
}

function test_woo_cart_page_in_another_language_does_not_undo_a_concurrent_add() {
	foreach ( array( '/en/cart/', '/cos/' ) as $path ) {
		devorba_test_cart_race( home_url_raw( $path ), true );
	}
}

/**
 * A new request of the logged-in customer for $url (and request params $params), its cart loaded
 * from the stored session.
 */
function devorba_test_cart_user_request( string $url, array $params = array() ): void {
	WC()->session = devorba_test_cart_user_session();
	devorba_test_request( $url );
	foreach ( $params as $k => $v ) {
		$_GET[ $k ]     = $v;
		$_REQUEST[ $k ] = $v;
	}
	global $wp_actions;
	unset( $wp_actions['woocommerce_load_cart_from_session'] );
	WC()->cart->set_cart_contents( array() );
	WC()->cart->get_cart();
}

/**
 * The en cart page of a cart stored in ru: with no other change meanwhile, the mapped cart and its
 * language are saved (the next views need no mapping). When another request changed the cart
 * meanwhile, the stored cart wins and stays in ru; the keys of the en lines shown on the page
 * (remove link, cart form) still work on the next request, which changes the cart and stores it
 * mapped, with its language.
 */
function test_woo_cart_page_view_saves_or_keeps_the_stored_cart_and_its_keys_work() {
	devorba_test_langs();
	list( , $en_cana, $ru_cana ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	list( , $en_pix, $ru_pix )   = devorba_woo_trio( devorba_woo_simple( 'Pix', 'ro' ) );
	list( , $en_caiet, $ru_caiet ) = devorba_woo_trio( devorba_woo_simple( 'Caiet', 'ro' ) );
	$user    = (int) wp_insert_user( array( 'user_login' => 'devorba_cart_keys', 'user_pass' => wp_generate_password(), 'role' => 'customer' ) );
	$session = WC()->session;
	$ids     = static function ( $s ) {
		return array_map( 'intval', array_column( (array) $s->get( 'cart' ), 'product_id' ) );
	};
	wp_set_current_user( $user );
	try {
		$add_ru = static function ( array $products ) {
			devorba_test_cart_user_request( home_url_raw( '/ru/' ) );
			foreach ( $products as $id ) {
				WC()->cart->add_to_cart( $id, 1 );
			}
			WC()->cart->calculate_totals();
			devorba_test_cart_request_end();
			WC()->session->save_data();
		};
		WC()->session = devorba_test_cart_user_session();
		devorba_test_cart_start( home_url_raw( '/ru/' ) );
		WC()->session->save_data();
		$add_ru( array( $ru_cana ) );
		devorba_assert_eq( $ids( devorba_test_cart_user_session() ), array( $ru_cana ), 'stored: the ru mug' );

		// The en cart page alone: the mapped cart is saved, with its language.
		devorba_test_cart_user_request( home_url_raw( '/en/cart/' ) );
		WC()->cart->calculate_totals();
		devorba_test_cart_request_end();
		WC()->session->save_data();
		$stored = devorba_test_cart_user_session();
		devorba_assert_eq( array( $ids( $stored ), $stored->get( Cart::SESSION_KEY ) ), array( array( $en_cana ), 'en' ), 'a view alone saves the en cart and its language' );

		// A ru page that shows the mini cart (mapped) without saving it (no totals): the stored
		// cart and its language stay en (wp65 e2e: the next ru fragments came in en).
		devorba_test_cart_user_request( home_url_raw( '/ru/' ) );
		do_action( 'woocommerce_before_mini_cart' );
		devorba_assert_eq( array_map( 'intval', array_column( WC()->cart->get_cart_contents(), 'product_id' ) ), array( $ru_cana ), 'the ru mini cart shows the ru mug' );
		devorba_test_cart_request_end();
		WC()->session->save_data();
		$stored = devorba_test_cart_user_session();
		devorba_assert_eq( array( $ids( $stored ), $stored->get( Cart::SESSION_KEY ) ), array( array( $en_cana ), 'en' ), 'not saved by WooCommerce: the en cart keeps its language' );

		// Back to ru (an add on /ru/), then the en cart page while a ru item is added meanwhile.
		$add_ru( array( $ru_pix ) );
		devorba_test_cart_user_request( home_url_raw( '/en/cart/' ) );
		do_action( 'woocommerce_check_cart_items' );
		WC()->cart->calculate_totals();
		$keys = array();
		foreach ( WC()->cart->get_cart_contents() as $key => $line ) {
			$keys[ (int) $line['product_id'] ] = $key;
		}
		devorba_assert_eq( array_keys( $keys ), array( $en_cana, $en_pix ), 'the en cart page shows the en lines' );
		$view = WC()->session;
		// Another request (its own process) adds the ru notebook and saves the session.
		$other = devorba_test_cart_user_session();
		$cart  = (array) $other->get( 'cart' );
		$key   = WC()->cart->generate_cart_id( $ru_caiet );
		$cart[ $key ] = array(
			'key'               => $key,
			'product_id'        => $ru_caiet,
			'variation_id'      => 0,
			'variation'         => array(),
			'quantity'          => 1,
			'data_hash'         => wc_get_cart_item_data_hash( wc_get_product( $ru_caiet ) ),
			'line_tax_data'     => array( 'subtotal' => array(), 'total' => array() ),
			'line_subtotal'     => 10.0,
			'line_subtotal_tax' => 0,
			'line_total'        => 10.0,
			'line_tax'          => 0,
		);
		$other->set( 'cart', $cart );
		$other->save_data();
		WC()->session = $view;
		devorba_test_cart_request_end();
		$view->save_data();
		$stored = devorba_test_cart_user_session();
		devorba_assert_eq( $ids( $stored ), array( $ru_cana, $ru_pix, $ru_caiet ), 'the cart changed meanwhile: the stored ru cart wins, the notebook stays' );
		devorba_assert( 'en' !== $stored->get( Cart::SESSION_KEY ), 'and its language is not en' );

		// The remove link of the en Pix line, rendered by that page.
		devorba_test_cart_user_request( home_url_raw( '/en/cart/' ), array( 'remove_item' => $keys[ $en_pix ] ) );
		devorba_assert( WC()->cart->remove_cart_item( $keys[ $en_pix ] ), 'the en key of the remove link is found' );
		WC()->cart->calculate_totals();
		devorba_test_cart_request_end();
		WC()->session->save_data();
		$stored = devorba_test_cart_user_session();
		devorba_assert_eq( array( $ids( $stored ), $stored->get( Cart::SESSION_KEY ) ), array( array( $en_cana, $en_caiet ), 'en' ), 'the change stores the cart mapped, with its language' );

		// The cart form of the en page: quantity 3 for the mug line.
		devorba_test_cart_user_request( home_url_raw( '/en/cart/' ), array( 'cart' => array( $keys[ $en_cana ] => array( 'qty' => 3 ) ) ) );
		devorba_assert( WC()->cart->set_quantity( $keys[ $en_cana ], 3 ), 'the en key of the cart form is found' );
		devorba_test_cart_request_end();
		WC()->session->save_data();
		$line = current( (array) devorba_test_cart_user_session()->get( 'cart' ) );
		devorba_assert_eq( array( $line['product_id'] ?? null, $line['quantity'] ?? null ), array( $en_cana, 3 ), 'the en mug, 3' );
	} finally {
		unset( $_GET['remove_item'], $_REQUEST['remove_item'], $_GET['cart'], $_REQUEST['cart'] );
		devorba_test_cart_end();
		WC()->session = $session;
		wp_set_current_user( 0 );
	}
}

/**
 * The en cart page of a ru cart while another request logs the customer out (the stored session
 * row is deleted): the view does not write the mapped cart back into a new row.
 */
function test_woo_cart_view_does_not_recreate_a_destroyed_session_with_the_cart() {
	devorba_test_langs();
	list( , , $ru_cana ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	$user    = (int) wp_insert_user( array( 'user_login' => 'devorba_cart_gone', 'user_pass' => wp_generate_password(), 'role' => 'customer' ) );
	$session = WC()->session;
	wp_set_current_user( $user );
	try {
		WC()->session = devorba_test_cart_user_session();
		devorba_test_cart_start( home_url_raw( '/ru/' ) );
		WC()->cart->add_to_cart( $ru_cana, 1 );
		WC()->cart->calculate_totals();
		devorba_test_cart_request_end();
		WC()->session->save_data();

		devorba_test_cart_user_request( home_url_raw( '/en/cart/' ) );
		WC()->cart->calculate_totals();
		// Meanwhile: logout in another request (WooCommerce deletes the session row).
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'woocommerce_sessions', array( 'session_key' => (string) $user ) );
		devorba_test_cart_request_end();
		WC()->session->save_data();
		$row = $wpdb->get_var( $wpdb->prepare( "SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s", (string) $user ) );
		$data = null === $row ? array() : (array) maybe_unserialize( $row );
		devorba_assert( ! isset( $data['cart'] ) && ! isset( $data[ Cart::SESSION_KEY ] ), 'the destroyed session gets no cart back' );
	} finally {
		devorba_test_cart_end();
		WC()->session = $session;
		wp_set_current_user( 0 );
	}
}

/**
 * A session handler without a snapshot (the Store API Cart-Token one is not a
 * WC_Session_Handler): a mapped cart WooCommerce saved keeps its language, as in 0.7.3, so the
 * next request in that language does not map it again.
 */
function test_woo_cart_language_saved_without_a_snapshot() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	$session = WC()->session;
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $ro, 1 );
		WC()->cart->calculate_totals();
		devorba_test_cart_request_end();
		$data = array( 'cart' => maybe_serialize( WC()->session->get( 'cart' ) ), Cart::SESSION_KEY => 'ro' );
		WC()->session = new class( $data ) extends \WC_Session {
			public function __construct( array $data ) {
				$this->_data = $data;
			}
		};
		devorba_test_request( home_url_raw( '/en/' ) );
		global $wp_actions;
		unset( $wp_actions['woocommerce_load_cart_from_session'] );
		WC()->cart->set_cart_contents( array() );
		WC()->cart->get_cart();
		WC()->cart->calculate_totals();
		devorba_test_cart_request_end();
		devorba_assert_eq( WC()->session->get( Cart::SESSION_KEY ), 'en', 'the mapped cart saved: its language is saved too' );
		devorba_assert_eq( (int) ( current( (array) WC()->session->get( 'cart' ) )['product_id'] ?? 0 ), $en, 'the session holds the en line' );
	} finally {
		WC()->session = $session;
		devorba_test_cart_end();
	}
}

/**
 * Store API requests that change the cart count as changes (the mapped cart and its language
 * are saved); reads, a shipping rate choice and the customer update do not.
 */
function test_woo_cart_store_api_changes_are_cart_changes() {
	$method = $_SERVER['REQUEST_METHOD'] ?? null;
	$cases  = array(
		array( 'POST', '/wp-json/wc/store/v1/cart/add-item', true ),
		array( 'POST', '/wp-json/wc/store/v1/cart/update-item', true ),
		array( 'POST', '/wp-json/wc/store/v1/cart/extensions', true ),

		array( 'POST', '/en/wp-json/wc/store/cart/remove-item', true ),
		array( 'GET', '/wp-json/wc/store/v1/cart', false ),
		array( 'POST', '/wp-json/wc/store/v1/cart/select-shipping-rate', false ),
		array( 'POST', '/wp-json/wc/store/v1/cart/update-customer', false ),
		array( 'POST', '/wp-json/wc/store/v1/checkout', false ),
	);
	$check  = new \ReflectionMethod( Cart::class, 'is_store_api_cart_change' );
	$check->setAccessible( true );
	try {
		foreach ( $cases as list( $verb, $path, $expected ) ) {
			$_SERVER['REQUEST_METHOD'] = $verb;
			devorba_test_request( home_url_raw( $path ) );
			devorba_assert_eq( $check->invoke( null ), $expected, $verb . ' ' . $path );
		}
		// The blocks send the customer update and the shipping rate in a batch.
		$batch = static function ( array $paths ) {
			$requests = array();
			foreach ( $paths as $path ) {
				$requests[] = array( 'method' => 'POST', 'path' => $path, 'body' => array() );
			}
			return wp_json_encode( array( 'requests' => $requests ) );
		};
		$batches = array(
			'only update-customer'                  => array( array( '/wc/store/v1/cart/update-customer' ), false ),
			'select-shipping-rate + update-customer' => array( array( '/wc/store/v1/cart/select-shipping-rate', '/wc/store/v1/cart/update-customer' ), false ),
			'update-customer + add-item'            => array( array( '/wc/store/v1/cart/update-customer', '/wc/store/v1/cart/add-item' ), true ),
			'update-item'                           => array( array( '/wc/store/v1/cart/update-item?key=x' ), true ),
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		foreach ( $batches as $what => list( $paths, $expected ) ) {
			$GLOBALS['HTTP_RAW_POST_DATA'] = $batch( $paths );
			devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/batch' ) );
			devorba_assert_eq( $check->invoke( null ), $expected, 'batch: ' . $what );
		}
		$GLOBALS['HTTP_RAW_POST_DATA'] = 'not json';
		devorba_assert_eq( $check->invoke( null ), false, 'batch: an unreadable body is a view' );
	} finally {
		unset( $GLOBALS['HTTP_RAW_POST_DATA'] );
		if ( null === $method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $method;
		}
	}
}

/**
 * The race: the wipers added on /ru/; a slow request for $slow_url reads the cart (and, with
 * $cart_page, shows it as the cart page: totals calculated, WooCommerce saves the cart); another
 * request adds the ru tyre variation and saves; then the slow request ends. The session cart
 * must hold both lines, and the slow request must not rewrite the saved cart.
 */
function devorba_test_cart_race( string $slow_url, bool $cart_page ): void {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro_wipers = devorba_woo_simple( 'Ștergătoare', 'ro', array( 'regular_price' => '389' ) );
	$ru_wipers = (int) devorba_duplicate_post( $ro_wipers, 'ru' );
	wp_update_post( array( 'ID' => $ru_wipers, 'post_status' => 'publish', 'post_title' => 'Дворники' ) );
	list( $ro_tyre, $en_tyre, $ru_tyre ) = devorba_woo_trio( devorba_test_woo_sized_product() );
	$ru_mare  = (int) Variations::translated_variation( devorba_test_woo_variation_by( $ro_tyre, 'mare' ), 'ru' );
	$en_large = (int) Variations::translated_variation( devorba_test_woo_variation_by( $ro_tyre, 'mare' ), 'en' );
	devorba_assert( $ru_mare > 0 && $en_large > 0, 'Mare has ru and en variations' );
	$ru_attrs = wc_get_product( $ru_mare )->get_variation_attributes();
	$label    = wp_parse_url( $slow_url, PHP_URL_PATH ) . ( $cart_page ? ' (cart page)' : '' ) . ': ';

	$user    = (int) wp_insert_user( array( 'user_login' => 'devorba_cart_race_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'customer' ) );
	$saved   = '_woocommerce_persistent_cart_' . get_current_blog_id();
	$session = WC()->session;
	wp_set_current_user( $user );
	try {
		// The wipers added on /ru/: the session and the saved cart hold the ru line.
		WC()->session = devorba_test_cart_user_session();
		devorba_test_cart_start( home_url_raw( '/ru/' ) );
		WC()->cart->add_to_cart( $ru_wipers, 1 );
		WC()->cart->calculate_totals();
		WC()->session->save_data();
		$saved_before = get_user_meta( $user, $saved, true );

		// A slow request in another language reads the cart from the session ...
		WC()->session = devorba_test_cart_user_session();
		devorba_test_request( $slow_url );
		global $wp_actions;
		unset( $wp_actions['woocommerce_load_cart_from_session'] );
		WC()->cart->set_cart_contents( array() );
		WC()->cart->get_cart();
		if ( $cart_page ) {
			// The cart page: the cart checks, then totals (WooCommerce saves the cart to the session).
			do_action( 'woocommerce_check_cart_items' );
			WC()->cart->calculate_totals();
			wc_clear_notices();
		} else {
			Cart::ensure_localized(); // Worst case: the slow request shows the cart (classic mini cart).
		}
		$shown = devorba_test_cart_line()['product_id'] ?? null;
		devorba_assert( $ru_wipers !== $shown, $label . 'the slow request shows the wipers mapped from ru' );
		devorba_assert_eq( get_user_meta( $user, $saved, true ), $saved_before, $label . 'showing the cart did not rewrite the saved cart' );
		$slow = WC()->session;

		// ... while another request adds the ru tyre variation and saves the session ...
		$other = devorba_test_cart_user_session();
		$cart  = (array) $other->get( 'cart' );
		$key   = WC()->cart->generate_cart_id( $ru_tyre, $ru_mare, $ru_attrs );
		$cart[ $key ] = array(
			'key'               => $key,
			'product_id'        => $ru_tyre,
			'variation_id'      => $ru_mare,
			'variation'         => $ru_attrs,
			'quantity'          => 1,
			'data_hash'         => wc_get_cart_item_data_hash( wc_get_product( $ru_mare ) ),
			'line_tax_data'     => array( 'subtotal' => array(), 'total' => array() ),
			'line_subtotal'     => 12.0,
			'line_subtotal_tax' => 0,
			'line_total'        => 12.0,
			'line_tax'          => 0,
		);
		$other->set( 'cart', $cart );
		$other->save_data();
		$items = array( 'cart' => $cart );
		foreach ( $items['cart'] as $k => $line ) {
			unset( $items['cart'][ $k ]['data'] );
		}
		update_user_meta( $user, $saved, $items );
		$saved_by_add = get_user_meta( $user, $saved, true );

		// ... then the slow request ends: WooCommerce saves its session if it changed.
		WC()->session = $slow;
		devorba_test_cart_request_end();
		$slow->save_data();

		$stored = devorba_test_cart_user_session();
		$lines  = array();
		foreach ( (array) $stored->get( 'cart' ) as $line ) {
			$lines[] = (int) $line['product_id'] . '/' . (int) $line['variation_id'];
		}
		sort( $lines );
		$expected = array( $ru_tyre . '/' . $ru_mare, $ru_wipers . '/0' );
		sort( $expected );
		devorba_assert_eq( $lines, $expected, $label . 'the session cart still holds the variation added meanwhile' );
		devorba_assert_eq( get_user_meta( $user, $saved, true ), $saved_by_add, $label . 'the slow request did not rewrite the saved cart' );

		// The /en/ cart then shows both lines: the wipers as the original, the tyre in en.
		WC()->session = $stored;
		devorba_test_request( home_url_raw( '/en/' ) );
		unset( $wp_actions['woocommerce_load_cart_from_session'] );
		WC()->cart->set_cart_contents( array() );
		WC()->cart->get_cart();
		Cart::ensure_localized();
		$shown = array();
		foreach ( WC()->cart->get_cart_contents() as $line ) {
			$shown[] = (int) $line['product_id'] . '/' . (int) $line['variation_id'];
		}
		sort( $shown );
		$expected = array( $en_tyre . '/' . $en_large, $ro_wipers . '/0' );
		sort( $expected );
		devorba_assert_eq( $shown, $expected, $label . '/en/: the wipers (original) and the en tyre variation' );
	} finally {
		devorba_test_cart_end();
		WC()->session = $session;
		wp_set_current_user( 0 );
	}
}

function test_woo_cart_one_language_untouched() {
	devorba_test_langs( array( 'ro' ) );
	$ro = devorba_woo_simple( 'Cana', 'ro' );
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		$key = WC()->cart->add_to_cart( $ro, 1 );
		devorba_test_cart_load( home_url_raw( '/' ) );
		devorba_assert_eq( devorba_test_cart_line()['key'] ?? null, $key, 'one language: the same line' );
		devorba_assert( null === WC()->session->get( Cart::SESSION_KEY ), 'one language: nothing stored in the session' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_cart_store_api_follows_header() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'Mug' ) );
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $ro, 1 );
		WC()->cart->calculate_totals();
		$total = WC()->cart->get_total( 'edit' );

		$_SERVER['HTTP_X_DEVORBA_LANG'] = 'en';
		devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/cart' ) );
		global $wp_actions;
		unset( $wp_actions['woocommerce_load_cart_from_session'] );
		WC()->cart->set_cart_contents( array() );
		$response = rest_ensure_response( rest_do_request( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) ) );
		devorba_assert_eq( $response->get_status(), 200, 'the cart answers 200' );
		$data = $response->get_data();
		devorba_assert_eq( $data['items'][0]['name'] ?? null, 'Mug', 'the ro item is rendered with its en name' );
		devorba_assert_eq( $data['items'][0]['id'] ?? null, $en, 'the ro item is the en product' );
		devorba_assert_eq( Context::current(), 'en', 'the request stays en' );
		devorba_assert_eq( WC()->cart->get_total( 'edit' ), $total, 'the total is unchanged' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_cart_store_api_falls_back_to_original() {
	devorba_test_langs();
	$ro = devorba_woo_simple( 'Farfurie', 'ro' );
	$ru = (int) devorba_duplicate_post( $ro, 'ru' );
	wp_update_post( array( 'ID' => $ru, 'post_status' => 'publish', 'post_title' => 'Тарелка' ) );
	try {
		devorba_test_cart_start( home_url_raw( '/ru/' ) );
		WC()->cart->add_to_cart( $ru, 1 );
		WC()->cart->calculate_totals();
		$total = WC()->cart->get_total( 'edit' );

		$_SERVER['HTTP_X_DEVORBA_LANG'] = 'en';
		devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/cart' ) );
		global $wp_actions;
		unset( $wp_actions['woocommerce_load_cart_from_session'] );
		WC()->cart->set_cart_contents( array() );
		$response = rest_ensure_response( rest_do_request( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) ) );
		devorba_assert_eq( $response->get_status(), 200, 'the cart answers 200' );
		$data = $response->get_data();
		devorba_assert_eq( $data['items'][0]['id'] ?? null, $ro, 'en without a translation: the original product' );
		devorba_assert_eq( $data['items'][0]['name'] ?? null, 'Farfurie', 'en without a translation: the original name' );
		devorba_assert_eq( WC()->cart->get_total( 'edit' ), $total, 'the total is unchanged' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_cart_saved_cart_merged_at_login_is_mapped() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	$user = wp_insert_user( array( 'user_login' => 'devorba_cart_buyer', 'user_pass' => wp_generate_password(), 'role' => 'customer' ) );
	try {
		// The customer's saved cart, filled on en in an earlier visit.
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en, 1 );
		WC()->cart->calculate_totals();
		$saved = WC()->session->get( 'cart' );

		// Guest cart on ro, its language stored.
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $ro, 2 );
		devorba_test_cart_load( home_url_raw( '/' ) );
		devorba_assert_eq( WC()->session->get( Cart::SESSION_KEY ), 'ro', 'the guest cart is ro' );

		// Login on a ro page: WooCommerce merges the saved en cart while loading.
		wp_set_current_user( (int) $user );
		update_user_meta( (int) $user, '_woocommerce_persistent_cart_' . get_current_blog_id(), array( 'cart' => $saved ) );
		update_user_meta( (int) $user, '_woocommerce_load_saved_cart_after_login', 1 );
		devorba_test_cart_load( home_url_raw( '/' ) );
		$line = devorba_test_cart_line();
		devorba_assert_eq( $line['product_id'] ?? null, $ro, 'the saved en line is mapped to ro' );
		devorba_assert_eq( $line['quantity'] ?? null, 3, 'and merged with the ro line' );
		$persistent = get_user_meta( (int) $user, '_woocommerce_persistent_cart_' . get_current_blog_id(), true );
		$first      = is_array( $persistent ) && ! empty( $persistent['cart'] ) ? reset( $persistent['cart'] ) : array();
		devorba_assert_eq( array( count( (array) ( $persistent['cart'] ?? array() ) ), $first['product_id'] ?? null, isset( $first['data'] ) ), array( 1, $ro, false ), 'the saved cart now holds the ro line, without the product object' );
	} finally {
		devorba_test_cart_end();
		wp_set_current_user( 0 );
	}
}

function test_woo_cart_order_again_and_restore_forget_language() {
	devorba_test_langs();
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->session->set( Cart::SESSION_KEY, 'ro' );
		$_GET['order_again'] = '12';
		Cart::on_load_start();
		devorba_assert( null === WC()->session->get( Cart::SESSION_KEY ), 'order again: the cart language is forgotten before the load' );

		unset( $_GET['order_again'] );
		WC()->session->set( Cart::SESSION_KEY, 'ro' );
		WC()->session->set( 'cart', array( 'x' => array( 'product_id' => 1 ) ) );
		Cart::on_load_start();
		devorba_assert_eq( WC()->session->get( Cart::SESSION_KEY ), 'ro', 'a guest with a session cart: the cart language is kept' );
		WC()->session->set( 'cart', null );

		do_action( 'woocommerce_cart_item_restored', 'k', WC()->cart );
		devorba_assert( null === WC()->session->get( Cart::SESSION_KEY ), 'an item restored (Undo): the cart language is forgotten' );
	} finally {
		unset( $_GET['order_again'] );
		devorba_test_cart_end();
	}
}

/**
 * The sized product in ro, en and ru; Mic has no ru translation (the ru product and variation
 * use the ro term, as on a site where the term was never translated into ru).
 *
 * @return array [ ro, en, ru, ro Mic variation, ru Mic variation ]
 */
function devorba_test_cart_term_names_setup(): array {
	devorba_test_langs();
	$sizes = devorba_test_woo_sizes();
	$ro    = devorba_test_woo_sized_product();
	list( , $en, $ru ) = devorba_woo_trio( $ro );
	$tt    = Translations::translation( 'tax_pa_marime', (int) $sizes['mic']->term_taxonomy_id, 'ru' );
	$term  = null !== $tt ? \DeVorba\Core\Duplicator::term_by_tt( $tt ) : null;
	if ( $term ) {
		wp_delete_term( (int) $term->term_id, 'pa_marime' );
		Translations::remove( 'tax_pa_marime', (int) $tt );
	}
	$mic    = devorba_test_woo_variation_by( $ro, 'mic' );
	$ru_mic = (int) Variations::translated_variation( $mic, 'ru' );
	update_post_meta( $ru_mic, 'attribute_pa_marime', 'mic' );
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $ru_mic );
	return array( $ro, $en, $ru, $mic, $ru_mic );
}

function test_woo_attribute_term_names_shown() {
	list( $ro, $en, $ru, $mic, $ru_mic ) = devorba_test_cart_term_names_setup();
	$small = (int) Variations::translated_variation( $mic, 'en' );

	devorba_test_go( home_url_raw( '/ru/' ) );
	// The name given: WooCommerce leaves out of the item data what the name already shows.
	$term = get_term_by( 'slug', 'mic', 'pa_marime' );
	devorba_assert_eq( $term ? $term->name : null, 'Mic', 'ru: a ro term without a ru translation is found, with its name' );
	$data = wc_get_formatted_cart_item_data( array( 'data' => wc_get_product( $ru_mic ), 'variation' => array( 'attribute_pa_marime' => 'mic' ) ), true, 'Футболка' );
	devorba_assert( false !== strpos( $data, 'Mic' ) && false === strpos( $data, ': mic' ), 'ru cart: the term name, not the slug (' . trim( $data ) . ')' );

	devorba_test_go( home_url_raw( '/en/' ) );
	$term = get_term_by( 'slug', 'mic', 'pa_marime' );
	devorba_assert_eq( $term ? $term->name : null, 'Small', 'en: a ro term shows the name of its en translation' );
	$term = get_term_by( 'slug', 'small', 'pa_marime' );
	devorba_assert_eq( $term ? $term->slug : null, 'small', 'en: a term of the language itself is unchanged' );

	// An en order seen in ro (the admin, the admin email): the item stores the en slug.
	devorba_test_go( home_url_raw( '/' ) );
	$order = wc_create_order();
	$order->add_product( wc_get_product( $small ), 1 );
	$order->save();
	$items = $order->get_items();
	$item  = reset( $items );
	$shown = array();
	foreach ( $item->get_formatted_meta_data() as $meta ) {
		$shown[] = wp_strip_all_tags( (string) $meta->display_value );
	}
	devorba_assert_eq( array_map( 'trim', $shown ), array( 'Mic' ), 'ro: the en order item shows the ro name of its term' );
	devorba_assert_eq( wc_get_order_item_meta( $item->get_id(), 'pa_marime', true ), 'small', 'the stored value is the slug, unchanged' );
}

function test_woo_attribute_term_names_store_api() {
	list( $ro, , , $mic ) = devorba_test_cart_term_names_setup();
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $ro, 1, $mic, array( 'attribute_pa_marime' => 'mic' ) );
		WC()->cart->calculate_totals();
		$_SERVER['HTTP_X_DEVORBA_LANG'] = 'ru';
		devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/cart' ) );
		global $wp_actions;
		unset( $wp_actions['woocommerce_load_cart_from_session'] );
		WC()->cart->set_cart_contents( array() );
		$data = rest_ensure_response( rest_do_request( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) ) )->get_data();
		devorba_assert_eq( $data['items'][0]['variation'][0]['value'] ?? null, 'Mic', 'Store API in ru: the term name, not the slug' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_slug_fallback_only_for_get_term_by() {
	devorba_test_langs();
	$ro = devorba_woo_attribute_terms( 'pa_marime', array( 'Mic' ), 'ro' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_term_by( 'slug', 'mic', 'pa_marime' ) ? 'found' : 'missing', 'found', 'get_term_by finds the ro term from en' );
	// A tax query (layered nav, attribute archives) keeps to the current language.
	$query = new \WP_Term_Query();
	$terms = $query->query(
		array(
			'get'                    => 'all',
			'number'                 => 1,
			'taxonomy'               => 'pa_marime',
			'update_term_meta_cache' => false,
			'orderby'                => 'none',
			'slug'                   => array( 'mic' ),
		)
	);
	devorba_assert_eq( $terms, array(), 'a tax query in en does not resolve the ro slug' );
	$posts = new \WP_Query( array( 'post_type' => 'product', 'tax_query' => array( array( 'taxonomy' => 'pa_marime', 'field' => 'slug', 'terms' => 'mic' ) ), 'fields' => 'ids' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	devorba_assert( false === strpos( $posts->request, (string) $ro['Mic']->term_taxonomy_id ), 'WP_Tax_Query does not use the ro term in en' );
	// Creating a term in en with a name used in ro is not refused as a duplicate.
	\DeVorba\Core\Context::switch_to( 'en' );
	try {
		$made = wp_insert_term( 'Mic', 'pa_marime' );
	} finally {
		\DeVorba\Core\Context::switch_to( null );
	}
	devorba_assert( ! is_wp_error( $made ), 'wp_insert_term in en ignores the ro term: ' . ( is_wp_error( $made ) ? $made->get_error_code() : 'ok' ) );
}
