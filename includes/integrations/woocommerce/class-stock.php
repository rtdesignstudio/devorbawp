<?php
/**
 * Stock shared across the translations of a product (spec §5.6).
 *
 * A product and its translations (a variation and its translated variations) always hold the
 * same stock. Each one keeps its own WooCommerce counter; this class keeps the counters equal,
 * in the same request:
 * - A relative change (order paid, cancelled or failed, refund with restock, order line edited in
 *   the admin, bulk edit "increase by", any code calling wc_update_product_stock() with
 *   'increase'/'decrease') is applied as the SAME atomic delta to every sibling, through
 *   wc_update_product_stock( $sibling, $n, $op ). The value read after the change is never
 *   copied: two orders in two languages at the same time would both start from the same value
 *   and one sale would be lost. With deltas each counter gets every order's n, so they stay equal.
 *   The delta is captured where every one of those paths meets: the woocommerce_update_product_stock_query
 *   filter (inside WC_Product_Data_Store_CPT::update_product_stock(), the single atomic UPDATE), and
 *   applied right after the UPDATE ran (woocommerce_updated_product_stock). The order hooks
 *   (woocommerce_reduce/restore_order_item_stock) are not used: they fire after that same call,
 *   for orders only, and listening to both would apply the delta twice.
 * - An absolute value (wc_update_product_stock( 'set' ); a stock edited in the admin or through
 *   REST, written by the product CRUD as the _stock meta) is written to every sibling.
 * - Stock kept on the parent of a variation: WooCommerce updates the parent
 *   (get_stock_managed_by_id()), so the siblings are the parent's translations.
 * - The stock status follows the stock on its own when the stock is managed (each sibling's save
 *   recomputes it from the same quantity). A status set by hand on a product that does not manage
 *   its stock is written to the siblings that do not manage theirs either.
 * - total_sales gets the same delta as WooCommerce applies to the product of each order line
 *   (woocommerce_recorded_sales, after wc_update_total_sales_counts()).
 * - A new translation starts with the original's stock, stock status and total sales.
 * Hence _stock, _stock_status and total_sales are "ignore" in the WooCommerce config: copied by
 * Sync on a save of the original, they would race with these writes (a status or a sales count
 * read before an order, copied after it). A static guard keeps the writes made here from being
 * propagated again, and the "outofstock" visibility term is not recorded as a change for Sync either.
 * Writes straight to the database, bypassing WooCommerce, are not seen (as in WCML).
 * With a single language nothing changes.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Duplicator;
use DeVorba\Core\Sync;

defined( 'ABSPATH' ) || exit;

class Stock {

	/**
	 * Recursion guard: true while this class writes the siblings.
	 *
	 * @var bool
	 */
	private static $running = false;

	/**
	 * Stock writes about to run, captured from their SQL: product id => [ operation, quantity ].
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * Products whose next added _stock of 0 is WooCommerce making sure a row exists before a
	 * stock write (add_post_meta( $id, '_stock', 0, true ) in update_product_stock()), not a value.
	 *
	 * @var array<int, true>
	 */
	private static $placeholder = array();

	public static function init(): void {
		// Last, so the SQL seen is the one that runs.
		add_filter( 'woocommerce_update_product_stock_query', array( __CLASS__, 'capture' ), PHP_INT_MAX, 4 );
		add_action( 'woocommerce_updated_product_stock', array( __CLASS__, 'on_updated_stock' ), 10, 1 );
		add_filter( 'add_post_metadata', array( __CLASS__, 'on_add_stock_meta' ), 10, 5 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_stock_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_stock_meta' ), 10, 4 );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'on_stock_status' ), 10, 3 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'on_stock_status' ), 10, 3 );
		add_action( 'woocommerce_recorded_sales', array( __CLASS__, 'on_recorded_sales' ), 10, 1 );
		// Before Products (10), which saves the new translation through the CRUD.
		add_action( 'devorba/duplicated', array( __CLASS__, 'on_duplicated' ), 5, 3 );
		add_filter( 'devorba/sync/record_terms', array( __CLASS__, 'skip_stock_visibility' ), 10, 3 );
	}

	/**
	 * devorba/sync/record_terms: the "outofstock" product visibility term follows the stock status,
	 * which this class keeps equal on every sibling; recorded as a change of the original, an
	 * order that sells it out would refresh every translation for nothing.
	 *
	 * @param int[]  $tt_ids
	 * @param int    $post_id
	 * @param string $taxonomy
	 * @return int[]
	 */
	public static function skip_stock_visibility( $tt_ids, $post_id, $taxonomy ) {
		if ( 'product_visibility' !== $taxonomy || ! is_array( $tt_ids ) ) {
			return $tt_ids;
		}
		$term = get_term_by( 'slug', 'outofstock', 'product_visibility' );
		if ( ! $term instanceof \WP_Term ) {
			return $tt_ids;
		}
		return array_values( array_diff( array_map( 'intval', $tt_ids ), array( (int) $term->term_taxonomy_id ) ) );
	}

	/**
	 * Whether this class is writing the siblings (their own stock events are not propagated).
	 */
	public static function running(): bool {
		return self::$running;
	}

	/**
	 * The other members of the translation group of a product or variation (itself excluded).
	 *
	 * @return int[]
	 */
	public static function siblings( int $product_id ): array {
		if ( $product_id <= 0 || ! Module::active() ) {
			return array();
		}
		$post_type = get_post_type( $product_id );
		if ( ! in_array( $post_type, array( 'product', 'product_variation' ), true ) || ! devorba_is_translatable_post_type( $post_type ) ) {
			return array();
		}
		$out = array();
		foreach ( devorba_get_translations( $product_id, 'post_' . $post_type ) as $id ) {
			$id = (int) $id;
			if ( $id > 0 && $id !== $product_id ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Run $callback with the recursion guard on.
	 */
	private static function run( callable $callback ): void {
		$was           = self::$running;
		self::$running = true;
		try {
			$callback();
		} finally {
			self::$running = $was;
		}
	}

	/**
	 * Whether a stock event is a write of ours or of a copy in progress (nothing to propagate).
	 */
	private static function quiet(): bool {
		return self::$running || Sync::running() || Duplicator::running() || ! Module::active();
	}

	/* ------------------------------------------------------------ Relative and absolute writes ------------------------------------------------------------ */

	/**
	 * woocommerce_update_product_stock_query: remember the operation and its quantity. For
	 * increase/decrease the quantity is the one in the atomic UPDATE (meta_value +n / -n), not a
	 * difference of values read around it.
	 *
	 * @param mixed  $sql
	 * @param mixed  $product_id Product holding the stock (the parent when it manages a variation's).
	 * @param mixed  $new_stock  Value WooCommerce expects after the write.
	 * @param mixed  $operation  set, increase or decrease.
	 * @return mixed The SQL, unchanged.
	 */
	public static function capture( $sql, $product_id, $new_stock, $operation ) {
		// The placeholder row was added (or already there) right before this query.
		unset( self::$placeholder[ (int) $product_id ] );
		if ( self::quiet() ) {
			return $sql;
		}
		$operation = (string) $operation;
		if ( 'set' === $operation ) {
			self::$pending[ (int) $product_id ] = array( 'set', (float) $new_stock );
			return $sql;
		}
		if ( ! in_array( $operation, array( 'increase', 'decrease' ), true ) ) {
			return $sql;
		}
		$delta = self::delta( (string) $sql, (int) $product_id, (float) $new_stock );
		if ( null !== $delta && 0.0 !== $delta ) {
			self::$pending[ (int) $product_id ] = array( $delta > 0 ? 'increase' : 'decrease', abs( $delta ) );
		}
		return $sql;
	}

	/**
	 * Signed change of a relative stock UPDATE: the number added to meta_value by WooCommerce's
	 * query. Its sign, not the operation passed in, says which way the stock moves: WooCommerce
	 * builds "meta_value %+f" from quantity * multiplier, so a 'decrease' of -3 runs "+3".
	 * A query rewritten by another plugin falls back to the difference with the stored value.
	 */
	private static function delta( string $sql, int $product_id, float $new_stock ): ?float {
		if ( preg_match( '/meta_value\s*([+-])\s*([0-9]+(?:\.[0-9]+)?)/', $sql, $m ) ) {
			return ( '-' === $m[1] ? -1 : 1 ) * (float) $m[2];
		}
		global $wpdb;
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock'", $product_id ) );
		return null === $current ? null : $new_stock - (float) $current;
	}

	/**
	 * woocommerce_updated_product_stock: the atomic UPDATE ran; the same change goes to the siblings.
	 *
	 * @param mixed $product_id
	 */
	public static function on_updated_stock( $product_id ): void {
		$product_id = (int) $product_id;
		$pending    = isset( self::$pending[ $product_id ] ) ? self::$pending[ $product_id ] : null;
		unset( self::$pending[ $product_id ] );
		if ( null === $pending || self::quiet() ) {
			return;
		}
		list( $operation, $qty ) = $pending;
		if ( 'set' === $operation ) {
			self::set_siblings( $product_id, $qty );
			return;
		}
		$siblings = self::siblings( $product_id );
		if ( ! $siblings ) {
			return;
		}
		self::run(
			static function () use ( $siblings, $qty, $operation ): void {
				foreach ( $siblings as $sibling ) {
					$product = wc_get_product( $sibling );
					if ( $product instanceof \WC_Product ) {
						wc_update_product_stock( $product, $qty, $operation );
					}
				}
			}
		);
	}

	/**
	 * added_post_meta / updated_post_meta: the product CRUD (admin, REST, code calling
	 * set_stock_quantity() then save()) writes the stock as meta, an absolute value.
	 * WooCommerce's own relative writes use SQL and never get here.
	 *
	 * @param mixed $meta_id
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 * @param mixed $meta_value
	 */
	public static function on_stock_meta( $meta_id, $object_id, $meta_key, $meta_value ): void {
		if ( '_stock' !== $meta_key ) {
			return;
		}
		if ( isset( self::$placeholder[ (int) $object_id ] ) ) {
			// WooCommerce's placeholder row, not a stock: the write that follows carries the change.
			unset( self::$placeholder[ (int) $object_id ] );
			return;
		}
		if ( self::quiet() || '' === $meta_value || null === $meta_value || ! is_numeric( $meta_value ) ) {
			return;
		}
		self::set_siblings( (int) $object_id, (float) $meta_value );
	}

	/**
	 * add_post_metadata: WooCommerce's update_product_stock() starts with
	 * add_post_meta( $id, '_stock', 0, true ) so the UPDATE has a row. When the row was missing
	 * that 0 would reach the siblings as an absolute stock before the real delta; it is marked
	 * here and skipped by on_stock_meta(). capture() clears the mark when the row already existed.
	 *
	 * @param mixed $check
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 * @param mixed $meta_value
	 * @param mixed $unique
	 * @return mixed $check, unchanged.
	 */
	public static function on_add_stock_meta( $check, $object_id, $meta_key, $meta_value, $unique ) {
		if ( '_stock' === $meta_key && true === $unique && is_numeric( $meta_value ) && 0.0 === (float) $meta_value ) {
			self::$placeholder[ (int) $object_id ] = true;
		}
		return $check;
	}

	/**
	 * Write the absolute stock $qty to the siblings of $product_id that hold another value.
	 * A sibling that does not manage its stock (yet: the original's "manage stock" reaches it
	 * after its meta) gets the counter written directly, so it is right once it does.
	 */
	private static function set_siblings( int $product_id, float $qty ): void {
		$siblings = self::siblings( $product_id );
		if ( ! $siblings ) {
			return;
		}
		self::run(
			static function () use ( $siblings, $qty ): void {
				global $wpdb;
				foreach ( $siblings as $sibling ) {
					$product = wc_get_product( $sibling );
					if ( ! $product instanceof \WC_Product ) {
						continue;
					}
					$holder  = $product->managing_stock() ? (int) $product->get_stock_managed_by_id() : $sibling;
					$current = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock'", $holder ) );
					if ( null !== $current && '' !== $current && wc_stock_amount( $current ) === wc_stock_amount( $qty ) ) {
						continue;
					}
					if ( $product->managing_stock() ) {
						wc_update_product_stock( $product, $qty, 'set' );
					} else {
						\WC_Data_Store::load( 'product' )->update_product_stock( $sibling, $qty, 'set' );
					}
				}
			}
		);
	}

	/* ------------------------------------------------------------ Stock status and sales ------------------------------------------------------------ */

	/**
	 * woocommerce_(variation_)set_stock_status: a status set by hand on a product that does not
	 * manage its stock reaches the siblings that do not manage theirs. A managed stock (or a
	 * variable product, whose status comes from its variations) needs nothing: each sibling
	 * computes its status from the same quantity.
	 *
	 * @param mixed $product_id
	 * @param mixed $status
	 * @param mixed $product
	 */
	public static function on_stock_status( $product_id, $status, $product = null ): void {
		if ( self::quiet() ) {
			return;
		}
		$product = $product instanceof \WC_Product ? $product : wc_get_product( (int) $product_id );
		if ( ! $product instanceof \WC_Product || $product->managing_stock() || $product->is_type( 'variable' ) ) {
			return;
		}
		$siblings = self::siblings( (int) $product_id );
		if ( ! $siblings ) {
			return;
		}
		self::run(
			static function () use ( $siblings, $status ): void {
				foreach ( $siblings as $sibling ) {
					$target = wc_get_product( $sibling );
					if ( $target instanceof \WC_Product && ! $target->managing_stock() && ! $target->is_type( 'variable' ) && $target->get_stock_status( 'edit' ) !== $status ) {
						$target->set_stock_status( (string) $status );
						$target->save();
					}
				}
			}
		);
	}

	/**
	 * woocommerce_recorded_sales: wc_update_total_sales_counts() added (order paid) or removed
	 * (order cancelled, trashed, deleted) each line's quantity to its product's total_sales, in
	 * one atomic UPDATE each; the siblings get the same.
	 *
	 * @param mixed $order_id
	 */
	public static function on_recorded_sales( $order_id ): void {
		if ( self::quiet() ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		// WooCommerce's own rule (wc_update_total_sales_counts()): a cancelled or trashed order, or
		// one being deleted, had its sales removed; any other had them added. The "sales recorded"
		// flag is not read back: a stale order cache would flip the direction.
		$removed   = in_array( $order->get_status(), array( 'cancelled', 'trash' ), true ) || doing_action( 'woocommerce_before_delete_order' );
		$operation = $removed ? 'decrease' : 'increase';
		$store     = \WC_Data_Store::load( 'product' );
		self::run(
			static function () use ( $order, $operation, $store ): void {
				foreach ( $order->get_items() as $item ) {
					if ( ! $item instanceof \WC_Order_Item_Product || ! $item->get_product_id() ) {
						continue;
					}
					foreach ( self::siblings( (int) $item->get_product_id() ) as $sibling ) {
						$store->update_product_sales( $sibling, absint( $item->get_quantity() ), $operation );
					}
				}
			}
		);
	}

	/* ------------------------------------------------------------ New translations ------------------------------------------------------------ */

	/**
	 * devorba/duplicated: a new translation of a product starts with the original's stock,
	 * stock status and total sales (the fields are "ignore": the copy does not carry them).
	 *
	 * @param mixed $new_id
	 * @param mixed $source_id
	 * @param mixed $lang
	 */
	public static function on_duplicated( $new_id, $source_id, $lang ): void {
		if ( ! Module::active() || 'product' !== get_post_type( (int) $new_id ) ) {
			return;
		}
		\WC_Cache_Helper::invalidate_cache_group( 'product_' . (int) $new_id );
		$source = wc_get_product( (int) $source_id );
		$target = wc_get_product( (int) $new_id );
		if ( ! $source instanceof \WC_Product || ! $target instanceof \WC_Product ) {
			return;
		}
		self::run(
			static function () use ( $source, $target ): void {
				$target->set_stock_quantity( $source->get_stock_quantity( 'edit' ) );
				$target->set_stock_status( $source->get_stock_status( 'edit' ) );
				$target->set_total_sales( $source->get_total_sales( 'edit' ) );
				$target->save();
			}
		);
	}
}
