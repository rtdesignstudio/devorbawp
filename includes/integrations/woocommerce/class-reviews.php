<?php
/**
 * Reviews shared across the translations of a product (spec §5.14), as in WCML.
 *
 * Each review stays on the product it was written on. On the front:
 * - The review list of a product page shows the reviews of every member of its translation group:
 *   comments_template_query_args (classic template) and pre_get_comments (the Product Reviews
 *   block, the default comment page, any front-end query of one product's comments) turn the
 *   product id into the group's ids. The Store API reviews route (Reviews blocks) gets the group's
 *   ids in its product_id parameter.
 * - The review count, the rating counts and the average are the group's, on every member, so the
 *   stars, the "Reviews (n)" tab, sorting by rating and the rating filter agree in every language.
 *
 * The figures: WooCommerce recalculates a product's own figures and saves the product whenever one
 * of its reviews changes (wp_update_comment_count on approval, unapproval, deletion; the rating
 * added on comment_post; the REST API). Every save of a product of a group goes through
 * before_save(), which replaces those figures with the group's (two queries), and the other
 * members are then saved with the same figures (woocommerce_update_product). wp_update_comment_count
 * also recounts the group after WooCommerce (nothing to write when the save already did it).
 * A new translation gets the group's figures; trashing, restoring or deleting a member recounts
 * the others.
 *
 * _wc_average_rating, _wc_review_count and _wc_rating_count are therefore "ignore" in the
 * WooCommerce config (like the stock, owned by Stock): copied by Sync on a save of the original,
 * the original's figures would race with these writes. The saves made here are not edits of the
 * product: Products and Variations do not sync them (owns_save()).
 * With a single language nothing changes.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Duplicator;
use DeVorba\Core\Sync;

defined( 'ABSPATH' ) || exit;

class Reviews {

	/**
	 * WooCommerce product props holding the figures.
	 */
	const PROPS = array( 'rating_counts', 'average_rating', 'review_count' );

	/**
	 * Recursion guard: true while this class saves the members of a group.
	 *
	 * @var bool
	 */
	private static $running = false;

	/**
	 * Products being saved with only their figures changed: id => true.
	 *
	 * @var array
	 */
	private static $rating_saves = array();

	/**
	 * Group figures to write on the other members once a product is saved: id => [ members, figures ].
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * Other members of products being deleted: id => ids.
	 *
	 * @var array
	 */
	private static $deleting = array();

	public static function init(): void {
		add_filter( 'comments_template_query_args', array( __CLASS__, 'template_query_args' ), 10, 1 );
		add_action( 'pre_get_comments', array( __CLASS__, 'pre_get_comments' ), 10, 1 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'store_api_request' ), 10, 3 );
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'before_save' ), 10, 1 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'after_save' ), PHP_INT_MAX, 1 );
		// After WooCommerce (10), which recalculates and saves the product's own figures.
		add_action( 'wp_update_comment_count', array( __CLASS__, 'recount' ), 20, 1 );
		// After Products (10), which saves the new translation through the CRUD.
		add_action( 'devorba/duplicated', array( __CLASS__, 'on_duplicated' ), 20, 3 );
		add_action( 'trashed_post_comments', array( __CLASS__, 'recount' ), 10, 1 );
		add_action( 'untrashed_post_comments', array( __CLASS__, 'recount' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'before_delete' ), 10, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'after_delete' ), 10, 1 );
	}

	/**
	 * Whether a save of $product_id is a write of the group figures (not an edit to sync).
	 */
	public static function owns_save( int $product_id ): bool {
		return self::$running || isset( self::$rating_saves[ $product_id ] );
	}

	/**
	 * The members of the translation group of a product (itself included), or [] when it has no
	 * other member or the integration is off.
	 *
	 * @return int[]
	 */
	public static function members( int $product_id ): array {
		if ( $product_id <= 0 || ! Module::active() || 'product' !== get_post_type( $product_id ) || ! devorba_is_translatable_post_type( 'product' ) ) {
			return array();
		}
		$ids = array_values( array_map( 'intval', devorba_get_translations( $product_id, 'post_product' ) ) );
		if ( ! in_array( $product_id, $ids, true ) ) {
			$ids[] = $product_id;
		}
		return count( $ids ) > 1 ? $ids : array();
	}

	/* ------------------------------------------------------------ Review lists ------------------------------------------------------------ */

	/**
	 * Comment query vars of one product become those of its whole group.
	 *
	 * @param array $vars
	 * @return array
	 */
	private static function group_vars( array $vars ): array {
		$post_id = isset( $vars['post_id'] ) ? (int) $vars['post_id'] : 0;
		if ( $post_id <= 0 || ! empty( $vars['post__in'] ) ) {
			return $vars;
		}
		$members = self::members( $post_id );
		if ( array() === $members ) {
			return $vars;
		}
		$vars['post_id']  = 0;
		$vars['post__in'] = $members;
		return $vars;
	}

	/**
	 * comments_template_query_args: the reviews of a product page are the group's.
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public static function template_query_args( $args ) {
		return is_array( $args ) ? self::group_vars( $args ) : $args;
	}

	/**
	 * pre_get_comments: a front-end query of one product's comments covers its group.
	 *
	 * @param \WP_Comment_Query $query
	 */
	public static function pre_get_comments( $query ): void {
		if ( ! $query instanceof \WP_Comment_Query || is_admin() || empty( $query->query_vars['post_id'] ) ) {
			return;
		}
		$query->query_vars = self::group_vars( $query->query_vars );
	}

	/**
	 * rest_request_before_callbacks: the Store API reviews of a product are the group's.
	 *
	 * @param mixed            $response
	 * @param mixed            $handler
	 * @param \WP_REST_Request $request
	 * @return mixed The response, unchanged.
	 */
	public static function store_api_request( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || ! preg_match( '#^/wc/store(/v\d+)?/products/reviews/?$#', (string) $request->get_route() ) ) {
			return $response;
		}
		$ids = $request->get_param( 'product_id' );
		if ( empty( $ids ) || ! Module::active() ) {
			return $response;
		}
		$out = array();
		foreach ( wp_parse_id_list( $ids ) as $id ) {
			$members = self::members( (int) $id );
			$out     = array_merge( $out, array() === $members ? array( (int) $id ) : $members );
		}
		$request->set_param( 'product_id', array_values( array_unique( $out ) ) );
		return $response;
	}

	/* ------------------------------------------------------------ Group figures ------------------------------------------------------------ */

	/**
	 * Rating counts, average and review count of the approved reviews of $ids, computed as
	 * WooCommerce does for one product (WC_Comments), in two queries.
	 *
	 * @param int[] $ids
	 * @return array [ rating_counts, average_rating, review_count ]
	 */
	public static function figures( array $ids ): array {
		global $wpdb;

		$ids  = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cm.meta_value, COUNT(*) AS n FROM {$wpdb->commentmeta} cm INNER JOIN {$wpdb->comments} c ON cm.comment_id = c.comment_ID WHERE cm.meta_key = 'rating' AND c.comment_post_ID IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND c.comment_approved = '1' AND cm.meta_value > 0 GROUP BY cm.meta_value", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$ids
			)
		);
		$counts = array();
		$sum    = 0.0;
		$total  = 0;
		foreach ( (array) $rows as $row ) {
			$n                           = absint( $row->n );
			$counts[ $row->meta_value ] = $n;
			$sum                        += (float) $row->meta_value * $n;
			$total                      += $n;
		}
		return array(
			'rating_counts'  => $counts,
			'average_rating' => $total ? number_format( $sum / $total, 2, '.', '' ) : 0,
			'review_count'   => (int) array_sum( \WC_Comments::get_review_counts_for_product_ids( $ids ) ),
		);
	}

	private static function apply_figures( \WC_Product $product, array $figures ): void {
		$product->set_rating_counts( $figures['rating_counts'] );
		$product->set_average_rating( $figures['average_rating'] );
		$product->set_review_count( $figures['review_count'] );
	}

	/**
	 * Save the figures on each of $ids that does not hold them yet.
	 *
	 * @param int[] $ids
	 */
	private static function write( array $ids, array $figures ): void {
		$was           = self::$running;
		self::$running = true;
		try {
			foreach ( $ids as $id ) {
				$product = wc_get_product( (int) $id );
				if ( ! $product instanceof \WC_Product ) {
					continue;
				}
				self::apply_figures( $product, $figures );
				if ( array() !== $product->get_changes() ) {
					$product->save();
				}
			}
		} finally {
			self::$running = $was;
		}
	}

	/**
	 * Recount the group of a product and write the figures on every member.
	 *
	 * @param mixed $product_id
	 */
	public static function recount( $product_id ): void {
		if ( self::$running ) {
			return;
		}
		$members = self::members( (int) $product_id );
		if ( array() !== $members ) {
			self::write( $members, self::figures( $members ) );
		}
	}

	/**
	 * woocommerce_before_product_object_save: a product of a group is saved with the group's
	 * figures, whatever WooCommerce computed for it alone.
	 *
	 * @param mixed $product
	 */
	public static function before_save( $product ): void {
		if ( self::$running || ! $product instanceof \WC_Product || $product->is_type( 'variation' ) || ! $product->get_id() ) {
			return;
		}
		// Copies of the original (sync, duplication, stock) do not change any review.
		if ( Sync::running() || Duplicator::running() || Stock::running() ) {
			return;
		}
		$id      = (int) $product->get_id();
		$members = self::members( $id );
		if ( array() === $members ) {
			return;
		}
		$figures = self::figures( $members );
		self::apply_figures( $product, $figures );
		$changes = array_keys( $product->get_changes() );
		if ( array() !== $changes && array() === array_diff( $changes, self::PROPS ) ) {
			self::$rating_saves[ $id ] = true;
		}
		self::$pending[ $id ] = array( array_diff( $members, array( $id ) ), $figures );
	}

	/**
	 * woocommerce_update_product (last): the other members get the figures the product was saved with.
	 *
	 * @param mixed $product_id
	 */
	public static function after_save( $product_id ): void {
		$product_id = (int) $product_id;
		unset( self::$rating_saves[ $product_id ] );
		if ( ! isset( self::$pending[ $product_id ] ) ) {
			return;
		}
		list( $others, $figures ) = self::$pending[ $product_id ];
		unset( self::$pending[ $product_id ] );
		self::write( $others, $figures );
	}

	/**
	 * devorba/duplicated: a new translation of a product starts with the group's figures.
	 *
	 * @param mixed $new_id
	 * @param mixed $source_id
	 * @param mixed $lang
	 */
	public static function on_duplicated( $new_id, $source_id, $lang ): void {
		self::recount( (int) $new_id );
	}

	/**
	 * before_delete_post: remember the other members of a product deleted for good.
	 *
	 * @param mixed $post_id
	 */
	public static function before_delete( $post_id ): void {
		$post_id = (int) $post_id;
		$members = self::members( $post_id );
		if ( array() !== $members ) {
			self::$deleting[ $post_id ] = array_values( array_diff( $members, array( $post_id ) ) );
		}
	}

	/**
	 * deleted_post: its reviews are gone; the other members are recounted.
	 *
	 * @param mixed $post_id
	 */
	public static function after_delete( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! isset( self::$deleting[ $post_id ] ) ) {
			return;
		}
		$others = self::$deleting[ $post_id ];
		unset( self::$deleting[ $post_id ] );
		if ( array() !== $others && ! self::$running ) {
			self::write( $others, self::figures( $others ) );
		}
	}
}
