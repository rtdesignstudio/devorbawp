<?php
/**
 * Speed of the WooCommerce pages (spec §8): the language rows of what a cart or a product page
 * links to (the cart lines, their variations, cross-sells, upsells, related products and the
 * WooCommerce pages) are loaded in a few batched queries, not one query per element.
 */

use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Pages;

require_once __DIR__ . '/lib-woo.php';
require_once __DIR__ . '/test-woo-cart.php';
require_once __DIR__ . '/test-woo-pages.php';

/**
 * Run $fn and return the queries it sent to the translations table: [ 'row' => queries of one
 * element (element_type = … AND element_id = …), 'group' => queries of one group (group_id = …),
 * 'all' => every query of the table ].
 */
function devorba_test_woo_translation_queries( callable $fn ): array {
	$out = array(
		'row'   => array(),
		'group' => array(),
		'all'   => array(),
	);
	$spy = static function ( $sql ) use ( &$out ) {
		if ( false !== strpos( (string) $sql, 'devorba_translations' ) ) {
			$out['all'][] = (string) $sql;
			if ( preg_match( '/element_type = \'[^\']+\' AND element_id = \d+/', (string) $sql ) ) {
				$out['row'][] = (string) $sql;
			}
			if ( preg_match( '/WHERE group_id = \d+/', (string) $sql ) ) {
				$out['group'][] = (string) $sql;
			}
		}
		return $sql;
	};
	add_filter( 'query', $spy );
	try {
		$fn();
	} finally {
		remove_filter( 'query', $spy );
	}
	return $out;
}

/**
 * The elements read one by one: "type:id".
 *
 * @return string[]
 */
function devorba_test_woo_rows_read( array $queries ): array {
	$out = array();
	foreach ( $queries['row'] as $sql ) {
		if ( preg_match( '/element_type = \'([^\']+)\' AND element_id = (\d+)/', $sql, $m ) ) {
			$out[] = $m[1] . ':' . $m[2];
		}
	}
	return $out;
}

/**
 * The WooCommerce pages, a variable product (upsells: two simple products; cross-sell: one) and a
 * simple product (cross-sells: two), all translated into en and ru.
 *
 * @return array [ variable, simple, Mic variation ]
 */
function devorba_test_woo_queries_catalog(): array {
	devorba_test_woo_pages();
	devorba_test_woo_sizes();
	$var = devorba_test_woo_sized_product();
	$s1  = devorba_woo_simple( 'Cana', 'ro' );
	$s2  = devorba_woo_simple( 'Farfurie', 'ro' );
	$s3  = devorba_woo_simple( 'Lingura', 'ro' );
	foreach ( array( $s2, $s3 ) as $id ) {
		devorba_woo_trio( $id );
	}
	$product = wc_get_product( $s1 );
	$product->set_cross_sell_ids( array( $s2, $s3 ) );
	$product->save();
	$product = wc_get_product( $var );
	$product->set_cross_sell_ids( array( $s3 ) );
	$product->set_upsell_ids( array( $s2, $s3 ) );
	$product->save();
	foreach ( array( $s1, $var ) as $id ) {
		devorba_woo_trio( $id );
	}
	return array( $var, $s1, devorba_test_woo_variation_by( $var, 'mic' ) );
}

/**
 * A new request: nothing cached.
 */
function devorba_test_woo_queries_cold(): void {
	wp_cache_flush();
	Pages::flush_memo();
	devorba_test_woo_forget_page_type();
}

function test_woo_cart_page_batches_translation_rows() {
	list( $var, $s1, $mic ) = devorba_test_woo_queries_catalog();
	$mare = devorba_test_woo_variation_by( $var, 'mare' );
	$more = array();
	foreach ( array( 'Bol', 'Tava' ) as $name ) {
		$more[] = devorba_woo_simple( $name, 'ro' );
		devorba_woo_trio( end( $more ) );
	}
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $s1, 1 );
		WC()->cart->add_to_cart( $var, 1, $mic, array( 'attribute_pa_marime' => 'mic' ) );
		WC()->cart->add_to_cart( $var, 1, $mare, array( 'attribute_pa_marime' => 'mare' ) );
		foreach ( $more as $id ) {
			WC()->cart->add_to_cart( $id, 1 );
		}
		WC()->cart->calculate_totals();
		devorba_test_cart_load( home_url_raw( '/en/cart/' ) );
		devorba_test_woo_queries_cold();
		$queries = devorba_test_woo_translation_queries(
			static function () {
				devorba_test_go( home_url_raw( '/en/cart/' ) );
				devorba_test_cart_load( home_url_raw( '/en/cart/' ) );
				ob_start();
				echo do_shortcode( '[woocommerce_cart]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				ob_end_clean();
			}
		);
		devorba_assert_eq( count( WC()->cart->get_cart_contents() ), 5, 'the en cart has its 5 lines' );
		// Only the page itself, read once by the main query.
		devorba_assert_eq( array_diff( devorba_test_woo_rows_read( $queries ), array( 'post_page:' . wc_get_page_id( 'cart' ) ) ), array(), 'en cart: no query per element (lines, variations, cross-sells, pages)' );
		devorba_assert( count( $queries['group'] ) <= 1, 'en cart: no query per group (got ' . count( $queries['group'] ) . ')' );
		devorba_assert_eq( count( $queries['all'] ), count( array_unique( $queries['all'] ) ), 'en cart: no query repeated' );
		devorba_assert( count( $queries['all'] ) <= 12, 'en cart: a handful of batched queries of the translations table (got ' . count( $queries['all'] ) . ')' );
	} finally {
		devorba_test_cart_end();
		devorba_test_woo_forget_page_type();
	}
}

function test_woo_product_page_batches_translation_rows() {
	list( $var ) = devorba_test_woo_queries_catalog();
	$en          = (int) Translations::translation( 'post_product', $var, 'en' );
	$url         = get_permalink( $en );
	devorba_test_woo_queries_cold();
	try {
		$queries = devorba_test_woo_translation_queries(
			static function () use ( $url ) {
				devorba_test_go( $url );
				ob_start();
				while ( have_posts() ) {
					the_post();
					wc_get_template_part( 'content', 'single-product' );
				}
				ob_end_clean();
			}
		);
		devorba_assert( is_singular( 'product' ), 'the en product page' );
		// At most the product itself, read by the main query (unless an earlier read cached it).
		devorba_assert_eq( array_diff( devorba_test_woo_rows_read( $queries ), array( 'post_product:' . $en ) ), array(), 'en variable product: no query per element (upsells, related, variations, pages), only the product itself' );
		devorba_assert( count( $queries['group'] ) <= 1, 'en variable product: no query per group (got ' . count( $queries['group'] ) . ')' );
		devorba_assert_eq( count( $queries['all'] ), count( array_unique( $queries['all'] ) ), 'en variable product: no query repeated' );
		devorba_assert( count( $queries['all'] ) <= 12, 'en variable product: a handful of batched queries of the translations table (got ' . count( $queries['all'] ) . ')' );
	} finally {
		wp_reset_postdata();
		devorba_test_woo_forget_page_type();
	}
}

function test_woo_cross_sells_primed_on_the_cart_only() {
	list( , $s1 ) = devorba_test_woo_queries_catalog();
	$cross        = array();
	foreach ( wc_get_product( $s1 )->get_cross_sell_ids() as $id ) {
		$cross[] = (int) Translations::translation( 'post_product', (int) $id, 'en' );
	}
	try {
		devorba_test_cart_start( home_url_raw( '/' ) );
		WC()->cart->add_to_cart( $s1, 1 );
		WC()->cart->calculate_totals();
		devorba_test_cart_load( home_url_raw( '/en/' ) );
		devorba_test_woo_queries_cold();
		$queries = devorba_test_woo_translation_queries(
			static function () {
				devorba_test_go( home_url_raw( '/en/' ) );
				devorba_test_cart_load( home_url_raw( '/en/' ) );
			}
		);
		$all = implode( "\n", $queries['all'] );
		foreach ( $cross as $id ) {
			devorba_assert( ! preg_match( '/\b' . $id . '\b/', $all ), 'another page: the cross-sell ' . $id . ' is not loaded' );
		}
		$queries = devorba_test_woo_translation_queries(
			static function () {
				WC()->cart->get_cross_sells();
			}
		);
		devorba_assert( count( $queries['all'] ) <= 1, 'the cart cross-sells: one batched query' );
		foreach ( $cross as $id ) {
			devorba_assert( null !== Translations::row( 'post_product', $id ), 'the cross-sell row ' . $id . ' is cached' );
		}
	} finally {
		devorba_test_cart_end();
		devorba_test_woo_forget_page_type();
	}
}
