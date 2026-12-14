<?php
/**
 * An order keeps its language (spec §5.11).
 *
 * The language is the order meta _devorba_language, written and read only through WC_Order
 * (update_meta_data / get_meta), so it works with the order tables (HPOS) and with posts:
 * - classic checkout (woocommerce_checkout_create_order): the language of the checkout request;
 * - block checkout (woocommerce_store_api_checkout_update_order_meta): the Store API request
 *   language (StoreApi::request_language(): header, referer, default);
 * - any other new order (admin, REST, CLI, cron) gets the default language when it is first
 *   saved; a new order made on a front-end request by other code gets the request language.
 * The order screen (HPOS and the posts screen) has an "Order language" box that changes it; the
 * order lists show its flag. The thank-you, view-order and payment links are built on the
 * WooCommerce pages of the order language, wherever they are asked for (another language, the
 * admin, an email).
 *
 * With a single language nothing is hooked into (every callback returns at once).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Admin\Admin;
use DeVorba\Core\Context;
use DeVorba\Core\Links;
use DeVorba\Core\Settings;

defined( 'ABSPATH' ) || exit;

class Orders {

	/**
	 * Order meta holding the language code.
	 */
	const META = '_devorba_language';

	/**
	 * Column of the order lists.
	 */
	const COLUMN = 'devorba_language';

	/**
	 * Field and nonce of the order screen box.
	 */
	const FIELD = 'devorba_order_language';
	const NONCE = 'devorba_order_language_nonce';

	/**
	 * Screen of the order lists and order screen with the order tables (HPOS).
	 */
	const HPOS_SCREEN = 'woocommerce_page_wc-orders';

	/**
	 * True while an order link is rebuilt in the order language (the filters let it through).
	 *
	 * @var bool
	 */
	private static $building = false;

	public static function init(): void {
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'on_checkout' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'on_store_api_checkout' ) );
		add_action( 'woocommerce_before_order_object_save', array( __CLASS__, 'on_before_save' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 10, 2 );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save_meta_box' ), 45, 2 );
		foreach ( array( self::HPOS_SCREEN, 'edit-shop_order' ) as $screen ) {
			add_filter( 'manage_' . $screen . '_columns', array( __CLASS__, 'add_column' ), 20 );
		}
		add_action( 'manage_' . self::HPOS_SCREEN . '_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_filter( 'woocommerce_get_checkout_order_received_url', array( __CLASS__, 'filter_received_url' ), 10, 2 );
		add_filter( 'woocommerce_get_view_order_url', array( __CLASS__, 'filter_view_url' ), 10, 2 );
		add_filter( 'woocommerce_get_checkout_payment_url', array( __CLASS__, 'filter_payment_url' ), 10, 2 );
	}

	/**
	 * The order language: its meta when it is an active language, the default language otherwise.
	 */
	public static function language( \WC_Order $order ): string {
		$lang = (string) $order->get_meta( self::META );
		return '' !== $lang && in_array( $lang, (array) Settings::get()['languages'], true ) ? $lang : devorba_default_language();
	}

	/**
	 * woocommerce_checkout_create_order: the language of the checkout request.
	 *
	 * @param mixed $order
	 */
	public static function on_checkout( $order ): void {
		if ( $order instanceof \WC_Order && Module::active() ) {
			$order->update_meta_data( self::META, self::request_language() );
		}
	}

	/**
	 * woocommerce_store_api_checkout_update_order_meta: the Store API request language (the order
	 * is saved by WooCommerce afterwards).
	 *
	 * @param mixed $order
	 */
	public static function on_store_api_checkout( $order ): void {
		if ( ! $order instanceof \WC_Order || ! Module::active() ) {
			return;
		}
		$lang = StoreApi::request_language();
		$order->update_meta_data( self::META, null === $lang ? self::request_language() : $lang );
	}

	/**
	 * woocommerce_before_order_object_save: a new order without a language gets one in the same
	 * write (the default language in the admin, REST, cron and CLI; the request language on the
	 * front end and the Store API). No query: a new order has no stored meta to read.
	 *
	 * @param mixed $order
	 */
	public static function on_before_save( $order ): void {
		if ( ! $order instanceof \WC_Order || $order->get_id() > 0 || ! Module::active() || '' !== (string) $order->get_meta( self::META ) ) {
			return;
		}
		$store = StoreApi::request_language();
		if ( null !== $store ) {
			$lang = $store;
		} elseif ( ( is_admin() && ! wp_doing_ajax() ) || Context::is_rest_request() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$lang = devorba_default_language();
		} else {
			$lang = self::request_language();
		}
		$order->update_meta_data( self::META, $lang );
	}

	/**
	 * Current language, the default one for "all languages".
	 */
	private static function request_language(): string {
		$lang = Context::current();
		return Context::ALL === $lang ? devorba_default_language() : $lang;
	}

	/**
	 * add_meta_boxes: the "Order language" box on the order screen (posts screen: shop_order;
	 * order tables: woocommerce_page_wc-orders).
	 *
	 * @param mixed $screen Post type or screen id.
	 * @param mixed $object WP_Post or WC_Order.
	 */
	public static function add_meta_box( $screen, $object = null ): void {
		if ( ! in_array( $screen, array( 'shop_order', self::HPOS_SCREEN ), true ) || ! Module::active() ) {
			return;
		}
		add_meta_box( 'devorba-order-language', __( 'Order language', 'devorba' ), array( __CLASS__, 'render_meta_box' ), $screen, 'side', 'default' );
	}

	/**
	 * The box: a select of the active languages.
	 *
	 * @param mixed $object WP_Post (posts screen) or WC_Order (order tables).
	 */
	public static function render_meta_box( $object ): void {
		$order = $object instanceof \WC_Order ? $object : wc_get_order( $object instanceof \WP_Post ? $object->ID : 0 );
		$current = $order instanceof \WC_Order ? self::language( $order ) : devorba_default_language();
		wp_nonce_field( self::FIELD, self::NONCE );
		echo '<label class="screen-reader-text" for="' . esc_attr( self::FIELD ) . '">' . esc_html__( 'Order language', 'devorba' ) . '</label>';
		echo '<select name="' . esc_attr( self::FIELD ) . '" id="' . esc_attr( self::FIELD ) . '" style="width:100%">';
		foreach ( (array) Settings::get()['languages'] as $code ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $current, $code, false ) . '>' . esc_html( Admin::language_label( (string) $code ) ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Emails and links to this order use this language.', 'devorba' ) . '</p>';
	}

	/**
	 * woocommerce_process_shop_order_meta (both screens, after WooCommerce saved the order data).
	 *
	 * @param mixed $order_id
	 * @param mixed $order
	 */
	public static function save_meta_box( $order_id, $order = null ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked right here.
		if ( ! Module::active() || ! isset( $_POST[ self::FIELD ], $_POST[ self::NONCE ] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::FIELD ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$lang = sanitize_key( wp_unslash( $_POST[ self::FIELD ] ) );
		// phpcs:enable
		if ( ! in_array( $lang, (array) Settings::get()['languages'], true ) ) {
			return;
		}
		// The stored order, not the object of the screen (with the order tables WooCommerce passes the
		// one it loaded before its own saves); that object gets the value too, for whatever reads it next.
		$stored = wc_get_order( (int) $order_id );
		if ( ! $stored instanceof \WC_Order ) {
			return;
		}
		if ( $order instanceof \WC_Order && $order !== $stored ) {
			$order->update_meta_data( self::META, $lang );
			$order->apply_changes();
		}
		if ( (string) $stored->get_meta( self::META ) === $lang ) {
			return;
		}
		$stored->update_meta_data( self::META, $lang );
		$stored->save();
	}

	/**
	 * The language column of the order lists, after the status.
	 *
	 * @param mixed $columns
	 * @return mixed
	 */
	public static function add_column( $columns ) {
		if ( ! is_array( $columns ) || ! Module::active() ) {
			return $columns;
		}
		$title = '<span class="devorba-col-title">' . esc_html__( 'Language', 'devorba' ) . '</span>';
		$out   = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out[ self::COLUMN ] = $title;
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = $title;
		}
		return $out;
	}

	/**
	 * The flag of the order language (order tables: the order; posts screen: the post id). The
	 * lists load the orders with their meta, so this reads no more rows.
	 *
	 * @param mixed $column
	 * @param mixed $order
	 */
	public static function render_column( $column, $order ): void {
		if ( self::COLUMN !== $column || ! Module::active() ) {
			return;
		}
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$lang = self::language( $order );
		echo '<span class="devorba-flag" title="' . esc_attr( Admin::language_label( $lang ) ) . '">' . Admin::flag_html( $lang ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- flag_html() escapes.
	}

	/**
	 * woocommerce_get_checkout_order_received_url.
	 *
	 * @param mixed $url
	 * @param mixed $order
	 * @return mixed
	 */
	public static function filter_received_url( $url, $order = null ) {
		return self::in_order_language(
			$url,
			$order,
			static function ( \WC_Order $order ) {
				return $order->get_checkout_order_received_url();
			}
		);
	}

	/**
	 * woocommerce_get_view_order_url.
	 *
	 * @param mixed $url
	 * @param mixed $order
	 * @return mixed
	 */
	public static function filter_view_url( $url, $order = null ) {
		return self::in_order_language(
			$url,
			$order,
			static function ( \WC_Order $order ) {
				return $order->get_view_order_url();
			}
		);
	}

	/**
	 * woocommerce_get_checkout_payment_url (the filter does not pass $on_checkout: a URL without
	 * pay_for_order was asked for on the checkout).
	 *
	 * @param mixed $url
	 * @param mixed $order
	 * @return mixed
	 */
	public static function filter_payment_url( $url, $order = null ) {
		$on_checkout = is_string( $url ) && false === strpos( $url, 'pay_for_order=' );
		return self::in_order_language(
			$url,
			$order,
			static function ( \WC_Order $order ) use ( $on_checkout ) {
				return $order->get_checkout_payment_url( $on_checkout );
			}
		);
	}

	/**
	 * $url as $build gives it with the language switched to the order's and the WooCommerce pages
	 * mapped to it (the admin included). Unchanged when the URL is already in the order language
	 * (read from its path, no query).
	 *
	 * @param mixed $url
	 * @param mixed $order
	 * @return mixed
	 */
	private static function in_order_language( $url, $order, callable $build ) {
		if ( self::$building || ! is_string( $url ) || ! $order instanceof \WC_Order || ! Module::active() ) {
			return $url;
		}
		$lang = self::language( $order );
		if ( Links::url_language( $url ) === $lang ) {
			return $url;
		}
		self::$building = true;
		Context::switch_to( $lang );
		try {
			$built = Pages::in_language(
				$lang,
				static function () use ( $build, $order ) {
					return $build( $order );
				}
			);
		} finally {
			Context::switch_to( null );
			self::$building = false;
		}
		return is_string( $built ) && '' !== $built ? $built : $url;
	}
}
