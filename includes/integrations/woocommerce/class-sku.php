<?php
/**
 * The SKU of a translated product.
 *
 * The translations of a product share its SKU (the field is copied). WooCommerce's uniqueness
 * check accepts that SKU only between members of the same translation group: another product
 * using it is still refused. The SKU lookup (wc_get_product_id_by_sku()) answers with the member
 * in the current language when there is one, otherwise with the original. Variations work the
 * same way once they are grouped (post_product_variation). The GTIN (global unique id, copied
 * like the SKU) gets the same uniqueness rule. The admin product search (list and the AJAX product
 * selectors) lists one member per group: the one in the current admin language, otherwise the
 * original ("all languages" lists every member).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Context;
use DeVorba\Core\Query;
use DeVorba\Core\Translations;

defined( 'ABSPATH' ) || exit;

class Sku {

	public static function init(): void {
		add_filter( 'wc_product_has_unique_sku', array( __CLASS__, 'has_unique_sku' ), 10, 3 );
		add_filter( 'woocommerce_get_product_id_by_sku', array( __CLASS__, 'product_id_by_sku' ), 10, 2 );
		add_filter( 'wc_product_has_global_unique_id', array( __CLASS__, 'has_global_unique_id' ), 10, 3 );
		// After WooCommerce's product list (priority 10) turned the search into post__in.
		add_filter( 'request', array( __CLASS__, 'admin_search_request' ), 20 );
		add_filter( 'woocommerce_json_search_found_products', array( __CLASS__, 'ajax_search_results' ) );
	}

	/**
	 * Members of the translation group of a product or variation, itself included: lang => id.
	 */
	private static function members( int $product_id ): array {
		$post_type = $product_id > 0 ? get_post_type( $product_id ) : false;
		if ( ! $post_type || ! devorba_is_translatable_post_type( $post_type ) ) {
			return array();
		}
		return devorba_get_translations( $product_id, 'post_' . $post_type );
	}

	/**
	 * wc_product_has_unique_sku: a SKU found only on other members of the product's own group
	 * does not count as taken.
	 *
	 * @param mixed  $sku_found  Whether another product uses the SKU.
	 * @param mixed  $product_id Product being checked (0 for a new one).
	 * @param mixed  $sku
	 * @return mixed
	 */
	public static function has_unique_sku( $sku_found, $product_id, $sku ) {
		return self::taken_outside_group( $sku_found, (int) $product_id, 'sku', (string) $sku );
	}

	/**
	 * wc_product_has_global_unique_id: same rule as the SKU for the GTIN (copied as well).
	 *
	 * @param mixed $found            Whether another product uses the GTIN.
	 * @param mixed $product_id       Product being checked (0 for a new one).
	 * @param mixed $global_unique_id
	 * @return mixed
	 */
	public static function has_global_unique_id( $found, $product_id, $global_unique_id ) {
		return self::taken_outside_group( $found, (int) $product_id, 'global_unique_id', (string) $global_unique_id );
	}

	/**
	 * Whether a product outside the group of $product_id uses $value in the lookup $column
	 * (sku or global_unique_id). $found is WooCommerce's answer, kept when there is no group.
	 *
	 * @param mixed $found
	 * @return mixed
	 */
	private static function taken_outside_group( $found, int $product_id, string $column, string $value ) {
		if ( ! $found || ! Module::active() ) {
			return $found;
		}
		$members = self::members( $product_id );
		if ( count( $members ) < 2 ) {
			return $found;
		}
		global $wpdb;
		$column = 'sku' === $column ? 'sku' : 'global_unique_id';
		// The query of WC_Product_Data_Store_CPT::is_existing_sku() / is_existing_global_unique_id(), without its LIMIT.
		$others = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT posts.ID FROM {$wpdb->posts} AS posts
				INNER JOIN {$wpdb->wc_product_meta_lookup} AS lookup ON posts.ID = lookup.product_id
				WHERE posts.post_type IN ( 'product', 'product_variation' )
				AND posts.post_status != 'trash'
				AND lookup.{$column} = %s
				AND lookup.product_id <> %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column name.
				wp_slash( $value ),
				$product_id
			)
		);
		$others = array_map( 'intval', (array) $others );
		return (bool) array_diff( $others, array_values( $members ) );
	}

	/**
	 * woocommerce_get_product_id_by_sku: the member of the found product's group in the current
	 * language, otherwise the original of the group.
	 *
	 * @param mixed $product_id Id WooCommerce found (0 when none).
	 * @param mixed $sku
	 * @return mixed
	 */
	public static function product_id_by_sku( $product_id, $sku ) {
		if ( (int) $product_id <= 0 || ! Module::active() ) {
			return $product_id;
		}
		$lang = Context::current();
		return self::pick( (int) $product_id, Context::ALL === $lang ? '' : $lang );
	}

	/**
	 * The member of the group of $id in $lang, otherwise the original of the group ($id itself
	 * when it has no group).
	 */
	private static function pick( int $id, string $lang ): int {
		$members = self::members( $id );
		if ( count( $members ) < 2 ) {
			return $id;
		}
		if ( '' !== $lang && isset( $members[ $lang ] ) ) {
			return (int) $members[ $lang ];
		}
		$type = 'post_' . get_post_type( $id );
		foreach ( $members as $member_id ) {
			$row = Translations::row( $type, (int) $member_id );
			if ( null !== $row && null === $row['source_lang'] ) {
				return (int) $member_id;
			}
		}
		return $id;
	}

	/**
	 * One id per translation group among $ids, in their order: the member in the current
	 * language, otherwise the original. Null when the current language is "all" (nothing to do).
	 *
	 * @param int[] $ids
	 * @return int[]|null
	 */
	public static function current_members( array $ids ): ?array {
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return null;
		}
		$out = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$id = self::pick( $id, $lang );
			}
			$out[ $id ] = $id;
		}
		return array_values( $out );
	}

	/**
	 * request (admin product list, after WooCommerce): the ids found by its search are reduced to
	 * one member per group, and the list is not filtered by language again (an original stands
	 * in for a missing translation).
	 *
	 * @param mixed $vars Query vars.
	 * @return mixed
	 */
	public static function admin_search_request( $vars ) {
		if ( ! is_array( $vars ) || empty( $vars['product_search'] ) || ! isset( $vars['post__in'] ) || ! is_array( $vars['post__in'] ) || ! Module::active() ) {
			return $vars;
		}
		$ids = self::current_members( $vars['post__in'] );
		if ( null === $ids ) {
			return $vars;
		}
		$vars['post__in']    = $ids ? $ids : array( 0 );
		$vars[ Query::ARG ] = Context::ALL;
		return $vars;
	}

	/**
	 * woocommerce_json_search_found_products (AJAX product selectors): one member per group.
	 *
	 * @param mixed $products id => formatted name.
	 * @return mixed
	 */
	public static function ajax_search_results( $products ) {
		if ( ! is_array( $products ) || ! $products || ! Module::active() ) {
			return $products;
		}
		$ids = self::current_members( array_keys( $products ) );
		if ( null === $ids ) {
			return $products;
		}
		// The ids WooCommerce was asked to leave out (e.g. the product being edited) stay out.
		$exclude = isset( $_GET['exclude'] ) ? wp_parse_id_list( wp_unslash( $_GET['exclude'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only, ids only.
		$out     = array();
		foreach ( $ids as $id ) {
			if ( in_array( $id, $exclude, true ) ) {
				continue;
			}
			if ( isset( $products[ $id ] ) ) {
				$out[ $id ] = $products[ $id ];
				continue;
			}
			$product = wc_get_product( $id );
			if ( $product instanceof \WC_Product ) {
				$out[ $id ] = wp_strip_all_tags( rawurldecode( $product->get_formatted_name() ) );
			}
		}
		return $out;
	}
}
