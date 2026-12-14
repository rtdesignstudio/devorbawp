<?php
/**
 * WooCommerce products: duplication and sync through the WooCommerce CRUD (prices, lookup table),
 * product and attachment ids mapped to their translations, the SKU shared by a translation group
 * only, and the SKU lookup answering in the current language.
 */

use DeVorba\Core\Context;
use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Products;

require_once __DIR__ . '/lib-woo.php';

/**
 * Row of wc_product_meta_lookup for a product, or null.
 */
function devorba_test_woo_lookup( int $product_id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $product_id ), ARRAY_A );
	return $row ? $row : null;
}

/**
 * An attachment in ro and its translation in en: [ ro, en ].
 */
function devorba_test_woo_image_pair( string $title ): array {
	$ro = devorba_test_post( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_title' => $title ), 'ro' );
	$en = Translations::translation( 'post_attachment', $ro, 'en' );
	if ( null === $en ) {
		$en = devorba_duplicate_post( $ro, 'en' );
		devorba_assert( is_int( $en ), 'attachment duplicated' );
	}
	return array( $ro, (int) $en );
}

function test_woo_duplicate_simple_copies_prices() {
	devorba_test_langs();
	$synced = array();
	$spy    = static function ( $target, $source, $lang ) use ( &$synced ) {
		$synced[] = array( (int) $target, (int) $source, (string) $lang );
	};
	add_action( 'devorba/woo/synced', $spy, 10, 3 );
	try {
		$ro = devorba_woo_simple( 'Tricou', 'ro', array( 'regular_price' => '100', 'sale_price' => '80', 'sku' => 'TS-1' ) );
		$en = devorba_duplicate_post( $ro, 'en' );
	} finally {
		remove_action( 'devorba/woo/synced', $spy, 10 );
	}
	devorba_assert( is_int( $en ), 'product duplicated' );
	$product = wc_get_product( $en );
	devorba_assert( $product instanceof \WC_Product_Simple, 'the translation is a simple product' );
	devorba_assert_eq( $product->get_regular_price(), '100', 'regular price copied' );
	devorba_assert_eq( $product->get_sale_price(), '80', 'sale price copied' );
	devorba_assert_eq( $product->get_price(), '80', 'active price copied' );
	devorba_assert_eq( $product->get_sku(), 'TS-1', 'SKU shared' );
	devorba_assert_eq( $synced, array( array( $en, $ro, 'en' ) ), 'devorba/woo/synced fired once for the duplicate' );
}

function test_woo_duplicate_maps_ids() {
	devorba_test_langs();
	list( $a1, $b1 ) = devorba_test_woo_image_pair( 'Imagine 1' );
	list( $a2, $b2 ) = devorba_test_woo_image_pair( 'Imagine 2' );
	$p2   = devorba_woo_simple( 'Pantaloni', 'ro' );
	$p2en = devorba_duplicate_post( $p2, 'en' );
	$p3   = devorba_woo_simple( 'Sosete', 'ro' );
	$p4   = devorba_woo_simple( 'Fular', 'ro' );
	$p4en = devorba_duplicate_post( $p4, 'en' );

	$ro = devorba_woo_simple(
		'Tricou',
		'ro',
		array(
			'gallery_image_ids' => array( $a1, $a2 ),
			'upsell_ids'        => array( $p2 ),
			'cross_sell_ids'    => array( $p3 ),
		)
	);
	$en      = devorba_duplicate_post( $ro, 'en' );
	$product = wc_get_product( $en );
	devorba_assert_eq( $product->get_gallery_image_ids(), array( $b1, $b2 ), 'gallery mapped to the attachments in en' );
	devorba_assert_eq( $product->get_upsell_ids(), array( $p2en ), 'upsells mapped to their translation' );
	devorba_assert_eq( $product->get_cross_sell_ids(), array( $p3 ), 'a cross-sell without translation stays the original' );

	// The mapping also applies to every sync of the original.
	$original = wc_get_product( $ro );
	$original->set_upsell_ids( array( $p2, $p4 ) );
	$original->set_cross_sell_ids( array( $p4, $p3 ) );
	$original->set_gallery_image_ids( array( $a2 ) );
	$original->save();
	$product = wc_get_product( $en );
	devorba_assert_eq( $product->get_upsell_ids(), array( $p2en, $p4en ), 'upsells mapped on sync' );
	devorba_assert_eq( $product->get_cross_sell_ids(), array( $p4en, $p3 ), 'cross-sells mapped on sync' );
	devorba_assert_eq( $product->get_gallery_image_ids(), array( $b2 ), 'gallery mapped on sync' );

	devorba_assert_eq( Products::map_ids( array( $p2, '' . $p3, $a1 ), 'en' ), array( $p2en, $p3, $b1 ), 'map_ids maps what has a translation, keeps the rest' );
}

function test_woo_duplicate_grouped_children() {
	devorba_test_langs();
	$p2   = devorba_woo_simple( 'Pantaloni', 'ro' );
	$p2en = devorba_duplicate_post( $p2, 'en' );
	$p3   = devorba_woo_simple( 'Sosete', 'ro' );

	$grouped = new \WC_Product_Grouped();
	$grouped->set_props( array( 'name' => 'Set', 'status' => 'publish' ) );
	$grouped->set_children( array( $p2, $p3 ) );
	$ro = (int) $grouped->save();
	Translations::set( 'post_product', $ro, 'ro' );

	$en      = devorba_duplicate_post( $ro, 'en' );
	$product = wc_get_product( $en );
	devorba_assert( $product instanceof \WC_Product_Grouped, 'the translation is a grouped product' );
	devorba_assert_eq( $product->get_children(), array( $p2en, $p3 ), 'grouped children mapped' );
}

function test_woo_lookup_row_exists() {
	$ro       = devorba_woo_simple( 'Tricou', 'ro', array( 'regular_price' => '100', 'sale_price' => '80', 'sku' => 'TS-1' ) );
	list( , $en ) = devorba_woo_trio( $ro );
	$row = devorba_test_woo_lookup( $en );
	devorba_assert( null !== $row, 'the translation has a lookup row' );
	devorba_assert_eq( null !== $row ? (float) $row['min_price'] : null, 80.0, 'lookup min_price' );
	devorba_assert_eq( null !== $row ? (float) $row['max_price'] : null, 80.0, 'lookup max_price' );
	devorba_assert_eq( null !== $row ? $row['sku'] : null, 'TS-1', 'lookup sku' );
}

function test_woo_sync_price_on_save() {
	$ro             = devorba_woo_simple( 'Tricou', 'ro', array( 'regular_price' => '100' ) );
	list( , $en, $ru ) = devorba_woo_trio( $ro );

	$synced = array();
	$spy    = static function ( $target, $source, $lang ) use ( &$synced ) {
		$synced[ (string) $lang ] = array( (int) $target, (int) $source );
	};
	add_action( 'devorba/woo/synced', $spy, 10, 3 );
	try {
		$product = wc_get_product( $ro );
		$product->set_regular_price( '120' );
		$product->save();
	} finally {
		remove_action( 'devorba/woo/synced', $spy, 10 );
	}

	foreach ( array( 'en' => $en, 'ru' => $ru ) as $lang => $id ) {
		$translation = wc_get_product( $id );
		devorba_assert_eq( $translation->get_regular_price(), '120', "regular price synced to {$lang}" );
		devorba_assert_eq( $translation->get_price(), '120', "active price synced to {$lang}" );
		$row = devorba_test_woo_lookup( $id );
		devorba_assert_eq( null !== $row ? (float) $row['max_price'] : null, 120.0, "lookup updated for {$lang}" );
		devorba_assert_eq( isset( $synced[ $lang ] ) ? $synced[ $lang ] : null, array( $id, $ro ), "devorba/woo/synced fired for {$lang}" );
	}

	// One-directional: a translation's save changes neither the original nor the others.
	$translation = wc_get_product( $en );
	$translation->set_regular_price( '130' );
	$translation->save();
	devorba_assert_eq( wc_get_product( $ro )->get_regular_price(), '120', 'the original keeps its price' );
	devorba_assert_eq( wc_get_product( $ru )->get_regular_price(), '120', 'the other translation keeps its price' );
}

function test_woo_sku_unique_within_group_only() {
	$ro             = devorba_woo_simple( 'Tricou', 'ro', array( 'sku' => 'TS-1' ) );
	list( , $en ) = devorba_woo_trio( $ro );

	$translation = wc_get_product( $en );
	$error       = null;
	try {
		$translation->set_sku( 'TS-1' );
		$translation->save();
	} catch ( \WC_Data_Exception $e ) {
		$error = $e->getErrorCode();
	}
	devorba_assert_eq( $error, null, 'the group shares its SKU' );
	devorba_assert( wc_product_has_unique_sku( $en, 'TS-1' ), 'unique within the group' );

	$other = wc_get_product( devorba_woo_simple( 'Alt', 'ro' ) );
	$error = null;
	try {
		$other->set_sku( 'TS-1' );
	} catch ( \WC_Data_Exception $e ) {
		$error = $e->getErrorCode();
	}
	devorba_assert_eq( $error, 'product_invalid_sku', 'another product cannot take the SKU' );
	devorba_assert( ! wc_product_has_unique_sku( 0, 'TS-1' ), 'a new product cannot take it either' );
}

function test_woo_gtin_unique_within_group_only() {
	$ro             = devorba_woo_simple( 'Tricou', 'ro', array( 'sku' => 'TS-1', 'global_unique_id' => '5901234123457' ) );
	list( , $en ) = devorba_woo_trio( $ro );
	devorba_assert_eq( wc_get_product( $en )->get_global_unique_id(), '5901234123457', 'GTIN copied' );

	foreach ( array( 'translation' => $en, 'original' => $ro ) as $label => $id ) {
		$product = wc_get_product( $id );
		$error   = null;
		try {
			$product->set_global_unique_id( '5901234123457' );
			$product->save();
		} catch ( \WC_Data_Exception $e ) {
			$error = $e->getErrorCode();
		}
		devorba_assert_eq( $error, null, "the {$label} keeps the GTIN shared by its group" );
	}

	$other = wc_get_product( devorba_woo_simple( 'Alt', 'ro' ) );
	$error = null;
	try {
		$other->set_global_unique_id( '5901234123457' );
	} catch ( \WC_Data_Exception $e ) {
		$error = $e->getErrorCode();
	}
	devorba_assert_eq( $error, 'product_invalid_global_unique_id', 'another product cannot take the GTIN' );
}

/**
 * Save $post_id through the product data meta box of the admin edit screen with $post as $_POST.
 *
 * @return string[] Errors the meta box reported.
 */
function devorba_test_woo_admin_save( int $post_id, array $post ): array {
	$saved_post                           = $_POST;
	\WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$_POST                                = wp_slash( $post );
	try {
		\WC_Meta_Box_Product_Data::save( $post_id, get_post( $post_id ) );
	} finally {
		$_POST = $saved_post;
	}
	$errors                               = \WC_Admin_Meta_Boxes::$meta_box_errors;
	\WC_Admin_Meta_Boxes::$meta_box_errors = array();
	return $errors;
}

function test_woo_admin_save_with_sku_and_gtin() {
	$ro                = devorba_woo_simple( 'Tricou', 'ro', array( 'sku' => 'TS-1', 'global_unique_id' => '5901234123457', 'regular_price' => '100' ) );
	list( , $en, $ru ) = devorba_woo_trio( $ro );
	$form              = array(
		'product-type'      => 'simple',
		'_sku'              => 'TS-1',
		'_global_unique_id' => '5901234123457',
		'_regular_price'    => '110',
		'_stock_status'     => 'instock',
	);
	devorba_assert_eq( devorba_test_woo_admin_save( $ro, $form ), array(), 'the original saves from the admin without errors' );
	devorba_assert_eq( wc_get_product( $en )->get_regular_price(), '110', 'the admin save is synced' );
	devorba_assert_eq( wc_get_product( $ru )->get_global_unique_id(), '5901234123457', 'the GTIN stays on the translations' );
	devorba_assert_eq( devorba_test_woo_admin_save( $en, array_merge( $form, array( '_regular_price' => '110' ) ) ), array(), 'a translation saves from the admin without errors' );
}

function test_woo_admin_sku_search_current_language() {
	devorba_test_langs();
	$ro    = devorba_woo_simple( 'Tricou', 'ro', array( 'sku' => 'TS-1' ) );
	$en    = devorba_duplicate_post( $ro, 'en' );
	$alone = devorba_woo_simple( 'Fular', 'ro', array( 'sku' => 'TS-2' ) );
	$store = \WC_Data_Store::load( 'product' );

	$expected = array( 'en' => array( $en, $alone ), 'ru' => array( $ro, $alone ), 'ro' => array( $ro, $alone ) );
	foreach ( $expected as $lang => $ids ) {
		Context::switch_to( $lang );
		try {
			// What WooCommerce's product list does with a search (WC_Admin_List_Table_Products::query_filters()).
			$found = $store->search_products( 'TS-', '', true, true );
			$vars  = apply_filters( 'request', array( 'post_type' => 'product', 'post_status' => 'any', 'post__in' => array_merge( $found, array( 0 ) ), 'product_search' => true ) );
			$query = new \WP_Query( array_merge( $vars, array( 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'posts_per_page' => -1 ) ) );
			$listed = array_map( 'intval', $query->posts );
			sort( $listed );
			$want = $ids;
			sort( $want );
			devorba_assert_eq( $listed, $want, "admin list search by SKU in {$lang}" );

			$ajax = apply_filters( 'woocommerce_json_search_found_products', array( $ro => 'Tricou (TS-1)', $en => 'Tricou EN (TS-1)', $alone => 'Fular (TS-2)' ) );
			$keys = array_keys( $ajax );
			sort( $keys );
			devorba_assert_eq( $keys, $want, "AJAX product search in {$lang}" );
		} finally {
			Context::switch_to( null );
		}
	}
	// The admin showing all languages.
	$all = static function () {
		return Context::ALL;
	};
	add_filter( 'devorba/current_language', $all );
	try {
		$ajax = apply_filters( 'woocommerce_json_search_found_products', array( $ro => 'a', $en => 'b' ) );
		devorba_assert_eq( array_keys( $ajax ), array( $ro, $en ), 'all languages: every member is listed' );
	} finally {
		remove_filter( 'devorba/current_language', $all );
	}
}

function test_woo_sku_lookup_current_language() {
	devorba_test_langs();
	$ro = devorba_woo_simple( 'Tricou', 'ro', array( 'sku' => 'TS-1' ) );
	$en = devorba_duplicate_post( $ro, 'en' );

	Context::switch_to( 'en' );
	try {
		devorba_assert_eq( wc_get_product_id_by_sku( 'TS-1' ), $en, 'en: the en translation' );
	} finally {
		Context::switch_to( null );
	}
	Context::switch_to( 'ru' );
	try {
		devorba_assert_eq( wc_get_product_id_by_sku( 'TS-1' ), $ro, 'ru without translation: the original' );
	} finally {
		Context::switch_to( null );
	}
	Context::switch_to( 'ro' );
	try {
		devorba_assert_eq( wc_get_product_id_by_sku( 'TS-1' ), $ro, 'ro: the original' );
	} finally {
		Context::switch_to( null );
	}
	devorba_assert_eq( wc_get_product_id_by_sku( 'NIMIC' ), 0, 'an unknown SKU stays 0' );
}

function test_woo_translated_purchase_note_not_synced() {
	$ro             = devorba_woo_simple( 'Tricou', 'ro', array( 'purchase_note' => 'Mulțumim' ) );
	list( , $en ) = devorba_woo_trio( $ro );

	$translation = wc_get_product( $en );
	$translation->set_purchase_note( 'Thank you' );
	$translation->save();

	$original = wc_get_product( $ro );
	$original->set_purchase_note( 'Mulțumim mult' );
	$original->set_regular_price( '15' );
	$original->save();

	$translation = wc_get_product( $en );
	devorba_assert_eq( $translation->get_purchase_note(), 'Thank you', 'the translated note is kept' );
	devorba_assert_eq( $translation->get_regular_price(), '15', 'the price of the same save is synced' );
}

function test_woo_products_inert_with_one_language() {
	devorba_test_langs( array( 'ro' ) );
	devorba_assert_eq( Products::map_ids( array( 1, 2 ), 'en' ), array( 1, 2 ), 'nothing is mapped with one language' );
	$ro = devorba_woo_simple( 'Tricou', 'ro', array( 'sku' => 'TS-9' ) );
	devorba_assert_eq( wc_get_product_id_by_sku( 'TS-9' ), $ro, 'the SKU lookup is untouched' );
}
