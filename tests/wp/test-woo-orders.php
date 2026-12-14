<?php
/**
 * An order keeps its language (spec §5.11): saved at checkout (classic and blocks), the default
 * language for orders made in the admin or over REST, changed from a field on the order screen,
 * shown as a flag in the order lists (HPOS and the posts screen), and the thank-you, view-order
 * and payment links built on the pages of the order language.
 */

use DeVorba\Admin\Admin;
use DeVorba\Core\Context;
use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Orders;

require_once __DIR__ . '/lib-woo.php';
require_once __DIR__ . '/test-woo-cart.php';
require_once __DIR__ . '/test-woo-pages.php';

/**
 * The order's language read back from storage (a fresh object, no cache of the one in hand).
 */
function devorba_test_order_meta( int $id ): string {
	wp_cache_flush();
	$order = wc_get_order( $id );
	devorba_assert( $order instanceof \WC_Order, 'order ' . $id . ' loads' );
	return (string) $order->get_meta( Orders::META );
}

/**
 * A saved order in $lang (the language written as it would have been by an earlier request).
 */
function devorba_test_order_in( string $lang ): \WC_Order {
	$order = new \WC_Order();
	$order->set_billing_email( 'ana@example.test' );
	$order->update_meta_data( Orders::META, $lang );
	$order->save();
	devorba_assert_eq( devorba_test_order_meta( $order->get_id() ), $lang, 'the order starts in ' . $lang );
	return wc_get_order( $order->get_id() );
}

function test_woo_classic_checkout_saves_language() {
	list( $ro ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	devorba_test_woo_stock_both(
		static function ( string $mode ) use ( $ro ) {
			try {
				devorba_test_cart_start( home_url_raw( '/ru/' ) );
				WC()->cart->add_to_cart( $ro, 1 );
				WC()->cart->calculate_totals();
				// An order left pending payment in ro, resumed by the checkout on /ru/.
				$pending = devorba_test_order_in( 'ro' );
				$pending->set_cart_hash( WC()->cart->get_cart_hash() );
				$pending->set_status( 'pending' );
				$pending->save();
				WC()->session->set( 'order_awaiting_payment', $pending->get_id() );
				$data = array(
					'payment_method'     => '',
					'billing_first_name' => 'Ana',
					'billing_email'      => 'ana@example.test',
				);
				$id   = WC()->checkout()->create_order( $data );
				devorba_assert_eq( $id, $pending->get_id(), 'the checkout resumed the pending order' . $mode );
				devorba_assert_eq( devorba_test_order_meta( (int) $id ), 'ru', 'the resumed order takes the checkout language' . $mode );
				devorba_assert_eq( Orders::language( wc_get_order( (int) $id ) ), 'ru', 'Orders::language() is ru' . $mode );

				// A new order made by the checkout.
				WC()->session->set( 'order_awaiting_payment', null );
				$id = WC()->checkout()->create_order( $data );
				devorba_assert( is_int( $id ) && $id > 0 && $id !== $pending->get_id(), 'the checkout created a new order' . $mode );
				devorba_assert_eq( devorba_test_order_meta( (int) $id ), 'ru', 'the new order keeps the checkout language' . $mode );
			} finally {
				if ( WC()->session ) {
					WC()->session->set( 'order_awaiting_payment', null );
				}
				devorba_test_cart_end();
			}
		}
	);
}

function test_woo_store_api_checkout_saves_language() {
	devorba_test_langs();
	devorba_test_woo_stock_both(
		static function ( string $mode ) {
			try {
				// The checkout draft was made earlier, in ro; the order is placed from an en page.
				devorba_test_request( home_url_raw( '/' ) );
				$order = devorba_test_order_in( 'ro' );
				devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/checkout' ) );
				$_SERVER['HTTP_X_DEVORBA_LANG'] = 'en';
				Context::reset();
				do_action( 'woocommerce_store_api_checkout_update_order_meta', $order );
				$order->save();
				devorba_assert_eq( devorba_test_order_meta( $order->get_id() ), 'en', 'the Store API checkout keeps the request language' . $mode );
			} finally {
				unset( $_SERVER['HTTP_X_DEVORBA_LANG'] );
			}
		}
	);
}

function test_woo_admin_order_default_language() {
	devorba_test_langs();
	wp_set_current_user( (int) get_user_by( 'login', 'admin' )->ID );
	set_current_screen( 'woocommerce_page_wc-orders' );
	Context::switch_to( 'en' );
	try {
		$order = wc_create_order();
		devorba_assert_eq( devorba_test_order_meta( $order->get_id() ), 'ro', 'an order made in the admin gets the default language' );
		devorba_assert_eq( Orders::language( $order ), 'ro', 'Orders::language() is the default language' );

		$bare = new \WC_Order();
		devorba_assert_eq( Orders::language( $bare ), 'ro', 'an order without the meta reads as the default language' );

		// The field on the order screen.
		foreach ( array( 'shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			global $wp_meta_boxes;
			$wp_meta_boxes = array();
			do_action( 'add_meta_boxes', $screen, 'shop_order' === $screen ? get_post( $order->get_id() ) : $order );
			devorba_assert( isset( $wp_meta_boxes[ $screen ]['side']['default']['devorba-order-language'] ), 'the language box is on the ' . $screen . ' screen' );
		}
		ob_start();
		Orders::render_meta_box( $order );
		$html = (string) ob_get_clean();
		devorba_assert( false !== strpos( $html, 'name="devorba_order_language"' ), 'the box holds the language select' );
		devorba_assert( false !== strpos( $html, 'value="ru"' ), 'the select lists ru' );
		devorba_assert( (bool) preg_match( '/value="ro"[^>]*selected/', $html ), 'the order language is selected' );

		devorba_test_woo_stock_both(
			static function ( string $mode ) {
				$order = wc_create_order();
				devorba_assert_eq( devorba_test_order_meta( $order->get_id() ), 'ro', 'admin order in ro' . $mode );
				$_POST = array(
					'devorba_order_language'       => 'ru',
					'devorba_order_language_nonce' => wp_create_nonce( 'devorba_order_language' ),
				);
				Orders::save_meta_box( $order->get_id(), $order );
				devorba_assert_eq( devorba_test_order_meta( $order->get_id() ), 'ru', 'the field changes the order language' . $mode );
				devorba_assert_eq( (string) $order->get_meta( Orders::META ), 'ru', 'the screen object has the new language too' . $mode );

				$_POST['devorba_order_language'] = 'xx';
				Orders::save_meta_box( $order->get_id(), wc_get_order( $order->get_id() ) );
				devorba_assert_eq( devorba_test_order_meta( $order->get_id() ), 'ru', 'an inactive language is refused' . $mode );

				$_POST = array( 'devorba_order_language' => 'en', 'devorba_order_language_nonce' => 'bad' );
				Orders::save_meta_box( $order->get_id(), wc_get_order( $order->get_id() ) );
				devorba_assert_eq( devorba_test_order_meta( $order->get_id() ), 'ru', 'a bad nonce changes nothing' . $mode );
				$_POST = array();
			}
		);
	} finally {
		Context::switch_to( null );
		$_POST = array();
	}
}

function test_woo_order_list_language_column() {
	devorba_test_langs();
	$order = wc_create_order();
	$order->update_meta_data( Orders::META, 'ru' );
	$order->save();
	set_current_screen( 'edit-shop_order' );

	foreach ( array( 'woocommerce_page_wc-orders', 'edit-shop_order' ) as $screen ) {
		$columns = apply_filters( 'manage_' . $screen . '_columns', array( 'cb' => '', 'order_number' => 'Order', 'order_status' => 'Status', 'order_total' => 'Total' ) );
		devorba_assert( isset( $columns[ Orders::COLUMN ] ), 'the language column is on ' . $screen );
		$keys = array_keys( $columns );
		devorba_assert_eq( array_search( Orders::COLUMN, $keys, true ), array_search( 'order_status', $keys, true ) + 1, 'the column follows the status on ' . $screen );
	}

	$flag = Admin::flag_html( 'ru' );
	ob_start();
	do_action( 'manage_woocommerce_page_wc-orders_custom_column', Orders::COLUMN, $order );
	$hpos = (string) ob_get_clean();
	devorba_assert( false !== strpos( $hpos, $flag ), 'HPOS list: the value is the ru flag' );
	ob_start();
	do_action( 'manage_shop_order_posts_custom_column', Orders::COLUMN, $order->get_id() );
	$posts = (string) ob_get_clean();
	devorba_assert( false !== strpos( $posts, $flag ), 'posts list: the value is the ru flag' );
	ob_start();
	do_action( 'manage_woocommerce_page_wc-orders_custom_column', 'order_total', $order );
	devorba_assert_eq( (string) ob_get_clean(), '', 'other columns are left alone' );
}

function test_woo_order_received_url_language() {
	$pages = devorba_test_woo_pages();
	foreach ( array( 'checkout' => 'oformlenie', 'myaccount' => 'kabinet' ) as $key => $slug ) {
		$ru = devorba_test_post( array( 'post_type' => 'page', 'post_name' => $slug, 'post_title' => ucfirst( $slug ) ), 'ru' );
		Translations::set( 'post_page', $ru, 'ru', (int) Translations::row( 'post_page', $pages[ $key ]['ro'] )['group_id'], 'ro' );
	}
	$order = wc_create_order();
	$order->update_meta_data( Orders::META, 'ru' );
	$order->save();
	$id = $order->get_id();

	$check = static function ( string $where ) use ( $order, $id ) {
		$received = $order->get_checkout_order_received_url();
		devorba_assert( 0 === strpos( $received, home_url_raw( '/ru/oformlenie/order-received/' . $id . '/' ) ), $where . ': the thank-you URL is on the ru checkout (' . $received . ')' );
		devorba_assert( false !== strpos( $received, 'key=' . $order->get_order_key() ), $where . ': the thank-you URL keeps the key' );
		$view = $order->get_view_order_url();
		devorba_assert( 0 === strpos( $view, home_url_raw( '/ru/kabinet/view-order/' . $id . '/' ) ), $where . ': the view-order URL is on the ru account page (' . $view . ')' );
		$pay = $order->get_checkout_payment_url();
		devorba_assert( 0 === strpos( $pay, home_url_raw( '/ru/oformlenie/order-pay/' . $id . '/' ) ), $where . ': the payment URL is on the ru checkout (' . $pay . ')' );
		devorba_assert( false !== strpos( $pay, 'pay_for_order=true' ), $where . ': the payment URL keeps pay_for_order' );
		$on_checkout = $order->get_checkout_payment_url( true );
		devorba_assert( false !== strpos( $on_checkout, '/ru/oformlenie/order-pay/' ) && false === strpos( $on_checkout, 'pay_for_order' ), $where . ': the on-checkout payment URL stays without pay_for_order (' . $on_checkout . ')' );
	};

	devorba_test_go( home_url_raw( '/' ) );
	$check( 'from ro' );
	devorba_assert_eq( Context::current(), 'ro', 'the language is back to ro after the links' );
	devorba_assert_eq( wc_get_checkout_url(), home_url_raw( '/finalizare/' ), 'the ro checkout link is unchanged afterwards' );

	devorba_test_go( home_url_raw( '/en/' ) );
	$check( 'from en' );

	// From the admin (an email sent from the order screen).
	set_current_screen( 'woocommerce_page_wc-orders' );
	Context::reset();
	$check( 'from the admin' );

	// An en order requested from ro: the en pages.
	unset( $GLOBALS['current_screen'] );
	devorba_test_go( home_url_raw( '/' ) );
	$order->update_meta_data( Orders::META, 'en' );
	$order->save();
	devorba_assert( 0 === strpos( $order->get_checkout_order_received_url(), home_url_raw( '/en/checkout/order-received/' . $id . '/' ) ), 'an en order: the en checkout' );
}

function test_woo_orders_one_language_untouched() {
	devorba_test_langs( array( 'ro' ) );
	$order = wc_create_order();
	devorba_assert_eq( devorba_test_order_meta( $order->get_id() ), '', 'one language: no language saved' );
	$columns = apply_filters( 'manage_woocommerce_page_wc-orders_columns', array( 'order_status' => 'Status' ) );
	devorba_assert( ! isset( $columns[ Orders::COLUMN ] ), 'one language: no column' );
}
