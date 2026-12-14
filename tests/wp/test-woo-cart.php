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
	devorba_test_request( $url );
	global $wp_actions;
	unset( $wp_actions['woocommerce_load_cart_from_session'] );
	WC()->cart->set_cart_contents( array() );
	WC()->cart->get_cart();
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
		devorba_assert_eq( WC()->session->get( Cart::SESSION_KEY ), 'en', 'the session keeps the cart language' );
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
