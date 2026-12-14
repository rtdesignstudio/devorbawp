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

	public static function init(): void {
		add_action( 'woocommerce_load_cart_from_session', array( __CLASS__, 'on_load_start' ), 10, 0 );
		add_action( 'woocommerce_cart_loaded_from_session', array( __CLASS__, 'on_loaded' ), 10, 1 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_added' ), 10, 4 );
		add_action( 'woocommerce_cart_item_restored', array( __CLASS__, 'forget_language' ), 10, 0 );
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
		if ( ! $cart instanceof \WC_Cart || ! Module::active() || ! WC()->session ) {
			return;
		}
		$lang = self::language();
		if ( null === $lang || WC()->session->get( self::SESSION_KEY ) === $lang ) {
			return;
		}
		if ( array() === array_filter( (array) $cart->get_cart_contents() ) ) {
			return; // Nothing to map; no session write for an empty cart.
		}
		self::localize( $lang, $cart );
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
		$stored = WC()->session->get( self::SESSION_KEY );
		if ( null === $stored ) {
			return;
		}
		$row = Translations::row( 'post_product', (int) $product_id );
		if ( null !== $row && $row['lang'] !== $stored ) {
			self::forget_language();
		}
	}

	/**
	 * Map every cart item to its translation in $lang and merge the lines that become the same.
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

		WC()->session->set( self::SESSION_KEY, $lang );
		if ( ! $changed ) {
			return;
		}
		$cart->set_cart_contents( $result );
		// Totals are recomputed (prices are shared: same amounts); this also saves the session cart.
		$cart->calculate_totals();
		self::update_persistent_cart( $cart );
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
	 * old-language lines are not merged back in.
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
