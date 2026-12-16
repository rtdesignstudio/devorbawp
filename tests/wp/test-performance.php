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

/**
 * Count every query while $fn runs.
 */
function devorba_perf_all_queries( callable $fn ): int {
	$count = 0;
	$spy   = static function ( $sql ) use ( &$count ) {
		$count++;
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

/**
 * 0.9.0: hidden languages and the term slugs of migrated sites cost nothing where they are not
 * used. Without a hidden language and on a site that was not migrated from WPML, a front page with
 * a loop and a menu shown by theme location makes exactly the queries it made before
 * HiddenLanguages::init() and the WPML compatibility module ran, and none of their hooks is
 * registered.
 */
function test_unused_features_add_no_front_queries() {
	devorba_test_langs();
	devorba_test_settings( array( 'hidden_languages' => array() ) );
	delete_option( \DeVorba\Import\Checks::MIGRATED_OPTION );
	register_nav_menu( 'perf', 'Perf' );
	$posts = array();
	for ( $i = 0; $i < 5; $i++ ) {
		$posts[] = devorba_test_post( array( 'post_title' => 'Unused ' . $i ), 'en' );
	}
	devorba_switch_language( 'en' );
	$menu = wp_create_nav_menu( 'Perf location en' );
	devorba_switch_language( null );
	foreach ( $posts as $post ) {
		wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'post', 'menu-item-object-id' => $post, 'menu-item-status' => 'publish' ) );
	}
	set_theme_mod( 'nav_menu_locations', array( 'perf' => $menu ) );

	$hooks = static function (): array {
		$h = \DeVorba\Core\HiddenLanguages::class;
		$t = \DeVorba\Compat\Wpml\TermSlugs::class;
		return array(
			'template_redirect'                 => has_action( 'template_redirect', array( $h, 'redirect' ) ),
			'devorba/switcher_items'            => has_filter( 'devorba/switcher_items', array( $h, 'filter_switcher_items' ) ),
			'devorba/hreflang_links'            => has_filter( 'devorba/hreflang_links', array( $h, 'filter_hreflang' ) ),
			'wp_sitemaps_posts_query_args'      => has_filter( 'wp_sitemaps_posts_query_args', array( $h, 'exclude_from_sitemap' ) ),
			'wp_sitemaps_taxonomies_query_args' => has_filter( 'wp_sitemaps_taxonomies_query_args', array( $h, 'exclude_from_sitemap' ) ),
			'wp_robots'                         => has_filter( 'wp_robots', array( $h, 'robots' ) ),
			'wp_headers'                        => has_filter( 'wp_headers', array( $h, 'headers' ) ),
			'aioseo_robots_meta'                => has_filter( 'aioseo_robots_meta', array( $h, 'aioseo_robots' ) ),
			'wpseo_robots'                      => has_filter( 'wpseo_robots', array( $h, 'yoast_robots' ) ),
			'rank_math/frontend/robots'         => has_filter( 'rank_math/frontend/robots', array( $h, 'rank_math_robots' ) ),
			'admin_bar_menu'                    => has_action( 'admin_bar_menu', array( $h, 'admin_bar' ) ),
			'wp_footer'                         => has_action( 'wp_footer', array( $h, 'badge' ) ),
			'parse_tax_query'                   => has_action( 'parse_tax_query', array( $t, 'filter_tax_query' ) ),
			'pre_get_terms'                     => has_action( 'pre_get_terms', array( $t, 'filter_term_query' ) ),
			'devorba/translations/changed'      => has_action( 'devorba/translations/changed', array( $t, 'bump' ) ),
		);
	};
	$render = static function (): int {
		wp_cache_flush();
		return devorba_perf_all_queries(
			static function () {
				devorba_test_go( home_url_raw( '/en/' ) );
				foreach ( $GLOBALS['wp_query']->posts as $post ) {
					get_permalink( $post );
					get_the_terms( $post, 'category' );
				}
				$secondary = new WP_Query( array( 'category_name' => 'uncategorized', 'posts_per_page' => 5 ) );
				foreach ( $secondary->posts as $post ) {
					get_permalink( $post );
				}
				get_terms( array( 'taxonomy' => 'category', 'slug' => 'uncategorized', 'hide_empty' => false ) );
				wp_nav_menu( array( 'theme_location' => 'perf', 'echo' => false, 'fallback_cb' => false ) );
			}
		);
	};

	try {
		$before = $render();
		devorba_assert( count( $GLOBALS['wp_query']->posts ) >= 5, 'setup: the loop has posts' );
		// The inits themselves read no option that is not autoloaded (an absent option costs a query).
		wp_cache_flush();
		wp_load_alloptions();
		$init = devorba_perf_all_queries(
			static function () {
				\DeVorba\Core\HiddenLanguages::init();
				\DeVorba\Compat\Wpml\Module::init();
			}
		);
		devorba_assert_eq( $init, 0, 'HiddenLanguages::init() and Module::init() make no query' );
		foreach ( $hooks() as $hook => $registered ) {
			devorba_assert( false === $registered, "no callback on {$hook} without a hidden language or a migration" );
		}
		$after = $render();
		devorba_assert_eq( $after, $before, "same queries after HiddenLanguages::init() and Module::init() ({$before} / {$after})" );
		devorba_assert_eq( $render(), $before, 'and again' );
	} finally {
		set_theme_mod( 'nav_menu_locations', array() );
		unregister_nav_menu( 'perf' );
	}
}

/**
 * 0.9.1 (F1): with untranslated content redirected, the template_redirect callback makes no query
 * on a normal 200 request (a page, a listing, a translated static front page): the lookup runs only
 * on a 404 under a language prefix.
 */
function test_untranslated_redirect_adds_no_query_on_normal_requests() {
	devorba_test_langs();
	devorba_test_settings( array( 'untranslated' => 'redirect' ) );
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'perf-acasa', 'post_title' => 'Acasa' ), 'ro' );
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'perf-home', 'post_title' => 'Home' ), 'en' );
	\DeVorba\Core\Translations::set( 'post_page', $en, 'en', (int) \DeVorba\Core\Translations::row( 'post_page', $ro )['group_id'], 'ro' );
	devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'perf-about', 'post_title' => 'About' ), 'en' );
	foreach ( array( '/en/perf-about/', '/en/' ) as $path ) {
		devorba_test_go( home_url_raw( $path ) );
		devorba_assert( ! is_404(), "setup: {$path} answers" );
		$q = devorba_perf_all_queries(
			static function () {
				\DeVorba\Core\Untranslated::target();
			}
		);
		devorba_assert_eq( $q, 0, "no query on {$path} (latest posts)" );
	}
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $ro );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert( is_front_page() && get_queried_object_id() === $en, 'setup: /en/ is the translated front page' );
	$q = devorba_perf_all_queries(
		static function () {
			devorba_assert_eq( \DeVorba\Core\Untranslated::target(), null, 'translated: no redirect' );
		}
	);
	devorba_assert_eq( $q, 0, 'no query on a translated static front page' );
}
