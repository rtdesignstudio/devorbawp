<?php
/**
 * The cart follows the current language (spec §5.10).
 *
 * When WooCommerce loads the cart from the session (woocommerce_cart_loaded_from_session: the
 * page loads on wp_loaded, the Store API when it reads the cart), each item becomes the product
 * or variation of the current language, with the variation attributes mapped to the translated
 * terms or values. Lines that end up as the same product (same variation, attributes and extra
 * data) merge into one, with the quantities added. Prices are shared, so totals do not change.
 * An item without a published translation in the current language becomes the original
 * (source-language) product or variation of its group; with none usable, it stays as it was added.
 *
 * Speed: the cart language is kept in the WooCommerce session; the cart is rebuilt only when it
 * differs from the current language. Every path that brings items in another way clears it, so
 * the next load maps them too: an item added, an item restored (Undo), and the two paths where
 * WooCommerce fills the cart while loading it (the saved cart merged at login, "Order again").
 *
 * Lazy: loading the cart only records the language it is needed in (no query). The items are
 * mapped once per request, on the first real need: totals calculated (cart, checkout, Store API,
 * order creation, the Mini-Cart block), the classic mini cart (and its wc-ajax fragments), the cart
 * checks, an item about to be added (before WooCommerce checks it against the cart); at load
 * already when the request names cart lines or adds an item (remove, undo, update, add-to-cart,
 * the wc-ajax add, Store API). Never on admin screens, for the heartbeat, or on a 404 (a missing
 * file served by WordPress). The header item count needs no mapping.
 *
 * Writes: WooCommerce saves the whole session at the end of a request, so a request that writes
 * the cart it read at its start undoes an item another request added meanwhile. A request that
 * changes the cart (an item added, removed, restored or its quantity changed, a coupon, the cart
 * emptied, the saved cart merged at login, "Order again") writes the mapped cart, its language
 * and the saved cart of a logged-in customer. A request that only shows the cart mapped to
 * another language (the cart and checkout pages too, where WooCommerce saves the cart after
 * calculating its totals) reads the session stored now just before WooCommerce saves it
 * (shutdown, 19): if another request changed the cart since this one loaded it, the stored cart
 * is kept (the mapped copy is dropped); otherwise the mapped cart and its language are saved
 * (the next views need no mapping). Keys this request did not change take their stored value.
 * The keys of the mapped lines shown on a page (remove links, the cart form, the Store API) match
 * on the next request: a request naming lines maps the cart at load.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Context;
use DeVorba\Core\Translations;

defined( 'ABSPATH' ) || exit;

class Cart {

	/**
	 * WooCommerce session key holding the language the cart items are in.
	 */
	const SESSION_KEY = 'devorba_cart_language';

	/**
	 * Cart item keys WooCommerce sets itself; the other keys are extra item data (part of the line key).
	 */
	const OWN_KEYS = array( 'key', 'product_id', 'variation_id', 'variation', 'quantity', 'data', 'data_hash', 'line_tax_data', 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax' );

	/**
	 * Language the cart was localized to in this request, written to the session when WooCommerce
	 * saves the cart; null when there is nothing to write.
	 *
	 * @var string|null
	 */
	private static $pending = null;

	/**
	 * Whether the localization of this request changed the items (the saved cart follows then).
	 *
	 * @var bool
	 */
	private static $pending_changed = false;

	/**
	 * Language the loaded cart has to be mapped to on its first real need; null when not needed.
	 *
	 * @var string|null
	 */
	private static $needed = null;

	/**
	 * Whether the cart of this request was mapped (ensure_localized() maps once).
	 *
	 * @var bool
	 */
	private static $mapped = false;

	/**
	 * Whether this request changed the cart (then the mapped cart and its language are saved).
	 *
	 * @var bool
	 */
	private static $mutated = false;

	/**
	 * The session data as loaded (raw, as stored), when the cart may be mapped; null otherwise
	 * (and for session handlers that are not WC_Session_Handler: the Store API Cart-Token one,
	 * custom ones). Read from the object cache WooCommerce filled when it loaded the session: the
	 * same data, except, with a persistent object cache drop-in, a write by another request in
	 * the short window between the session init and wp_loaded.
	 *
	 * @var array|null
	 */
	private static $snapshot = null;

	/**
	 * Session keys that hold the cart or follow from it: a request that did not change the cart
	 * leaves them as they are stored.
	 */
	const CART_SESSION_KEYS = array( 'cart', 'cart_totals', 'applied_coupons', 'coupon_discount_totals', 'coupon_discount_tax_totals', 'removed_cart_contents', self::SESSION_KEY );

	public static function init(): void {
		add_action( 'woocommerce_load_cart_from_session', array( __CLASS__, 'on_load_start' ), 10, 0 );
		add_action( 'woocommerce_cart_loaded_from_session', array( __CLASS__, 'on_loaded' ), 10, 1 );
		// Before WC_Session_Handler::save_data (shutdown, 20).
		add_action( 'shutdown', array( __CLASS__, 'before_session_save' ), 19, 0 );
		// The cart changed in this request.
		foreach ( array( 'woocommerce_add_to_cart', 'woocommerce_cart_item_removed', 'woocommerce_cart_item_restored', 'woocommerce_after_cart_item_quantity_update', 'woocommerce_cart_item_set_quantity', 'woocommerce_applied_coupon', 'woocommerce_removed_coupon', 'woocommerce_cart_emptied' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'mark_changed' ), 0, 0 );
		}
		// The first real need of the items: map them then (once per request).
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'ensure_localized' ), 1, 0 );
		add_action( 'woocommerce_before_mini_cart', array( __CLASS__, 'ensure_localized' ), 1, 0 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'ensure_localized' ), 0, 0 );
		// An item about to be added: the cart is mapped before WooCommerce validates it and looks
		// for its line (sold individually, stock in the cart, same line).
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'before_add' ), 1, 1 );
		add_filter( 'woocommerce_add_to_cart_quantity', array( __CLASS__, 'before_add' ), 1, 1 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_added' ), 10, 4 );
		add_action( 'woocommerce_cart_item_restored', array( __CLASS__, 'forget_language' ), 10, 0 );
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'on_emptied' ), 10, 0 );
	}

	/**
	 * The cart is about to load (before WooCommerce merges the saved cart or an order's items):
	 * when it will bring items that never went through add_to_cart, forget the cart language.
	 */
	public static function on_load_start(): void {
		self::$mutated = false;
		if ( ! Module::active() || ! WC()->session || null === WC()->session->get( self::SESSION_KEY ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce verifies the nonce; this only clears a cache key.
		$order_again = isset( $_GET['order_again'] );
		$user        = get_current_user_id();
		$saved_merge = $user > 0 && ( null === WC()->session->get( 'cart', null ) || (bool) get_user_meta( $user, '_woocommerce_load_saved_cart_after_login', true ) );
		if ( $order_again || $saved_merge ) {
			self::forget_language();
			self::mark_changed();
		}
	}

	/**
	 * Forget the cart language: the next load maps every item.
	 */
	public static function forget_language(): void {
		self::$pending         = null;
		self::$pending_changed = false;
		if ( Module::active() && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, null );
		}
	}

	/**
	 * Cart loaded from the session: localize it when its language is not the current one.
	 *
	 * @param mixed $cart WC_Cart.
	 */
	public static function on_loaded( $cart ): void {
		self::$pending         = null;
		self::$pending_changed = false;
		self::$needed          = null;
		self::$mapped          = false;
		self::$snapshot        = null;
		if ( self::is_store_api_cart_change() ) {
			self::mark_changed();
		}
		if ( ! $cart instanceof \WC_Cart || ! Module::active() || ! WC()->session || self::is_background_request() ) {
			return;
		}
		$lang = self::language();
		if ( null === $lang ) {
			return;
		}
		$empty = array() === array_filter( (array) $cart->get_cart_contents() );
		if ( ! $empty && WC()->session instanceof \WC_Session_Handler ) {
			// What was loaded (the object cache of this request): a view that changes the session
			// (the cart mapped, the shipping rates of this language...) leaves the cart as stored.
			self::$snapshot = (array) WC()->session->get_session_data();
		}
		if ( WC()->session->get( self::SESSION_KEY ) === $lang ) {
			return;
		}
		if ( $empty ) {
			// Nothing to map: an item of this language added now keeps the cart in it.
			self::$pending = $lang;
			return;
		}
		self::$needed = $lang;
		if ( self::names_cart_lines() ) {
			self::ensure_localized();
		}
	}

	/**
	 * Map the cart to the language it is needed in, once per request (the first real need).
	 * Nothing on a 404: a missing file served by WordPress shows no cart worth writing.
	 */
	public static function ensure_localized(): void {
		if ( self::$mapped || null === self::$needed || ! WC()->cart instanceof \WC_Cart ) {
			return;
		}
		if ( did_action( 'wp' ) && is_404() ) {
			return;
		}
		self::$mapped = true;
		self::localize( self::$needed, WC()->cart );
	}

	/**
	 * woocommerce_add_to_cart_validation and woocommerce_add_to_cart_quantity (the first filter of
	 * WC_Cart::add_to_cart(), on every add path): map the cart before WooCommerce validates the
	 * item against it. The value is returned unchanged. The added item itself is never mapped
	 * during the add: its key stays the one add_to_cart() returns; an item of another language
	 * makes on_added() forget the cart language, so the next load maps it.
	 *
	 * @param mixed $value Validation result or quantity.
	 * @return mixed
	 */
	public static function before_add( $value ) {
		self::ensure_localized();
		return $value;
	}

	/**
	 * The cart was emptied: nothing is left to map; an empty cart is in the current language
	 * (the next item added in it stores the cart language, as after loading an empty cart).
	 */
	public static function on_emptied(): void {
		self::$needed          = null;
		self::$mapped          = false;
		self::$pending_changed = false;
		self::$pending         = Module::active() && ! self::is_background_request() ? self::language() : null;
	}

	/**
	 * A Store API request that changes the cart: not GET, on a cart route (items, coupons,
	 * extensions) or a batch holding one; choosing a shipping rate and updating the customer are
	 * not.
	 */
	private static function is_store_api_cart_change(): bool {
		if ( ! StoreApi::is_store_api_request() ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'GET' === $method || 'HEAD' === $method || 'OPTIONS' === $method ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only request classification.
		$route = isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );
		if ( preg_match( '#/wc/store/(?:v\d+/)?batch#', $route ) ) {
			return self::batch_changes_cart();
		}
		return self::is_cart_change_route( $route );
	}

	/**
	 * A cart route that changes the cart (items, coupons, extensions); choosing a shipping rate
	 * and updating the customer do not.
	 */
	private static function is_cart_change_route( string $route ): bool {
		if ( preg_match( '#/wc/store/(?:v\d+/)?cart/(?:select-shipping-rate|update-customer)#', $route ) ) {
			return false;
		}
		return 1 === preg_match( '#/wc/store/(?:v\d+/)?cart(?:/|$)#', $route );
	}

	/**
	 * A Store API batch (the Cart and Checkout blocks send the customer update and the shipping
	 * rate through it): a change only when one of its requests is a non-GET cart change route.
	 * An unreadable body counts as a view.
	 */
	private static function batch_changes_cart(): bool {
		$body = json_decode( (string) \WP_REST_Server::get_raw_data(), true );
		if ( ! is_array( $body ) || ! isset( $body['requests'] ) || ! is_array( $body['requests'] ) ) {
			return false;
		}
		foreach ( $body['requests'] as $request ) {
			if ( ! is_array( $request ) || ! isset( $request['path'] ) || ! is_string( $request['path'] ) ) {
				continue;
			}
			$method = isset( $request['method'] ) && is_string( $request['method'] ) ? strtoupper( $request['method'] ) : 'POST';
			if ( 'GET' !== $method && self::is_cart_change_route( (string) wp_parse_url( $request['path'], PHP_URL_PATH ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Admin screens and the heartbeat never show the cart: nothing is mapped there.
	 */
	private static function is_background_request(): bool {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only request classification.
		return wp_doing_ajax() && isset( $_POST['action'] ) && 'heartbeat' === $_POST['action'];
	}

	/**
	 * Whether the request names cart lines by key (remove, undo, the cart form, the wc-ajax
	 * remove, the Store API): their keys are those of the localized cart, so it is mapped at once.
	 */
	private static function names_cart_lines(): bool {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only request classification.
		foreach ( array( 'remove_item', 'undo_item', 'cart', 'cart_item_key', 'add-to-cart' ) as $param ) {
			if ( isset( $_REQUEST[ $param ] ) ) {
				return true;
			}
		}
		if ( isset( $_GET['wc-ajax'] ) && 'add_to_cart' === $_GET['wc-ajax'] ) {
			return true;
		}
		// phpcs:enable WordPress.Security.NonceVerification
		return StoreApi::is_store_api_request();
	}

	/**
	 * The cart changed in this request (an item added, removed, restored, a quantity, a coupon,
	 * emptied, merged at load).
	 */
	public static function mark_changed(): void {
		self::$mutated = true;
	}

	/**
	 * shutdown, 19: before WooCommerce saves the session (20).
	 *
	 * The cart changed: the language of a cart localized in this request is saved with it, and
	 * the saved cart of a logged-in customer is kept in step (never for an empty cart).
	 *
	 * Otherwise, when the cart was mapped here, the session is put back to what is stored now:
	 * the cart keys from storage, and every key this request did not change. WooCommerce then
	 * saves the stored cart, not the copy read at the start of the request (an item added
	 * meanwhile stays).
	 */
	public static function before_session_save(): void {
		if ( ! Module::active() || ! WC()->session || ! WC()->cart instanceof \WC_Cart ) {
			return;
		}
		if ( self::$mutated ) {
			self::$mutated = false;
			if ( null === self::$pending || array() === array_filter( (array) WC()->cart->get_cart_contents() ) ) {
				return;
			}
			$changed               = self::$pending_changed;
			WC()->session->set( self::SESSION_KEY, self::$pending );
			self::$pending         = null;
			self::$pending_changed = false;
			if ( $changed ) {
				self::update_persistent_cart( WC()->cart );
			}
			return;
		}
		if ( null === self::$snapshot ) {
			if ( ! self::$mapped || ! self::$pending_changed ) {
				return;
			}
			// No snapshot (the Store API Cart-Token session, a custom handler): as in 0.7.3, the
			// language goes with a mapped cart WooCommerce saved, so later pages do not map again.
			if ( null !== self::$pending && self::session_holds_the_cart() ) {
				WC()->session->set( self::SESSION_KEY, self::$pending );
				self::update_persistent_cart( WC()->cart );
			}
			self::$pending         = null;
			self::$pending_changed = false;
			return;
		}
		if ( ! self::session_changed( self::$snapshot ) ) {
			return; // WooCommerce will not save the session: nothing to read or merge.
		}
		$stored = self::stored_session_data();
		if ( null === $stored ) {
			return; // No session (nothing is saved): the request goes on as it is.
		}
		$cart_unchanged = self::merge_with_stored( self::$snapshot, $stored );
		// WooCommerce saved the mapped cart in this request (totals calculated); a page that only
		// showed it (the classic mini cart) leaves the session cart, so not its language either.
		$cart_saved = self::session_holds_the_cart();
		if ( $cart_unchanged && $cart_saved && self::$mapped && null !== self::$pending && array() !== array_filter( (array) WC()->cart->get_cart_contents() ) ) {
			// Nobody changed the cart meanwhile: the mapped cart is saved, as by a change.
			WC()->session->set( self::SESSION_KEY, self::$pending );
			self::update_persistent_cart( WC()->cart );
		}
		self::$snapshot        = null;
		self::$pending         = null;
		self::$pending_changed = false;
	}

	/**
	 * Whether this request changed the session it loaded (then WooCommerce saves it): a loaded
	 * key with another value now, or a key WooCommerce keeps for the cart that was not there
	 * (e.g. the shipping rates of the packages, which carry the page language). In memory: no
	 * query; the stored session is read only when this is true.
	 *
	 * @param array $loaded Raw session data as loaded.
	 */
	private static function session_changed( array $loaded ): bool {
		$session = WC()->session;
		foreach ( $loaded as $key => $raw ) {
			if ( maybe_serialize( $session->get( (string) $key ) ) !== $raw ) {
				return true;
			}
		}
		$keys = array_merge( self::CART_SESSION_KEYS, array( 'chosen_shipping_methods', 'shipping_method_counts', 'previous_shipping_methods', 'customer', 'wc_notices', 'chosen_payment_method' ) );
		$packages = function_exists( 'WC' ) && WC()->shipping() ? count( (array) WC()->shipping()->get_packages() ) : 0;
		for ( $i = 0; $i < max( 1, $packages ); $i++ ) {
			$keys[] = 'shipping_for_package_' . $i;
		}
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $loaded ) && null !== $session->get( $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the session holds the cart of this request as WooCommerce saves it (the mapped
	 * cart was saved: totals calculated), and the cart is not empty.
	 */
	private static function session_holds_the_cart(): bool {
		$items = array();
		foreach ( WC()->cart->get_cart() as $key => $values ) {
			unset( $values['data'] );
			$items[ $key ] = $values;
		}
		return array() !== $items && maybe_serialize( WC()->session->get( 'cart' ) ) === maybe_serialize( $items );
	}

	/**
	 * Merge this request's session with the one stored now, before WooCommerce saves it: every
	 * key this request did not change takes its stored value (what other requests saved
	 * meanwhile); a key it changed keeps its value, except the cart keys when another request
	 * changed the cart since this one loaded it (then the stored cart wins: an item added
	 * meanwhile stays). Returns whether the stored cart was unchanged.
	 *
	 * @param array $loaded Raw session data as loaded (values as stored).
	 * @param array $stored Raw session data stored now.
	 */
	private static function merge_with_stored( array $loaded, array $stored ): bool {
		$cart_unchanged = true;
		foreach ( self::CART_SESSION_KEYS as $key ) {
			if ( ( $loaded[ $key ] ?? null ) !== ( $stored[ $key ] ?? null ) ) {
				$cart_unchanged = false;
				break;
			}
		}
		$session = WC()->session;
		foreach ( array_keys( $loaded + $stored ) as $key ) {
			$key     = (string) $key;
			$was     = isset( $loaded[ $key ] ) ? maybe_unserialize( $loaded[ $key ] ) : null;
			$now     = $session->get( $key );
			$changed = maybe_serialize( $now ) !== maybe_serialize( $was );
			if ( $changed && ( $cart_unchanged || ! in_array( $key, self::CART_SESSION_KEYS, true ) ) ) {
				continue; // This request's own change: kept.
			}
			$value = isset( $stored[ $key ] ) ? maybe_unserialize( $stored[ $key ] ) : null;
			if ( maybe_serialize( $now ) === maybe_serialize( $value ) ) {
				continue;
			}
			if ( null === $value ) {
				$session->__unset( $key );
			} else {
				$session->set( $key, $value );
			}
		}
		return $cart_unchanged;
	}

	/**
	 * The session data stored now (raw), bypassing this request's object cache: array() when the
	 * row is gone (e.g. another request logged the customer out and destroyed the session: the
	 * cart then counts as changed and its keys are dropped, not written back); null when there is
	 * no session (nothing is saved) or the storage cannot be read.
	 */
	private static function stored_session_data(): ?array {
		$session = WC()->session;
		if ( ! $session instanceof \WC_Session_Handler || ! $session->has_session() ) {
			return null;
		}
		if ( method_exists( $session, 'get_session_data_from_storage' ) ) {
			return (array) $session->get_session_data_from_storage();
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the stored row itself, not the cached copy.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s", $session->get_customer_id() ) );
		return null === $raw ? array() : (array) maybe_unserialize( $raw );
	}

	/**
	 * An item was added: when its product is not in the cart language, the next load maps it.
	 *
	 * @param mixed $key          Cart item key.
	 * @param mixed $product_id   Product id.
	 * @param mixed $quantity     Quantity.
	 * @param mixed $variation_id Variation id.
	 */
	public static function on_added( $key, $product_id, $quantity = 0, $variation_id = 0 ): void {
		if ( ! Module::active() || ! WC()->session ) {
			return;
		}
		$stored = null !== self::$pending ? self::$pending : WC()->session->get( self::SESSION_KEY );
		if ( null === $stored ) {
			return;
		}
		$row = Translations::row( 'post_product', (int) $product_id );
		if ( null !== $row && $row['lang'] !== $stored ) {
			self::forget_language();
		}
	}

	/**
	 * Map every cart item to its translation in $lang and merge the lines that become the same,
	 * in memory: the cart language and the items are saved when WooCommerce saves the cart.
	 */
	public static function localize( string $lang, ?\WC_Cart $cart = null ): void {
		$cart = $cart ? $cart : WC()->cart;
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$contents = array_filter( (array) $cart->get_cart_contents() );
		Translations::prime( 'post_product', array_column( $contents, 'product_id' ) );
		Translations::prime( Variations::TYPE, array_filter( array_column( $contents, 'variation_id' ) ) );

		$changed = false;
		$result  = array();
		foreach ( $contents as $key => $item ) {
			$mapped = self::map_item( $item, $lang );
			if ( null !== $mapped ) {
				$changed = true;
				$item    = $mapped;
				$key     = $cart->generate_cart_id( $item['product_id'], $item['variation_id'], $item['variation'], self::extra_data( $item ) );
			}
			$item['key'] = $key;
			if ( isset( $result[ $key ] ) ) {
				$changed        = true;
				$result[ $key ] = self::merge( $result[ $key ], $item );
			} else {
				$result[ $key ] = $item;
			}
		}

		self::$pending         = $lang;
		self::$pending_changed = $changed;
		if ( $changed ) {
			// Prices are shared: the totals WooCommerce keeps in the session stay right.
			$cart->set_cart_contents( $result );
			// The rows of the new lines, batched (Products::prime_cart() saw the stored ones).
			Products::prime_cart( $cart );
		}
	}

	/**
	 * Language the cart should be in: the current one, the request language for the Store API,
	 * null in the admin showing all languages.
	 */
	private static function language(): ?string {
		$lang = Context::current();
		if ( Context::ALL !== $lang ) {
			return $lang;
		}
		return StoreApi::request_language();
	}

	/**
	 * The item as the product (and variation) of $lang, or null when it stays as it is. Without a
	 * published translation in $lang, the item becomes the original (source-language) product and
	 * variation of its group, as the cross-sells and upsells of a product without a translation.
	 */
	private static function map_item( array $item, string $lang ): ?array {
		$product_id = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
		if ( $product_id <= 0 ) {
			return null;
		}
		$mapped = self::map_item_to( $item, $lang );
		if ( false !== $mapped ) {
			return $mapped;
		}
		$original = self::original_language( $product_id );
		if ( null === $original || $original === $lang ) {
			return null;
		}
		$mapped = self::map_item_to( $item, $original );
		return false !== $mapped ? $mapped : null;
	}

	/**
	 * Language of the original (no source language) of the group of a product, or null.
	 */
	private static function original_language( int $product_id ): ?string {
		$row = Translations::row( 'post_product', $product_id );
		if ( null === $row ) {
			return null;
		}
		foreach ( Translations::group( (int) $row['group_id'] ) as $lang => $member ) {
			if ( 'post_product' === $member['type'] && null === $member['source'] ) {
				return (string) $lang;
			}
		}
		return null;
	}

	/**
	 * The item as the product (and variation) of $lang; null when it already is; false when
	 * $lang has no usable (published, purchasable) product or variation for it.
	 *
	 * @return array|null|false
	 */
	private static function map_item_to( array $item, string $lang ) {
		$product_id   = (int) $item['product_id'];
		$variation_id = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
		$target       = Translations::translation( 'post_product', $product_id, $lang );
		if ( null === $target ) {
			return false;
		}
		$target_variation = 0;
		if ( $variation_id > 0 ) {
			$target_variation = (int) Variations::translated_variation( $variation_id, $lang );
			if ( $target_variation <= 0 ) {
				return false;
			}
		}
		if ( $target === $product_id && $target_variation === $variation_id ) {
			return null;
		}
		if ( 'publish' !== get_post_status( $target ) ) {
			return false;
		}
		$product = wc_get_product( $target_variation > 0 ? $target_variation : $target );
		if ( ! $product instanceof \WC_Product || ! $product->exists() || ! $product->is_purchasable() ) {
			return false;
		}
		if ( $target_variation > 0 && $product->get_parent_id() !== $target ) {
			return false;
		}

		$variation = array();
		foreach ( (array) ( isset( $item['variation'] ) ? $item['variation'] : array() ) as $attr => $value ) {
			list( $key, $mapped )            = Attributes::map_attribute( (string) $attr, (string) $value, $product_id, $target, $lang );
			$variation[ 'attribute_' . $key ] = $mapped;
		}

		$item['product_id']   = $target;
		$item['variation_id'] = $target_variation;
		$item['variation']    = $variation;
		$item['data']         = $product;
		$item['data_hash']    = wc_get_cart_item_data_hash( $product );
		return $item;
	}

	/**
	 * Extra item data (added by plugins), part of the line key like WooCommerce does.
	 */
	private static function extra_data( array $item ): array {
		return array_diff_key( $item, array_flip( self::OWN_KEYS ) );
	}

	/**
	 * Two lines that are the same product: quantities and line amounts added.
	 */
	private static function merge( array $into, array $item ): array {
		$into['quantity'] = (float) $into['quantity'] + (float) $item['quantity'];
		if ( (float) (int) $into['quantity'] === (float) $into['quantity'] ) {
			$into['quantity'] = (int) $into['quantity'];
		}
		foreach ( array( 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax' ) as $field ) {
			if ( isset( $into[ $field ], $item[ $field ] ) ) {
				$into[ $field ] = (float) $into[ $field ] + (float) $item[ $field ];
			}
		}
		return $into;
	}

	/**
	 * Saved cart of a logged-in customer (WooCommerce restores it at login): kept in step, so the
	 * old-language lines are not merged back in. Only when the cart changed (before_session_save).
	 */
	private static function update_persistent_cart( \WC_Cart $cart ): void {
		if ( method_exists( \WC_Cart_Session::class, 'are_updates_enabled_for_cart' ) && ! \WC_Cart_Session::are_updates_enabled_for_cart( $cart ) ) {
			return;
		}
		if ( ! get_current_user_id() || ! apply_filters( 'woocommerce_persistent_cart_enabled', true ) ) {
			return;
		}
		// As WC_Cart_Session::get_cart_for_session(): the items without their product object.
		$items = array();
		foreach ( $cart->get_cart() as $key => $values ) {
			unset( $values['data'] );
			$items[ $key ] = $values;
		}
		update_user_meta( get_current_user_id(), '_woocommerce_persistent_cart_' . get_current_blog_id(), array( 'cart' => $items ) );
	}
}
