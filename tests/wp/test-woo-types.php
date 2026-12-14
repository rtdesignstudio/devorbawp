<?php
/**
 * WooCommerce: what is translatable (products, their categories and tags, the global attribute
 * taxonomies; variations follow their product; shipping classes, visibility, product types and
 * coupons stay shared), the WooCommerce group of Settings > Content, and the language given to
 * existing items when a type is turned on.
 */

use DeVorba\Admin\SettingsCatalog;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Types;

require_once __DIR__ . '/lib-woo.php';
require_once __DIR__ . '/test-admin-rest.php';

/**
 * The global attribute pa_$slug, created and registered the way WooCommerce does on init.
 */
function devorba_test_woo_attribute( string $slug, string $name ): string {
	$taxonomy = 'pa_' . $slug;
	if ( 0 === wc_attribute_taxonomy_id_by_name( $taxonomy ) ) {
		// Registered by an earlier test (rolled back): WooCommerce refuses a slug in use.
		unregister_taxonomy( $taxonomy );
		$created = wc_create_attribute( array( 'name' => $name, 'slug' => $slug ) );
		devorba_assert( ! is_wp_error( $created ), 'attribute created' . ( is_wp_error( $created ) ? ': ' . $created->get_error_message() : '' ) );
	}
	if ( ! taxonomy_exists( $taxonomy ) ) {
		register_taxonomy( $taxonomy, array( 'product' ), array( 'hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false ) );
	}
	return $taxonomy;
}

function test_woo_products_translatable_by_default() {
	devorba_test_langs();
	devorba_assert( true === devorba_is_translatable_post_type( 'product' ), 'products are translated by default' );
	devorba_assert( true === devorba_is_translatable_taxonomy( 'product_cat' ), 'product categories are translated by default' );
	devorba_assert( true === devorba_is_translatable_taxonomy( 'product_tag' ), 'product tags are translated by default' );
	devorba_test_settings( array( 'post_types' => array( 'product' => 0 ) ) );
	devorba_assert( false === devorba_is_translatable_post_type( 'product' ), 'the Content setting still wins' );
}

function test_woo_attribute_taxonomies_translatable() {
	devorba_test_langs();
	$taxonomy = devorba_test_woo_attribute( 'marime', 'Mărime' );
	devorba_assert_eq( $taxonomy, 'pa_marime', 'WooCommerce names the taxonomy from the slug' );
	devorba_assert( true === Types::is_attribute_taxonomy( 'pa_marime' ), 'pa_marime is an attribute taxonomy' );
	devorba_assert( false === Types::is_attribute_taxonomy( 'pa_nimic' ), 'a pa_ name WooCommerce does not know is not' );
	devorba_assert( false === Types::is_attribute_taxonomy( 'product_cat' ), 'product_cat is not' );
	devorba_assert( true === devorba_is_translatable_taxonomy( 'pa_marime' ), 'attribute taxonomies are translatable' );

	// They follow products, unless the Content section says otherwise for one of them.
	devorba_test_settings( array( 'post_types' => array( 'product' => 0 ) ) );
	devorba_assert( false === devorba_is_translatable_taxonomy( 'pa_marime' ), 'not translatable when products are not' );
	devorba_test_settings( array( 'taxonomies' => array( 'pa_marime' => 1 ) ) );
	devorba_assert( true === devorba_is_translatable_taxonomy( 'pa_marime' ), 'its own setting wins' );
	devorba_test_settings( array( 'post_types' => array( 'product' => 1 ), 'taxonomies' => array( 'pa_marime' => 0 ) ) );
	devorba_assert( false === devorba_is_translatable_taxonomy( 'pa_marime' ), 'its own setting wins (off)' );

	// One language: the integration changes nothing.
	Settings::update( array_merge( Settings::get(), array( 'taxonomies' => array_diff_key( Settings::get()['taxonomies'], array( 'pa_marime' => 1 ) ) ) ) );
	devorba_assert( true === devorba_is_translatable_taxonomy( 'pa_marime' ), 'following products again' );
	devorba_test_langs( array( 'ro' ) );
	devorba_assert( false === devorba_is_translatable_taxonomy( 'pa_marime' ), 'inert with one language' );
}

function test_woo_variation_follows_parent() {
	devorba_test_langs();
	devorba_assert( true === devorba_is_translatable_post_type( 'product_variation' ), 'variations translatable with products' );
	devorba_assert_eq( devorba_is_translatable_post_type( 'product_variation' ), devorba_is_translatable_post_type( 'product' ), 'same as products' );
	devorba_test_settings( array( 'post_types' => array( 'product' => 0 ) ) );
	devorba_assert( false === devorba_is_translatable_post_type( 'product_variation' ), 'not translatable without products' );
	devorba_assert_eq( devorba_is_translatable_post_type( 'product_variation' ), devorba_is_translatable_post_type( 'product' ), 'same as products (off)' );
	// No setting of its own: one stored by hand is ignored.
	devorba_test_settings( array( 'post_types' => array( 'product_variation' => 1 ) ) );
	devorba_assert( false === devorba_is_translatable_post_type( 'product_variation' ), 'a stored setting of its own is ignored' );
}

function test_woo_shared_types() {
	devorba_test_langs();
	devorba_test_settings(
		array(
			'post_types' => array( 'shop_coupon' => 1 ),
			'taxonomies' => array( 'product_shipping_class' => 1, 'product_visibility' => 1, 'product_type' => 1 ),
		)
	);
	foreach ( array( 'product_shipping_class', 'product_visibility', 'product_type' ) as $taxonomy ) {
		devorba_assert( false === devorba_is_translatable_taxonomy( $taxonomy ), "$taxonomy stays shared" );
	}
	devorba_assert( false === devorba_is_translatable_post_type( 'shop_coupon' ), 'coupons stay shared' );
	devorba_assert( false === devorba_is_translatable_post_type( 'shop_order' ), 'orders are not translated' );
}

function test_woo_content_catalog() {
	devorba_test_langs();
	devorba_test_woo_attribute( 'marime', 'Mărime' );
	$catalog = SettingsCatalog::catalog();
	$by_name = array();
	foreach ( array( 'postTypes', 'taxonomies' ) as $list ) {
		foreach ( $catalog[ $list ] as $entry ) {
			$by_name[ $entry['name'] ] = $entry;
		}
	}
	foreach ( array( 'product', 'product_cat', 'product_tag', 'pa_marime' ) as $name ) {
		devorba_assert( isset( $by_name[ $name ] ), "$name is listed" );
		devorba_assert_eq( isset( $by_name[ $name ]['group'] ) ? $by_name[ $name ]['group'] : null, 'woocommerce', "$name is in the WooCommerce group" );
	}
	devorba_assert_eq( isset( $by_name['post']['group'] ) ? $by_name['post']['group'] : null, '', 'posts are in no group' );
	devorba_assert_eq( isset( $by_name['product_cat']['slug'] ) ? $by_name['product_cat']['slug'] : null, 'product-category', 'the slug hint is the URL base' );
	devorba_assert_eq( isset( $by_name['product_tag']['slug'] ) ? $by_name['product_tag']['slug'] : null, 'product-tag', 'product tags too' );
	devorba_assert_eq( isset( $by_name['category']['slug'] ) ? $by_name['category']['slug'] : null, 'category', 'categories keep theirs' );
	devorba_assert_eq( isset( $by_name['pa_marime']['follows'] ) ? $by_name['pa_marime']['follows'] : null, 'product', 'attributes follow products' );
	foreach ( array( 'product_variation', 'shop_coupon', 'product_shipping_class', 'product_visibility', 'product_type' ) as $name ) {
		devorba_assert( ! isset( $by_name[ $name ] ), "$name is not listed" );
	}

	// The attribute's own choice is saved like any listed taxonomy.
	devorba_admin_user( 'administrator' );
	$r = devorba_ar_rest( 'POST', '/settings/content', array( 'taxonomies' => array( 'pa_marime' => false ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'saved' );
	devorba_assert_eq( isset( Settings::get()['taxonomies']['pa_marime'] ) ? Settings::get()['taxonomies']['pa_marime'] : null, 0, 'pa_marime turned off' );
}

function test_backfill_language_on_enable() {
	devorba_test_langs();
	devorba_test_settings( array( 'post_types' => array( 'product' => 0 ) ) );
	$ids = array();
	for ( $i = 1; $i <= 3; $i++ ) {
		$product = new \WC_Product_Simple();
		$product->set_props( array( 'name' => 'Produs ' . $i, 'status' => 'publish', 'regular_price' => '10' ) );
		$ids[] = (int) $product->save();
	}
	$draft = new \WC_Product_Simple();
	$draft->set_props( array( 'name' => 'Ciornă', 'status' => 'draft' ) );
	$ids[] = (int) $draft->save();
	foreach ( $ids as $id ) {
		devorba_assert( null === Translations::row( 'post_product', $id ), "product $id has no language while products are not translated" );
	}
	$page = devorba_test_post( array( 'post_title' => 'Pagina', 'post_type' => 'page' ), 'en' );

	devorba_admin_user( 'administrator' );
	$types = array();
	foreach ( array_keys( SettingsCatalog::content_objects()['post_types'] ) as $name ) {
		if ( isset( Settings::get()['post_types'][ $name ] ) ) {
			$types[ $name ] = (bool) Settings::get()['post_types'][ $name ];
		}
	}
	$types['product'] = true;
	$r                = devorba_ar_rest( 'POST', '/settings/content', array( 'post_types' => $types ) );
	devorba_assert_eq( $r->get_status(), 200, 'saved' );
	devorba_assert( true === devorba_is_translatable_post_type( 'product' ), 'products translated' );
	foreach ( $ids as $id ) {
		$row = Translations::row( 'post_product', $id );
		devorba_assert( null !== $row, "product $id got a language row" );
		devorba_assert_eq( $row ? $row['lang'] : null, 'ro', "product $id is in the default language" );
		devorba_assert_eq( $row ? (int) $row['group_id'] : null, $row ? (int) $row['id'] : -1, "product $id starts its own group" );
	}
	devorba_assert_eq( Translations::row( 'post_page', $page )['lang'], 'en', 'items that had a language keep it' );
}

function test_backfill_language_generic() {
	devorba_test_langs();
	devorba_test_settings( array( 'post_types' => array( 'product' => 0 ), 'taxonomies' => array( 'product_cat' => 0 ) ) );
	$terms = array();
	for ( $i = 1; $i <= 3; $i++ ) {
		$made    = wp_insert_term( 'Categorie ' . $i, 'product_cat' );
		$terms[] = (int) $made['term_taxonomy_id'];
	}
	$tagged = devorba_test_tt( (int) wp_insert_term( 'Cu limbă', 'product_cat' )['term_id'], 'product_cat' );
	Translations::set( 'tax_product_cat', $tagged, 'en' );
	foreach ( $terms as $tt ) {
		devorba_assert( null === Translations::row( 'tax_product_cat', $tt ), 'no language yet' );
	}

	// WooCommerce's own "Uncategorized" category has no language either.
	devorba_assert( Settings::backfill_language( 'taxonomies', 'product_cat' ) >= 3, 'the three terms completed' );
	foreach ( $terms as $tt ) {
		devorba_assert_eq( Translations::row( 'tax_product_cat', $tt )['lang'], 'ro', 'term in the default language' );
	}
	devorba_assert_eq( Translations::row( 'tax_product_cat', $tagged )['lang'], 'en', 'a term with a language keeps it' );
	devorba_assert_eq( Settings::backfill_language( 'taxonomies', 'product_cat' ), 0, 'nothing left the second time' );
	devorba_assert_eq( Settings::backfill_language( 'nope', 'product_cat' ), 0, 'unknown group' );

	// Batches: more items than one batch.
	$auto = wp_insert_post( array( 'post_type' => 'product', 'post_title' => 'auto', 'post_status' => 'auto-draft' ) );
	$made = array();
	for ( $i = 0; $i < 5; $i++ ) {
		$made[] = (int) wp_insert_post( array( 'post_type' => 'product', 'post_title' => 'p' . $i, 'post_status' => 'publish' ) );
	}
	$filter = static function () {
		return 2;
	};
	add_filter( 'devorba/backfill_batch', $filter );
	$done = Settings::backfill_language( 'post_types', 'product' );
	remove_filter( 'devorba/backfill_batch', $filter );
	devorba_assert( $done >= 5, 'every product completed across batches' );
	foreach ( $made as $id ) {
		devorba_assert_eq( Translations::row( 'post_product', $id )['lang'], 'ro', "product $id completed" );
	}
	devorba_assert_eq( Settings::backfill_language( 'post_types', 'product' ), 0, 'none left' );
	devorba_assert( null === Translations::row( 'post_product', (int) $auto ), 'auto-drafts are left alone' );
}

function test_woo_trio_needs_no_settings() {
	devorba_test_langs();
	$ids = devorba_woo_trio( devorba_woo_simple( 'Tricou', 'ro' ) );
	devorba_assert_eq( count( $ids ), 3, 'three products' );
	devorba_assert( ! isset( Settings::get()['post_types']['product'] ), 'products translated through the WooCommerce configuration, not a setting' );
}

function test_backfill_language_concurrent_rows() {
	global $wpdb;
	devorba_test_langs();
	devorba_test_settings( array( 'post_types' => array( 'product' => 0 ) ) );
	$made = array();
	for ( $i = 0; $i < 6; $i++ ) {
		$made[] = (int) wp_insert_post( array( 'post_type' => 'product', 'post_title' => 'c' . $i, 'post_status' => 'publish' ) );
	}
	$table = \DeVorba\Installer::table();
	// Another request gives a language to items of a batch between its SELECT and its INSERT:
	// the whole first batch, then one item of the second.
	$inserts = 0;
	$racing  = false;
	$raced   = array();
	$race    = static function ( $sql ) use ( $wpdb, $table, &$inserts, &$racing, &$raced ) {
		if ( $racing || 0 !== strpos( ltrim( $sql ), 'INSERT' ) || false === strpos( $sql, $table . ' (group_id' ) || ! preg_match_all( "/\(0, 'post_product', (\d+), /", $sql, $m ) ) {
			return $sql;
		}
		$inserts++;
		$take   = 1 === $inserts ? $m[1] : ( 2 === $inserts ? array( $m[1][0] ) : array() );
		$racing = true;
		foreach ( $take as $id ) {
			Translations::set( 'post_product', (int) $id, 'en' );
			$raced[] = (int) $id;
		}
		$racing = false;
		return $sql;
	};
	$batch = static function () {
		return 2;
	};
	add_filter( 'query', $race );
	add_filter( 'devorba/backfill_batch', $batch );
	$done = Settings::backfill_language( 'post_types', 'product' );
	remove_filter( 'devorba/backfill_batch', $batch );
	remove_filter( 'query', $race );
	devorba_assert_eq( count( $raced ), 3, 'three items got a language from the other request' );
	foreach ( $made as $id ) {
		$row = Translations::row( 'post_product', $id );
		devorba_assert_eq( $row ? $row['lang'] : null, in_array( $id, $raced, true ) ? 'en' : 'ro', "product $id has its language" );
	}
	devorba_assert( $done >= 3, 'the rest of the batches were completed' );
	devorba_assert_eq( Settings::backfill_language( 'post_types', 'product' ), 0, 'none left' );
}
