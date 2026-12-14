<?php
/**
 * Store API requests follow the page language (spec §5.9): the Cart and Checkout blocks send
 * the page language in the X-DeVorba-Lang header (assets/woo-store-api.js, an apiFetch
 * middleware); without it the language comes from the referer, then the default.
 */

use DeVorba\Core\Context;
use DeVorba\Integrations\Woocommerce\StoreApi;

require_once __DIR__ . '/lib-woo.php';
require_once __DIR__ . '/test-woo-pages.php';

/**
 * Run a Store API GET as a real request would arrive: request globals first (the language is
 * established from them), then the REST dispatch.
 */
function devorba_test_store_api_get( string $route ): \WP_REST_Response {
	devorba_test_request( home_url_raw( '/wp-json' . $route ) );
	$response = rest_do_request( new \WP_REST_Request( 'GET', $route ) );
	return rest_ensure_response( $response );
}

/**
 * Empty the session cart WooCommerce keeps for the CLI request.
 */
function devorba_test_store_api_empty_cart(): void {
	if ( function_exists( 'WC' ) && WC()->cart ) {
		WC()->cart->empty_cart();
	}
}

function test_woo_store_api_header_language() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'Mug' ) );
	try {
		$_SERVER['HTTP_X_DEVORBA_LANG'] = 'en';
		devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/cart' ) );
		devorba_assert_eq( Context::current(), 'en', 'the header sets the Store API request language' );
		devorba_assert_eq( StoreApi::request_language(), 'en', 'request_language() is the header language' );

		wc_load_cart();
		devorba_test_store_api_empty_cart();
		WC()->cart->add_to_cart( $en, 1 );
		$response = devorba_test_store_api_get( '/wc/store/v1/cart' );
		devorba_assert_eq( $response->get_status(), 200, 'the cart answers 200' );
		$data = $response->get_data();
		devorba_assert_eq( isset( $data['items'][0]['name'] ) ? $data['items'][0]['name'] : null, 'Mug', 'an en cart item is rendered with its en name' );
		devorba_assert_eq( Context::current(), 'en', 'the cart request stays en' );

		// The product lists of the Store API are filtered by the request language.
		$response = devorba_test_store_api_get( '/wc/store/v1/products' );
		$names    = wp_list_pluck( (array) $response->get_data(), 'name' );
		devorba_assert( in_array( 'Mug', $names, true ), 'en: the en product is listed' );
		devorba_assert( ! in_array( 'Cana', $names, true ), 'en: the ro product is not listed' );

		$_SERVER['HTTP_X_DEVORBA_LANG'] = 'ro';
		$response = devorba_test_store_api_get( '/wc/store/v1/products' );
		$names    = wp_list_pluck( (array) $response->get_data(), 'name' );
		devorba_assert( in_array( 'Cana', $names, true ) && ! in_array( 'Mug', $names, true ), 'ro header: the ro product only' );
	} finally {
		devorba_test_store_api_empty_cart();
		unset( $_SERVER['HTTP_X_DEVORBA_LANG'] );
	}
}

function test_woo_store_api_referer_fallback() {
	devorba_test_langs();
	try {
		$_SERVER['HTTP_REFERER'] = home_url_raw( '/en/cart/' );
		devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/cart' ) );
		devorba_assert_eq( Context::current(), 'en', 'without the header the referer page language is used' );
		devorba_assert_eq( StoreApi::request_language(), 'en', 'request_language() follows the referer' );

		$_SERVER['HTTP_X_DEVORBA_LANG'] = 'ru';
		devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/cart' ) );
		devorba_assert_eq( StoreApi::request_language(), 'ru', 'the header wins over the referer' );
		unset( $_SERVER['HTTP_X_DEVORBA_LANG'] );

		unset( $_SERVER['HTTP_REFERER'] );
		devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/cart' ) );
		devorba_assert_eq( StoreApi::request_language(), 'ro', 'without header and referer: the default language' );
		wc_load_cart();
		$response = devorba_test_store_api_get( '/wc/store/v1/cart' );
		devorba_assert_eq( $response->get_status(), 200, 'without header and referer the cart answers 200' );

		$_GET = array( 'rest_route' => '/wc/store/v1/cart' );
		$_SERVER['REQUEST_URI'] = '/?rest_route=/wc/store/v1/cart';
		$_SERVER['HTTP_X_DEVORBA_LANG'] = 'en';
		Context::reset();
		devorba_assert_eq( StoreApi::request_language(), 'en', 'plain permalinks (?rest_route=) are a Store API request' );

		devorba_test_request( home_url_raw( '/wp-json/wp/v2/posts' ) );
		devorba_assert( null === StoreApi::request_language(), 'request_language() is null outside the Store API' );
		devorba_test_request( home_url_raw( '/en/cart/' ) );
		devorba_assert( null === StoreApi::request_language(), 'request_language() is null on a page view' );
	} finally {
		unset( $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_X_DEVORBA_LANG'] );
		$_GET = array();
	}
}

function test_woo_store_api_script_enqueued() {
	$pages = devorba_test_woo_pages();
	wp_update_post(
		array(
			'ID'           => $pages['checkout']['en'],
			'post_content' => '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout"></div><!-- /wp:woocommerce/checkout -->',
		)
	);
	wp_update_post(
		array(
			'ID'           => $pages['cart']['en'],
			'post_content' => '[woocommerce_cart]',
		)
	);
	try {
		devorba_test_go( home_url_raw( '/en/checkout/' ) );
		devorba_test_woo_forget_page_type();
		StoreApi::enqueue();
		devorba_assert( wp_script_is( StoreApi::HANDLE, 'enqueued' ), 'block checkout: the Store API middleware is enqueued' );
		$script = wp_scripts()->registered[ StoreApi::HANDLE ];
		devorba_assert( in_array( 'wp-api-fetch', $script->deps, true ), 'the middleware depends on wp-api-fetch' );
		$inline = (string) implode( '', (array) wp_scripts()->get_data( StoreApi::HANDLE, 'before' ) );
		devorba_assert( false !== strpos( $inline, '"lang":"en"' ), 'the middleware carries the page language' );
		devorba_assert( false !== strpos( $inline, Context::HEADER ), 'the middleware uses the DeVorba header' );
		devorba_assert( file_exists( DEVORBA_PATH . 'assets/woo-store-api.js' ), 'the middleware script ships' );
		wp_dequeue_script( StoreApi::HANDLE );
		wp_deregister_script( StoreApi::HANDLE );

		devorba_test_go( home_url_raw( '/en/cart/' ) );
		devorba_test_woo_forget_page_type();
		StoreApi::enqueue();
		devorba_assert( ! wp_script_is( StoreApi::HANDLE, 'enqueued' ), 'shortcode cart: not enqueued' );

		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_test_woo_forget_page_type();
		StoreApi::enqueue();
		devorba_assert( ! wp_script_is( StoreApi::HANDLE, 'enqueued' ), 'front page: not enqueued' );

		devorba_test_go( home_url_raw( '/en/my-account/' ) );
		devorba_test_woo_forget_page_type();
		StoreApi::enqueue();
		devorba_assert( ! wp_script_is( StoreApi::HANDLE, 'enqueued' ), 'account page: not enqueued' );

		devorba_assert( false !== has_action( 'wp_enqueue_scripts', array( StoreApi::class, 'enqueue' ) ), 'hooked on wp_enqueue_scripts' );
	} finally {
		wp_dequeue_script( StoreApi::HANDLE );
		wp_deregister_script( StoreApi::HANDLE );
	}
}

function test_woo_store_api_one_language_inert() {
	devorba_test_langs( array( 'ro' ) );
	$id = devorba_test_post(
		array(
			'post_type'    => 'page',
			'post_name'    => 'pagina-checkout',
			'post_content' => '<!-- wp:woocommerce/checkout /-->',
		),
		'ro'
	);
	try {
		devorba_test_go( get_permalink( $id ) );
		StoreApi::enqueue();
		devorba_assert( ! wp_script_is( StoreApi::HANDLE, 'enqueued' ), 'one language: the middleware is not enqueued' );
	} finally {
		wp_dequeue_script( StoreApi::HANDLE );
		wp_deregister_script( StoreApi::HANDLE );
	}
}

function test_woo_store_api_user_locale_is_front() {
	devorba_test_langs();
	devorba_assert( false !== has_filter( 'devorba/strings/front_rest_request', array( StoreApi::class, 'claim_front_request' ) ), 'claimed from boot, before the first string translation of the request' );
	try {
		// WooCommerce 8.9's Cart and Checkout blocks: wp.apiFetch adds _locale=user.
		$_SERVER['HTTP_REFERER'] = home_url_raw( '/ru/korzina/' );
		$_REQUEST['_locale']     = 'user';
		devorba_test_request( home_url_raw( '/ru/wp-json/wc/store/v1/checkout?_locale=user' ) );
		\DeVorba\Strings\Gettext::reset();
		devorba_assert( \DeVorba\Strings\Gettext::applies(), 'a Store API request with _locale=user from a front page gets the string translations (payment titles)' );

		devorba_test_request( home_url_raw( '/wp-json/wp/v2/posts?_locale=user' ) );
		\DeVorba\Strings\Gettext::reset();
		devorba_assert( ! \DeVorba\Strings\Gettext::applies(), 'any other REST request with _locale=user keeps the user locale' );

		$_SERVER['HTTP_REFERER'] = admin_url( 'post.php?post=1&action=edit' );
		devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/cart?_locale=user' ) );
		\DeVorba\Strings\Gettext::reset();
		devorba_assert( ! \DeVorba\Strings\Gettext::applies(), 'a Store API request from an admin screen (the block editor) does not' );
	} finally {
		unset( $_SERVER['HTTP_REFERER'], $_REQUEST['_locale'] );
		$_GET = array();
		\DeVorba\Strings\Gettext::reset();
	}
}
