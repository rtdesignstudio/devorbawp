<?php
/**
 * WooCommerce variations and attributes across languages: variations duplicated and kept in step
 * with the original (added, deleted, copied fields), global attribute terms mapped to their
 * translation, local attribute values matched by position, default attributes mapped, the
 * attribute labels registered as texts and the slug of a translated term following its name.
 */

use DeVorba\Core\Context;
use DeVorba\Core\Duplicator;
use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Attributes;
use DeVorba\Integrations\Woocommerce\Variations;

require_once __DIR__ . '/lib-woo.php';

/**
 * The pa_marime attribute with the ro terms Mic and Mare and their en translations Small and Large.
 *
 * @return \WP_Term[] mic, mare, small, large.
 */
function devorba_test_woo_sizes(): array {
	$ro = devorba_woo_attribute_terms( 'pa_marime', array( 'Mic', 'Mare' ), 'ro' );
	$en = devorba_woo_attribute_terms( 'pa_marime', array( 'Small', 'Large' ), 'en' );
	foreach ( array( array( $ro['Mic'], $en['Small'] ), array( $ro['Mare'], $en['Large'] ) ) as $pair ) {
		$row = Translations::row( 'tax_pa_marime', (int) $pair[0]->term_taxonomy_id );
		Translations::set( 'tax_pa_marime', (int) $pair[1]->term_taxonomy_id, 'en', (int) $row['group_id'], 'ro' );
	}
	return array(
		'mic'   => $ro['Mic'],
		'mare'  => $ro['Mare'],
		'small' => $en['Small'],
		'large' => $en['Large'],
	);
}

/**
 * Variable product in ro sized Mic (T-M, 10, stock 5) and Mare (T-L, 12, stock 7).
 */
function devorba_test_woo_sized_product(): int {
	return devorba_woo_variable(
		'Tricou',
		'ro',
		array(
			array( 'attributes' => array( 'pa_marime' => 'Mic' ), 'sku' => 'T-M', 'regular_price' => '10', 'manage_stock' => true, 'stock_quantity' => 5 ),
			array( 'attributes' => array( 'pa_marime' => 'Mare' ), 'sku' => 'T-L', 'regular_price' => '12', 'manage_stock' => true, 'stock_quantity' => 7 ),
		)
	);
}

/**
 * Children of a variable product, in menu order (any status but trash).
 *
 * @return int[]
 */
function devorba_test_woo_children( int $product_id ): array {
	return array_map(
		'intval',
		get_posts(
			array(
				'post_parent' => $product_id,
				'post_type'   => 'product_variation',
				'post_status' => array( 'publish', 'private' ),
				'orderby'     => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
				'fields'      => 'ids',
				'numberposts' => -1,
			)
		)
	);
}

function test_woo_duplicate_variable_creates_variations() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro      = devorba_test_woo_sized_product();
	$ro_vars = devorba_test_woo_children( $ro );
	devorba_assert_eq( count( $ro_vars ), 2, 'the original has 2 variations' );

	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert( is_int( $en ), 'product duplicated' );
	$product = wc_get_product( $en );
	devorba_assert( $product instanceof \WC_Product_Variable, 'the translation is a variable product' );
	devorba_assert_eq( count( devorba_test_woo_children( $en ) ), 2, 'the translation has 2 variations' );

	$expected = array(
		array( 'small', 'T-M', '10', 5 ),
		array( 'large', 'T-L', '12', 7 ),
	);
	foreach ( $ro_vars as $i => $ro_var ) {
		$en_var = Variations::translated_variation( $ro_var, 'en' );
		devorba_assert( null !== $en_var, 'variation ' . $i . ' has a translation' );
		if ( null === $en_var ) {
			continue;
		}
		$variation = wc_get_product( $en_var );
		devorba_assert( $variation instanceof \WC_Product_Variation, 'variation ' . $i . ' is a variation' );
		devorba_assert_eq( $variation->get_parent_id(), $en, 'variation ' . $i . ' belongs to the translation' );
		devorba_assert_eq( get_post_meta( $en_var, 'attribute_pa_marime', true ), $expected[ $i ][0], 'variation ' . $i . ' uses the translated term' );
		devorba_assert_eq( $variation->get_sku(), $expected[ $i ][1], 'variation ' . $i . ' SKU shared' );
		devorba_assert_eq( $variation->get_regular_price(), $expected[ $i ][2], 'variation ' . $i . ' price copied' );
		devorba_assert_eq( $variation->get_stock_quantity(), $expected[ $i ][3], 'variation ' . $i . ' stock copied' );
		$row = Translations::row( 'post_product_variation', $en_var );
		devorba_assert_eq( null !== $row ? array( $row['lang'], $row['source_lang'] ) : null, array( 'en', 'ro' ), 'variation ' . $i . ' tagged en, from ro' );
		devorba_assert_eq( Translations::translation( 'post_product_variation', $en_var, 'ro' ), $ro_var, 'variation ' . $i . ' linked to the original variation' );
	}
	devorba_assert_eq( Variations::translated_variation( $ro_vars[0], 'ro' ), $ro_vars[0], 'a variation in the language itself is its own translation' );
	devorba_assert_eq( Attributes::map_attribute_value( 'pa_marime', 'mare', $ro, $en, 'en' ), 'large', 'map_attribute_value maps a global term' );
	devorba_assert_eq( Attributes::map_attribute_value( 'attribute_pa_marime', 'mic', $ro, $en, 'en' ), 'small', 'map_attribute_value accepts the meta key' );
	devorba_assert_eq( Attributes::map_attribute_value( 'pa_marime', 'mare', $ro, 0, 'ru' ), 'mare', 'a term without translation stays the original' );
}

function test_woo_duplicate_variable_purchasable() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro          = devorba_test_woo_sized_product();
	list( , $en ) = devorba_woo_trio( $ro );
	$product     = wc_get_product( $en );
	devorba_assert( $product->is_purchasable(), 'the translation is purchasable' );
	devorba_assert( $product->is_in_stock(), 'the translation is in stock' );
	devorba_assert_eq( (float) $product->get_variation_price( 'min' ), 10.0, 'variation prices synced on the translation' );
	foreach ( devorba_test_woo_children( $en ) as $en_var ) {
		$variation = wc_get_product( $en_var );
		devorba_assert( $variation->is_purchasable(), 'translated variation ' . $en_var . ' is purchasable' );
		devorba_assert( $variation->is_in_stock(), 'translated variation ' . $en_var . ' is in stock' );
	}
}

/**
 * Variable product in ro with the local attribute Culoare: Roșu | Albastru, and its en and ru
 * translations: [ ro, en, ru, ro variations ].
 */
function devorba_test_woo_colored(): array {
	devorba_test_langs();
	$ro = devorba_woo_variable(
		'Tricou',
		'ro',
		array(
			array( 'attributes' => array( 'Culoare' => 'Roșu' ), 'regular_price' => '10' ),
			array( 'attributes' => array( 'Culoare' => 'Albastru' ), 'regular_price' => '11' ),
		)
	);
	list( , $en, $ru ) = devorba_woo_trio( $ro );
	return array( $ro, $en, $ru, devorba_test_woo_children( $ro ) );
}

/**
 * The translator changes the values of the local attribute Culoare on a translation.
 */
function devorba_test_woo_translate_colors( int $product_id, array $values ): void {
	$product    = wc_get_product( $product_id );
	$attributes = $product->get_attributes();
	// A copy: an attribute changed in place is not seen as a change by the CRUD.
	$attributes['culoare'] = clone $attributes['culoare'];
	$attributes['culoare']->set_options( $values );
	$product->set_attributes( $attributes );
	$product->save();
}

function test_woo_local_attribute_by_position() {
	list( $ro, $en, , $ro_vars ) = devorba_test_woo_colored();
	foreach ( array( 'Roșu', 'Albastru' ) as $i => $value ) {
		$en_var = (int) Variations::translated_variation( $ro_vars[ $i ], 'en' );
		devorba_assert_eq( get_post_meta( $en_var, 'attribute_culoare', true ), $value, 'a local value stays the original text on duplication (' . $i . ')' );
	}

	devorba_test_woo_translate_colors( $en, array( 'Red', 'Blue' ) );

	foreach ( array( 'Red', 'Blue' ) as $i => $value ) {
		$en_var = (int) Variations::translated_variation( $ro_vars[ $i ], 'en' );
		devorba_assert_eq( get_post_meta( $en_var, 'attribute_culoare', true ), $value, 'translated variation ' . $i . ' rewritten to the value at the same position' );
		devorba_assert( wc_get_product( $en_var )->is_purchasable(), 'translated variation ' . $i . ' still purchasable' );
		devorba_assert_eq( get_post_meta( $ro_vars[ $i ], 'attribute_culoare', true ), array( 'Roșu', 'Albastru' )[ $i ], 'the original variation ' . $i . ' is untouched' );
	}
	devorba_assert( wc_get_product( $en )->is_purchasable(), 'the translation is still purchasable' );
	devorba_assert_eq( Attributes::map_attribute_value( 'culoare', 'Albastru', $ro, $en, 'en' ), 'Blue', 'map_attribute_value maps a local value by position' );
	devorba_assert_eq( Attributes::map_attribute_value( 'culoare', 'Verde', $ro, $en, 'en' ), 'Verde', 'an unknown local value stays as it is' );
}

function test_woo_local_attribute_not_overwritten() {
	list( $ro, $en, , $ro_vars ) = devorba_test_woo_colored();
	devorba_test_woo_translate_colors( $en, array( 'Red', 'Blue' ) );

	// A later save of the original: a new variation price and a new product weight.
	$variation = wc_get_product( $ro_vars[0] );
	$variation->set_regular_price( '15' );
	$variation->save();
	$original = wc_get_product( $ro );
	$original->set_weight( '2' );
	$original->save();

	$attributes = wc_get_product( $en )->get_attributes();
	devorba_assert_eq( isset( $attributes['culoare'] ) ? $attributes['culoare']->get_options() : null, array( 'Red', 'Blue' ), 'the translator text is kept' );
	devorba_assert_eq( wc_get_product( $en )->get_weight(), '2', 'the copied field was synced' );
	$en_var = (int) Variations::translated_variation( $ro_vars[0], 'en' );
	devorba_assert_eq( get_post_meta( $en_var, 'attribute_culoare', true ), 'Red', 'the translated variation keeps the translated value' );
	devorba_assert_eq( wc_get_product( $en_var )->get_regular_price(), '15', 'the variation price was synced' );

	// The original adds a value in front: positions follow, the translator's text stays.
	$original   = wc_get_product( $ro );
	$attributes            = $original->get_attributes();
	$attributes['culoare'] = clone $attributes['culoare'];
	$attributes['culoare']->set_options( array( 'Verde', 'Roșu', 'Albastru' ) );
	$original->set_attributes( $attributes );
	$original->save();
	$attributes = wc_get_product( $en )->get_attributes();
	devorba_assert_eq( $attributes['culoare']->get_options(), array( 'Verde', 'Red', 'Blue' ), 'a new value is added, the translated ones keep their text' );
	devorba_assert_eq( get_post_meta( $en_var, 'attribute_culoare', true ), 'Red', 'the translated variation still matches its value' );
}

function test_woo_variation_added_in_original() {
	devorba_test_langs();
	$sizes           = devorba_test_woo_sizes();
	$ro              = devorba_woo_variable( 'Tricou', 'ro', array( array( 'attributes' => array( 'pa_marime' => 'Mic' ), 'regular_price' => '10' ) ) );
	list( , $en, $ru ) = devorba_woo_trio( $ro );

	$original   = wc_get_product( $ro );
	$attributes              = $original->get_attributes();
	$attributes['pa_marime'] = clone $attributes['pa_marime'];
	$attributes['pa_marime']->set_options( array_merge( $attributes['pa_marime']->get_options(), array( (int) $sizes['mare']->term_id ) ) );
	$original->set_attributes( $attributes );
	$original->save();

	$variation = new \WC_Product_Variation();
	$variation->set_parent_id( $ro );
	$variation->set_props( array( 'status' => 'publish', 'regular_price' => '14', 'sku' => 'T-NEW' ) );
	$variation->set_attributes( array( 'pa_marime' => 'mare' ) );
	$new = (int) $variation->save();

	$en_new = Variations::translated_variation( $new, 'en' );
	devorba_assert( null !== $en_new, 'the new variation has an en translation' );
	devorba_assert_eq( count( devorba_test_woo_children( $en ) ), 2, 'the translation has 2 variations' );
	devorba_assert_eq( null !== $en_new ? wp_get_post_parent_id( $en_new ) : null, $en, 'it belongs to the en product' );
	devorba_assert_eq( null !== $en_new ? get_post_meta( $en_new, 'attribute_pa_marime', true ) : null, 'large', 'its attribute is mapped' );
	devorba_assert_eq( null !== $en_new ? wc_get_product( $en_new )->get_regular_price() : null, '14', 'its price is copied' );
	devorba_assert_eq( null !== $en_new ? wc_get_product( $en_new )->get_sku() : null, 'T-NEW', 'its SKU is shared' );
	$ru_new = Variations::translated_variation( $new, 'ru' );
	devorba_assert_eq( null !== $ru_new ? wp_get_post_parent_id( $ru_new ) : null, $ru, 'the ru translation got it too' );
	devorba_assert_eq( Translations::row( 'post_product_variation', $new )['lang'] ?? null, 'ro', 'the new variation has the language of its product' );
	\WC_Post_Data::do_deferred_product_sync(); // End of the request: WooCommerce syncs the variable products.
	devorba_assert_eq( (float) wc_get_product( $en )->get_variation_price( 'max' ), 14.0, 'the en product prices include the new variation' );

	// A later change of a copied field on the original variation reaches its translations.
	$variation = wc_get_product( $new );
	$variation->set_regular_price( '16' );
	$variation->set_menu_order( 5 );
	$variation->save();
	devorba_assert_eq( null !== $en_new ? wc_get_product( $en_new )->get_regular_price() : null, '16', 'the new price is copied' );
	devorba_assert_eq( null !== $en_new ? (int) get_post_field( 'menu_order', $en_new ) : null, 5, 'the order is copied' );
}

function test_woo_variation_deleted_in_original() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro          = devorba_test_woo_sized_product();
	list( , $en ) = devorba_woo_trio( $ro );
	$ro_vars     = devorba_test_woo_children( $ro );
	$en_gone     = (int) Variations::translated_variation( $ro_vars[1], 'en' );
	$en_kept     = (int) Variations::translated_variation( $ro_vars[0], 'en' );

	wc_get_product( $ro_vars[1] )->delete( true );

	devorba_assert( null === get_post( $en_gone ), 'the translated variation is deleted' );
	devorba_assert( null === Translations::row( 'post_product_variation', $en_gone ), 'its record is gone' );
	devorba_assert_eq( devorba_test_woo_children( $en ), array( $en_kept ), 'the other variation stays' );
}

function test_woo_default_attributes_mapped() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro       = devorba_test_woo_sized_product();
	$original = wc_get_product( $ro );
	$original->set_default_attributes( array( 'pa_marime' => 'mic' ) );
	$original->save();

	list( , $en ) = devorba_woo_trio( $ro );
	devorba_assert_eq( wc_get_product( $en )->get_default_attributes(), array( 'pa_marime' => 'small' ), 'the default attributes are mapped on duplication' );

	$original = wc_get_product( $ro );
	$original->set_default_attributes( array( 'pa_marime' => 'mare' ) );
	$original->save();
	devorba_assert_eq( wc_get_product( $en )->get_default_attributes(), array( 'pa_marime' => 'large' ), 'the default attributes are mapped on sync' );
}

function test_woo_type_change_propagates() {
	devorba_test_langs();
	$sizes       = devorba_test_woo_sizes();
	$ro          = devorba_woo_simple( 'Tricou', 'ro', array( 'regular_price' => '10' ) );
	list( , $en ) = devorba_woo_trio( $ro );
	devorba_assert( wc_get_product( $en ) instanceof \WC_Product_Simple, 'the translation starts simple' );

	// The original becomes variable and gets 2 variations (as the admin does: variations, then the product save).
	$attribute = new \WC_Product_Attribute();
	$attribute->set_id( wc_attribute_taxonomy_id_by_name( 'pa_marime' ) );
	$attribute->set_name( 'pa_marime' );
	$attribute->set_options( array( (int) $sizes['mic']->term_id, (int) $sizes['mare']->term_id ) );
	$attribute->set_visible( true );
	$attribute->set_variation( true );
	$product = new \WC_Product_Variable( $ro );
	$product->set_attributes( array( 'pa_marime' => $attribute ) );
	$product->save();
	foreach ( array( 'mic' => '10', 'mare' => '12' ) as $slug => $price ) {
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $ro );
		$variation->set_props( array( 'status' => 'publish', 'regular_price' => $price ) );
		$variation->set_attributes( array( 'pa_marime' => $slug ) );
		$variation->save();
	}
	\WC_Product_Variable::sync( $ro );
	// The end of the request: the prices of the translation are synced from its own variations.
	\WC_Post_Data::do_deferred_product_sync();
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $en );

	$translation = wc_get_product( $en );
	devorba_assert( $translation instanceof \WC_Product_Variable, 'the translation became variable' );
	devorba_assert_eq( count( devorba_test_woo_children( $en ) ), 2, 'the translation has 2 variations' );
	$values = array();
	foreach ( devorba_test_woo_children( $en ) as $en_var ) {
		$values[] = get_post_meta( $en_var, 'attribute_pa_marime', true );
	}
	devorba_assert_eq( $values, array( 'small', 'large' ), 'the translated variations use the translated terms' );
	devorba_assert( $translation->is_purchasable(), 'the translation is purchasable' );
}

function test_woo_type_change_reconciles_on_save() {
	// Variations the original got while the hooks could not follow (e.g. imported) appear on the
	// translation at the next save of the original.
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro          = devorba_test_woo_sized_product();
	list( , $en ) = devorba_woo_trio( $ro );
	$ro_vars     = devorba_test_woo_children( $ro );
	$en_var      = (int) Variations::translated_variation( $ro_vars[1], 'en' );
	wp_delete_post( $en_var, true );
	devorba_assert_eq( count( devorba_test_woo_children( $en ) ), 1, 'one translated variation is missing' );

	$original = wc_get_product( $ro );
	$original->set_weight( '3' );
	$original->save();
	devorba_assert_eq( count( devorba_test_woo_children( $en ) ), 2, 'the missing variation is created again' );
	$again = Variations::translated_variation( $ro_vars[1], 'en' );
	devorba_assert_eq( null !== $again ? get_post_meta( $again, 'attribute_pa_marime', true ) : null, 'large', 'with its mapped attribute' );
}

function test_woo_delete_translation_removes_variations() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro          = devorba_test_woo_sized_product();
	list( , $en ) = devorba_woo_trio( $ro );
	$ro_vars     = devorba_test_woo_children( $ro );
	$en_vars     = devorba_test_woo_children( $en );
	devorba_assert_eq( count( $en_vars ), 2, 'the translation has 2 variations' );

	wp_delete_post( $en, true );

	foreach ( $en_vars as $en_var ) {
		devorba_assert( null === get_post( $en_var ), 'translated variation ' . $en_var . ' deleted' );
		devorba_assert( null === Translations::row( 'post_product_variation', $en_var ), 'translated variation ' . $en_var . ' has no record' );
	}
	devorba_assert( get_post( $ro ) instanceof \WP_Post, 'the original stays' );
	devorba_assert_eq( devorba_test_woo_children( $ro ), $ro_vars, 'the original variations stay' );
	foreach ( $ro_vars as $ro_var ) {
		devorba_assert( null !== Translations::row( 'post_product_variation', $ro_var ), 'original variation ' . $ro_var . ' keeps its record' );
	}
}

function test_woo_attribute_label_string() {
	devorba_test_langs();
	if ( taxonomy_exists( 'pa_marime' ) ) {
		unregister_taxonomy( 'pa_marime' ); // Left registered by an earlier test.
	}
	$id = wc_create_attribute( array( 'name' => 'Mărime', 'slug' => 'marime' ) );
	devorba_assert( is_int( $id ), 'attribute created' );
	register_taxonomy( 'pa_marime', array( 'product' ), array( 'hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false ) );
	// WooCommerce fills this list on init (WC_Post_Types::register_taxonomies()).
	global $wc_product_attributes;
	$known                              = $wc_product_attributes;
	$wc_product_attributes['pa_marime'] = wc_get_attribute( $id );
	try {
		devorba_test_woo_label_checks( $id );
	} finally {
		$wc_product_attributes = $known;
	}
}

function devorba_test_woo_label_checks( int $id ): void {
	$row = devorba_test_woo_string_row( 'WooCommerce', 'pa_marime', 'attribute_label' );
	devorba_assert_eq( null !== $row ? $row['value'] : null, 'Mărime', 'the label is registered as a text' );
	devorba_assert( devorba_add_string_translation( 'WooCommerce', 'pa_marime', 'en', 'Size', 'attribute_label' ), 'translation saved' );

	Context::switch_to( 'en' );
	try {
		devorba_assert_eq( wc_attribute_label( 'pa_marime' ), 'Size', 'the label is translated in en' );
	} finally {
		Context::switch_to( null );
	}
	Context::switch_to( 'ro' );
	try {
		devorba_assert_eq( wc_attribute_label( 'pa_marime' ), 'Mărime', 'the label stays in ro' );
	} finally {
		Context::switch_to( null );
	}

	// Labels are edited in the admin (registration from front-end requests is insert-only).
	set_current_screen( 'product_page_product_attributes' );
	$updated = wc_update_attribute( $id, array( 'name' => 'Mărimea', 'slug' => 'marime' ) );
	devorba_assert( is_int( $updated ), 'attribute renamed' . ( is_wp_error( $updated ) ? ': ' . $updated->get_error_message() : '' ) );
	$row = devorba_test_woo_string_row( 'WooCommerce', 'pa_marime', 'attribute_label' );
	devorba_assert_eq( null !== $row ? $row['value'] : null, 'Mărimea', 'a renamed label is registered again' );
}

/**
 * The registered string row, or null.
 */
function devorba_test_woo_string_row( string $domain, string $name, string $context ): ?array {
	return \DeVorba\Strings\Store::find( $domain, $name, $context );
}

function test_woo_term_slug_follows_name() {
	devorba_test_langs();
	$ro_terms = devorba_woo_attribute_terms( 'pa_marime', array( 'Mic', 'Mare' ), 'ro' );
	$ro       = devorba_woo_variable( 'Tricou', 'ro', array( array( 'attributes' => array( 'pa_marime' => 'Mare' ) ) ) );
	// Drafts: no published content uses the translated terms yet.
	$en = devorba_duplicate_post( $ro, 'en' );
	$ru = devorba_duplicate_post( $ro, 'ru' );

	$en_tt   = (int) Translations::translation( 'tax_pa_marime', (int) $ro_terms['Mare']->term_taxonomy_id, 'en' );
	$en_term = Duplicator::term_by_tt( $en_tt );
	devorba_assert_eq( $en_term ? $en_term->slug : null, 'mare-en', 'the duplicated term has the suffixed slug' );
	devorba_assert_eq( $en_term ? (int) $en_term->count : null, 0, 'the translated term is not public yet' );
	$en_var = devorba_test_woo_children( $en );
	devorba_assert_eq( get_post_meta( $en_var[0], 'attribute_pa_marime', true ), 'mare-en', 'the translated variation uses it' );

	wp_update_term( (int) $en_term->term_id, 'pa_marime', array( 'name' => 'Large' ) );
	devorba_assert_eq( get_term( (int) $en_term->term_id, 'pa_marime' )->slug, 'large', 'the slug follows the translated name' );
	devorba_assert_eq( get_post_meta( $en_var[0], 'attribute_pa_marime', true ), 'large', 'the translated variation follows the slug' );
	devorba_assert_eq( get_post_meta( devorba_test_woo_children( $ro )[0], 'attribute_pa_marime', true ), 'mare', 'the original variation is untouched' );

	// (a) One-shot: a second rename keeps the slug.
	wp_update_term( (int) $en_term->term_id, 'pa_marime', array( 'name' => 'Big' ) );
	devorba_assert_eq( get_term( (int) $en_term->term_id, 'pa_marime' )->slug, 'large', 'a second rename keeps the slug' );

	// (c) A slug set by hand never changes.
	$ru_term = Duplicator::term_by_tt( (int) Translations::translation( 'tax_pa_marime', (int) $ro_terms['Mare']->term_taxonomy_id, 'ru' ) );
	wp_update_term( (int) $ru_term->term_id, 'pa_marime', array( 'slug' => 'bolshoy' ) );
	wp_update_term( (int) $ru_term->term_id, 'pa_marime', array( 'name' => 'Большой' ) );
	devorba_assert_eq( get_term( (int) $ru_term->term_id, 'pa_marime' )->slug, 'bolshoy', 'a slug set by hand stays' );

	// The original term never changes its slug.
	wp_update_term( (int) $ro_terms['Mare']->term_id, 'pa_marime', array( 'name' => 'Mare XL' ) );
	devorba_assert_eq( get_term( (int) $ro_terms['Mare']->term_id, 'pa_marime' )->slug, 'mare', 'the original keeps its slug' );
}

function test_woo_term_slug_public_term_not_renamed() {
	// (b) A translated term used by published content keeps its address.
	devorba_test_langs();
	$ro_terms     = devorba_woo_attribute_terms( 'pa_marime', array( 'Mic' ), 'ro' );
	$ro           = devorba_woo_variable( 'Pantaloni', 'ro', array( array( 'attributes' => array( 'pa_marime' => 'Mic' ) ) ) );
	list( , $en ) = devorba_woo_trio( $ro ); // Published.
	$en_term      = Duplicator::term_by_tt( (int) Translations::translation( 'tax_pa_marime', (int) $ro_terms['Mic']->term_taxonomy_id, 'en' ) );
	devorba_assert( $en_term && (int) $en_term->count > 0, 'the translated term is used by a published product' );
	wp_update_term( (int) $en_term->term_id, 'pa_marime', array( 'name' => 'Small' ) );
	devorba_assert_eq( get_term( (int) $en_term->term_id, 'pa_marime' )->slug, 'mic-en', 'a public term is never renamed' );
	devorba_assert_eq( get_post_meta( devorba_test_woo_children( $en )[0], 'attribute_pa_marime', true ), 'mic-en', 'its variations keep the slug' );
}

function test_woo_category_slug_follows_name() {
	devorba_test_langs();
	$made = wp_insert_term( 'Haine', 'product_cat' );
	$tt   = (int) $made['term_taxonomy_id'];
	Translations::set( 'tax_product_cat', $tt, 'ro' );
	$en_tt = Duplicator::duplicate_term( $tt, 'en' );
	devorba_assert( is_int( $en_tt ), 'category duplicated' );
	$en_term = Duplicator::term_by_tt( (int) $en_tt );
	wp_update_term( (int) $en_term->term_id, 'product_cat', array( 'name' => 'Clothes' ) );
	devorba_assert_eq( get_term( (int) $en_term->term_id, 'product_cat' )->slug, 'clothes', 'any translated term follows its name' );
}

function test_woo_variations_inert_with_one_language() {
	devorba_test_langs( array( 'ro' ) );
	$ro = devorba_test_woo_sized_product();
	foreach ( devorba_test_woo_children( $ro ) as $var ) {
		devorba_assert( null === Translations::row( 'post_product_variation', $var ), 'no record for variation ' . $var . ' with one language' );
	}
}

function test_woo_variation_deleted_with_delete_sync() {
	devorba_test_langs();
	devorba_test_settings( array( 'sync' => array( 'delete' => 1 ) ) );
	devorba_test_woo_sizes();
	$ro              = devorba_test_woo_sized_product();
	list( , $en, $ru ) = devorba_woo_trio( $ro );
	$ro_vars         = devorba_test_woo_children( $ro );
	$en_gone         = (int) Variations::translated_variation( $ro_vars[1], 'en' );
	$ru_gone         = (int) Variations::translated_variation( $ro_vars[1], 'ru' );

	wc_get_product( $ro_vars[1] )->delete( true );
	devorba_assert( null === get_post( $en_gone ) && null === get_post( $ru_gone ), 'the translated variations are deleted' );
	devorba_assert_eq( count( devorba_test_woo_children( $en ) ), 1, 'en keeps one variation' );
	devorba_assert_eq( count( devorba_test_woo_children( $ro ) ), 1, 'ro keeps one variation' );
}

function test_woo_delete_original_keeps_translation_variations() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro          = devorba_test_woo_sized_product();
	list( , $en ) = devorba_woo_trio( $ro );
	$en_vars     = devorba_test_woo_children( $en );

	wp_delete_post( $ro, true );
	devorba_assert( get_post( $en ) instanceof \WP_Post, 'the translation stays (sync.delete off)' );
	devorba_assert_eq( devorba_test_woo_children( $en ), $en_vars, 'its variations stay' );
}

function test_woo_duplicate_from_translation_follows_original() {
	devorba_test_langs();
	$ro = devorba_woo_variable(
		'Tricou',
		'ro',
		array(
			array( 'attributes' => array( 'Culoare' => 'Roșu' ) ),
			array( 'attributes' => array( 'Culoare' => 'Albastru' ) ),
		)
	);
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_test_woo_translate_colors( $en, array( 'Red', 'Blue' ) );

	// ru is made from the en translation: it starts from the en text, but follows ro.
	$ru = devorba_duplicate_post( $en, 'ru' );
	devorba_assert_eq( wc_get_product( $ru )->get_attributes()['culoare']->get_options(), array( 'Red', 'Blue' ), 'ru starts from the en text' );
	devorba_assert_eq( count( devorba_test_woo_children( $ru ) ), 2, 'ru has 2 variations' );
	$original   = wc_get_product( $ro );
	$attributes = $original->get_attributes();
	$attributes['culoare'] = clone $attributes['culoare'];
	$attributes['culoare']->set_options( array( 'Roșu', 'Albastru', 'Verde' ) );
	$original->set_attributes( $attributes );
	$original->save();
	devorba_assert_eq( wc_get_product( $ru )->get_attributes()['culoare']->get_options(), array( 'Red', 'Blue', 'Verde' ), 'ru follows the positions of ro' );
}

function test_woo_attribute_only_on_translation_dropped() {
	// The structure follows the original: an attribute added only on a translation is dropped
	// at the next sync of the original.
	list( $ro, $en ) = devorba_test_woo_colored();
	$product         = wc_get_product( $en );
	$attributes      = $product->get_attributes();
	$extra           = new \WC_Product_Attribute();
	$extra->set_name( 'Material' );
	$extra->set_options( array( 'Cotton' ) );
	$extra->set_position( 5 );
	$extra->set_visible( true );
	$attributes['material'] = $extra;
	$product->set_attributes( $attributes );
	$product->save();
	devorba_assert( isset( wc_get_product( $en )->get_attributes()['material'] ), 'the translator added an attribute' );

	$original = wc_get_product( $ro );
	$original->set_weight( '4' );
	$original->save();
	$attributes = wc_get_product( $en )->get_attributes();
	devorba_assert( ! isset( $attributes['material'] ), 'the attribute that exists only on the translation is dropped' );
	devorba_assert( isset( $attributes['culoare'] ), 'the original attributes stay' );
}

function test_woo_attribute_lookup_of_translation_in_default_language() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	list( , $en ) = devorba_woo_trio( devorba_test_woo_sized_product() );
	// The lookup update runs later, in the admin, cron or WP-CLI: the default language.
	Context::switch_to( 'ro' );
	$warnings = array();
	set_error_handler(
		static function ( $errno, $message ) use ( &$warnings ) {
			$warnings[] = $message;
			return true;
		},
		E_WARNING | E_NOTICE
	);
	try {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductAttributesLookup\LookupDataStore::class )->create_data_for_product( wc_get_product( $en ) );
	} finally {
		restore_error_handler();
		Context::switch_to( null );
	}
	devorba_assert_eq( $warnings, array(), 'the en variations get their lookup data without a warning' );
	global $wpdb;
	$terms = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->prefix}wc_product_attributes_lookup WHERE product_or_parent_id = %d AND is_variation_attribute = 1 ORDER BY term_id", $en ) ) );
	$sizes = devorba_test_woo_sizes_ids();
	devorba_assert_eq( $terms, $sizes, 'the lookup rows of the en product name the en terms' );
}

/**
 * Term ids of Small and Large (en), sorted.
 *
 * @return int[]
 */
function devorba_test_woo_sizes_ids(): array {
	$ids = array();
	foreach ( array( 'small', 'large' ) as $slug ) {
		$found = get_terms( array( 'taxonomy' => 'pa_marime', 'slug' => $slug, 'hide_empty' => false, 'devorba_lang' => 'en', 'fields' => 'ids' ) );
		$ids[] = (int) reset( $found );
	}
	sort( $ids );
	return $ids;
}

function test_woo_stock_write_does_not_rematch_translation() {
	devorba_test_langs();
	$ro  = devorba_woo_simple( 'Cana', 'ro', array( 'manage_stock' => true, 'stock_quantity' => 24 ) );
	$ids = devorba_woo_trio( $ro );
	// The stock write comes in a later request: nothing recorded while the products were made.
	\DeVorba\Core\Sync::reset();
	// Spy: reads of _default_attributes made from Attributes::map_defaults().
	$calls = 0;
	$spy   = static function ( $value, $object_id, $meta_key ) use ( &$calls ) {
		if ( '_default_attributes' === $meta_key ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
				if ( isset( $frame['function'] ) && 'map_defaults' === $frame['function'] ) {
					$calls++;
					break;
				}
			}
		}
		return $value;
	};
	add_filter( 'get_post_metadata', $spy, 10, 3 );
	wc_update_product_stock( $ids[0], 40, 'set' );
	wc_update_product_stock( $ids[0], 2, 'decrease' );
	remove_filter( 'get_post_metadata', $spy, 10 );
	devorba_assert_eq( $calls, 0, 'stock written by Stock to the translations does not match their attributes again' );
	$stocks = array();
	foreach ( $ids as $id ) {
		\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
		wp_cache_delete( $id, 'post_meta' );
		$stocks[] = (int) wc_get_product( $id )->get_stock_quantity( 'edit' );
	}
	devorba_assert_eq( $stocks, array( 38, 38, 38 ), 'the stock still reaches every translation' );
}

/**
 * Variable product in ro sized Mic / Mare (default Mic) with en and ru translations made while the
 * terms had no translation: the en product and variations use the ro terms. [ ro, en, ro variations ].
 */
function devorba_test_woo_untranslated_sizes(): array {
	devorba_test_langs();
	$ro_terms = devorba_woo_attribute_terms( 'pa_marime', array( 'Mic', 'Mare' ), 'ro' );
	$ro       = devorba_test_woo_sized_product();
	$original = wc_get_product( $ro );
	$original->set_default_attributes( array( 'pa_marime' => 'mic' ) );
	$original->save();
	list( , $en ) = devorba_woo_trio( $ro );
	$ro_vars      = devorba_test_woo_children( $ro );
	// As products translated by 0.6.x: the terms have no en translation, the en product and its
	// variations use the ro terms.
	foreach ( $ro_terms as $term ) {
		$tt = Translations::translation( 'tax_pa_marime', (int) $term->term_taxonomy_id, 'en' );
		$en_term = null !== $tt ? Duplicator::term_by_tt( $tt ) : null;
		if ( $en_term ) {
			wp_delete_term( (int) $en_term->term_id, 'pa_marime' );
			Translations::remove( 'tax_pa_marime', (int) $tt );
		}
	}
	wp_set_object_terms( $en, array( (int) $ro_terms['Mic']->term_id, (int) $ro_terms['Mare']->term_id ), 'pa_marime' );
	foreach ( $ro_vars as $i => $ro_var ) {
		update_post_meta( (int) Variations::translated_variation( $ro_var, 'en' ), 'attribute_pa_marime', 0 === $i ? 'mic' : 'mare' );
	}
	update_post_meta( $en, '_default_attributes', array( 'pa_marime' => 'mic' ) );
	\DeVorba\Core\Sync::reset();
	$en_var = (int) Variations::translated_variation( $ro_vars[0], 'en' );
	devorba_assert_eq( get_post_meta( $en_var, 'attribute_pa_marime', true ), 'mic', 'before: the en variation uses the ro term' );
	$have = array_map( 'intval', wp_get_object_terms( $en, 'pa_marime', array( 'fields' => 'ids' ) ) );
	sort( $have );
	$want = array( (int) $ro_terms['Mic']->term_id, (int) $ro_terms['Mare']->term_id );
	sort( $want );
	devorba_assert_eq( $have, $want, 'before: the en product has the ro terms' );
	return array( $ro, $en, $ro_vars, $ro_terms );
}

/**
 * The en, mapped state of the product made by devorba_test_woo_untranslated_sizes(), Mic translated.
 */
function devorba_test_woo_assert_mic_translated( int $en, array $ro_vars, int $small_id, int $mare_id, string $how ): void {
	$en_var = (int) Variations::translated_variation( $ro_vars[0], 'en' );
	wp_cache_delete( $en_var, 'post_meta' );
	wp_cache_delete( $en, 'post_meta' );
	devorba_assert_eq( get_post_meta( $en_var, 'attribute_pa_marime', true ), 'mic-en', $how . ': the en variation uses the translated term' );
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $en_var );
	devorba_assert_eq( wc_get_product( $en_var )->get_attributes( 'edit' ), array( 'pa_marime' => 'mic-en' ), $how . ': the CRUD reads it too' );
	$terms = wp_get_object_terms( $en, 'pa_marime', array( 'fields' => 'ids' ) );
	sort( $terms );
	$want = array( $small_id, $mare_id );
	sort( $want );
	devorba_assert_eq( array_map( 'intval', $terms ), $want, $how . ': the en product has the translated term (Mare stays the original)' );
	devorba_assert_eq( get_post_meta( $en, '_default_attributes', true ), array( 'pa_marime' => 'mic-en' ), $how . ': the default attributes are mapped' );
	$other = (int) Variations::translated_variation( $ro_vars[1], 'en' );
	devorba_assert_eq( get_post_meta( $other, 'attribute_pa_marime', true ), 'mare', $how . ': the untranslated term stays' );
}

function test_woo_term_translated_later_reaches_products() {
	list( , $en, $ro_vars, $ro_terms ) = devorba_test_woo_untranslated_sizes();
	\DeVorba\Core\Sync::reset();
	$tt = devorba_duplicate_term( (int) $ro_terms['Mic']->term_id, 'pa_marime', 'en' );
	devorba_assert( ! is_wp_error( $tt ), 'the term is translated' );
	$small = Duplicator::term_by_tt( (int) Translations::translation( 'tax_pa_marime', (int) $ro_terms['Mic']->term_taxonomy_id, 'en' ) );
	devorba_assert_eq( $small ? $small->slug : null, 'mic-en', 'the translated term' );
	devorba_test_woo_assert_mic_translated( $en, $ro_vars, $small ? (int) $small->term_id : 0, (int) $ro_terms['Mare']->term_id, 'term translated' );
}

function test_woo_term_linked_later_reaches_products() {
	list( , $en, $ro_vars, $ro_terms ) = devorba_test_woo_untranslated_sizes();
	$made  = wp_insert_term( 'Small', 'pa_marime', array( 'slug' => 'mic-en' ) );
	$small = get_term( (int) $made['term_id'], 'pa_marime' );
	Translations::set( 'tax_pa_marime', (int) $small->term_taxonomy_id, 'en' );
	devorba_assert_eq( get_post_meta( (int) Variations::translated_variation( $ro_vars[0], 'en' ), 'attribute_pa_marime', true ), 'mic', 'an unlinked en term changes nothing' );
	// The term is linked to Mic afterwards (the translation editor's link).
	$row = Translations::row( 'tax_pa_marime', (int) $ro_terms['Mic']->term_taxonomy_id );
	Translations::set( 'tax_pa_marime', (int) $small->term_taxonomy_id, 'en', (int) $row['group_id'], 'ro' );
	devorba_test_woo_assert_mic_translated( $en, $ro_vars, (int) $small->term_id, (int) $ro_terms['Mare']->term_id, 'term linked' );
}

function test_woo_crud_save_of_original_maps_terms() {
	list( $ro, $en, $ro_vars, $ro_terms ) = devorba_test_woo_untranslated_sizes();
	// The term translation exists but reached no product (made before this version, or imported).
	$made  = wp_insert_term( 'Small', 'pa_marime', array( 'slug' => 'mic-en' ) );
	$small = get_term( (int) $made['term_id'], 'pa_marime' );
	$row   = Translations::row( 'tax_pa_marime', (int) $ro_terms['Mic']->term_taxonomy_id );
	remove_all_actions( 'devorba/translations/changed' );
	Translations::set( 'tax_pa_marime', (int) $small->term_taxonomy_id, 'en', (int) $row['group_id'], 'ro' );
	devorba_assert_eq( get_post_meta( (int) Variations::translated_variation( $ro_vars[0], 'en' ), 'attribute_pa_marime', true ), 'mic', 'before the save: not mapped' );
	// A later request saves the original through the CRUD without changing anything (WP-CLI, REST).
	\DeVorba\Core\Sync::reset();
	wc_get_product( $ro )->save();
	devorba_test_woo_assert_mic_translated( $en, $ro_vars, (int) $small->term_id, (int) $ro_terms['Mare']->term_id, 'original saved' );
}

/**
 * Calls of Attributes::map_defaults() (reads of _default_attributes from it) while $fn runs.
 */
function devorba_test_woo_map_defaults_calls( callable $fn ): int {
	$calls = 0;
	$spy   = static function ( $value, $object_id, $meta_key ) use ( &$calls ) {
		if ( '_default_attributes' === $meta_key ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
				if ( isset( $frame['function'] ) && 'map_defaults' === $frame['function'] ) {
					$calls++;
					break;
				}
			}
		}
		return $value;
	};
	add_filter( 'get_post_metadata', $spy, 10, 3 );
	try {
		$fn();
	} finally {
		remove_filter( 'get_post_metadata', $spy, 10 );
	}
	return $calls;
}

function test_woo_variation_stock_sync_does_not_rematch() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro      = devorba_test_woo_sized_product();
	devorba_woo_trio( $ro );
	$mic     = 0;
	foreach ( devorba_test_woo_children( $ro ) as $child ) {
		if ( 'mic' === get_post_meta( $child, 'attribute_pa_marime', true ) ) {
			$mic = $child;
		}
	}
	\DeVorba\Core\Sync::reset();
	$calls = devorba_test_woo_map_defaults_calls(
		static function () use ( $mic ) {
			// An order lowers a variation's stock; WooCommerce syncs the parent at the end of the request.
			wc_update_product_stock( $mic, 1, 'decrease' );
			\WC_Post_Data::do_deferred_product_sync();
		}
	);
	devorba_assert_eq( $calls, 0, 'the parent synced after a variation stock write does not match its translations again' );
	// A real save of the original still does.
	$calls = devorba_test_woo_map_defaults_calls(
		static function () use ( $ro ) {
			wc_get_product( $ro )->save();
		}
	);
	devorba_assert( $calls > 0, 'a save of the original still matches its translations' );
}

function test_woo_rematched_variation_title_in_its_language() {
	list( , $en, $ro_vars, $ro_terms ) = devorba_test_woo_untranslated_sizes();
	wp_update_post( array( 'ID' => $en, 'post_title' => 'T-shirt' ) );
	$made  = wp_insert_term( 'Small', 'pa_marime', array( 'slug' => 'mic-en' ) );
	$small = get_term( (int) $made['term_id'], 'pa_marime' );
	$row   = Translations::row( 'tax_pa_marime', (int) $ro_terms['Mic']->term_taxonomy_id );
	// The language each translated product or variation is saved in (WooCommerce 8.9 writes the
	// variation title from the term names then, read in the current language).
	$saved = array();
	$spy   = static function ( $id ) use ( &$saved ) {
		$saved[ (int) $id ][] = Context::current();
	};
	add_action( 'woocommerce_update_product_variation', $spy, 1 );
	add_action( 'woocommerce_update_product', $spy, 1 );
	// The admin (default language) links the term: the en variation is saved with its new term.
	Translations::set( 'tax_pa_marime', (int) $small->term_taxonomy_id, 'en', (int) $row['group_id'], 'ro' );
	remove_action( 'woocommerce_update_product_variation', $spy, 1 );
	remove_action( 'woocommerce_update_product', $spy, 1 );
	$en_var = (int) Variations::translated_variation( $ro_vars[0], 'en' );
	devorba_assert( isset( $saved[ $en_var ] ), 'the en variation was saved' );
	devorba_assert_eq( array_unique( $saved[ $en_var ] ?? array() ), array( 'en' ), 'in en' );
	devorba_assert_eq( array_unique( $saved[ $en ] ?? array( 'en' ) ), array( 'en' ), 'the en product too' );
	clean_post_cache( $en_var );
	$title = get_post_field( 'post_title', $en_var );
	devorba_assert( false === strpos( $title, 'Mic' ), 'the en variation title has no ro term name: ' . $title );
	if ( false !== strpos( $title, ' - ' ) ) {
		devorba_assert( false !== strpos( $title, 'Small' ), 'it names the en term: ' . $title );
	}
	devorba_assert_eq( Context::current(), 'ro', 'the language is back' );
}

function test_woo_synced_variations_saved_in_their_language() {
	devorba_test_langs();
	devorba_test_woo_sizes();
	$ro    = devorba_test_woo_sized_product();
	$saved = array();
	$spy   = static function ( $id ) use ( &$saved ) {
		$row = Translations::row( 'post_product_variation', (int) $id );
		if ( null !== $row && null !== $row['source_lang'] ) {
			$saved[] = $row['lang'] . '=' . Context::current();
		}
	};
	add_action( 'woocommerce_update_product_variation', $spy, 1 );
	try {
		list( , $en ) = devorba_woo_trio( $ro );
		$original = wc_get_product( $ro );
		$original->set_menu_order( 3 );
		$original->save();
		foreach ( devorba_test_woo_children( $ro ) as $i => $var ) {
			$variation = wc_get_product( $var );
			$variation->set_menu_order( 10 - $i );
			$variation->save();
		}
	} finally {
		remove_action( 'woocommerce_update_product_variation', $spy, 1 );
	}
	devorba_assert( count( $saved ) > 0, 'translated variations were saved' );
	foreach ( array_unique( $saved ) as $pair ) {
		list( $lang, $current ) = explode( '=', $pair );
		devorba_assert_eq( $current, $lang, 'a ' . $lang . ' variation is saved in ' . $lang );
	}
	devorba_assert_eq( Context::current(), 'ro', 'the language is back' );
}
