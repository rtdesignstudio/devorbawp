<?php
/**
 * Coupon restrictions apply to the whole translation group (spec §5.2): a coupon limited to a
 * product or a category, or excluding them, treats their translations the same way. The ids are
 * expanded while WooCommerce validates and applies the coupon; the coupon itself never changes.
 */

use DeVorba\Core\Duplicator;
use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Coupons;
use DeVorba\Integrations\Woocommerce\Variations;

require_once __DIR__ . '/lib-woo.php';
require_once __DIR__ . '/test-woo-cart.php';

/**
 * Published percent coupon $code (10 %) with the given props (set_props()).
 */
function devorba_test_coupon( string $code, array $props ): \WC_Coupon {
	$coupon = new \WC_Coupon();
	$coupon->set_props( array_merge( array( 'code' => $code, 'discount_type' => 'percent', 'amount' => 10 ), $props ) );
	$coupon->save();
	return new \WC_Coupon( $code );
}

/**
 * Discount of the cart (excluding tax), after the totals were calculated.
 */
function devorba_test_cart_discount(): float {
	WC()->cart->calculate_totals();
	return (float) WC()->cart->get_discount_total();
}

function test_woo_coupon_product_restriction_group() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro', array( 'regular_price' => '20' ) ) );
	devorba_test_coupon( 'cana10', array( 'product_ids' => array( $ro ) ) );
	try {
		// In en the cart keeps the en product.
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en, 1 );
		devorba_assert_eq( devorba_test_cart_line()['product_id'] ?? null, $en, 'the cart holds the en product' );
		devorba_assert( WC()->cart->apply_coupon( 'cana10' ), 'the coupon limited to the ro product is valid for the en product' );
		devorba_assert_eq( devorba_test_cart_discount(), 2.0, 'the coupon applies to the en product (10 % of 20)' );
	} finally {
		WC()->cart->remove_coupons();
		devorba_test_cart_end();
	}
}

function test_woo_coupon_variation_restriction_group() {
	$ro_id = devorba_woo_variable(
		'Tricou',
		'ro',
		array(
			array( 'attributes' => array( 'Culoare' => 'Rosu' ), 'regular_price' => '20' ),
			array( 'attributes' => array( 'Culoare' => 'Albastru' ), 'regular_price' => '20' ),
		)
	);
	list( $ro, $en ) = devorba_woo_trio( $ro_id );
	$ro_variation    = (int) wc_get_product( $ro )->get_children()[0];
	$en_variation    = Variations::translated_variation( $ro_variation, 'en' );
	devorba_assert( null !== $en_variation && $en_variation !== $ro_variation, 'the ro variation has an en translation' );
	devorba_test_coupon( 'rosu10', array( 'product_ids' => array( $ro_variation ) ) );
	try {
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en, 1, (int) $en_variation );
		devorba_assert( WC()->cart->apply_coupon( 'rosu10' ), 'the coupon limited to the ro variation is valid for the en variation' );
		devorba_assert_eq( devorba_test_cart_discount(), 2.0, 'the coupon applies to the en variation' );
	} finally {
		WC()->cart->remove_coupons();
		devorba_test_cart_end();
	}
}

/**
 * A ro category, a ro product in it (price 10) duplicated into en and ru (their category is the
 * translated one), and a ro product without that category (price 20) duplicated too.
 *
 * @return array [ ro cat term_id, en product, en other product, en cat term_id, ro product ]
 */
function devorba_test_coupon_category_setup(): array {
	devorba_test_langs();
	$made = wp_insert_term( 'Cani', 'product_cat' );
	$cat  = get_term( (int) $made['term_id'], 'product_cat' );
	Translations::set( 'tax_product_cat', (int) $cat->term_taxonomy_id, 'ro' );
	$ro_in = devorba_woo_simple( 'Cana', 'ro', array( 'category_ids' => array( (int) $cat->term_id ) ) );
	list( , $en_in )    = devorba_woo_trio( $ro_in );
	list( , $en_other ) = devorba_woo_trio( devorba_woo_simple( 'Farfurie', 'ro', array( 'regular_price' => '20' ) ) );
	$en_cats = wc_get_product_cat_ids( $en_in );
	devorba_assert( ! in_array( (int) $cat->term_id, $en_cats, true ) && array() !== $en_cats, 'the en product is in the translated category, not the ro one' );
	$en_tt = Translations::translation( 'tax_product_cat', (int) $cat->term_taxonomy_id, 'en' );
	$en_cat = $en_tt ? Duplicator::term_by_tt( $en_tt ) : null;
	devorba_assert( $en_cat && in_array( (int) $en_cat->term_id, $en_cats, true ), 'the en category is the translation of the ro one' );
	return array( (int) $cat->term_id, $en_in, $en_other, $en_cat ? (int) $en_cat->term_id : 0, $ro_in );
}

function test_woo_coupon_category_exclusion_group() {
	list( $ro_cat, $en_in, $en_other ) = devorba_test_coupon_category_setup();
	devorba_test_coupon( 'faracani', array( 'excluded_product_categories' => array( $ro_cat ) ) );
	try {
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en_in, 1 );
		WC()->cart->add_to_cart( $en_other, 1 );
		devorba_assert( WC()->cart->apply_coupon( 'faracani' ), 'the coupon is valid (one product is not excluded)' );
		devorba_assert_eq( devorba_test_cart_discount(), 2.0, 'the en product of the translated excluded category gets no discount (only 10 % of 20)' );
	} finally {
		WC()->cart->remove_coupons();
		devorba_test_cart_end();
	}
}

function test_woo_coupon_category_restriction_group() {
	list( $ro_cat, $en_in ) = devorba_test_coupon_category_setup();
	devorba_test_coupon( 'cani10', array( 'product_categories' => array( $ro_cat ) ) );
	try {
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en_in, 1 );
		devorba_assert( WC()->cart->apply_coupon( 'cani10' ), 'the coupon limited to the ro category is valid for a product of the en category' );
		devorba_assert_eq( devorba_test_cart_discount(), 1.0, 'the coupon applies to it (10 % of 10)' );
	} finally {
		WC()->cart->remove_coupons();
		devorba_test_cart_end();
	}
}

function test_woo_coupon_excluded_product_group() {
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	devorba_test_coupon( 'faracana', array( 'excluded_product_ids' => array( $ro ) ) );
	try {
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en, 1 );
		devorba_assert( ! WC()->cart->apply_coupon( 'faracana' ), 'the coupon excluding the ro product is refused for the en product' );
	} finally {
		WC()->cart->remove_coupons();
		wc_clear_notices();
		devorba_test_cart_end();
	}
}

function test_woo_coupon_unchanged() {
	list( $ro_cat, $en, , , $ro ) = devorba_test_coupon_category_setup();
	$other_cat                   = (int) wp_insert_term( 'Vaze', 'product_cat' )['term_id'];
	$other_product               = devorba_woo_simple( 'Vaza', 'ro' );
	$coupon                      = devorba_test_coupon(
		'neschimbat',
		array(
			'product_ids'                 => array( $ro ),
			'excluded_product_ids'        => array( $other_product ),
			'product_categories'          => array( $ro_cat ),
			'excluded_product_categories' => array( $other_cat ),
		)
	);
	try {
		devorba_test_cart_start( home_url_raw( '/en/' ) );
		WC()->cart->add_to_cart( $en, 1 );
		devorba_assert( WC()->cart->apply_coupon( 'neschimbat' ), 'the coupon is valid for the en product' );
		devorba_test_cart_discount();
		devorba_assert_eq( $coupon->get_product_ids(), array( $ro ), 'the coupon object still lists only the ro product' );
		devorba_assert_eq( $coupon->get_product_categories(), array( $ro_cat ), 'the coupon object still lists only the ro category' );
		devorba_assert( ! Coupons::validating(), 'the validation scope is closed' );
		$fresh = new \WC_Coupon( 'neschimbat' );
		devorba_assert_eq( $fresh->get_product_ids(), array( $ro ), 'the stored coupon lists only the ro product' );
		devorba_assert_eq( $fresh->get_excluded_product_ids(), array( $other_product ), 'the stored excluded products are unchanged' );
		devorba_assert_eq( $fresh->get_product_categories(), array( $ro_cat ), 'the stored categories are unchanged' );
		devorba_assert_eq( $fresh->get_excluded_product_categories(), array( $other_cat ), 'the stored excluded categories are unchanged' );
		devorba_assert_eq( (string) get_post_meta( $fresh->get_id(), 'product_ids', true ), (string) $ro, 'the coupon meta is unchanged' );
	} finally {
		WC()->cart->remove_coupons();
		devorba_test_cart_end();
	}
}

function test_woo_coupon_one_language() {
	devorba_test_langs( array( 'ro' ) );
	$ro = devorba_woo_simple( 'Cana', 'ro' );
	$other = devorba_woo_simple( 'Farfurie', 'ro' );
	devorba_test_coupon( 'doarcana', array( 'product_ids' => array( $ro ) ) );
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $other, 1 );
		devorba_assert( ! WC()->cart->apply_coupon( 'doarcana' ), 'one language: a coupon limited to another product is refused, as without the plugin' );
	} finally {
		WC()->cart->remove_coupons();
		wc_clear_notices();
		devorba_test_cart_end();
	}
}

function test_woo_coupon_expansion_one_query_per_list() {
	list( $ro_cat, $en_in, , $en_cat, $ro_in ) = devorba_test_coupon_category_setup();
	list( $ro_plate, $en_plate, $ru_plate )      = devorba_woo_trio( devorba_woo_simple( 'Farfurie', 'ro' ) );
	$ru_in                                       = Translations::translation( 'post_product', $ro_in, 'ru' );
	Coupons::forget();
	wp_cache_flush();
	global $wpdb;
	$before   = $wpdb->num_queries;
	$products = Coupons::expand_posts( array( $ro_in, $ro_plate ) );
	devorba_assert_eq( $wpdb->num_queries - $before, 1, 'two products and their translations: one query' );
	sort( $products );
	$expected = array( $ro_in, $en_in, (int) $ru_in, $ro_plate, $en_plate, $ru_plate );
	sort( $expected );
	devorba_assert_eq( $products, $expected, 'every translation of both products' );
	$before     = $wpdb->num_queries;
	$categories = Coupons::expand_categories( array( $ro_cat ) );
	devorba_assert_eq( $wpdb->num_queries - $before, 1, 'a category and its translations: one query' );
	devorba_assert( in_array( $ro_cat, $categories, true ) && in_array( $en_cat, $categories, true ) && 3 === count( $categories ), 'the category with its en and ru translations' );
	$before = $wpdb->num_queries;
	Coupons::expand_posts( array( $ro_in, $ro_plate ) );
	Coupons::expand_categories( array( $ro_cat ) );
	devorba_assert_eq( $wpdb->num_queries - $before, 0, 'the lists are kept for the request' );
}
