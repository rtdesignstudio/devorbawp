<?php
/**
 * Reviews are shared across the translations of a product (spec §5.14): the page of a product
 * shows the reviews of every language of its group, and the average rating and the review count
 * are the group's, on every member, recalculated when a review is approved or deleted.
 */

require_once __DIR__ . '/lib-woo.php';

/**
 * Review of $rating stars on $product_id, approved unless $approved is 0. As on the front
 * (WC_Comments::add_comment_rating), the rating is stored, then WooCommerce recalculates the product.
 */
function devorba_test_review( int $product_id, int $rating, int $approved = 1 ): int {
	$id = (int) wp_insert_comment(
		array(
			'comment_post_ID'      => $product_id,
			'comment_type'         => 'review',
			'comment_approved'     => $approved,
			'comment_content'      => 'Review ' . $rating,
			'comment_author'       => 'Ana',
			'comment_author_email' => 'ana@example.test',
		)
	);
	add_comment_meta( $id, 'rating', $rating, true );
	\WC_Comments::clear_transients( $product_id );
	return $id;
}

/**
 * Rating figures of a product, read fresh.
 */
function devorba_test_ratings( int $product_id ): array {
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $product_id );
	clean_post_cache( $product_id );
	$product = wc_get_product( $product_id );
	return array(
		'average' => $product->get_average_rating(),
		'reviews' => (int) $product->get_review_count(),
		'ratings' => (int) $product->get_rating_count(),
	);
}

/**
 * Reviews shown by the classic product page (comments_template()) for $product_id, in a request for $url.
 *
 * @return int[] Comment ids.
 */
function devorba_test_page_reviews( int $product_id, string $url ): array {
	global $wp_query, $post, $withcomments;
	devorba_test_request( $url );
	$post               = get_post( $product_id );
	$wp_query           = new \WP_Query( array( 'p' => $product_id, 'post_type' => 'product' ) );
	$wp_query->is_single = true;
	$wp_query->post     = $post;
	$withcomments       = true;
	setup_postdata( $post );
	ob_start();
	comments_template();
	ob_end_clean();
	$withcomments = false;
	return array_map( 'intval', wp_list_pluck( (array) $wp_query->comments, 'comment_ID' ) );
}

function test_woo_reviews_shared() {
	list( $ro, $en, $ru ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	$five  = devorba_test_review( $ro, 5 );
	$three = devorba_test_review( $en, 3 );

	$shown = devorba_test_page_reviews( $ru, get_permalink( $ru ) );
	sort( $shown );
	devorba_assert_eq( $shown, array( $five, $three ), 'the ru product page shows the ro and en reviews' );

	foreach ( array( 'ro' => $ro, 'en' => $en, 'ru' => $ru ) as $lang => $id ) {
		$figures = devorba_test_ratings( $id );
		devorba_assert_eq( $figures['average'], '4.00', $lang . ': the average is the group\'s' );
		devorba_assert_eq( $figures['reviews'], 2, $lang . ': the review count is the group\'s' );
		devorba_assert_eq( $figures['ratings'], 2, $lang . ': the rating count is the group\'s' );
	}
	global $wpdb;
	$lookup = $wpdb->get_var( $wpdb->prepare( "SELECT average_rating FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $ru ) );
	devorba_assert_eq( (string) $lookup, '4.00', 'the lookup table holds the group average (sorting by rating)' );
}

function test_woo_review_counts_after_delete() {
	list( $ro, $en, $ru ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	devorba_test_review( $ro, 5 );
	$three = devorba_test_review( $en, 3 );
	wp_delete_comment( $three, true );
	foreach ( array( 'ro' => $ro, 'en' => $en, 'ru' => $ru ) as $lang => $id ) {
		$figures = devorba_test_ratings( $id );
		devorba_assert_eq( $figures['reviews'], 1, $lang . ': 1 review after the en one was deleted' );
		devorba_assert_eq( $figures['average'], '5.00', $lang . ': the average is 5' );
	}
}

function test_woo_review_counts_on_approval() {
	list( $ro, $en, $ru ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	devorba_test_review( $ro, 5 );
	$pending = devorba_test_review( $ru, 1, 0 );
	devorba_assert_eq( devorba_test_ratings( $en )['reviews'], 1, 'a pending review is not counted' );
	wp_set_comment_status( $pending, 'approve' );
	foreach ( array( 'ro' => $ro, 'en' => $en, 'ru' => $ru ) as $lang => $id ) {
		$figures = devorba_test_ratings( $id );
		devorba_assert_eq( $figures['reviews'], 2, $lang . ': the approved review is counted' );
		devorba_assert_eq( $figures['average'], '3.00', $lang . ': average of 5 and 1' );
	}
}

function test_woo_reviews_translation_trashed_or_deleted() {
	list( $ro, $en, $ru ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	devorba_test_review( $ro, 5 );
	devorba_test_review( $en, 3 );
	wp_trash_post( $en );
	if ( 'trash' === get_post_status( $ru ) ) {
		wp_untrash_post( $ru );
	}
	devorba_assert_eq( devorba_test_ratings( $ru )['average'], '5.00', 'the reviews of a trashed translation leave the group figures' );
	wp_untrash_post( $en );
	devorba_assert_eq( devorba_test_ratings( $ru )['average'], '4.00', 'restored, they count again' );
	wp_delete_post( $en, true );
	devorba_assert_eq( devorba_test_ratings( $ro )['reviews'], 1, 'deleted for good, its reviews leave the group figures' );
	devorba_assert_eq( devorba_test_ratings( $ru )['average'], '5.00', 'on every remaining member' );
}

function test_woo_reviews_new_translation_gets_group_figures() {
	devorba_test_langs();
	$ro = devorba_woo_simple( 'Cana', 'ro' );
	devorba_test_review( $ro, 4 );
	$en = devorba_duplicate_post( $ro, 'en' );
	$figures = devorba_test_ratings( (int) $en );
	devorba_assert_eq( $figures['average'], '4.00', 'a new translation starts with the group average' );
	devorba_assert_eq( $figures['reviews'], 1, 'and the group review count' );
}

function test_woo_reviews_rating_fields_owned_by_reviews() {
	devorba_test_langs();
	foreach ( array( '_wc_average_rating', '_wc_review_count', '_wc_rating_count' ) as $key ) {
		devorba_assert_eq( \DeVorba\Core\FieldModes::mode( $key ), 'ignore', $key . ' is not copied by Sync (Reviews writes the group figures)' );
	}
}

function test_woo_reviews_store_api_group() {
	list( $ro, $en, $ru ) = devorba_woo_trio( devorba_woo_simple( 'Cana', 'ro' ) );
	devorba_test_review( $ro, 5 );
	devorba_test_review( $en, 3 );
	devorba_test_request( home_url_raw( '/wp-json/wc/store/v1/products/reviews' ) );
	$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/reviews' );
	$request->set_query_params( array( 'product_id' => (string) $ru ) );
	$response = rest_ensure_response( rest_do_request( $request ) );
	devorba_assert_eq( $response->get_status(), 200, 'the Store API answers' );
	devorba_assert_eq( count( (array) $response->get_data() ), 2, 'the Store API lists the reviews of the whole group for the ru product' );
}

function test_woo_reviews_one_language() {
	devorba_test_langs( array( 'ro' ) );
	$a = devorba_woo_simple( 'Cana', 'ro' );
	$b = devorba_woo_simple( 'Farfurie', 'ro' );
	devorba_test_review( $a, 5 );
	devorba_test_review( $b, 1 );
	devorba_assert_eq( devorba_test_ratings( $a )['average'], '5.00', 'one language: each product keeps its own figures' );
	devorba_assert_eq( count( devorba_test_page_reviews( $a, get_permalink( $a ) ) ), 1, 'one language: the page shows its own reviews' );
}
