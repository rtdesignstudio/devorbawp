<?php
/**
 * WooCommerce: the update from 0.6.x (spec §6). Stock aligned once to the smallest stock of each
 * translation group (old values kept in _devorba_stock_before_align, one admin notice), the
 * products resynced from their originals (variations, lookup) by Upgrade::resync_all().
 */

use DeVorba\Core\Translations;
use DeVorba\Installer;
use DeVorba\Integrations\Woocommerce\Upgrade;

require_once __DIR__ . '/lib-woo.php';
require_once __DIR__ . '/test-admin.php';

/**
 * A ro product with stock 24 and its en (22) and ru (23) translations, as 0.6.x left them: each
 * translation sold from its own counter. The stock is written as meta, Stock not listening.
 *
 * @return int[] [ ro, en, ru ]
 */
function devorba_test_woo_upgrade_group(): array {
	$ro  = devorba_woo_simple( 'Cana veche', 'ro', array( 'manage_stock' => true, 'stock_quantity' => 24 ) );
	$ids = devorba_woo_trio( $ro );
	devorba_test_woo_raw_stock( $ids[1], 22 );
	devorba_test_woo_raw_stock( $ids[2], 23 );
	devorba_test_woo_raw_stock( $ro, 24 );
	return $ids;
}

/**
 * Write the _stock meta of a product straight to the database (no meta hooks: Stock would copy it).
 */
function devorba_test_woo_raw_stock( int $id, int $qty ): void {
	global $wpdb;
	$wpdb->update( $wpdb->postmeta, array( 'meta_value' => (string) $qty ), array( 'post_id' => $id, 'meta_key' => '_stock' ) );
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
	wp_cache_delete( $id, 'post_meta' );
}

function devorba_test_woo_upgrade_stock( int $id ): ?int {
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
	wp_cache_delete( $id, 'post_meta' );
	$qty = wc_get_product( $id )->get_stock_quantity( 'edit' );
	return null === $qty ? null : (int) $qty;
}

/**
 * Forget any earlier upgrade: not aligned, no notice, nothing queued or in progress.
 */
function devorba_test_woo_upgrade_reset(): void {
	foreach ( array( Upgrade::ALIGNED, Upgrade::NOTICE, Upgrade::PENDING, Upgrade::STATE, Upgrade::RESYNC_CURSOR, Upgrade::RESYNC_ITEM, Upgrade::LOCK ) as $option ) {
		delete_option( $option );
	}
}

/**
 * The HTML of the stock alignment notice (hooked to admin_notices).
 */
function devorba_test_woo_notices(): string {
	// WooCommerce's own notices need a screen: only ours is printed.
	devorba_assert( false !== has_action( 'admin_notices', array( Upgrade::class, 'notice' ) ), 'notice hooked to admin_notices' );
	ob_start();
	Upgrade::notice();
	return (string) ob_get_clean();
}

function test_woo_upgrade_aligns_min_stock() {
	devorba_test_langs();
	devorba_test_woo_upgrade_reset();
	list( $ro, $en, $ru ) = devorba_test_woo_upgrade_group();
	$before = array( $ro => 24, $en => 22, $ru => 23 );
	foreach ( $before as $id => $qty ) {
		devorba_assert_eq( devorba_test_woo_upgrade_stock( $id ), $qty, "0.6.x stock of {$id}" );
	}

	Installer::migrate( 5 );

	foreach ( array( $ro, $en, $ru ) as $id ) {
		devorba_assert_eq( devorba_test_woo_upgrade_stock( $id ), 22, "stock of {$id} aligned to the smallest" );
	}
	devorba_assert_eq( get_post_meta( $ro, '_devorba_stock_before_align', true ), '24', 'ro keeps its old stock' );
	devorba_assert_eq( get_post_meta( $ru, '_devorba_stock_before_align', true ), '23', 'ru keeps its old stock' );
	devorba_assert_eq( get_post_meta( $en, '_devorba_stock_before_align', true ), '', 'en (unchanged) gets no backup' );
	devorba_assert_eq( get_option( Upgrade::ALIGNED ), DEVORBA_VERSION, 'alignment marked done' );

	$admin = wp_insert_user( array( 'user_login' => 'zzalign' . wp_generate_password( 4, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	wp_set_current_user( $admin );
	$html = devorba_test_woo_notices();
	devorba_assert_eq( substr_count( $html, 'devorba-woo-stock-aligned' ), 1, 'one admin notice' );
	devorba_assert( 1 === preg_match( '/post\.php\?post=' . $ro . '&(amp;|#038;)action=edit/', $html ), 'notice links the changed products' );
	devorba_assert( 0 === preg_match( '/post\.php\?post=' . $en . '&(amp;|#038;)action=edit/', $html ), 'not the unchanged ones' );

	Upgrade::dismiss_notice( false );
	devorba_assert_eq( substr_count( devorba_test_woo_notices(), 'devorba-woo-stock-aligned' ), 0, 'dismissed' );
}

function test_woo_upgrade_align_result_shape() {
	devorba_test_langs();
	list( $ro, $en, $ru ) = devorba_test_woo_upgrade_group();
	$result = Upgrade::align_stock();
	devorba_assert_eq( $result['groups'], 1, 'one group aligned' );
	devorba_assert_eq( $result['changed'], array( $ro => array( 24, 22 ), $ru => array( 23, 22 ) ), 'changed: id => [ before, after ]' );
}

function test_woo_upgrade_runs_once() {
	devorba_test_langs();
	devorba_test_woo_upgrade_reset();
	list( $ro, $en, $ru ) = devorba_test_woo_upgrade_group();
	Installer::migrate( 5 );
	$notice = get_option( Upgrade::NOTICE );

	// Stock that differs again (a later edit by hand, say) is not touched by a second migration.
	devorba_test_woo_raw_stock( $en, 30 );
	Installer::migrate( 5 );
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $en ), 30, 'second migration changes nothing' );
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro ), 22, 'ro left alone' );
	devorba_assert_eq( get_post_meta( $en, '_devorba_stock_before_align', true ), '', 'no new backup' );
	devorba_assert_eq( get_option( Upgrade::NOTICE ), $notice, 'notice unchanged' );
}

function test_woo_upgrade_new_install_marks_aligned() {
	devorba_test_langs();
	devorba_test_woo_upgrade_reset();
	Installer::migrate( 0 );
	devorba_assert_eq( get_option( Upgrade::ALIGNED ), DEVORBA_VERSION, 'a new install has nothing to align' );
}

function test_woo_upgrade_backfills_config_types() {
	devorba_test_langs();
	global $wpdb;
	$id = devorba_woo_simple( 'Fara limba', 'ro' );
	Translations::remove( 'post_product', $id );
	devorba_assert_eq( Translations::row( 'post_product', $id ), null, 'no language row (0.6.x product)' );
	Installer::migrate( 5 );
	$row = Translations::row( 'post_product', $id );
	devorba_assert_eq( null === $row ? null : $row['lang'], 'ro', 'the product got the default language' );
}

function test_woo_upgrade_recounts_reviews() {
	devorba_test_langs();
	list( $ro, $en ) = devorba_woo_trio( devorba_woo_simple( 'Cu recenzii', 'ro' ) );
	$comment = wp_insert_comment( array( 'comment_post_ID' => $en, 'comment_type' => 'review', 'comment_approved' => 1, 'comment_content' => 'Bun', 'comment_author' => 'A' ) );
	add_comment_meta( $comment, 'rating', 4 );
	// 0.6.x: each product counted its own reviews.
	update_post_meta( $ro, '_wc_review_count', 0 );
	update_post_meta( $ro, '_wc_average_rating', 0 );
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $ro );
	Installer::migrate( 5 );
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $ro );
	wp_cache_delete( $ro, 'post_meta' );
	devorba_assert_eq( (int) wc_get_product( $ro )->get_review_count(), 1, 'ro counts the group reviews' );
	devorba_assert_eq( (float) wc_get_product( $ro )->get_average_rating(), 4.0, 'ro has the group rating' );
}

/**
 * A ro variable product and an en translation as 0.6.x duplicated it: post and meta copied,
 * no variations, no lookup row.
 *
 * @return int[] [ ro, en ]
 */
function devorba_test_woo_upgrade_variable(): array {
	devorba_test_langs();
	$ro = devorba_woo_variable(
		'Tricou vechi',
		'ro',
		array(
			array( 'attributes' => array( 'Culoare' => 'Rosu' ), 'regular_price' => '11' ),
			array( 'attributes' => array( 'Culoare' => 'Verde' ), 'regular_price' => '12' ),
		)
	);
	remove_all_actions( 'devorba/duplicated' );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert( is_int( $en ), 'duplicated the 0.6.x way' );
	global $wpdb;
	$wpdb->delete( $wpdb->wc_product_meta_lookup, array( 'product_id' => $en ) );
	return array( $ro, (int) $en );
}

function test_woo_resync_repairs() {
	list( $ro, $en ) = devorba_test_woo_upgrade_variable();
	global $wpdb;
	devorba_assert_eq( count( get_children( array( 'post_parent' => $en, 'post_type' => 'product_variation' ) ) ), 0, 'en has no variations' );
	devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $en ) ), '0', 'en has no lookup row' );

	delete_option( Upgrade::RESYNC_CURSOR );
	$result = Upgrade::resync_all();
	devorba_assert_eq( $result['remaining'], 0, 'nothing left' );
	devorba_assert( $result['done'] >= 1, 'at least the ro product resynced' );

	$variations = get_children( array( 'post_parent' => $en, 'post_type' => 'product_variation' ) );
	devorba_assert_eq( count( $variations ), 2, 'en has the variations' );
	foreach ( array_keys( $variations ) as $variation ) {
		devorba_assert_eq( Translations::row( 'post_product_variation', (int) $variation )['lang'] ?? null, 'en', 'variation in en' );
	}
	devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $en ) ), '1', 'en has its lookup row' );
	devorba_assert_eq( get_option( Upgrade::RESYNC_CURSOR, 'none' ), 'none', 'cursor cleared at the end' );
}

function test_woo_resync_in_batches() {
	devorba_test_langs();
	$ids = array();
	foreach ( array( 'A', 'B', 'C' ) as $name ) {
		$ids[] = devorba_woo_trio( devorba_woo_simple( 'Zz lot ' . $name, 'ro' ) )[0];
	}
	delete_option( Upgrade::RESYNC_CURSOR );
	$total = 0;
	$calls = 0;
	do {
		$result = Upgrade::resync_all( 1 );
		$total += $result['done'];
		++$calls;
	} while ( $result['remaining'] > 0 && $calls < 100 );
	devorba_assert_eq( $result['remaining'], 0, 'finished' );
	devorba_assert( $total >= 3 && $calls === $total, 'one product per call' );
}

function test_woo_upgrade_variation_gets_product_language() {
	devorba_test_langs();
	$en        = devorba_woo_variable( 'Zz en var', 'en', array( array( 'attributes' => array( 'Marime' => 'S' ) ) ) );
	$variation = (int) wc_get_product( $en )->get_children()[0];
	Translations::remove( 'post_product_variation', $variation );
	Installer::migrate( 5 );
	$row = Translations::row( 'post_product_variation', $variation );
	devorba_assert_eq( null === $row ? null : $row['lang'], 'en', 'the variation takes its product language, not the default' );
	devorba_assert_eq( null === $row ? 'x' : $row['source_lang'], null, 'in a group of its own' );
}

function test_woo_upgrade_second_language_backfills() {
	devorba_test_langs( array( 'ro' ) );
	$id = devorba_woo_simple( 'Zz o limba', 'ro' );
	Translations::remove( 'post_product', $id );
	devorba_test_langs( array( 'ro', 'en' ) );
	$row = Translations::row( 'post_product', $id );
	devorba_assert_eq( null === $row ? null : $row['lang'], 'ro', 'one language → two: the product got the default language' );
}

function test_woo_activated_plugin_queues_work() {
	devorba_test_langs();
	devorba_test_woo_upgrade_reset();
	list( $ro, $en ) = devorba_test_woo_upgrade_group();
	$comment = wp_insert_comment( array( 'comment_post_ID' => $en, 'comment_type' => 'review', 'comment_approved' => 1, 'comment_content' => 'Bun', 'comment_author' => 'A' ) );
	add_comment_meta( $comment, 'rating', 5 );
	update_post_meta( $ro, '_wc_review_count', 0 );
	do_action( 'activated_plugin', 'other/other.php' );
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro ), 24, 'another plugin: nothing' );
	do_action( 'activated_plugin', 'woocommerce/woocommerce.php' );
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro ), 22, 'WooCommerce activated: aligned (never aligned before)' );
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $ro );
	wp_cache_delete( $ro, 'post_meta' );
	devorba_assert_eq( (int) wc_get_product( $ro )->get_review_count(), 1, 'and the group reviews recounted' );
	devorba_assert_eq( get_option( Upgrade::PENDING, 'none' ), array(), 'queue emptied' );
}

/**
 * A ro variable product with sizes S and M (stock 10 and 8) and an en translation as 0.6.x left
 * it: duplicated without variations, then variations made by hand on it (en stock 7 and 9, plus
 * one per entry of $extra), each in a group of its own.
 *
 * @param string[] $extra More hand-made sizes on the translation.
 * @return array [ ro, en, ro variations by size, en variations by size ]
 */
function devorba_test_woo_handmade( array $extra = array() ): array {
	devorba_test_langs();
	$ro = devorba_woo_variable(
		'Zz tricou manual',
		'ro',
		array(
			array( 'attributes' => array( 'Marime' => 'S' ), 'manage_stock' => true, 'stock_quantity' => 10 ),
			array( 'attributes' => array( 'Marime' => 'M' ), 'manage_stock' => true, 'stock_quantity' => 8 ),
		)
	);
	$ro_vars = array();
	foreach ( wc_get_product( $ro )->get_children() as $id ) {
		$ro_vars[ wc_get_product( $id )->get_attribute( 'marime' ) ] = (int) $id;
	}
	$hooks = $GLOBALS['wp_filter']['devorba/duplicated'] ?? null;
	remove_all_actions( 'devorba/duplicated' );
	$en = (int) devorba_duplicate_post( $ro, 'en' );
	if ( null !== $hooks ) {
		$GLOBALS['wp_filter']['devorba/duplicated'] = $hooks;
	}
	$product = wc_get_product( $en );
	if ( $extra ) {
		$attributes = $product->get_attributes();
		$attributes['marime']->set_options( array_merge( $attributes['marime']->get_options(), $extra ) );
		$product->set_attributes( $attributes );
		$product->save();
	}
	$en_vars = array();
	foreach ( array_merge( array( 'S' => 7, 'M' => 9 ), array_fill_keys( $extra, 3 ) ) as $size => $qty ) {
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $en );
		$variation->set_props( array( 'status' => 'publish', 'regular_price' => '10', 'manage_stock' => true, 'stock_quantity' => $qty ) );
		$variation->set_attributes( array( 'marime' => $size ) );
		$id = (int) $variation->save();
		Translations::remove( 'post_product_variation', $id );
		$en_vars[ $size ] = $id;
	}
	return array( $ro, $en, $ro_vars, $en_vars );
}

function test_woo_upgrade_links_handmade_variations() {
	devorba_test_woo_upgrade_reset();
	list( $ro, $en, $ro_vars, $en_vars ) = devorba_test_woo_handmade();
	Installer::migrate( 5 );
	Upgrade::resync_all();
	$children = get_children( array( 'post_parent' => $en, 'post_type' => 'product_variation', 'fields' => 'ids' ) );
	devorba_assert_eq( count( $children ), 2, 'exactly two en variations (the hand-made ones, not duplicates)' );
	foreach ( array( 'S' => 7, 'M' => 8 ) as $size => $qty ) {
		devorba_assert_eq( Translations::translation( 'post_product_variation', $ro_vars[ $size ], 'en' ), $en_vars[ $size ], "en {$size} linked to ro {$size}" );
		devorba_assert_eq( devorba_test_woo_upgrade_stock( $en_vars[ $size ] ), $qty, "en {$size} stock aligned" );
		devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro_vars[ $size ] ), $qty, "ro {$size} stock aligned" );
	}
	devorba_assert_eq( Upgrade::notice_lists()['unmatched'], array(), 'nothing unmatched' );
}

function test_woo_first_save_links_handmade_variations() {
	devorba_test_woo_upgrade_reset();
	list( $ro, $en, $ro_vars, $en_vars ) = devorba_test_woo_handmade();
	Installer::migrate( 0 ); // Language rows only.
	$product = wc_get_product( $ro );
	$product->set_short_description( 'Salvat din nou' );
	$product->set_menu_order( 3 );
	$product->save();
	$children = get_children( array( 'post_parent' => $en, 'post_type' => 'product_variation', 'fields' => 'ids' ) );
	devorba_assert_eq( count( $children ), 2, 'a save of the original links instead of duplicating' );
	devorba_assert_eq( Translations::translation( 'post_product_variation', $ro_vars['M'], 'en' ), $en_vars['M'], 'en M linked' );
}

function test_woo_upgrade_unmatched_variation_in_notice() {
	devorba_test_woo_upgrade_reset();
	list( $ro, $en, $ro_vars, $en_vars ) = devorba_test_woo_handmade( array( 'XL' ) );
	Installer::migrate( 5 );
	devorba_assert_eq( Upgrade::notice_lists()['unmatched'], array( $en_vars['XL'] ), 'XL matches no original variation' );
	devorba_assert( null !== get_post( $en_vars['XL'] ), 'and is left alone' );
	$admin = wp_insert_user( array( 'user_login' => 'zzunm' . wp_generate_password( 4, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	wp_set_current_user( $admin );
	devorba_assert( false !== strpos( devorba_test_woo_notices(), 'match no variation of the original' ), 'the notice says so' );
}

function test_woo_upgrade_resumes_after_interruption() {
	devorba_test_woo_upgrade_reset();
	$groups = array( devorba_test_woo_upgrade_group(), devorba_test_woo_upgrade_group() );
	// One item per request.
	$budget = static function () {
		return 0;
	};
	add_filter( 'devorba/woo/upgrade_time_budget', $budget );
	Installer::migrate( 5 );
	devorba_assert_eq( get_option( Upgrade::ALIGNED, 'no' ), 'no', 'not finished after the first request' );
	devorba_assert( in_array( 'align', (array) get_option( Upgrade::PENDING ), true ), 'align still queued' );
	$runs = 1;
	while ( get_option( Upgrade::PENDING ) && $runs < 50 ) {
		Upgrade::run();
		++$runs;
	}
	remove_filter( 'devorba/woo/upgrade_time_budget', $budget );
	devorba_assert( $runs > 2, 'took several requests' );
	devorba_assert_eq( get_option( Upgrade::ALIGNED ), DEVORBA_VERSION, 'finished at last' );
	foreach ( $groups as $ids ) {
		foreach ( $ids as $id ) {
			devorba_assert_eq( devorba_test_woo_upgrade_stock( $id ), 22, "stock of {$id} aligned" );
		}
		devorba_assert( in_array( $ids[0], Upgrade::notice_lists()['stock'], true ), 'each batch added to the notice' );
	}
	devorba_assert_eq( get_option( Upgrade::STATE, array() ), array(), 'no progress left' );
}

function test_woo_upgrade_backup_never_overwritten() {
	devorba_test_woo_upgrade_reset();
	list( $ro, $en ) = devorba_test_woo_upgrade_group();
	Upgrade::align_stock();
	devorba_assert_eq( get_post_meta( $ro, '_devorba_stock_before_align', true ), '24', 'first run: old value kept' );
	// A run repeated after an interruption, the stock having moved meanwhile.
	devorba_test_woo_raw_stock( $ro, 25 );
	Upgrade::align_stock();
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro ), 22, 'aligned again' );
	devorba_assert_eq( get_post_meta( $ro, '_devorba_stock_before_align', false ), array( '24' ), 'the true old value stays, once' );
}

function test_woo_upgrade_skips_item_that_keeps_failing() {
	devorba_test_woo_upgrade_reset();
	list( $ro ) = devorba_test_woo_upgrade_group();
	$group = (int) Translations::row( 'post_product', $ro )['group_id'];
	// Three requests stopped while aligning this group.
	update_option( Upgrade::STATE, array( 'align' => array( 'cursor' => 0, 'item' => $group, 'tries' => Upgrade::MAX_TRIES ) ) );
	update_option( Upgrade::PENDING, array( 'align' ) );
	Upgrade::run();
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro ), 24, 'the group is skipped' );
	devorba_assert_eq( get_option( Upgrade::ALIGNED ), DEVORBA_VERSION, 'the rest finishes' );
}

function test_woo_resync_resumes() {
	devorba_test_woo_upgrade_reset();
	devorba_test_langs();
	foreach ( array( 'A', 'B' ) as $name ) {
		devorba_woo_trio( devorba_woo_simple( 'Zz reluare ' . $name, 'ro' ) );
	}
	$budget = static function () {
		return 0;
	};
	add_filter( 'devorba/woo/upgrade_time_budget', $budget );
	$first = Upgrade::resync_all();
	devorba_assert_eq( $first['done'], 1, 'the time budget stops after one product' );
	devorba_assert( Upgrade::resync_unfinished(), 'unfinished: a cursor is kept' );
	$second = Upgrade::resync_all();
	remove_filter( 'devorba/woo/upgrade_time_budget', $budget );
	devorba_assert_eq( $second['remaining'], $first['remaining'] - 1, 'continues where it stopped' );
}

function test_woo_upgrade_lock_blocks_overlapping_run() {
	devorba_test_woo_upgrade_reset();
	list( $ro ) = devorba_test_woo_upgrade_group();
	$group = (int) Translations::row( 'post_product', $ro )['group_id'];
	$state = array( 'align' => array( 'cursor' => 0, 'item' => $group, 'tries' => 1 ) );
	update_option( Upgrade::STATE, $state );
	update_option( Upgrade::PENDING, array( 'align' ) );

	// Another request holds the lock.
	$token = Upgrade::lock( 60 );
	devorba_assert( null !== $token, 'lock taken' );
	devorba_assert_eq( Upgrade::lock( 60 ), null, 'a second taker is refused' );
	Upgrade::run();
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro ), 24, 'locked: nothing done' );
	wp_cache_delete( Upgrade::STATE, 'options' );
	devorba_assert_eq( get_option( Upgrade::STATE ), $state, 'locked: no try counted' );
	devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'align' ), 'locked: still queued' );
	Upgrade::unlock( $token );

	// A lock left by a request that died expires.
	$stale = Upgrade::lock( -1 );
	devorba_assert( null !== $stale, 'stale lock written' );
	Upgrade::run();
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro ), 22, 'expired lock: the work runs' );
	global $wpdb;
	devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", Upgrade::LOCK ) ), '0', 'lock released' );
}

function test_woo_upgrade_budget_by_request() {
	$seen   = array();
	$filter = static function ( $default ) use ( &$seen ) {
		$seen[] = $default;
		return $default;
	};
	add_filter( 'devorba/woo/upgrade_time_budget', $filter );
	devorba_test_woo_upgrade_reset();
	Upgrade::run();
	remove_filter( 'devorba/woo/upgrade_time_budget', $filter );
	devorba_assert_eq( $seen, array( Upgrade::TIME_BUDGET ), 'WP-CLI: the long budget' );
	devorba_assert( Upgrade::TIME_BUDGET_ADMIN < Upgrade::TIME_BUDGET, 'admin requests get a shorter one' );
}

function test_woo_align_notes_group_before_writing() {
	devorba_test_woo_upgrade_reset();
	list( $ro, $en, $ru ) = devorba_test_woo_upgrade_group();
	$group = (int) Translations::row( 'post_product', $ro )['group_id'];
	// The request dies during the first stock write.
	$die = static function () {
		throw new \RuntimeException( 'stopped' );
	};
	add_action( 'woocommerce_updated_product_stock', $die, 1 );
	try {
		Upgrade::align_and_note( $group );
	} catch ( \RuntimeException $e ) {
		unset( $e );
	}
	remove_action( 'woocommerce_updated_product_stock', $die, 1 );
	$listed = Upgrade::notice_lists()['stock'];
	sort( $listed );
	$expected = array( $ro, $ru );
	sort( $expected );
	devorba_assert_eq( $listed, $expected, 'the interrupted group is in the notice' );
}

function test_woo_resync_retries_interrupted_product() {
	devorba_test_woo_upgrade_reset();
	devorba_test_langs();
	$ro = devorba_woo_trio( devorba_woo_simple( 'Zz reincercare', 'ro' ) )[0];
	// A request died while resyncing $ro.
	update_option( Upgrade::RESYNC_CURSOR, $ro - 1 );
	update_option( Upgrade::RESYNC_ITEM, array( 'item' => $ro, 'tries' => 1 ) );
	$result = Upgrade::resync_all( 1 );
	devorba_assert_eq( $result['done'], 1, 'retried' );
	// One that failed every time is skipped.
	update_option( Upgrade::RESYNC_CURSOR, $ro - 1 );
	update_option( Upgrade::RESYNC_ITEM, array( 'item' => $ro, 'tries' => Upgrade::MAX_TRIES ) );
	$result = Upgrade::resync_all( 1 );
	devorba_assert_eq( $result['done'], 0, 'skipped after the last try' );
	devorba_assert( (int) get_option( Upgrade::RESYNC_CURSOR, 0 ) >= $ro || 0 === $result['remaining'], 'moved past it' );
}

function test_woo_resync_busy_while_another_runs() {
	devorba_test_woo_upgrade_reset();
	devorba_test_langs();
	$ro = devorba_woo_trio( devorba_woo_simple( 'Zz ocupat', 'ro' ) )[0];
	update_option( Upgrade::RESYNC_CURSOR, $ro - 1 );
	$item = array( 'item' => $ro, 'tries' => 1 );
	update_option( Upgrade::RESYNC_ITEM, $item );

	// Another request (a second tab) is resyncing.
	$token = Upgrade::lock( 60, Upgrade::RESYNC_LOCK );
	devorba_assert( null !== $token, 'resync lock taken' );
	devorba_assert( null !== ( $upgrade = Upgrade::lock( 60 ) ), 'the upgrade lock is a different one' );
	Upgrade::unlock( (string) $upgrade );
	$result = Upgrade::resync_all( 1 );
	devorba_assert( ! empty( $result['busy'] ), 'an overlapping resync answers busy' );
	devorba_assert_eq( $result['done'], 0, 'busy: nothing done' );
	wp_cache_delete( Upgrade::RESYNC_ITEM, 'options' );
	wp_cache_delete( Upgrade::RESYNC_CURSOR, 'options' );
	devorba_assert_eq( get_option( Upgrade::RESYNC_ITEM ), $item, 'busy: no try counted' );
	devorba_assert_eq( (int) get_option( Upgrade::RESYNC_CURSOR ), $ro - 1, 'busy: the cursor stays' );

	// "Start again" while another resync runs does not move its cursor either.
	devorba_admin_user( 'administrator' );
	$request = new \WP_REST_Request( 'POST', '/devorba/v1/woo/resync' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( (string) wp_json_encode( array( 'start' => true ) ) );
	$data = rest_do_request( $request )->get_data();
	devorba_assert( ! empty( $data['busy'] ), 'the route answers busy' );
	wp_cache_delete( Upgrade::RESYNC_CURSOR, 'options' );
	devorba_assert_eq( (int) get_option( Upgrade::RESYNC_CURSOR ), $ro - 1, 'busy: start again leaves the cursor' );
	Upgrade::unlock( $token, Upgrade::RESYNC_LOCK );

	$result = Upgrade::resync_all( 1 );
	devorba_assert( empty( $result['busy'] ), 'free again' );
	devorba_assert_eq( $result['done'], 1, 'the resync runs once the lock is released' );
	global $wpdb;
	devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", Upgrade::RESYNC_LOCK ) ), '0', 'resync lock released' );
}
