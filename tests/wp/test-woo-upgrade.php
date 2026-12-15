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

/**
 * The notice says when the alignment happened (site date and time format, site timezone), so an
 * old one is not taken for a new alignment.
 */
function test_woo_upgrade_notice_says_when() {
	devorba_test_langs();
	devorba_test_woo_upgrade_reset();
	devorba_test_woo_upgrade_group();
	$before = time();
	Installer::migrate( 5 );
	$notice = get_option( Upgrade::NOTICE );
	devorba_assert( is_array( $notice ) && isset( $notice['time'] ) && (int) $notice['time'] >= $before, 'time of the alignment kept' );
	$admin = wp_insert_user( array( 'user_login' => 'zzwhen' . wp_generate_password( 4, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	wp_set_current_user( $admin );
	$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $notice['time'] );
	$html = devorba_test_woo_notices();
	devorba_assert( false !== strpos( $html, esc_html( sprintf( 'DeVorbaWP aligned the stock of your translated products on %s.', $when ) ) ), 'notice says when: ' . $html );
}

/**
 * Each alignment replaces the notice with its own content: an old notice not dismissed does not
 * add to it, and an alignment that changes nothing leaves no notice about stock. The backups of
 * the first alignment are kept (never overwritten).
 */
function test_woo_upgrade_new_alignment_replaces_the_notice() {
	devorba_test_langs();
	devorba_test_woo_upgrade_reset();
	list( $ro, $en, $ru ) = devorba_test_woo_upgrade_group();
	update_option( Upgrade::NOTICE, array( 'stock' => array( 999999 ), 'unmatched' => array(), 'time' => 1000 ), false );
	Installer::migrate( 5 );
	$notice = get_option( Upgrade::NOTICE );
	sort( $notice['stock'] );
	$expected = array( $ro, $ru );
	sort( $expected );
	devorba_assert_eq( $notice['stock'], $expected, 'only the products of this alignment' );
	devorba_assert( (int) $notice['time'] > 1000, 'time of this alignment' );

	// Aligned again (switch off, then on): the stock is already equal, so nothing changes.
	delete_option( Upgrade::ALIGNED );
	devorba_test_woo_raw_stock( $en, 22 );
	Upgrade::queue( array( 'align' ) );
	devorba_assert( '' !== (string) get_option( Upgrade::ALIGNED ), 'aligned again' );
	devorba_assert_eq( Upgrade::notice_lists()['stock'], array(), 'nothing changed: no stock notice' );
}

/**
 * A second alignment (switch off, then on again) keeps the stock from before that alignment, as
 * its notice says: the backups of an earlier alignment are dropped when a run starts from the
 * first item, never when an interrupted run resumes.
 */
function test_woo_upgrade_second_alignment_backs_up_its_own_values() {
	devorba_test_langs();
	devorba_test_woo_upgrade_reset();
	list( $ro, $en, $ru ) = devorba_test_woo_upgrade_group();
	Installer::migrate( 5 );
	devorba_assert_eq( get_post_meta( $ro, Upgrade::BACKUP_META, true ), '24', 'first alignment: ro backup' );

	// A sale in en while off: 22 → 20. On again: aligned to 20.
	delete_option( Upgrade::ALIGNED );
	devorba_test_woo_raw_stock( $en, 20 );
	Upgrade::queue( array( 'align' ) );
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro ), 20, 'aligned again' );
	devorba_assert_eq( get_post_meta( $ro, Upgrade::BACKUP_META, true ), '22', 'ro: the value before the second alignment' );
	devorba_assert_eq( get_post_meta( $ru, Upgrade::BACKUP_META, true ), '22', 'ru: the value before the second alignment' );
	devorba_assert_eq( get_post_meta( $en, Upgrade::BACKUP_META, true ), '', 'en (unchanged) has none' );
	devorba_assert_eq( count( get_post_meta( $ro, Upgrade::BACKUP_META ) ), 1, 'one backup per product' );

	// A resumed run (cursor stored) keeps the backups written before the interruption.
	delete_option( Upgrade::ALIGNED );
	update_option( Upgrade::STATE, array( 'align' => array( 'cursor' => PHP_INT_MAX ) ), false );
	Upgrade::queue( array( 'align' ) );
	devorba_assert_eq( get_post_meta( $ro, Upgrade::BACKUP_META, true ), '22', 'resumed run: backup kept' );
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
	// Only queued inside the option hook (write only); the next run does it.
	Upgrade::run();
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

/**
 * A ro variable product with sizes S and M and its en and ru translations as 0.6.x left them:
 * duplicated without any variation.
 *
 * @return array [ ro, en, ru, ro variation ids ]
 */
function devorba_test_woo_bare_translations( string $name ): array {
	devorba_test_langs();
	$ro    = devorba_woo_variable(
		$name,
		'ro',
		array(
			array( 'attributes' => array( 'Marime' => 'S' ), 'manage_stock' => true, 'stock_quantity' => 10 ),
			array( 'attributes' => array( 'Marime' => 'M' ), 'manage_stock' => true, 'stock_quantity' => 8 ),
		)
	);
	// A copy: remove_all_actions() empties the hook object itself.
	$hooks = isset( $GLOBALS['wp_filter']['devorba/duplicated'] ) ? clone $GLOBALS['wp_filter']['devorba/duplicated'] : null;
	remove_all_actions( 'devorba/duplicated' );
	$en = (int) devorba_duplicate_post( $ro, 'en' );
	$ru = (int) devorba_duplicate_post( $ro, 'ru' );
	if ( null !== $hooks ) {
		$GLOBALS['wp_filter']['devorba/duplicated'] = $hooks;
	}
	foreach ( array( $en, $ru ) as $id ) {
		devorba_assert_eq( get_children( array( 'post_parent' => $id, 'post_type' => 'product_variation', 'fields' => 'ids' ) ), array(), '0.6.x shape: translation without variations' );
	}
	return array( $ro, $en, $ru, array_map( 'intval', wc_get_product( $ro )->get_children() ) );
}

function devorba_test_woo_assert_variations_created( array $set, string $label ): void {
	list( $ro, $en, $ru, $ro_vars ) = $set;
	foreach ( array( 'en' => $en, 'ru' => $ru ) as $lang => $id ) {
		$children = array_map( 'intval', get_children( array( 'post_parent' => $id, 'post_type' => 'product_variation', 'fields' => 'ids' ) ) );
		devorba_assert_eq( count( $children ), 2, "{$label}: {$lang} translation got both variations" );
		foreach ( $ro_vars as $ro_var ) {
			$linked = Translations::translation( 'post_product_variation', $ro_var, $lang );
			devorba_assert( null !== $linked && in_array( (int) $linked, $children, true ), "{$label}: ro variation {$ro_var} linked in {$lang}" );
		}
	}
}

function test_woo_upgrade_creates_missing_variations_without_resync() {
	devorba_test_woo_upgrade_reset();
	$set = devorba_test_woo_bare_translations( 'Zz tricou fara variatii' );
	Installer::migrate( 5 );
	$runs = 0;
	while ( get_option( Upgrade::PENDING ) && $runs < 20 ) {
		Upgrade::run();
		++$runs;
	}
	devorba_assert_eq( get_option( Upgrade::PENDING ), array(), 'queue finished' );
	devorba_test_woo_assert_variations_created( $set, 'upgrade' );
	devorba_assert_eq( get_option( Upgrade::RESYNC_CURSOR, 0 ), 0, 'Resync products not involved' );
	devorba_assert_eq( get_option( Upgrade::STATE, array() ), array(), 'no progress left' );

	// Done once: running the queue again creates nothing more.
	Installer::migrate( 5 );
	devorba_test_woo_assert_variations_created( $set, 'second run' );
}

function test_woo_upgrade_missing_variations_resumable() {
	devorba_test_woo_upgrade_reset();
	$sets   = array( devorba_test_woo_bare_translations( 'Zz unu' ), devorba_test_woo_bare_translations( 'Zz doi' ) );
	$budget = static function () {
		return 0;
	};
	add_filter( 'devorba/woo/upgrade_time_budget', $budget );
	Installer::migrate( 5 );
	devorba_assert( in_array( 'variations', (array) get_option( Upgrade::PENDING ), true ), 'variations still queued after one request' );
	$runs = 1;
	while ( get_option( Upgrade::PENDING ) && $runs < 50 ) {
		Upgrade::run();
		++$runs;
	}
	remove_filter( 'devorba/woo/upgrade_time_budget', $budget );
	devorba_assert( $runs > 2, 'took several requests' );
	foreach ( $sets as $i => $set ) {
		devorba_test_woo_assert_variations_created( $set, "product {$i}" );
	}
}

function test_woo_upgrade_missing_variations_only_for_products_that_need_them() {
	devorba_test_woo_upgrade_reset();
	$bare = devorba_test_woo_bare_translations( 'Zz gol' );
	$ro   = devorba_woo_variable( 'Zz complet', 'ro', array( array( 'attributes' => array( 'Marime' => 'S' ) ) ) );
	devorba_woo_trio( $ro );
	$ids = Upgrade::missing_variations( 0, 100 );
	devorba_assert( in_array( $bare[0], $ids, true ), 'original whose translations miss variations listed' );
	devorba_assert( ! in_array( $ro, $ids, true ), 'original whose translations have them all not listed' );
	devorba_assert( ! in_array( $bare[1], $ids, true ), 'translations never listed' );
}

function test_woo_update_from_070_queues_missing_variations() {
	devorba_test_woo_upgrade_reset();
	update_option( Upgrade::ALIGNED, '0.7.0', false );
	$set = devorba_test_woo_bare_translations( 'Zz din 070' );
	foreach ( array( '0.6.2', '0.7.1', '' ) as $previous ) {
		Upgrade::after_update( $previous );
		devorba_assert( ! in_array( 'variations', (array) get_option( Upgrade::PENDING, array() ), true ), "from '{$previous}': nothing queued" );
	}
	// The update itself, as on the first request after it: only queued (no front-end work).
	update_option( 'devorba_version', '0.7.0' );
	\DeVorba\Plugin::maybe_upgrade();
	devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'variations' ), 'from 0.7.0: variations queued' );
	devorba_assert_eq( count( get_children( array( 'post_parent' => $set[1], 'post_type' => 'product_variation', 'fields' => 'ids' ) ) ), 0, 'not run in the request that queued it' );
	Upgrade::maybe_run(); // WP-CLI request.
	devorba_assert_eq( get_option( Upgrade::PENDING ), array(), 'queue finished' );
	devorba_test_woo_assert_variations_created( $set, 'from 0.7.0' );
}

/**
 * A WPML site (ro, en) with one product group as WooCommerce Multilingual leaves it: the ro
 * variable product (stock 24, one variation) and its en translation (stock 22, no variation).
 *
 * @return array [ ro, en, ro variation ]
 */
function devorba_test_woo_wpml_products(): array {
	require_once __DIR__ . '/../fixtures/wpml/class-seed.php';
	require_once __DIR__ . '/lib-import.php';
	devorba_test_langs( array( 'ro', 'en' ) );
	$ro  = devorba_woo_variable( 'Zz importat', 'ro', array( array( 'attributes' => array( 'Marime' => 'S' ) ) ) );
	$var = (int) wc_get_product( $ro )->get_children()[0];
	$en  = new \WC_Product_Variable();
	$en->set_props( array( 'name' => 'Zz imported', 'status' => 'publish' ) );
	$en->set_attributes( wc_get_product( $ro )->get_attributes() );
	$en = (int) $en->save();
	foreach ( array( $ro => 24, $en => 22 ) as $id => $qty ) {
		update_post_meta( $id, '_manage_stock', 'yes' );
		devorba_test_woo_raw_stock( $id, 0 );
		update_post_meta( $id, '_stock', (string) $qty );
		devorba_test_woo_raw_stock( $id, $qty );
	}
	\DeVorba\Tests\Wpml\Seed::site( array( 'ro', 'en' ), array( 'custom_posts_sync_option' => array( 'post' => '1', 'page' => '1', 'product' => '1' ) ) );
	\DeVorba\Tests\Wpml\Seed::group( 'post_product', array( 'ro' => $ro, 'en' => $en ), 'ro' );
	\DeVorba\Tests\Wpml\Seed::group( 'post_product_variation', array( 'ro' => $var ), 'ro' );
	return array( $ro, $en, $var );
}

function test_woo_wpml_import_queues_the_upgrade_work() {
	devorba_test_woo_upgrade_reset();
	// A fresh install: marked aligned, nothing queued.
	update_option( Upgrade::ALIGNED, DEVORBA_VERSION, false );
	list( $ro, $en, $var ) = devorba_test_woo_wpml_products();
	devorba_impf_steps();
	$http = static function () {
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $http, 10, 3 );
	try {
		$engine = new \DeVorba\Import\Engine();
		$engine->start( array() );
		for ( $i = 0; $i < 500 && empty( $engine->run_batch()['done'] ); $i++ ) {
			continue;
		}
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert( (bool) get_option( \DeVorba\Import\Checks::MIGRATED_OPTION ), 'import finished' );
	devorba_assert_eq( Translations::translation( 'post_product', $ro, 'en' ), $en, 'product group imported' );
	devorba_assert_eq( get_option( Upgrade::ALIGNED, 'no' ), 'no', 'alignment marker reset for the imported groups' );
	$pending = (array) get_option( Upgrade::PENDING, array() );
	foreach ( array( 'link', 'variations', 'align', 'reviews' ) as $task ) {
		devorba_assert( in_array( $task, $pending, true ), "{$task} queued by the import" );
	}

	$runs = 0;
	while ( get_option( Upgrade::PENDING ) && $runs < 20 ) {
		Upgrade::run();
		++$runs;
	}
	devorba_assert_eq( get_option( Upgrade::PENDING ), array(), 'queue finished' );
	$linked = Translations::translation( 'post_product_variation', $var, 'en' );
	devorba_assert( null !== $linked && (int) wp_get_post_parent_id( (int) $linked ) === $en, 'en got the variation' );
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $ro ), 22, 'ro stock aligned to the smallest' );
	devorba_assert_eq( devorba_test_woo_upgrade_stock( $en ), 22, 'en stock kept' );
	devorba_assert_eq( (int) get_post_meta( $ro, Upgrade::BACKUP_META, true ), 24, 'old ro stock kept' );
	devorba_assert( in_array( $ro, Upgrade::notice_lists()['stock'], true ), 'admin notice lists it' );
	devorba_assert_eq( get_option( Upgrade::ALIGNED ), DEVORBA_VERSION, 'aligned again' );
}

function test_woo_after_import_without_woocommerce_leaves_it_to_activation() {
	devorba_test_woo_upgrade_reset();
	update_option( Upgrade::ALIGNED, '0.7.0', false );
	update_option( Upgrade::STATE, array( 'align' => array( 'cursor' => 99 ), 'other' => array( 'cursor' => 1 ) ), false );
	Upgrade::after_import();
	devorba_assert_eq( get_option( Upgrade::ALIGNED, 'no' ), 'no', 'marker reset' );
	devorba_assert_eq( get_option( Upgrade::STATE ), array( 'other' => array( 'cursor' => 1 ) ), 'cursors of the upgrade tasks dropped' );
}

function test_woo_variations_task_waits_for_a_resync() {
	devorba_test_woo_upgrade_reset();
	$set = devorba_test_woo_bare_translations( 'Zz cursa' );
	// Another request is resyncing products.
	$token = Upgrade::lock( 60, Upgrade::RESYNC_LOCK );
	devorba_assert( null !== $token, 'resync lock taken' );
	Installer::migrate( 5 );
	devorba_assert( in_array( 'variations', (array) get_option( Upgrade::PENDING ), true ), 'variations still queued while a resync runs' );
	devorba_assert_eq( count( get_children( array( 'post_parent' => $set[1], 'post_type' => 'product_variation', 'fields' => 'ids' ) ) ), 0, 'nothing created meanwhile' );
	Upgrade::unlock( $token, Upgrade::RESYNC_LOCK );
	Upgrade::run();
	devorba_assert_eq( get_option( Upgrade::PENDING ), array(), 'queue finished after the resync' );
	devorba_test_woo_assert_variations_created( $set, 'after the resync' );
}

function test_woo_resync_busy_while_the_variations_task_runs() {
	devorba_test_woo_upgrade_reset();
	devorba_test_woo_bare_translations( 'Zz cursa doi' );
	$seen  = array();
	$probe = static function () use ( &$seen ) {
		if ( ! $seen ) {
			$seen[] = Upgrade::resync_all( 1 );
		}
	};
	add_action( 'devorba/synced', $probe, 1, 0 );
	try {
		Installer::migrate( 5 );
	} finally {
		remove_action( 'devorba/synced', $probe, 1 );
	}
	devorba_assert( ! empty( $seen ), 'resync tried while the task resynced a product' );
	devorba_assert( ! empty( $seen[0]['busy'] ), 'Resync products answers busy meanwhile' );
	devorba_assert_eq( $seen[0]['done'] ?? null, 0, 'and does nothing' );
}

function test_woo_update_from_070_without_woocommerce_active_queues() {
	devorba_test_woo_upgrade_reset();
	// class_exists( 'WooCommerce' ) is true here; the task must not depend on it.
	$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/integrations/woocommerce/class-upgrade.php' );
	$start  = strpos( $source, 'public static function after_update' );
	$body   = substr( $source, $start, strpos( $source, 'public static function after_import' ) - $start );
	devorba_assert( false === strpos( $body, "class_exists( 'WooCommerce' )" ), 'after_update() does not require WooCommerce to be active' );
	Upgrade::after_update( '0.7.0' );
	devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'variations' ), 'queued; maybe_run() waits until WooCommerce is ready' );
}
