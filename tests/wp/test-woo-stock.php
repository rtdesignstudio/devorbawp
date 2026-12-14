<?php
/**
 * WooCommerce stock shared across translations (spec §5.6): a relative change (order paid,
 * cancelled, refunded with restock) is applied as the same atomic delta to every translation,
 * an absolute set (admin, REST) is written to every translation, stock status and total sales
 * follow, variation stock and stock kept on the parent included. Every scenario runs with the
 * WooCommerce order tables (HPOS) on and off.
 */

use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Stock;
use DeVorba\Integrations\Woocommerce\Variations;

require_once __DIR__ . '/lib-woo.php';

/**
 * Run $scenario once with HPOS on and once with it off ($scenario receives a label for messages).
 */
function devorba_test_woo_stock_both( callable $scenario ): void {
	foreach ( array( true, false ) as $hpos ) {
		devorba_woo_hpos( $hpos );
		$scenario( $hpos ? ' (HPOS)' : ' (posts)' );
		// WooCommerce refuses to switch the order storage while orders exist only in one of them.
		foreach ( array( 'shop_order_refund', 'shop_order' ) as $type ) {
			foreach ( wc_get_orders( array( 'limit' => -1, 'type' => $type, 'status' => array_keys( wc_get_order_statuses() ) ) ) as $order ) {
				$order->delete( true );
			}
		}
	}
}

/**
 * Simple product in ro with managed stock $qty, duplicated into en and ru.
 *
 * @return int[] [ ro, en, ru ]
 */
function devorba_test_woo_stocked( int $qty = 24 ): array {
	$ro = devorba_woo_simple( 'Cana', 'ro', array( 'manage_stock' => true, 'stock_quantity' => $qty ) );
	return devorba_woo_trio( $ro );
}

/**
 * Order (pending) for $qty of each product id in $items (id => qty), paid when $pay.
 */
function devorba_test_woo_order( array $items, bool $pay = true ): \WC_Order {
	$order = wc_create_order();
	foreach ( $items as $id => $qty ) {
		$order->add_product( wc_get_product( (int) $id ), (int) $qty );
	}
	$order->calculate_totals();
	$order->save();
	if ( $pay ) {
		$order->payment_complete();
	}
	return wc_get_order( $order->get_id() );
}

/**
 * Stock of each id, read fresh from the database.
 *
 * @param int[] $ids
 * @return array id => stock (int) or null.
 */
function devorba_test_woo_stocks( array $ids ): array {
	$out = array();
	foreach ( $ids as $id ) {
		\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
		wp_cache_delete( (int) $id, 'post_meta' );
		$product    = wc_get_product( (int) $id );
		$qty        = $product ? $product->get_stock_quantity( 'edit' ) : null;
		$out[ $id ] = null === $qty ? null : (int) $qty;
	}
	return $out;
}

/**
 * Expected stocks: every id => $qty.
 */
function devorba_test_woo_all( array $ids, int $qty ): array {
	return array_fill_keys( $ids, $qty );
}

function test_woo_stock_siblings() {
	list( $ro, $en, $ru ) = devorba_test_woo_stocked();
	$siblings             = Stock::siblings( $en );
	sort( $siblings );
	$expected = array( $ro, $ru );
	sort( $expected );
	devorba_assert_eq( $siblings, $expected, 'the siblings of a translation are the other members of its group' );
	devorba_assert_eq( devorba_test_woo_stocks( array( $ro, $en, $ru ) ), devorba_test_woo_all( array( $ro, $en, $ru ), 24 ), 'a duplicated product starts with the original stock' );
}

function test_woo_order_reduces_all_languages() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids = devorba_test_woo_stocked();
			devorba_test_woo_order( array( $ids[1] => 2 ) );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 22 ), 'a paid order of 2 on en leaves 22 in every language' . $label );
		}
	);
}

function test_woo_two_orders_different_languages() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids = devorba_test_woo_stocked();
			devorba_test_woo_order( array( $ids[1] => 2 ) );
			devorba_test_woo_order( array( $ids[2] => 3 ) );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 19 ), '2 on en then 3 on ru leave 19 everywhere' . $label );
		}
	);
}

function test_woo_stock_delta_not_value() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			global $wpdb;
			$ids = devorba_test_woo_stocked();
			// Another order on ru, landed between the read and the write of this one (simulated).
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = meta_value - 3 WHERE post_id = %d AND meta_key = '_stock'", $ids[2] ) );
			devorba_test_woo_order( array( $ids[1] => 2 ) );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), array( $ids[0] => 22, $ids[1] => 22, $ids[2] => 19 ), 'each counter loses the 2 sold, the value is not copied' . $label );
		}
	);
}

function test_woo_stock_managed_later() {
	devorba_test_langs();
	$ro      = devorba_woo_simple( 'Cana', 'ro' );
	$ids     = devorba_woo_trio( $ro );
	$product = wc_get_product( $ro );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( 10 );
	$product->save();
	devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 10 ), 'stock turned on with 10 on the original reaches every language' );
	foreach ( $ids as $id ) {
		devorba_assert( wc_get_product( $id )->managing_stock(), 'product ' . $id . ' manages its stock' );
	}
}

function test_woo_cancel_restores_all() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids   = devorba_test_woo_stocked();
			$order = devorba_test_woo_order( array( $ids[1] => 2 ) );
			$order->update_status( 'cancelled' );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 24 ), 'cancelling the en order gives the 2 back everywhere' . $label );
		}
	);
}

function test_woo_refund_restock() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids   = devorba_test_woo_stocked();
			$order = devorba_test_woo_order( array( $ids[1] => 2 ) );
			$items = $order->get_items();
			$item  = reset( $items );
			$refund = wc_create_refund(
				array(
					'order_id'      => $order->get_id(),
					'amount'        => 10,
					'line_items'    => array( $item->get_id() => array( 'qty' => 1, 'refund_total' => 10 ) ),
					'restock_items' => true,
				)
			);
			devorba_assert( ! is_wp_error( $refund ), 'the refund is created' . $label );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 23 ), 'a refund restocking 1 adds 1 everywhere' . $label );
		}
	);
}

function test_woo_admin_set_absolute() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids     = devorba_test_woo_stocked();
			$product = wc_get_product( $ids[2] );
			$product->set_stock_quantity( 50 );
			$product->save();
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 50 ), 'setting 50 on ru sets 50 everywhere' . $label );
			wc_update_product_stock( $ids[0], 40, 'set' );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 40 ), 'wc_update_product_stock set 40 on ro sets 40 everywhere' . $label );
		}
	);
}

/**
 * pa_marime with the ro terms Mic, Mare and their en translations Small, Large.
 */
function devorba_test_woo_stock_sizes(): void {
	$ro = devorba_woo_attribute_terms( 'pa_marime', array( 'Mic', 'Mare' ), 'ro' );
	$en = devorba_woo_attribute_terms( 'pa_marime', array( 'Small', 'Large' ), 'en' );
	foreach ( array( array( $ro['Mic'], $en['Small'] ), array( $ro['Mare'], $en['Large'] ) ) as $pair ) {
		$row = Translations::row( 'tax_pa_marime', (int) $pair[0]->term_taxonomy_id );
		Translations::set( 'tax_pa_marime', (int) $pair[1]->term_taxonomy_id, 'en', (int) $row['group_id'], 'ro' );
	}
}

/**
 * Variation of $product_id whose pa_marime is $slug.
 */
function devorba_test_woo_variation_by( int $product_id, string $slug ): int {
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $product_id );
	foreach ( wc_get_product( $product_id )->get_children() as $child ) {
		if ( wc_get_product( $child )->get_attribute( 'pa_marime' ) && get_post_meta( $child, 'attribute_pa_marime', true ) === $slug ) {
			return (int) $child;
		}
	}
	throw new \Exception( 'no variation ' . $slug . ' under ' . $product_id );
}

function test_woo_variation_stock() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			devorba_test_langs();
			devorba_test_woo_stock_sizes();
			$ro = devorba_woo_variable(
				'Tricou',
				'ro',
				array(
					array( 'attributes' => array( 'pa_marime' => 'Mic' ), 'manage_stock' => true, 'stock_quantity' => 24 ),
					array( 'attributes' => array( 'pa_marime' => 'Mare' ), 'manage_stock' => true, 'stock_quantity' => 24 ),
				)
			);
			list( , $en, $ru ) = devorba_woo_trio( $ro );
			$mare              = devorba_test_woo_variation_by( $ro, 'mare' );
			$mic               = devorba_test_woo_variation_by( $ro, 'mic' );
			$large             = devorba_test_woo_variation_by( $en, 'large' );
			$ru_mare           = Variations::translated_variation( $mare, 'ru' );
			devorba_assert_eq( Variations::translated_variation( $mare, 'en' ), $large, 'Large is the en translation of Mare' . $label );
			devorba_assert( null !== $ru_mare && $ru_mare !== $mare, 'Mare has a ru translation' . $label );

			devorba_test_woo_order( array( $large => 2 ) );
			devorba_assert_eq( devorba_test_woo_stocks( array( $mare, $large, $ru_mare ) ), devorba_test_woo_all( array( $mare, $large, $ru_mare ), 22 ), 'an order of 2 Large on en reduces Mare in ro and ru' . $label );
			devorba_assert_eq( devorba_test_woo_stocks( array( $mic ) ), array( $mic => 24 ), 'the other variation keeps its stock' . $label );

			$variation = wc_get_product( $ru_mare );
			$variation->set_stock_quantity( 30 );
			$variation->save();
			devorba_assert_eq( devorba_test_woo_stocks( array( $mare, $large, $ru_mare ) ), devorba_test_woo_all( array( $mare, $large, $ru_mare ), 30 ), 'setting a ru variation stock sets it on the ro and en variations' . $label );
		}
	);
}

function test_woo_parent_managed_stock() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			devorba_test_langs();
			devorba_test_woo_stock_sizes();
			$ro      = devorba_woo_variable(
				'Tricou',
				'ro',
				array(
					array( 'attributes' => array( 'pa_marime' => 'Mic' ) ),
					array( 'attributes' => array( 'pa_marime' => 'Mare' ) ),
				)
			);
			$product = wc_get_product( $ro );
			$product->set_manage_stock( true );
			$product->set_stock_quantity( 24 );
			$product->save();
			$ids   = devorba_woo_trio( $ro );
			$large = devorba_test_woo_variation_by( $ids[1], 'large' );
			devorba_assert_eq( wc_get_product( $large )->get_stock_managed_by_id(), $ids[1], 'the en variation stock is kept on its parent' . $label );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 24 ), 'the parents start at 24' . $label );

			devorba_test_woo_order( array( $large => 2 ) );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 22 ), 'an order on an en variation reduces the ro, en and ru parents' . $label );
		}
	);
}

function test_woo_stock_status_and_total_sales() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids = devorba_test_woo_stocked( 2 );
			devorba_test_woo_order( array( $ids[1] => 2 ) );
			foreach ( $ids as $id ) {
				\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
				wp_cache_delete( $id, 'post_meta' );
				$product = wc_get_product( $id );
				devorba_assert_eq( $product->get_stock_status(), 'outofstock', 'product ' . $id . ' is out of stock' . $label );
				devorba_assert_eq( (int) $product->get_total_sales(), 2, 'product ' . $id . ' counts the 2 sold' . $label );
			}
		}
	);
}

function test_woo_stock_status_unmanaged() {
	devorba_test_langs();
	$ro      = devorba_woo_simple( 'Cana', 'ro' );
	$ids     = devorba_woo_trio( $ro );
	$product = wc_get_product( $ids[1] );
	$product->set_stock_status( 'outofstock' );
	$product->save();
	foreach ( $ids as $id ) {
		\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
		devorba_assert_eq( wc_get_product( $id )->get_stock_status(), 'outofstock', 'a stock status set by hand reaches product ' . $id );
	}
}

function test_woo_stock_no_recursion() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids    = devorba_test_woo_stocked();
			$writes = array();
			$count  = static function ( $product ) use ( &$writes ): void {
				$id            = $product instanceof \WC_Product ? $product->get_id() : (int) $product;
				$writes[ $id ] = ( isset( $writes[ $id ] ) ? $writes[ $id ] : 0 ) + 1;
			};
			$sql = array();
			$query = static function ( $id ) use ( &$sql ): void {
				$sql[ (int) $id ] = ( isset( $sql[ (int) $id ] ) ? $sql[ (int) $id ] : 0 ) + 1;
			};
			add_action( 'woocommerce_product_set_stock', $count );
			add_action( 'woocommerce_updated_product_stock', $query );
			devorba_test_woo_order( array( $ids[1] => 2 ) );
			remove_action( 'woocommerce_product_set_stock', $count );
			remove_action( 'woocommerce_updated_product_stock', $query );
			ksort( $sql );
			devorba_assert_eq( $sql, devorba_test_woo_all( $ids, 1 ), 'exactly one stock write per product' . $label );
			devorba_assert_eq( array( $ids[0] => $writes[ $ids[0] ], $ids[2] => $writes[ $ids[2] ] ), array( $ids[0] => 1, $ids[2] => 1 ), 'exactly one stock change per sibling' . $label );
		}
	);
}

function test_woo_stock_one_language() {
	devorba_test_langs( array( 'ro' ) );
	$ro = devorba_woo_simple( 'Cana', 'ro', array( 'manage_stock' => true, 'stock_quantity' => 24 ) );
	devorba_assert_eq( Stock::siblings( $ro ), array(), 'no siblings with one language' );
	devorba_test_woo_order( array( $ro => 2 ) );
	devorba_assert_eq( devorba_test_woo_stocks( array( $ro ) ), array( $ro => 22 ), 'WooCommerce alone reduces the stock' );
}

function test_woo_order_on_original_does_not_sync_group() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids = devorba_test_woo_stocked( 2 );
			// The order comes in a later request: nothing recorded while the products were made.
			\DeVorba\Core\Sync::reset();
			$synced = 0;
			$cb     = static function () use ( &$synced ): void {
				$synced++;
			};
			add_action( 'devorba/synced', $cb );
			// Sells out the original: stock, stock status and total sales change (all ignore-mode).
			devorba_test_woo_order( array( $ids[0] => 2 ) );
			wp_update_post( array( 'ID' => $ids[0] ) );
			remove_action( 'devorba/synced', $cb );
			devorba_assert_eq( $synced, 0, 'an order that sells out the original refreshes no translation' . $label );
			\WC_Cache_Helper::invalidate_cache_group( 'product_' . $ids[1] );
			devorba_assert_eq( wc_get_product( $ids[1] )->get_stock_status(), 'outofstock', 'the translation still follows the stock status' . $label );
		}
	);
}

function test_woo_stock_negative_decrease() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids = devorba_test_woo_stocked();
			// WooCommerce runs "meta_value +3" for a decrease of -3: the product goes up.
			wc_update_product_stock( $ids[0], -3, 'decrease' );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 27 ), 'a decrease of -3 adds 3 everywhere' . $label );
			wc_update_product_stock( $ids[1], -2, 'increase' );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 25 ), 'an increase of -2 removes 2 everywhere' . $label );
		}
	);
}

function test_woo_stock_rewritten_query_sign() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			global $wpdb;
			$ids = devorba_test_woo_stocked();
			// Another plugin rewrites the query (no "meta_value +n"): the fallback compares values.
			$rewrite = static function ( $sql, $product_id, $new_stock ) use ( $wpdb ) {
				return $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %f WHERE post_id = %d AND meta_key = '_stock'", $new_stock, $product_id );
			};
			add_filter( 'woocommerce_update_product_stock_query', $rewrite, 10, 3 );
			wc_update_product_stock( $ids[0], -3, 'decrease' );
			remove_filter( 'woocommerce_update_product_stock_query', $rewrite, 10 );
			devorba_assert_eq( devorba_test_woo_stocks( $ids ), devorba_test_woo_all( $ids, 27 ), 'a rewritten decrease of -3 adds 3 everywhere' . $label );
		}
	);
}

function test_woo_stock_missing_row_not_zeroed() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			global $wpdb;
			$ids = devorba_test_woo_stocked();
			// A managed member without a _stock row: WooCommerce first adds it with 0.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock'", $ids[1] ) );
			wp_cache_delete( $ids[1], 'post_meta' );
			\WC_Cache_Helper::invalidate_cache_group( 'product_' . $ids[1] );
			devorba_test_woo_order( array( $ids[1] => 2 ) );
			$stocks = devorba_test_woo_stocks( $ids );
			devorba_assert_eq( array( $stocks[ $ids[0] ], $stocks[ $ids[2] ] ), array( 22, 22 ), 'the siblings get only the 2 sold, not the 0 of the new row' . $label );
			// The CRUD adding a missing row with 0 (not unique) still reaches the siblings.
			delete_post_meta( $ids[0], '_stock' );
			update_post_meta( $ids[0], '_stock', 0 );
			$stocks = devorba_test_woo_stocks( $ids );
			devorba_assert_eq( array( $stocks[ $ids[1] ], $stocks[ $ids[2] ] ), array( 0, 0 ), 'a stock of 0 written by the CRUD still reaches the siblings' . $label );
		}
	);
}

function test_woo_cancel_decreases_total_sales() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids   = devorba_test_woo_stocked();
			$order = devorba_test_woo_order( array( $ids[1] => 2 ) );
			$order->update_status( 'cancelled' );
			foreach ( $ids as $id ) {
				\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
				wp_cache_delete( $id, 'post_meta' );
				devorba_assert_eq( (int) wc_get_product( $id )->get_total_sales(), 0, 'cancelling takes the 2 sold off product ' . $id . $label );
			}
		}
	);
}

function test_woo_cancel_total_sales_stale_flag() {
	devorba_test_woo_stock_both(
		static function ( string $label ): void {
			$ids   = devorba_test_woo_stocked();
			$order = devorba_test_woo_order( array( $ids[1] => 2 ) );
			// The "sales recorded" flag reads stale (an order cache not refreshed) while the
			// listeners of woocommerce_recorded_sales run: the operation must not depend on it.
			$stale_meta  = static function ( $value, $object_id, $meta_key ) {
				return '_recorded_sales' === $meta_key ? array( 'yes' ) : $value;
			};
			$stale_prop  = '__return_true';
			$arm         = static function () use ( $stale_meta, $stale_prop ): void {
				add_filter( 'get_post_metadata', $stale_meta, 10, 3 );
				add_filter( 'woocommerce_order_get_recorded_sales', $stale_prop );
			};
			$disarm      = static function () use ( $stale_meta, $stale_prop ): void {
				remove_filter( 'get_post_metadata', $stale_meta, 10 );
				remove_filter( 'woocommerce_order_get_recorded_sales', $stale_prop );
			};
			add_action( 'woocommerce_recorded_sales', $arm, 1 );
			add_action( 'woocommerce_recorded_sales', $disarm, 99 );
			$order->update_status( 'cancelled' );
			remove_action( 'woocommerce_recorded_sales', $arm, 1 );
			remove_action( 'woocommerce_recorded_sales', $disarm, 99 );
			foreach ( $ids as $id ) {
				\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
				wp_cache_delete( $id, 'post_meta' );
				devorba_assert_eq( (int) wc_get_product( $id )->get_total_sales(), 0, 'cancelling takes the 2 sold off product ' . $id . ' even with a stale flag' . $label );
			}
		}
	);
}
