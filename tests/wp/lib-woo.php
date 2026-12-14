<?php
/**
 * Helpers shared by the WooCommerce tests (test-woo-*.php).
 * Not a test file (no test- prefix): the runner does not run it, the test files require it.
 *
 * Products are created through the WooCommerce CRUD, the way the admin and the REST API do,
 * so the lookup table, transients and variation prices are in place.
 */

use Automattic\WooCommerce\Utilities\OrderUtil;
use DeVorba\Core\Translations;

/**
 * Simple product in $lang, published, price 10 unless $props says otherwise.
 *
 * @param array $props WC_Product props (set_props()), e.g. sku, regular_price, manage_stock.
 * @return int Product id.
 */
function devorba_woo_simple( string $name, string $lang, array $props = array() ): int {
	$product = new \WC_Product_Simple();
	$product->set_props( array_merge( array( 'name' => $name, 'status' => 'publish', 'regular_price' => '10' ), $props ) );
	$id = (int) $product->save();
	if ( $id <= 0 ) {
		throw new \Exception( 'devorba_woo_simple: the product was not saved' );
	}
	Translations::set( 'post_product', $id, $lang );
	return $id;
}

/**
 * Variable product in $lang with one variation per entry of $variations.
 *
 * Each entry holds the variation props (set_props(), price 10 by default) and an `attributes`
 * map: attribute => value. An attribute named `pa_*` is a global one (created with its terms when
 * missing, the value being the term name); any other name is a local attribute of the product.
 * The product's attributes list every value, in the order the variations name them.
 *
 * @param array $variations e.g. array( array( 'attributes' => array( 'pa_marime' => 'Mic' ), 'sku' => 'M-1' ) ).
 * @return int Product id.
 */
function devorba_woo_variable( string $name, string $lang, array $variations ): int {
	$values = array();
	foreach ( $variations as $variation ) {
		foreach ( (array) ( isset( $variation['attributes'] ) ? $variation['attributes'] : array() ) as $attribute => $value ) {
			if ( ! isset( $values[ $attribute ] ) || ! in_array( (string) $value, $values[ $attribute ], true ) ) {
				$values[ $attribute ][] = (string) $value;
			}
		}
	}

	$attributes = array();
	$slugs      = array();
	$position   = 0;
	foreach ( $values as $attribute => $list ) {
		$item = new \WC_Product_Attribute();
		if ( 0 === strpos( (string) $attribute, 'pa_' ) ) {
			$terms = devorba_woo_attribute_terms( (string) $attribute, $list, $lang );
			$item->set_id( wc_attribute_taxonomy_id_by_name( (string) $attribute ) );
			$item->set_name( (string) $attribute );
			$item->set_options( array_values( array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) ) ) );
			foreach ( $terms as $value => $term ) {
				$slugs[ $attribute ][ $value ] = $term->slug;
			}
			$key = (string) $attribute;
		} else {
			$item->set_id( 0 );
			$item->set_name( (string) $attribute );
			$item->set_options( $list );
			$key = sanitize_title( (string) $attribute );
		}
		$item->set_position( $position++ );
		$item->set_visible( true );
		$item->set_variation( true );
		$attributes[ $key ] = $item;
	}

	$product = new \WC_Product_Variable();
	$product->set_props( array( 'name' => $name, 'status' => 'publish' ) );
	$product->set_attributes( $attributes );
	$id = (int) $product->save();
	if ( $id <= 0 ) {
		throw new \Exception( 'devorba_woo_variable: the product was not saved' );
	}
	Translations::set( 'post_product', $id, $lang );

	foreach ( $variations as $props ) {
		$chosen = array();
		foreach ( (array) ( isset( $props['attributes'] ) ? $props['attributes'] : array() ) as $attribute => $value ) {
			$chosen[ isset( $slugs[ $attribute ] ) ? (string) $attribute : sanitize_title( (string) $attribute ) ] = isset( $slugs[ $attribute ][ $value ] ) ? $slugs[ $attribute ][ $value ] : (string) $value;
		}
		unset( $props['attributes'] );
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $id );
		$variation->set_props( array_merge( array( 'status' => 'publish', 'regular_price' => '10' ), $props ) );
		$variation->set_attributes( $chosen );
		$variation_id = (int) $variation->save();
		if ( $variation_id <= 0 ) {
			throw new \Exception( 'devorba_woo_variable: a variation was not saved' );
		}
		if ( devorba_is_translatable_post_type( 'product_variation' ) ) {
			Translations::set( 'post_product_variation', $variation_id, $lang );
		}
	}
	\WC_Product_Variable::sync( $id );
	return $id;
}

/**
 * The global attribute $taxonomy (created and registered when missing) with a term per name in
 * $names (created when missing, in $lang when the taxonomy is translatable).
 *
 * @return \WP_Term[] name => term.
 */
function devorba_woo_attribute_terms( string $taxonomy, array $names, string $lang ): array {
	$slug = substr( $taxonomy, 3 );
	if ( 0 === wc_attribute_taxonomy_id_by_name( $taxonomy ) ) {
		// Registered by an earlier test whose attribute row was rolled back: WooCommerce refuses the slug then.
		if ( taxonomy_exists( $taxonomy ) ) {
			unregister_taxonomy( $taxonomy );
		}
		$created = wc_create_attribute( array( 'name' => ucfirst( $slug ), 'slug' => $slug ) );
		if ( is_wp_error( $created ) ) {
			throw new \Exception( 'devorba_woo_attribute_terms: ' . $created->get_error_message() );
		}
	}
	// WooCommerce registers the attribute taxonomies on init; one created now needs it by hand.
	if ( ! taxonomy_exists( $taxonomy ) ) {
		register_taxonomy( $taxonomy, array( 'product' ), array( 'hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false ) );
	}
	$terms = array();
	foreach ( $names as $name ) {
		// The term of $lang with that slug (get_term_by() would look in the current language).
		$found = get_terms(
			array(
				'taxonomy'     => $taxonomy,
				'slug'         => sanitize_title( $name ),
				'hide_empty'   => false,
				'devorba_lang' => devorba_is_translatable_taxonomy( $taxonomy ) ? $lang : 'all',
			)
		);
		$term  = is_array( $found ) && $found ? reset( $found ) : null;
		if ( ! $term instanceof \WP_Term ) {
			$made = wp_insert_term( $name, $taxonomy );
			if ( is_wp_error( $made ) ) {
				throw new \Exception( 'devorba_woo_attribute_terms: ' . $made->get_error_message() );
			}
			$term = get_term( (int) $made['term_id'], $taxonomy );
			if ( devorba_is_translatable_taxonomy( $taxonomy ) ) {
				Translations::set( 'tax_' . $taxonomy, (int) $term->term_taxonomy_id, $lang );
			}
		}
		$terms[ $name ] = $term;
	}
	return $terms;
}

/**
 * ro, en and ru active (products are translatable through the WooCommerce config), and $ro_id duplicated into en and ru (published).
 *
 * @return int[] [ ro, en, ru ]
 */
function devorba_woo_trio( int $ro_id ): array {
	devorba_test_langs();
	$out = array( $ro_id );
	foreach ( array( 'en', 'ru' ) as $lang ) {
		$id = devorba_duplicate_post( $ro_id, $lang );
		if ( is_wp_error( $id ) ) {
			throw new \Exception( 'devorba_woo_trio: ' . $id->get_error_message() );
		}
		wp_update_post( array( 'ID' => (int) $id, 'post_status' => 'publish' ) );
		$out[] = (int) $id;
	}
	return $out;
}

/**
 * Turn the WooCommerce order tables (HPOS) on or off for the rest of the test (the option is
 * rolled back with the test's transaction). Fails loudly when WooCommerce refuses the switch.
 */
function devorba_woo_hpos( bool $on ): void {
	update_option( 'woocommerce_custom_orders_table_enabled', $on ? 'yes' : 'no' );
	if ( OrderUtil::custom_orders_table_usage_is_enabled() !== $on ) {
		throw new \Exception( 'devorba_woo_hpos: WooCommerce kept the order tables ' . ( $on ? 'off' : 'on' ) );
	}
}
