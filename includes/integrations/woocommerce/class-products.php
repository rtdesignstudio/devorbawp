<?php
/**
 * Duplication and sync of products (spec §5.3, §5.7).
 *
 * The fields themselves are copied by the core (Duplicator, Sync) with the modes of the
 * WooCommerce config file. On top of that:
 * - the product and attachment ids of the gallery, upsells, cross-sells and grouped children
 *   become their translation in the target language, or stay the same when there is none
 *   (filter devorba/duplicate/meta_value, used by duplication and by every sync);
 * - a save through the WooCommerce CRUD (admin, REST, code) writes its meta after
 *   wp_after_insert_post, or without any post save at all: Sync runs again once the product
 *   is fully saved (woocommerce_update_product);
 * - every duplicated or synced translation is saved through the CRUD (refresh()), so its
 *   wc_product_meta_lookup row and transients follow the copied values, then
 *   devorba/woo/synced fires (variations hook in there).
 * Speed: the language rows of what a cart or a product page links to (the cart lines and their
 * variations, the cart's cross-sells when the cart shows them, upsells, related products, grouped children) are loaded in batches
 * before WooCommerce prints the links (one query per element type, not one per element).
 * With a single language nothing changes.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Duplicator;
use DeVorba\Core\Sync;
use DeVorba\Core\Translations;

defined( 'ABSPATH' ) || exit;

class Products {

	/**
	 * Meta holding a list of product ids (serialized arrays).
	 */
	const ID_LIST_META = array( '_upsell_ids', '_crosssell_ids', '_children' );

	/**
	 * Meta holding attachment ids separated by commas.
	 */
	const GALLERY_META = '_product_image_gallery';

	public static function init(): void {
		add_filter( 'devorba/duplicate/meta_value', array( __CLASS__, 'meta_value' ), 10, 5 );
		add_action( 'devorba/duplicated', array( __CLASS__, 'on_duplicated' ), 10, 3 );
		add_action( 'devorba/synced', array( __CLASS__, 'on_synced' ), 10, 3 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_crud_update' ), 10, 1 );
		// After Cart (10), which moves the lines to the current language.
		add_action( 'woocommerce_cart_loaded_from_session', array( __CLASS__, 'prime_cart' ), 20, 1 );
		add_action( 'wp', array( __CLASS__, 'prime_product_page' ) );
		add_filter( 'woocommerce_related_products', array( __CLASS__, 'prime_related' ), 10, 1 );
		add_filter( 'woocommerce_cart_crosssell_ids', array( __CLASS__, 'prime_cross_sells' ), 10, 1 );
	}

	/**
	 * Load the language rows (and, with $posts, the posts) of products and variations in batches.
	 *
	 * @param int[] $products   Product ids.
	 * @param int[] $variations Variation ids.
	 * @param bool  $posts      Also the posts (when WooCommerce will load them one by one).
	 */
	public static function prime( array $products, array $variations = array(), bool $posts = true ): void {
		if ( ! Module::active() ) {
			return;
		}
		$products   = array_values( array_unique( array_filter( array_map( 'intval', $products ) ) ) );
		$variations = array_values( array_unique( array_filter( array_map( 'intval', $variations ) ) ) );
		if ( $posts && ( $products || $variations ) ) {
			_prime_post_caches( array_merge( $products, $variations ), false, false );
		}
		if ( $products ) {
			Translations::prime_rows( 'post_product', $products );
		}
		if ( $variations && devorba_is_translatable_post_type( 'product_variation' ) ) {
			Translations::prime_rows( Variations::TYPE, $variations );
		}
	}

	/**
	 * woocommerce_cart_loaded_from_session: the cart lines and their variations.
	 *
	 * @param mixed $cart WC_Cart.
	 */
	public static function prime_cart( $cart ): void {
		if ( ! $cart instanceof \WC_Cart || ! Module::active() ) {
			return;
		}
		$products   = array();
		$variations = array();
		foreach ( $cart->get_cart_contents() as $item ) {
			$products[] = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			if ( ! empty( $item['variation_id'] ) ) {
				$variations[] = (int) $item['variation_id'];
			}
		}
		// Rows only: the cart is loaded on every page (the mini-cart links its lines).
		self::prime( $products, $variations, false );
	}

	/**
	 * woocommerce_cart_crosssell_ids: the cross-sells of the cart, when the cart page asks for them.
	 *
	 * @param mixed $ids
	 * @return mixed
	 */
	public static function prime_cross_sells( $ids ) {
		if ( is_array( $ids ) && $ids ) {
			self::prime( $ids, array(), false );
		}
		return $ids;
	}

	/**
	 * wp: on a product page, the product, its variations, upsells and grouped children.
	 */
	public static function prime_product_page(): void {
		if ( ! Module::active() || is_admin() || ! is_singular( 'product' ) ) {
			return;
		}
		$product = wc_get_product( (int) get_queried_object_id() );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$children = $product->get_children();
		$products = array_merge( array( $product->get_id() ), $product->get_upsell_ids() );
		if ( $product->is_type( 'grouped' ) ) {
			$products = array_merge( $products, $children );
			$children = array();
		}
		self::prime( $products, $children );
	}

	/**
	 * woocommerce_related_products: the related products, before they are printed.
	 *
	 * @param mixed $ids
	 * @return mixed
	 */
	public static function prime_related( $ids ) {
		if ( is_array( $ids ) && $ids ) {
			self::prime( $ids );
		}
		return $ids;
	}

	/**
	 * Each id becomes its translation in $lang, or stays itself when it has none.
	 *
	 * @param array $ids Post ids (products, variations, attachments).
	 * @return int[]
	 */
	public static function map_ids( array $ids, string $lang ): array {
		$active = Module::active();
		$out    = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && $active ) {
				$mapped = Duplicator::translated_post( $id, $lang );
				$id     = null !== $mapped ? $mapped : $id;
			}
			$out[] = $id;
		}
		return $out;
	}

	/**
	 * Save a product through the WooCommerce CRUD and rebuild its lookup row (a save without
	 * changed props leaves the row alone), so values written as meta reach the lookup table,
	 * the transients and the caches.
	 */
	public static function refresh( int $product_id ): void {
		// The product type may have changed through its product_type term (synced from the
		// original): WooCommerce caches the type, and saving the stale class would set it back.
		\WC_Cache_Helper::invalidate_cache_group( 'product_' . $product_id );
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$product->save();
		self::refresh_lookup( $product_id );
	}

	/**
	 * Rewrite the wc_product_meta_lookup row of a product from its meta.
	 */
	public static function refresh_lookup( int $product_id ): void {
		$store = \WC_Data_Store::load( 'product' );
		if ( method_exists( $store, 'has_callable' ) && $store->has_callable( 'refresh_product_lookup_table' ) ) {
			// WooCommerce 10.8+.
			$store->refresh_product_lookup_table( $product_id );
			return;
		}
		// Older versions only have the protected method.
		$update = \Closure::bind(
			function ( int $id ): void {
				$this->update_lookup_table( $id, 'wc_product_meta_lookup' );
			},
			new \WC_Product_Data_Store_CPT(),
			\WC_Product_Data_Store_CPT::class
		);
		$update( $product_id );
	}

	/**
	 * Whether $post_id is a product (not a variation: those are left to their own code).
	 */
	private static function is_product( int $post_id ): bool {
		return 'product' === get_post_type( $post_id );
	}

	/**
	 * devorba/duplicate/meta_value: map the ids of the gallery, upsells, cross-sells and grouped
	 * children to the target language (duplication and copy-field sync).
	 *
	 * @param mixed  $value
	 * @param string $meta_key
	 * @param int    $source_id
	 * @param int    $target_id
	 * @param string $lang
	 * @return mixed
	 */
	public static function meta_value( $value, $meta_key, $source_id, $target_id, $lang ) {
		$is_list = in_array( $meta_key, self::ID_LIST_META, true );
		if ( ( ! $is_list && self::GALLERY_META !== $meta_key ) || ! Module::active() ) {
			return $value;
		}
		if ( $is_list ) {
			return is_array( $value ) ? self::map_ids( $value, (string) $lang ) : $value;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		return implode( ',', self::map_ids( wp_parse_id_list( $value ), (string) $lang ) );
	}

	/**
	 * devorba/duplicated: the new product is saved through the CRUD.
	 *
	 * @param int    $new_id
	 * @param int    $source_id
	 * @param string $lang
	 */
	public static function on_duplicated( $new_id, $source_id, $lang ): void {
		self::after_copy( (int) $new_id, (int) $source_id, (string) $lang );
	}

	/**
	 * devorba/synced: the synced translation is saved through the CRUD.
	 *
	 * @param int    $target_id
	 * @param int    $source_id
	 * @param string $lang
	 */
	public static function on_synced( $target_id, $source_id, $lang ): void {
		self::after_copy( (int) $target_id, (int) $source_id, (string) $lang );
	}

	private static function after_copy( int $target_id, int $source_id, string $lang ): void {
		if ( ! Module::active() || ! self::is_product( $target_id ) ) {
			return;
		}
		self::refresh( $target_id );
		/**
		 * Fires after a translation of a product was created or synced from its original and
		 * saved through the WooCommerce CRUD.
		 *
		 * @param int    $target_id The translation.
		 * @param int    $source_id The original.
		 * @param string $lang      Language of the translation.
		 */
		do_action( 'devorba/woo/synced', $target_id, $source_id, $lang );
	}

	/**
	 * woocommerce_update_product: the CRUD writes the product's meta after the post save (or
	 * without one), once wp_after_insert_post has run; the changes recorded since are synced now.
	 *
	 * @param int $product_id
	 */
	public static function on_crud_update( $product_id ): void {
		// A stock write of Stock on a sibling, or a write of the group's review figures, is not an
		// edit of the product (nothing to sync).
		// Nor prices and stock status recomputed from the variations (WC_Product_Variable::sync(),
		// after every order of a variation): each translation recomputes its own.
		if ( Module::active() && ! Sync::running() && ! Stock::running() && ! Reviews::owns_save( (int) $product_id ) && ! Variations::variable_sync( (int) $product_id ) ) {
			Sync::on_save( (int) $product_id );
		}
	}
}
