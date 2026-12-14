<?php
/**
 * Coupon restrictions apply to the whole translation group (spec §5.2), as in WCML.
 *
 * Coupons are shared (not translated). A coupon limited to a product, a variation or a product
 * category, or excluding them, treats their translations the same way: while WooCommerce
 * validates and applies a coupon, the ids it reads from the coupon (product ids, excluded product
 * ids, categories, excluded categories) are extended with the ids of every translation. The
 * coupon itself never changes: the ids are extended only through the getters' view filters, only
 * inside the validation scope, so the coupon screens, the REST API and any other read see (and
 * save) the stored ids.
 *
 * The validation scope: WC_Discounts reads the items to check through get_items_to_validate()
 * (filter woocommerce_coupon_get_items_to_validate) before it looks at the coupon's ids, in
 * is_coupon_valid() and in apply_coupon(). The scope opens there and closes where those two end:
 * woocommerce_coupon_is_valid (valid), woocommerce_coupon_error (refused) and
 * woocommerce_coupon_get_items_to_apply (items chosen for the discount). The cart (classic and
 * Store API) and the admin "Apply coupon" on an order all go through WC_Discounts, whatever the
 * language of the items: an en product in the cart matches a coupon limited to the ro product.
 * Speed: each list costs one query per request (the group members read with a self-join of the
 * translations table), whatever the number of ids.
 * With a single language nothing changes.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class Coupons {

	/**
	 * Whether WooCommerce is validating or applying a coupon.
	 *
	 * @var bool
	 */
	private static $validating = false;

	/**
	 * Extended id lists of this request: key => ids.
	 *
	 * @var array
	 */
	private static $memo = array();

	public static function init(): void {
		add_filter( 'woocommerce_coupon_get_items_to_validate', array( __CLASS__, 'open' ), PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'close' ), PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_coupon_error', array( __CLASS__, 'close' ), PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( __CLASS__, 'close' ), PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_coupon_get_product_ids', array( __CLASS__, 'product_ids' ), 10, 1 );
		add_filter( 'woocommerce_coupon_get_excluded_product_ids', array( __CLASS__, 'product_ids' ), 10, 1 );
		add_filter( 'woocommerce_coupon_get_product_categories', array( __CLASS__, 'category_ids' ), 10, 1 );
		add_filter( 'woocommerce_coupon_get_excluded_product_categories', array( __CLASS__, 'category_ids' ), 10, 1 );
		add_action( 'devorba/translations/changed', array( __CLASS__, 'forget' ), 10, 0 );
	}

	/**
	 * Whether the coupon ids are being extended (WooCommerce is validating or applying a coupon).
	 */
	public static function validating(): bool {
		return self::$validating;
	}

	/**
	 * woocommerce_coupon_get_items_to_validate: WooCommerce is about to check the items against a coupon.
	 *
	 * @param mixed $items
	 * @return mixed The items, unchanged.
	 */
	public static function open( $items ) {
		self::$validating = Module::active();
		return $items;
	}

	/**
	 * End of a validation or of the choice of the items to discount.
	 *
	 * @param mixed $value Filtered value, returned unchanged.
	 * @return mixed
	 */
	public static function close( $value ) {
		self::$validating = false;
		return $value;
	}

	/**
	 * The extended lists are rebuilt after a translation link changed.
	 */
	public static function forget(): void {
		self::$memo = array();
	}

	/**
	 * Product and excluded product ids: each product or variation with all its translations.
	 *
	 * @param mixed $ids
	 * @return mixed
	 */
	public static function product_ids( $ids ) {
		if ( ! self::$validating || ! is_array( $ids ) || array() === $ids ) {
			return $ids;
		}
		return self::expand_posts( $ids );
	}

	/**
	 * Category and excluded category ids (term ids): each category with all its translations.
	 *
	 * @param mixed $ids
	 * @return mixed
	 */
	public static function category_ids( $ids ) {
		if ( ! self::$validating || ! is_array( $ids ) || array() === $ids ) {
			return $ids;
		}
		return self::expand_categories( $ids );
	}

	/**
	 * The ids, then the ids of their translations (products and variations): one query.
	 *
	 * @param array $ids
	 * @return int[]
	 */
	public static function expand_posts( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$key = 'p:' . implode( ',', $ids );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$types = array();
		foreach ( array( 'product', 'product_variation' ) as $type ) {
			if ( devorba_is_translatable_post_type( $type ) ) {
				$types[] = 'post_' . $type;
			}
		}
		$out = $ids;
		if ( array() !== $types && array() !== $ids ) {
			// Post ids are unique across post types: an id matches the row of its own type only.
			$table   = Installer::table();
			$members = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- lists of placeholders.
					"SELECT DISTINCT b.element_id FROM {$table} a INNER JOIN {$table} b ON b.group_id = a.group_id AND b.element_type = a.element_type WHERE a.element_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND a.element_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
					array_merge( $types, $ids )
				)
			);
			foreach ( (array) $members as $member ) {
				$out[] = (int) $member;
			}
		}
		self::$memo[ $key ] = array_values( array_unique( $out ) );
		return self::$memo[ $key ];
	}

	/**
	 * The product_cat term ids, then the term ids of their translations (the translations are
	 * stored by term_taxonomy_id): one query.
	 *
	 * @param array $ids
	 * @return int[]
	 */
	public static function expand_categories( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$key = 'c:' . implode( ',', $ids );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$out = $ids;
		if ( devorba_is_translatable_taxonomy( 'product_cat' ) && array() !== $ids ) {
			$table   = Installer::table();
			$members = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- list of placeholders.
					"SELECT DISTINCT tt2.term_id FROM {$wpdb->term_taxonomy} tt1 INNER JOIN {$table} a ON a.element_type = 'tax_product_cat' AND a.element_id = tt1.term_taxonomy_id INNER JOIN {$table} b ON b.group_id = a.group_id AND b.element_type = a.element_type INNER JOIN {$wpdb->term_taxonomy} tt2 ON tt2.term_taxonomy_id = b.element_id AND tt2.taxonomy = 'product_cat' WHERE tt1.taxonomy = 'product_cat' AND tt1.term_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
					$ids
				)
			);
			foreach ( (array) $members as $member ) {
				$out[] = (int) $member;
			}
		}
		self::$memo[ $key ] = array_values( array_unique( $out ) );
		return self::$memo[ $key ];
	}
}
