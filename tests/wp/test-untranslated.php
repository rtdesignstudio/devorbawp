<?php
/**
 * 0.9.1 (F1): content that is not translated into the language of the request (WPML parity).
 * Setting `untranslated`: '404' (default, the behaviour of earlier versions) or 'redirect' (301 to
 * the translation in the requested language under its own slug, else to the default-language
 * item; the language home of an untranslated static front page goes to the default home).
 * hreflang and the switcher never announce /L/ as the L version of an untranslated front page.
 */
use DeVorba\Core\Front;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Core\Untranslated;

/**
 * Languages ro (default), en, ru. Pages: "acasa" (static front page, en translation "home"),
 * "contacte" (ro only), "despre" (ro) with its ru translation "o-nas"; category "stiri" (ro only).
 */
function devorba_ut_fixture( string $mode ): array {
	devorba_ut_unhook();
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_test_settings( array( 'untranslated' => $mode ) );
	$f = array(
		'home_ro'  => devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'acasa-ut', 'post_title' => 'Acasa' ), 'ro' ),
		'home_en'  => devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'home-ut', 'post_title' => 'Home' ), 'en' ),
		'contacte' => devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'contacte-ut', 'post_title' => 'Contacte' ), 'ro' ),
		'despre'   => devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre-ut', 'post_title' => 'Despre' ), 'ro' ),
		'o_nas'    => devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'o-nas-ut', 'post_title' => 'O nas' ), 'ru' ),
	);
	Translations::set( 'post_page', $f['home_en'], 'en', (int) Translations::row( 'post_page', $f['home_ro'] )['group_id'], 'ro' );
	Translations::set( 'post_page', $f['o_nas'], 'ru', (int) Translations::row( 'post_page', $f['despre'] )['group_id'], 'ro' );
	devorba_switch_language( 'ro' );
	$term = wp_insert_term( 'Stiri UT', 'category', array( 'slug' => 'stiri-ut' ) );
	devorba_switch_language( null );
	$f['stiri'] = is_wp_error( $term ) ? (int) $term->get_error_data() : (int) $term['term_id'];
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $f['home_ro'] );
	return $f;
}

function devorba_ut_unhook(): void {
	remove_action( 'template_redirect', array( Untranslated::class, 'redirect' ), 1 );
}

function test_untranslated_setting_default_and_sanitize() {
	devorba_assert_eq( Settings::defaults()['untranslated'], '404', 'the default keeps the earlier behaviour (404)' );
	devorba_test_settings( array( 'untranslated' => 'redirect' ) );
	devorba_assert_eq( Settings::get()['untranslated'], 'redirect', 'redirect is stored' );
	devorba_test_settings( array( 'untranslated' => 'elsewhere' ) );
	devorba_assert_eq( Settings::get()['untranslated'], '404', 'an unknown value becomes 404' );
	$stored = get_option( Settings::OPTION );
	unset( $stored['untranslated'] );
	update_option( Settings::OPTION, $stored );
	Settings::flush_cache();
	devorba_assert_eq( Settings::get()['untranslated'], '404', 'settings stored before 0.9.1: 404' );
}

function test_untranslated_page_404_mode_stays_404() {
	devorba_ut_fixture( '404' );
	devorba_test_go( home_url_raw( '/ru/contacte-ut/' ) );
	devorba_assert( is_404(), 'a ro-only page under /ru/ is a 404' );
	devorba_assert_eq( Untranslated::target(), null, 'mode 404: no redirect' );
}

function test_untranslated_page_redirects_to_the_default_language() {
	devorba_ut_fixture( 'redirect' );
	devorba_test_go( home_url_raw( '/ru/contacte-ut/' ) );
	devorba_assert( is_404(), 'setup: a ro-only page under /ru/ is a 404' );
	devorba_assert_eq( Untranslated::target(), home_url_raw( '/contacte-ut/' ), 'redirect mode: to the ro page' );
	devorba_test_go( home_url_raw( '/ru/contacte-ut/?utm_source=x&b=1' ) );
	devorba_assert_eq( Untranslated::target(), home_url_raw( '/contacte-ut/?utm_source=x&b=1' ), 'the query string is kept' );
	devorba_test_go( home_url_raw( '/en/contacte-ut/' ) );
	devorba_assert_eq( Untranslated::target(), home_url_raw( '/contacte-ut/' ), 'en too' );
}

function test_translated_item_under_default_slug_redirects_to_its_translation() {
	devorba_ut_fixture( 'redirect' );
	devorba_test_go( home_url_raw( '/ru/despre-ut/' ) );
	devorba_assert( is_404(), 'setup: the ro slug under /ru/ is a 404' );
	devorba_assert_eq( Untranslated::target(), home_url_raw( '/ru/o-nas-ut/' ), 'to the ru translation, under its own slug' );
	wp_update_post( array( 'ID' => devorba_ut_fixture_ids()['o_nas'], 'post_status' => 'draft' ) );
	devorba_test_go( home_url_raw( '/ru/despre-ut/' ) );
	devorba_assert_eq( Untranslated::target(), home_url_raw( '/despre-ut/' ), 'a draft translation: to the ro page' );
}

/**
 * IDs of the fixture pages by slug (the fixture already ran in this test).
 */
function devorba_ut_fixture_ids(): array {
	$o = get_posts( array( 'post_type' => 'page', 'name' => 'o-nas-ut', 'post_status' => 'any', 'suppress_filters' => true, 'fields' => 'ids' ) );
	return array( 'o_nas' => (int) $o[0] );
}

function test_untranslated_term_archive_redirects() {
	$f = devorba_ut_fixture( 'redirect' );
	wp_insert_post( array( 'post_title' => 'In stiri', 'post_status' => 'publish', 'post_category' => array( $f['stiri'] ) ) );
	devorba_test_go( home_url_raw( '/ru/category/stiri-ut/' ) );
	devorba_assert( is_404(), 'setup: the ro category under /ru/ is a 404' );
	devorba_assert_eq( Untranslated::target(), home_url_raw( '/category/stiri-ut/' ), 'to the ro category archive' );
	devorba_test_settings( array( 'untranslated' => '404' ) );
	devorba_assert_eq( Untranslated::target(), null, 'mode 404: none' );
}

function test_untranslated_nothing_to_redirect_to() {
	devorba_ut_fixture( 'redirect' );
	devorba_test_go( home_url_raw( '/ru/nothing-here-ut/' ) );
	devorba_assert( is_404(), 'setup: 404' );
	devorba_assert_eq( Untranslated::target(), null, 'a path that exists in no language stays a 404' );
	$draft = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'ciorna-ut', 'post_status' => 'draft' ), 'ro' );
	devorba_test_go( home_url_raw( '/ru/ciorna-ut/' ) );
	devorba_assert_eq( Untranslated::target(), null, 'a draft in the default language: no redirect' );
	devorba_test_go( home_url_raw( '/nothing-here-ut/' ) );
	devorba_assert_eq( Untranslated::target(), null, 'a 404 without a language prefix: no redirect' );
	devorba_test_go( home_url_raw( '/ru/contacte-ut/feed/' ) );
	devorba_assert_eq( Untranslated::target(), null, 'feeds are not redirected' );
	devorba_assert( $draft > 0, 'setup: the draft exists' );
}

function test_untranslated_front_page_redirects_language_home() {
	devorba_ut_fixture( 'redirect' );
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert( is_front_page(), 'setup: /ru/ is the front page' );
	devorba_assert_eq( Untranslated::target(), home_url_raw( '/' ), 'no ru front page: /ru/ goes to the default home' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( Untranslated::target(), null, 'en has its front page: no redirect' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( Untranslated::target(), null, 'the default home: no redirect' );

	devorba_test_settings( array( 'untranslated' => '404' ) );
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert_eq( Untranslated::target(), null, 'mode 404: /ru/ is served as before' );

	devorba_test_settings( array( 'untranslated' => 'redirect' ) );
	update_option( 'show_on_front', 'posts' );
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert_eq( Untranslated::target(), null, 'latest posts on the front: /ru/ is a real listing' );
}

function test_untranslated_front_page_not_in_hreflang_or_switcher() {
	foreach ( array( '404', 'redirect' ) as $mode ) {
		devorba_ut_fixture( $mode );
		devorba_test_go( home_url_raw( '/' ) );
		$links = Front::hreflang_links();
		devorba_assert_eq( array_keys( $links ), array( 'ro', 'en', 'x-default' ), "mode {$mode}: the home's hreflang leaves out ru (no ru front page)" );
		devorba_assert_eq( $links['en'], home_url_raw( '/en/' ), "mode {$mode}: en is its home" );
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq( array_keys( Front::hreflang_links() ), array( 'ro', 'en', 'x-default' ), "mode {$mode}: the same on /en/" );
		devorba_assert_eq( array_column( devorba_get_switcher_items( array( 'skip_missing' => true ) ), 'code' ), array( 'ro', 'en' ), "mode {$mode}: the switcher skips ru as for any untranslated page" );
		$by = devorba_switcher_by_code( devorba_get_switcher_items() );
		devorba_assert( $by['ru']['missing'] && ! $by['en']['missing'], "mode {$mode}: ru is missing, en is not" );
		devorba_assert_eq( $by['en']['url'], home_url_raw( '/en/' ), "mode {$mode}: en links to its home" );
	}
	update_option( 'show_on_front', 'posts' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( array_keys( Front::hreflang_links() ), array( 'ro', 'en', 'ru', 'x-default' ), 'latest posts on the front: every language home' );
}

function test_untranslated_redirect_hook_sends_a_301() {
	devorba_ut_fixture( 'redirect' );
	devorba_assert_eq( has_action( 'template_redirect', array( Untranslated::class, 'redirect' ) ), false, 'setup: not hooked' );
	Untranslated::init();
	devorba_assert_eq( has_action( 'template_redirect', array( Untranslated::class, 'redirect' ) ), 1, 'redirect mode: hooked at priority 1' );
	devorba_ut_unhook();
	devorba_test_settings( array( 'untranslated' => '404' ) );
	Untranslated::init();
	devorba_assert_eq( has_action( 'template_redirect', array( Untranslated::class, 'redirect' ) ), false, 'mode 404: nothing hooked' );

	devorba_test_settings( array( 'untranslated' => 'redirect' ) );
	devorba_test_go( home_url_raw( '/ru/contacte-ut/' ) );
	// Only this spy on wp_redirect (other tests leave their own traps on that core hook).
	global $wp_filter;
	$saved = isset( $wp_filter['wp_redirect'] ) ? $wp_filter['wp_redirect'] : null;
	unset( $wp_filter['wp_redirect'] );
	$spy = static function ( $location, $status ) {
		throw new \RuntimeException( $status . ' ' . $location );
	};
	add_filter( 'wp_redirect', $spy, 10, 2 );
	$sent = '';
	try {
		Untranslated::redirect();
	} catch ( \RuntimeException $e ) {
		$sent = $e->getMessage();
	} finally {
		unset( $wp_filter['wp_redirect'] );
		if ( null !== $saved ) {
			$wp_filter['wp_redirect'] = $saved;
		}
	}
	devorba_assert_eq( $sent, '301 ' . home_url_raw( '/contacte-ut/' ), 'a 301 to the ro page' );
}

function test_untranslated_not_for_hidden_languages() {
	devorba_ut_fixture( 'redirect' );
	devorba_test_settings( array( 'hidden_languages' => array( 'ru' ) ) );
	devorba_test_go( home_url_raw( '/ru/contacte-ut/' ) );
	devorba_assert_eq( Untranslated::target(), null, 'a hidden language is left to HiddenLanguages (it redirects visitors itself)' );
}

/**
 * 0.9.1 review: in 404 mode /ru/ shows the ro front page when it has no ru translation; ru is
 * "missing", but the switcher never drops the language being read (themes render it as the current
 * item, the dropdown's button), also with skip_missing.
 */
function test_switcher_keeps_the_current_language_on_an_untranslated_home() {
	devorba_ut_fixture( '404' );
	devorba_test_go( home_url_raw( '/ru/' ) );
	$items = devorba_get_switcher_items( array( 'skip_missing' => true ) );
	devorba_assert_eq( array_column( $items, 'code' ), array( 'ro', 'en', 'ru' ), 'ru stays: it is the current language' );
	$by = devorba_switcher_by_code( $items );
	devorba_assert( $by['ru']['active'], 'and is the active item' );
	devorba_assert_eq( $by['ru']['url'], home_url_raw( '/ru/' ), 'linking to its home' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( array_column( devorba_get_switcher_items( array( 'skip_missing' => true ) ), 'code' ), array( 'ro', 'en' ), 'on /en/ the missing ru is still skipped' );
}

/**
 * 0.9.1 review (F1 gaps): a CPT whose base slug is translated in en (proiect -> project).
 */
function test_untranslated_cpt_single_with_a_translated_base() {
	devorba_ut_fixture( 'redirect' );
	register_post_type( 'proiect', array( 'public' => true, 'label' => 'Proiect', 'has_archive' => true, 'rewrite' => array( 'slug' => 'proiect' ) ) );
	try {
		devorba_test_settings(
			array(
				'post_types' => array_merge( Settings::get()['post_types'], array( 'proiect' => 1 ) ),
				'slugs'      => array(
					'post_type' => array( 'proiect' => array( 'en' => 'project' ) ),
					'taxonomy'  => array(),
				),
			)
		);
		$only = devorba_test_post( array( 'post_type' => 'proiect', 'post_name' => 'doar-ro-ut' ), 'ro' );
		$ro   = devorba_test_post( array( 'post_type' => 'proiect', 'post_name' => 'tradus-ut' ), 'ro' );
		$en   = devorba_test_post( array( 'post_type' => 'proiect', 'post_name' => 'translated-ut' ), 'en' );
		Translations::set( 'post_proiect', $en, 'en', (int) Translations::row( 'post_proiect', $ro )['group_id'], 'ro' );
		devorba_assert_eq( get_permalink( $en ), home_url_raw( '/en/project/translated-ut/' ), 'setup: en permalink uses the translated base' );

		devorba_test_go( home_url_raw( '/en/project/doar-ro-ut/' ) );
		devorba_assert( is_404(), 'setup: a ro-only item under the en base is a 404' );
		devorba_assert_eq( Untranslated::target(), get_permalink( $only ), 'to the ro item, under the ro base' );

		devorba_test_go( home_url_raw( '/en/project/tradus-ut/' ) );
		devorba_assert_eq( Untranslated::target(), home_url_raw( '/en/project/translated-ut/' ), 'the ro slug under the en base: to the en translation' );

		// The default base under the en prefix: /en/proiect/... (the en base is project).
		devorba_test_go( home_url_raw( '/en/proiect/tradus-ut/' ) );
		devorba_assert( is_404(), 'setup: the default base under /en/ is a 404' );
		devorba_assert_eq( Untranslated::target(), home_url_raw( '/en/project/translated-ut/' ), 'the default base and slug: to the en translation' );
		devorba_test_go( home_url_raw( '/en/proiect/doar-ro-ut/' ) );
		devorba_assert_eq( Untranslated::target(), get_permalink( $only ), 'the default base, ro-only item: to the ro item' );
	} finally {
		unregister_post_type( 'proiect' );
	}
}

/**
 * The posts page (page_for_posts) is a page path like any other: under /ru/ without a ru
 * translation it goes to the ro posts page, with one to the ru posts page.
 */
function test_untranslated_posts_page() {
	devorba_ut_fixture( 'redirect' );
	$blog = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'blog-ut', 'post_title' => 'Blog' ), 'ro' );
	update_option( 'page_for_posts', $blog );
	devorba_test_go( home_url_raw( '/ru/blog-ut/' ) );
	devorba_assert( is_404(), 'setup: the ro posts page under /ru/ is a 404' );
	devorba_assert_eq( Untranslated::target(), home_url_raw( '/blog-ut/' ), 'to the ro posts page' );
	$ru = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'blog-ru-ut', 'post_title' => 'Blog RU' ), 'ru' );
	Translations::set( 'post_page', $ru, 'ru', (int) Translations::row( 'post_page', $blog )['group_id'], 'ro' );
	devorba_test_go( home_url_raw( '/ru/blog-ut/' ) );
	devorba_assert_eq( Untranslated::target(), home_url_raw( '/ru/blog-ru-ut/' ), 'translated: to the ru posts page' );
	devorba_test_go( home_url_raw( '/ru/blog-ru-ut/' ) );
	devorba_assert( ! is_404() && Untranslated::target() === null, 'the ru posts page itself is served' );
}

/**
 * Latest posts on the front: /ru/page/2/ is a listing of the ru posts, never redirected.
 */
function test_untranslated_paged_latest_posts_stay() {
	devorba_ut_fixture( 'redirect' );
	update_option( 'show_on_front', 'posts' );
	update_option( 'posts_per_page', 1 );
	devorba_test_post( array( 'post_title' => 'Ru 1', 'post_date' => '2024-01-01 10:00:00' ), 'ru' );
	devorba_test_post( array( 'post_title' => 'Ru 2', 'post_date' => '2024-01-02 10:00:00' ), 'ru' );
	devorba_test_go( home_url_raw( '/ru/page/2/' ) );
	devorba_assert( ! is_404() && is_home() && is_paged(), '/ru/page/2/ is the second page of the listing' );
	devorba_assert_eq( Untranslated::target(), null, 'not redirected' );
}
