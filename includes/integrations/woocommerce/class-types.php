<?php
/**
 * What WooCommerce content is translatable.
 *
 * Products, their categories and tags come from the config file (includes/config/woocommerce/
 * devorba-config.xml), so Settings > Content can change them like any type. On top of that:
 * - variations have no setting of their own: they follow products;
 * - the global attribute taxonomies (pa_*) follow products until Settings > Content sets one of
 *   them; they are not public, so they are added to the Content section here;
 * - shipping classes, visibility, product types and coupons stay shared, whatever is stored.
 * The products, their taxonomies and the attributes form the "WooCommerce" group of the section.
 * With a single language nothing changes.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Settings;

defined( 'ABSPATH' ) || exit;

class Types {

	/**
	 * Post types that stay the same in every language.
	 */
	const SHARED_POST_TYPES = array( 'shop_coupon', 'shop_order', 'shop_order_refund', 'shop_order_placehold' );

	/**
	 * Taxonomies that stay the same in every language.
	 */
	const SHARED_TAXONOMIES = array( 'product_shipping_class', 'product_visibility', 'product_type' );

	/**
	 * Types of the "WooCommerce" group of Settings > Content (besides the pa_* taxonomies).
	 */
	const GROUP = array( 'product', 'product_cat', 'product_tag' );

	public static function init(): void {
		add_filter( 'devorba/is_translatable_post_type', array( __CLASS__, 'post_type' ), 10, 2 );
		add_filter( 'devorba/is_translatable_taxonomy', array( __CLASS__, 'taxonomy' ), 10, 2 );
		add_filter( 'devorba/content_objects', array( __CLASS__, 'content_objects' ) );
		add_filter( 'devorba/content_entry', array( __CLASS__, 'content_entry' ), 10, 3 );
	}

	/**
	 * Whether $tax is the taxonomy of a global WooCommerce attribute (pa_*).
	 */
	public static function is_attribute_taxonomy( string $tax ): bool {
		return 0 === strpos( $tax, 'pa_' ) && function_exists( 'wc_attribute_taxonomy_id_by_name' ) && wc_attribute_taxonomy_id_by_name( $tax ) > 0;
	}

	/**
	 * devorba/is_translatable_post_type: variations follow products, coupons and orders stay shared.
	 *
	 * @param mixed $result Translatable so far.
	 * @return mixed
	 */
	public static function post_type( $result, $post_type ) {
		if ( ! Module::active() ) {
			return $result;
		}
		if ( 'product_variation' === $post_type ) {
			return devorba_is_translatable_post_type( 'product' );
		}
		if ( in_array( $post_type, self::SHARED_POST_TYPES, true ) ) {
			return false;
		}
		return $result;
	}

	/**
	 * devorba/is_translatable_taxonomy: attribute taxonomies follow products unless they have a
	 * setting of their own; shipping classes, visibility and product types stay shared.
	 *
	 * @param mixed $result Translatable so far.
	 * @return mixed
	 */
	public static function taxonomy( $result, $taxonomy ) {
		if ( ! Module::active() ) {
			return $result;
		}
		$taxonomy = (string) $taxonomy;
		if ( in_array( $taxonomy, self::SHARED_TAXONOMIES, true ) ) {
			return false;
		}
		if ( self::is_attribute_taxonomy( $taxonomy ) ) {
			$own = Settings::get()['taxonomies'];
			return isset( $own[ $taxonomy ] ) ? ! empty( $own[ $taxonomy ] ) : devorba_is_translatable_post_type( 'product' );
		}
		return $result;
	}

	/**
	 * devorba/content_objects: the attribute taxonomies are listed in Settings > Content (they are
	 * not public), the shared types are not.
	 *
	 * @param mixed $objects [ 'post_types' => name => object, 'taxonomies' => name => object ].
	 * @return mixed
	 */
	public static function content_objects( $objects ) {
		if ( ! Module::active() || ! is_array( $objects ) ) {
			return $objects;
		}
		foreach ( self::SHARED_POST_TYPES as $name ) {
			unset( $objects['post_types'][ $name ] );
		}
		foreach ( self::SHARED_TAXONOMIES as $name ) {
			unset( $objects['taxonomies'][ $name ] );
		}
		foreach ( wc_get_attribute_taxonomy_names() as $name ) {
			$taxonomy = get_taxonomy( $name );
			if ( $taxonomy instanceof \WP_Taxonomy ) {
				$objects['taxonomies'][ $name ] = $taxonomy;
			}
		}
		return $objects;
	}

	/**
	 * devorba/content_entry: the WooCommerce group, and what an attribute taxonomy follows.
	 *
	 * @param mixed  $entry The catalog entry of a type.
	 * @param string $group post_types or taxonomies.
	 * @param string $name  Type name.
	 * @return mixed
	 */
	public static function content_entry( $entry, $group, $name ) {
		if ( ! Module::active() || ! is_array( $entry ) ) {
			return $entry;
		}
		$name = (string) $name;
		if ( 'taxonomies' === $group && self::is_attribute_taxonomy( $name ) ) {
			$entry['group']   = 'woocommerce';
			$entry['follows'] = 'product';
		} elseif ( in_array( $name, self::GROUP, true ) ) {
			$entry['group'] = 'woocommerce';
		}
		return $entry;
	}
}
