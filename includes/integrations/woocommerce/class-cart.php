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
 * Writes: the localized cart is only in memory until WooCommerce saves the cart in that request
 * (woocommerce_after_calculate_totals: the cart and checkout pages, the Store API, an item added,
 * removed or changed); the cart language and the saved cart of a logged-in customer are written
 * then, with it. WooCommerce saves the whole session at the end of a request, so a request that
 * only reads the cart (an admin screen, the heartbeat, /favicon.ico in the default language) must
 * not change it: saved at its end, its copy would undo an item another request added meanwhile.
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

	public static function init(): void {
		add_action( 'woocommerce_load_cart_from_session', array( __CLASS__, 'on_load_start' ), 10, 0 );
		add_action( 'woocommerce_cart_loaded_from_session', array( __CLASS__, 'on_loaded' ), 10, 1 );
		// Before WC_Cart_Session::set_session (1000), which saves the cart to the session.
		add_action( 'woocommerce_after_calculate_totals', array( __CLASS__, 'on_saved' ), 999, 1 );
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
		if ( ! Module::active() || ! WC()->session || null === WC()->session->get( self::SESSION_KEY ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce verifies the nonce; this only clears a cache key.
		$order_again = isset( $_GET['order_again'] );
		$user        = get_current_user_id();
		$saved_merge = $user > 0 && ( null === WC()->session->get( 'cart', null ) || (bool) get_user_meta( $user, '_woocommerce_load_saved_cart_after_login', true ) );
		if ( $order_again || $saved_merge ) {
			self::forget_language();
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
		if ( ! $cart instanceof \WC_Cart || ! Module::active() || ! WC()->session || self::is_background_request() ) {
			return;
		}
		$lang = self::language();
		if ( null === $lang || WC()->session->get( self::SESSION_KEY ) === $lang ) {
			return;
		}
		if ( array() === array_filter( (array) $cart->get_cart_contents() ) ) {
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
	 * WooCommerce is saving the cart (woocommerce_after_calculate_totals, before its own
	 * set_session): the language of a cart localized in this request is saved with it, and the
	 * saved cart of a logged-in customer is kept in step. Never for an empty cart.
	 *
	 * @param mixed $cart WC_Cart.
	 */
	public static function on_saved( $cart ): void {
		if ( null === self::$pending || ! $cart instanceof \WC_Cart || ! Module::active() || ! WC()->session || $cart !== WC()->cart ) {
			return;
		}
		if ( array() === array_filter( (array) $cart->get_cart_contents() ) ) {
			return;
		}
		$changed               = self::$pending_changed;
		WC()->session->set( self::SESSION_KEY, self::$pending );
		self::$pending         = null;
		self::$pending_changed = false;
		if ( $changed ) {
			self::update_persistent_cart( $cart );
		}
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
	 * old-language lines are not merged back in. Only when WooCommerce saves the cart (on_saved).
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
