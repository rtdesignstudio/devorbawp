<?php
/**
 * I4: front-end hot path budget (settings reads, language rows primed for loops and menus,
 * get_pages without extra SQL).
 */

/**
 * Count reads of the stored settings option while $fn runs.
 */
function devorba_perf_option_reads( callable $fn ): int {
	$reads = 0;
	$count = static function ( $value ) use ( &$reads ) {
		$reads++;
		return $value;
	};
	add_filter( 'option_devorba_settings', $count );
	try {
		$fn();
	} finally {
		remove_filter( 'option_devorba_settings', $count );
	}
	return $reads;
}

/**
 * Count the queries on the translations table while $fn runs.
 */
function devorba_perf_queries( callable $fn ): int {
	$count = 0;
	$table = \DeVorba\Installer::table();
	$spy   = static function ( $sql ) use ( &$count, $table ) {
		if ( false !== strpos( (string) $sql, 'FROM ' . $table ) ) {
			$count++;
		}
		return $sql;
	};
	add_filter( 'query', $spy );
	try {
		$fn();
	} finally {
		remove_filter( 'query', $spy );
	}
	return $count;
}

function test_settings_are_not_reread_per_call() {
	devorba_test_langs();
	$reads = devorba_perf_option_reads(
		static function () {
			for ( $i = 0; $i < 50; $i++ ) {
				\DeVorba\Core\Settings::get();
				devorba_default_language();
			}
		}
	);
	devorba_assert_eq( $reads, 0, 'memoised settings: no option read per call' );
	update_option( 'devorba_settings', array_merge( \DeVorba\Core\Settings::get(), array( 'hreflang' => 0 ) ) );
	devorba_assert_eq( \DeVorba\Core\Settings::get()['hreflang'], 0, 'memo invalidated by an option write' );
	\DeVorba\Core\Settings::update( array_merge( \DeVorba\Core\Settings::get(), array( 'hreflang' => 1 ) ) );
	devorba_assert_eq( \DeVorba\Core\Settings::get()['hreflang'], 1, 'memo invalidated by Settings::update' );
}

function test_front_loop_and_menu_query_budget() {
	devorba_test_langs();
	$posts = array();
	for ( $i = 0; $i < 8; $i++ ) {
		$posts[] = devorba_test_post( array( 'post_title' => 'News ' . $i ), 'en' );
	}
	$pages = array();
	for ( $i = 0; $i < 6; $i++ ) {
		$pages[] = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Page ' . $i ), 'en' );
	}
	devorba_switch_language( 'en' );
	$menu = wp_create_nav_menu( 'Perf menu en' );
	$cat  = wp_insert_term( 'Perf cat', 'category' );
	devorba_switch_language( null );
	foreach ( $pages as $page ) {
		wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $page, 'menu-item-status' => 'publish' ) );
	}
	wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'taxonomy', 'menu-item-object' => 'category', 'menu-item-object-id' => (int) $cat['term_id'], 'menu-item-status' => 'publish' ) );
	wp_cache_flush();

	devorba_test_go( home_url_raw( '/en/' ) );
	$loop = devorba_perf_queries(
		static function () {
			foreach ( $GLOBALS['wp_query']->posts as $post ) {
				get_permalink( $post );
			}
		}
	);
	devorba_assert( count( $GLOBALS['wp_query']->posts ) >= 8, 'setup: the loop has posts' );
	devorba_assert_eq( $loop, 0, 'loop permalinks cost no query (rows primed on the_posts)' );

	$secondary = new WP_Query( array( 'post_type' => 'page', 'posts_per_page' => -1 ) );
	$loop2     = devorba_perf_queries(
		static function () use ( $secondary ) {
			foreach ( $secondary->posts as $post ) {
				get_permalink( $post );
			}
		}
	);
	devorba_assert_eq( $loop2, 0, 'secondary loop permalinks cost no query' );

	wp_cache_flush();
	devorba_test_go( home_url_raw( '/en/' ) );
	$menu_queries = devorba_perf_queries(
		static function () use ( $menu ) {
			wp_nav_menu( array( 'menu' => $menu, 'echo' => false, 'fallback_cb' => false ) );
		}
	);
	$again = devorba_perf_queries(
		static function () use ( $menu ) {
			wp_nav_menu( array( 'menu' => $menu, 'echo' => false, 'fallback_cb' => false ) );
		}
	);
	// Pages, categories, and the menu's own language (is it translated item by item?).
	devorba_assert( $menu_queries <= 3, "menu with 6 page items and 1 category item: one language query per element type ({$menu_queries})" );
	devorba_assert_eq( $again, 0, 'rendering the menu again costs no query' );

	$reads = devorba_perf_option_reads(
		static function () use ( $menu ) {
			foreach ( $GLOBALS['wp_query']->posts as $post ) {
				get_permalink( $post );
			}
			wp_nav_menu( array( 'menu' => $menu, 'echo' => false, 'fallback_cb' => false ) );
			home_url( '/' );
		}
	);
	devorba_assert_eq( $reads, 0, 'rendering reads the settings option zero times' );
}

function test_get_pages_adds_no_query_when_repeated() {
	devorba_test_langs();
	for ( $i = 0; $i < 4; $i++ ) {
		devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'P ' . $i ), 'en' );
	}
	devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Ro' ), 'ro' );
	wp_cache_flush();
	devorba_test_go( home_url_raw( '/en/' ) );
	$first = get_pages();
	$q     = devorba_perf_queries(
		static function () {
			get_pages();
			get_pages( array( 'sort_column' => 'menu_order' ) );
		}
	);
	devorba_assert( count( $first ) >= 4, 'setup: en pages listed' );
	devorba_assert_eq( count( array_filter( $first, static function ( $p ) { return 'Ro' === $p->post_title; } ) ), 0, 'get_pages keeps the current language' );
	devorba_assert( 0 === $q, "repeated get_pages calls add no language query ({$q})" );
}
