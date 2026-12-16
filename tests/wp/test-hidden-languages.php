<?php
/**
 * Hidden languages (0.9.0, A): visitors are sent to the default language and never see the hidden
 * one (switcher, hreflang, sitemaps, robots); users who can edit see it, with a label.
 */
use DeVorba\Core\HiddenLanguages;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;

/**
 * Remove every callback HiddenLanguages::init() registers (core hooks are not restored by the runner).
 */
function devorba_hl_unhook(): void {
	$c = HiddenLanguages::class;
	remove_action( 'template_redirect', array( $c, 'redirect' ), 0 );
	remove_filter( 'devorba/switcher_items', array( $c, 'filter_switcher_items' ) );
	remove_filter( 'devorba/hreflang_links', array( $c, 'filter_hreflang' ) );
	remove_filter( 'wp_sitemaps_posts_query_args', array( $c, 'exclude_from_sitemap' ), 20 );
	remove_filter( 'wp_sitemaps_taxonomies_query_args', array( $c, 'exclude_from_sitemap' ), 20 );
	remove_filter( 'wp_robots', array( $c, 'robots' ) );
	remove_filter( 'wp_headers', array( $c, 'headers' ) );
	remove_filter( 'aioseo_robots_meta', array( $c, 'aioseo_robots' ) );
	remove_filter( 'wpseo_robots', array( $c, 'yoast_robots' ) );
	remove_filter( 'rank_math/frontend/robots', array( $c, 'rank_math_robots' ) );
	remove_action( 'admin_bar_menu', array( $c, 'admin_bar' ), 100 );
	remove_action( 'wp_footer', array( $c, 'badge' ) );
}

/**
 * ro (default), en, ru with ru hidden: a page group ro/en/ru, and a page that exists only in ru.
 */
function devorba_hl_fixture(): array {
	devorba_hl_unhook();
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_test_settings( array( 'hidden_languages' => array( 'ru' ) ) );
	\DeVorba\Core\Context::reset();
	HiddenLanguages::init();
	$ro    = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre-hl', 'post_title' => 'Despre' ), 'ro' );
	$group = (int) Translations::row( 'post_page', $ro )['group_id'];
	$en    = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'about-hl', 'post_title' => 'About' ), 'en' );
	Translations::set( 'post_page', $en, 'en', $group, 'ro' );
	$ru = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'o-nas-hl', 'post_title' => 'O nas' ), 'ru' );
	Translations::set( 'post_page', $ru, 'ru', $group, 'ro' );
	$only = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'tolko-hl', 'post_title' => 'Tolko' ), 'ru' );
	return array(
		'ro'   => $ro,
		'en'   => $en,
		'ru'   => $ru,
		'only' => $only,
	);
}

function devorba_hl_editor(): int {
	$id = (int) wp_insert_user( array( 'user_login' => 'hl' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
	wp_set_current_user( $id );
	return $id;
}

function test_hidden_setting_sanitized() {
	$out = Settings::sanitize(
		array(
			'languages'        => array( 'ro', 'en', 'ru' ),
			'default_language' => 'ro',
			'hidden_languages' => array( 'ru', 'ro', 'xx', 'ru' ),
		)
	);
	devorba_assert_eq( $out['hidden_languages'], array( 'ru' ), 'only active, non-default, unique codes' );
	$out = Settings::sanitize(
		array(
			'languages'        => array( 'ro', 'en' ),
			'default_language' => 'ro',
			'hidden_languages' => array( 'ru' ),
		)
	);
	devorba_assert_eq( $out['hidden_languages'], array(), 'an inactive language is not hidden' );
	$out = Settings::sanitize(
		array(
			'languages'        => array( 'ro', 'en', 'ru' ),
			'default_language' => 'ro',
			'hidden_languages' => array( 'ru', 'en' ),
		)
	);
	devorba_assert_eq( $out['hidden_languages'], array( 'en', 'ru' ), 'in the order of the languages' );
	devorba_assert_eq( Settings::defaults()['hidden_languages'], array(), 'none hidden by default' );
}

function test_default_language_is_never_hidden() {
	$out = Settings::sanitize(
		array(
			'languages'        => array( 'ro', 'en', 'ru' ),
			'default_language' => 'ru',
			'hidden_languages' => array( 'ru' ),
		)
	);
	devorba_assert_eq( $out['hidden_languages'], array(), 'the default language is never hidden' );
}

function test_no_hidden_languages_registers_no_hooks() {
	devorba_hl_unhook();
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	HiddenLanguages::init();
	devorba_assert_eq( has_action( 'template_redirect', array( HiddenLanguages::class, 'redirect' ) ), false, 'no redirect hook' );
	devorba_assert_eq( has_filter( 'devorba/hreflang_links', array( HiddenLanguages::class, 'filter_hreflang' ) ), false, 'no hreflang hook' );
	devorba_assert_eq( has_filter( 'wp_robots', array( HiddenLanguages::class, 'robots' ) ), false, 'no robots hook' );
	devorba_assert_eq( has_filter( 'wp_headers', array( HiddenLanguages::class, 'headers' ) ), false, 'no headers hook' );
	devorba_assert_eq( has_filter( 'wpseo_robots', array( HiddenLanguages::class, 'yoast_robots' ) ), false, 'no SEO plugin hook' );
	devorba_assert_eq( HiddenLanguages::codes(), array(), 'no hidden codes' );
}

function test_init_registers_hooks_once() {
	devorba_hl_fixture();
	HiddenLanguages::init();
	devorba_assert_eq( has_action( 'template_redirect', array( HiddenLanguages::class, 'redirect' ) ), 0, 'redirect at priority 0' );
	devorba_assert_eq( has_filter( 'wp_sitemaps_posts_query_args', array( HiddenLanguages::class, 'exclude_from_sitemap' ) ), 20, 'sitemap args at priority 20' );
	devorba_assert( HiddenLanguages::is_hidden( 'ru' ) && ! HiddenLanguages::is_hidden( 'en' ), 'is_hidden' );
	devorba_hl_unhook();
}

function test_visitor_redirected_to_default_translation() {
	$f = devorba_hl_fixture();
	devorba_test_go( home_url_raw( '/ru/o-nas-hl/' ) );
	devorba_assert_eq( devorba_current_language(), 'ru', 'the request is in ru' );
	devorba_assert( HiddenLanguages::should_redirect(), 'a visitor is redirected' );
	devorba_assert_eq( HiddenLanguages::redirect_target(), get_permalink( $f['ro'] ), 'to the default-language translation' );
	devorba_test_go( home_url_raw( '/en/about-hl/' ) );
	devorba_assert( ! HiddenLanguages::should_redirect(), 'a visible language is not redirected' );
	devorba_test_go( home_url_raw( '/despre-hl/' ) );
	devorba_assert( ! HiddenLanguages::should_redirect(), 'the default language is not redirected' );
	devorba_hl_unhook();
}

function test_visitor_redirected_home_without_translation() {
	devorba_hl_fixture();
	devorba_test_go( home_url_raw( '/ru/tolko-hl/' ) );
	devorba_assert( HiddenLanguages::should_redirect(), 'a visitor is redirected' );
	devorba_assert_eq( HiddenLanguages::redirect_target(), devorba_home_url( 'ro' ), 'to the default-language home' );
	devorba_hl_unhook();
}

function test_secondary_urls_redirected() {
	devorba_hl_fixture();
	foreach ( array( '/ru/feed/', '/ru/page/2/', '/ru/no-such-page-hl/', '/ru/' ) as $path ) {
		devorba_test_go( home_url_raw( $path ) );
		devorba_assert( HiddenLanguages::should_redirect(), $path . ' is redirected' );
	}
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert_eq( HiddenLanguages::redirect_target(), devorba_home_url( 'ro' ), 'the ru home goes to the ro home' );
	devorba_hl_unhook();
}

function test_editor_sees_hidden_language() {
	devorba_hl_fixture();
	devorba_hl_editor();
	devorba_test_go( home_url_raw( '/ru/o-nas-hl/' ) );
	devorba_assert( HiddenLanguages::viewer_sees_hidden(), 'an editor sees hidden languages' );
	devorba_assert( ! HiddenLanguages::should_redirect(), 'an editor is not redirected' );
	$robots = HiddenLanguages::robots( array() );
	devorba_assert( ! empty( $robots['noindex'] ) && true === $robots['noindex'], 'noindex on a hidden-language page' );
	devorba_assert( ! empty( $robots['nofollow'] ), 'nofollow on a hidden-language page' );
	require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
	$bar = new WP_Admin_Bar();
	HiddenLanguages::admin_bar( $bar );
	$node = $bar->get_node( 'devorba-hidden-language' );
	devorba_assert( null !== $node, 'admin bar node added' );
	devorba_assert( null !== $node && false !== strpos( (string) $node->title, 'Hidden language' ), 'admin bar label' );

	devorba_test_go( home_url_raw( '/en/about-hl/' ) );
	devorba_assert_eq( HiddenLanguages::robots( array() ), array(), 'robots untouched on a visible language' );
	$bar = new WP_Admin_Bar();
	HiddenLanguages::admin_bar( $bar );
	devorba_assert( null === $bar->get_node( 'devorba-hidden-language' ), 'no node on a visible language' );

	add_filter( 'devorba/see_hidden_languages', '__return_false' );
	devorba_test_go( home_url_raw( '/ru/o-nas-hl/' ) );
	devorba_assert( HiddenLanguages::should_redirect(), 'the filter can send editors away too' );
	remove_filter( 'devorba/see_hidden_languages', '__return_false' );

	wp_set_current_user( (int) wp_insert_user( array( 'user_login' => 'hls' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) ) );
	devorba_assert( HiddenLanguages::should_redirect(), 'a subscriber is redirected' );
	devorba_hl_unhook();
}

function test_badge_only_without_admin_bar() {
	devorba_hl_fixture();
	devorba_hl_editor();
	devorba_test_go( home_url_raw( '/ru/o-nas-hl/' ) );
	add_filter( 'show_admin_bar', '__return_false', 99 );
	ob_start();
	HiddenLanguages::badge();
	$html = (string) ob_get_clean();
	devorba_assert( false !== strpos( $html, 'devorba-hidden-badge' ), 'badge printed without the admin bar' );
	remove_filter( 'show_admin_bar', '__return_false', 99 );
	add_filter( 'show_admin_bar', '__return_true', 99 );
	ob_start();
	HiddenLanguages::badge();
	devorba_assert_eq( (string) ob_get_clean(), '', 'no badge when the admin bar shows' );
	remove_filter( 'show_admin_bar', '__return_true', 99 );
	devorba_hl_unhook();
}

function test_switcher_hides_language_for_visitors_only() {
	devorba_hl_fixture();
	devorba_test_go( home_url_raw( '/en/about-hl/' ) );
	devorba_assert_eq( array_column( \DeVorba\Core\Switcher::items(), 'code' ), array( 'ro', 'en' ), 'a visitor does not get ru' );
	devorba_hl_editor();
	devorba_assert_eq( array_column( \DeVorba\Core\Switcher::items(), 'code' ), array( 'ro', 'en', 'ru' ), 'an editor gets ru' );
	devorba_hl_unhook();
}

function test_compat_languages_hide_hidden() {
	devorba_hl_fixture();
	devorba_test_go( home_url_raw( '/en/about-hl/' ) );
	$languages = \DeVorba\Compat\Wpml\Module::languages();
	devorba_assert( ! isset( $languages['ru'] ) && isset( $languages['en'] ), 'compat languages leave ru out for a visitor' );
	devorba_hl_unhook();
}

function test_hreflang_never_lists_hidden() {
	devorba_hl_fixture();
	devorba_test_go( home_url_raw( '/en/about-hl/' ) );
	$keys = array_keys( \DeVorba\Core\Front::hreflang_links() );
	devorba_assert( ! in_array( 'ru', $keys, true ) && in_array( 'en', $keys, true ) && in_array( 'x-default', $keys, true ), 'visitor: no ru alternate' );
	devorba_hl_editor();
	devorba_test_go( home_url_raw( '/ru/o-nas-hl/' ) );
	$keys = array_keys( \DeVorba\Core\Front::hreflang_links() );
	devorba_assert( ! in_array( 'ru', $keys, true ) && in_array( 'ro', $keys, true ), 'editor: no ru alternate either' );
	devorba_test_go( home_url_raw( '/' ) );
	$keys = array_keys( \DeVorba\Core\Front::hreflang_links() );
	devorba_assert( ! in_array( 'ru', $keys, true ), 'front page: no ru alternate' );
	devorba_hl_unhook();
}

function test_hreflang_filter_runs_on_empty_result() {
	devorba_test_langs( array( 'ro', 'en' ) );
	$seen = null;
	$cb   = static function ( $urls ) use ( &$seen ) {
		$seen = $urls;
		return $urls;
	};
	add_filter( 'devorba/hreflang_links', $cb );
	devorba_test_go( home_url_raw( '/en/?s=nothing' ) );
	devorba_assert_eq( \DeVorba\Core\Front::hreflang_links(), array(), 'search: no alternates' );
	devorba_assert_eq( $seen, array(), 'the filter ran on the empty result' );
	remove_filter( 'devorba/hreflang_links', $cb );
}

function test_core_sitemaps_exclude_hidden() {
	$f = devorba_hl_fixture();
	devorba_switch_language( 'en' );
	$cat_en = wp_insert_term( 'News HL', 'category', array( 'slug' => 'news-hl' ) );
	devorba_switch_language( 'ru' );
	$cat_ru = wp_insert_term( 'Novosti HL', 'category', array( 'slug' => 'novosti-hl' ) );
	devorba_switch_language( null );
	devorba_switch_language( null );
	$post_en = devorba_test_post( array( 'post_title' => 'News HL' ), 'en' );
	$post_ru = devorba_test_post( array( 'post_title' => 'Novosti HL' ), 'ru' );
	wp_set_object_terms( $post_en, array( (int) $cat_en['term_id'] ), 'category' );
	wp_set_object_terms( $post_ru, array( (int) $cat_ru['term_id'] ), 'category' );

	devorba_test_go( home_url_raw( '/' ) );
	$pages = new WP_Sitemaps_Posts();
	$locs  = wp_list_pluck( $pages->get_url_list( 1, 'page' ), 'loc' );
	devorba_assert( in_array( get_permalink( $f['en'] ), $locs, true ), 'page sitemap lists the en page' );
	devorba_assert( in_array( get_permalink( $f['ro'] ), $locs, true ), 'page sitemap lists the ro page' );
	devorba_assert_eq( array_values( preg_grep( '#/ru/#', $locs ) ), array(), 'page sitemap has no ru URL' );
	$count = (int) ( new WP_Query(
		array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'devorba_lang'   => 'all',
			'devorba_lang_not' => array( 'ru' ),
			'fields'         => 'ids',
			'posts_per_page' => -1,
		)
	) )->post_count;
	devorba_assert_eq( count( $locs ) - ( 'posts' === get_option( 'show_on_front' ) ? 1 : 0 ), $count, 'every listed page but ru' );
	$per = static function () use ( $count ) {
		return max( 1, $count );
	};
	add_filter( 'wp_sitemaps_max_urls', $per );
	devorba_assert_eq( $pages->get_max_num_pages( 'page' ), 1, 'page count without ru (one page of exactly the visible pages)' );
	remove_filter( 'wp_sitemaps_max_urls', $per );
	$small = static function () use ( $count ) {
		return max( 1, $count - 1 );
	};
	if ( $count > 1 ) {
		add_filter( 'wp_sitemaps_max_urls', $small );
		devorba_assert_eq( $pages->get_max_num_pages( 'page' ), 2, 'page count follows the visible pages' );
		remove_filter( 'wp_sitemaps_max_urls', $small );
	}

	$terms = new WP_Sitemaps_Taxonomies();
	$locs  = wp_list_pluck( $terms->get_url_list( 1, 'category' ), 'loc' );
	devorba_assert( in_array( get_term_link( (int) $cat_en['term_id'], 'category' ), $locs, true ), 'taxonomy sitemap lists the en term' );
	devorba_assert_eq( array_values( preg_grep( '#/ru/#', $locs ) ), array(), 'taxonomy sitemap has no ru URL' );
	devorba_hl_unhook();
}

function test_exclude_arg_ignored_for_single_language_queries() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	$en = devorba_test_post( array( 'post_title' => 'Only EN' ), 'en' );
	$ru = devorba_test_post( array( 'post_title' => 'Only RU' ), 'ru' );
	$ids = array_map( 'intval', ( new WP_Query( array( 'devorba_lang' => 'en', 'devorba_lang_not' => array( 'en' ), 'fields' => 'ids', 'posts_per_page' => -1 ) ) )->posts );
	devorba_assert( in_array( $en, $ids, true ), 'a single-language query keeps its posts' );
	$ids = array_map( 'intval', ( new WP_Query( array( 'devorba_lang' => 'all', 'devorba_lang_not' => array( 'ru' ), 'fields' => 'ids', 'posts_per_page' => -1 ) ) )->posts );
	devorba_assert( in_array( $en, $ids, true ) && ! in_array( $ru, $ids, true ), 'an all-language query leaves the excluded language out' );
	$ids = array_map( 'intval', ( new WP_Query( array( 'devorba_lang' => 'all', 'devorba_lang_not' => array( 'ro' ), 'fields' => 'ids', 'posts_per_page' => -1 ) ) )->posts );
	devorba_assert( in_array( $ru, $ids, true ), 'the default language cannot be excluded (the argument is ignored)' );
}

/* ------------------------------------------------ Settings, REST and WP-CLI (Task 2) */

/**
 * POST devorba/v1/settings/languages with a JSON body, as an administrator.
 */
function devorba_hl_rest( array $params ): \WP_REST_Response {
	wp_set_current_user( (int) wp_insert_user( array( 'user_login' => 'hla' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) ) );
	$request = new \WP_REST_Request( 'POST', '/' . \DeVorba\Admin\Rest::NS . '/settings/languages' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( (string) wp_json_encode( $params ) );
	return rest_do_request( $request );
}

function devorba_hl_rest_code( \WP_REST_Response $response ): string {
	$data = $response->get_data();
	return $response->is_error() && is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
}

function test_rest_saves_hidden_languages() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_assert( in_array( 'hidden_languages', \DeVorba\Admin\SettingsCatalog::section_keys()['languages'], true ), 'hidden_languages belongs to the Languages section' );
	$r = devorba_hl_rest( array( 'hidden_languages' => array( 'ru' ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'POST /settings/languages succeeds' );
	devorba_assert_eq( Settings::get()['hidden_languages'], array( 'ru' ), 'ru saved as hidden' );
	devorba_assert_eq( $r->get_data()['settings']['hidden_languages'] ?? null, array( 'ru' ), 'the response has the new value' );

	$r = devorba_hl_rest( array( 'languages' => array( 'ro', 'en', 'ru' ) ) );
	devorba_assert_eq( Settings::get()['hidden_languages'], array( 'ru' ), 'a save without hidden_languages keeps them' );

	$r = devorba_hl_rest( array( 'hidden_languages' => array( 'ro', 'ru', 'zz' ) ) );
	devorba_assert_eq( Settings::get()['hidden_languages'], array( 'ru' ), 'the default language and unknown codes are dropped' );

	// The default language moves to the hidden ru: ru is no longer hidden (no redirect loop).
	$r = devorba_hl_rest( array( 'default_language' => 'ru', 'confirm_default' => true, 'hidden_languages' => array( 'ru' ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'default changed' );
	devorba_assert_eq( Settings::get()['default_language'], 'ru', 'ru is the default' );
	devorba_assert_eq( Settings::get()['hidden_languages'], array(), 'the default language is never hidden' );

	$r = devorba_hl_rest( array( 'hidden_languages' => array( array( 'x' ) ) ) );
	devorba_assert_eq( devorba_hl_rest_code( $r ), 'rest_invalid_param', 'a code that is not a string is refused' );
	$r = devorba_hl_rest( array( 'hidden_languages' => array( str_repeat( 'a', 21 ) ) ) );
	devorba_assert_eq( devorba_hl_rest_code( $r ), 'rest_invalid_param', 'a code longer than 20 characters is refused' );

	$r = devorba_hl_rest( array( 'default_language' => 'ro', 'confirm_default' => true, 'hidden_languages' => array( 'en', 'ru' ) ) );
	$r = devorba_hl_rest( array( 'hidden_languages' => array() ) );
	devorba_assert_eq( Settings::get()['hidden_languages'], array(), 'an empty list shows every language again' );
}

function test_cli_hide_show_list() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	$cli = new \DeVorba\Cli\LanguageCommand();

	$r = $cli->run( 'hide', 'ru' );
	devorba_assert_eq( $r['status'], 'ok', 'hide ru' );
	devorba_assert_eq( HiddenLanguages::codes(), array( 'ru' ), 'ru hidden' );
	devorba_assert_eq( $r['hidden'], array( 'ru' ), 'the result lists the hidden languages' );
	devorba_assert( '' !== $r['message'], 'a message' );

	$r = $cli->run( 'hide', 'RU' );
	devorba_assert_eq( $r['status'], 'ok', 'hiding again is fine (case-insensitive)' );
	devorba_assert_eq( HiddenLanguages::codes(), array( 'ru' ), 'still once' );

	$r = $cli->run( 'list' );
	devorba_assert_eq( $r['status'], 'ok', 'list' );
	devorba_assert_eq( array_column( $r['rows'], 'code' ), array( 'ro', 'en', 'ru' ), 'one row per active language, in order' );
	devorba_assert_eq( array_keys( $r['rows'][0] ), array( 'code', 'name', 'default', 'hidden' ), 'columns code, name, default, hidden' );
	devorba_assert_eq( array( $r['rows'][0]['default'], $r['rows'][2]['hidden'], $r['rows'][1]['hidden'] ), array( 'yes', 'yes', 'no' ), 'default and hidden marked' );

	$r = $cli->run( 'show', 'ru' );
	devorba_assert_eq( $r['status'], 'ok', 'show ru' );
	devorba_assert_eq( HiddenLanguages::codes(), array(), 'nothing hidden' );
	devorba_assert_eq( $r['hidden'], array(), 'the result lists none' );
}

function test_cli_refuses_default_and_unknown() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_test_settings( array( 'hidden_languages' => array( 'en' ) ) );
	$before = Settings::get();
	$cli    = new \DeVorba\Cli\LanguageCommand();

	$r = $cli->run( 'hide', 'ro' );
	devorba_assert_eq( $r['status'], 'error', 'the default language cannot be hidden' );
	devorba_assert_eq( $r['message'], 'The default language cannot be hidden.', 'the message says why' );
	devorba_assert_eq( $r['hidden'], array( 'en' ), 'the result lists the hidden languages' );
	foreach ( array( array( 'hide', 'fr' ), array( 'hide', 'zz' ), array( 'show', 'zz' ), array( 'hide', '' ), array( 'hush', 'en' ) ) as $call ) {
		$r = $cli->run( $call[0], $call[1] );
		devorba_assert_eq( $r['status'], 'error', 'refused: ' . implode( ' ', $call ) );
	}
	devorba_assert_eq( Settings::get(), $before, 'settings unchanged' );
}

/* ------------------------------------------------ Pilot fix: noindex when an SEO plugin drops wp_robots */

/**
 * The headers WordPress would send for the current request (WP::send_headers() filters them).
 */
function devorba_hl_headers(): array {
	return (array) apply_filters( 'wp_headers', array(), $GLOBALS['wp'] );
}

function test_hidden_language_sends_noindex_header() {
	devorba_hl_fixture();
	devorba_hl_editor();
	devorba_test_go( home_url_raw( '/ru/o-nas-hl/' ) );
	devorba_assert( ! HiddenLanguages::should_redirect(), 'an editor stays on the hidden language' );
	devorba_assert_eq( devorba_hl_headers()['X-Robots-Tag'] ?? null, 'noindex, nofollow', 'X-Robots-Tag on a hidden-language page' );
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert_eq( devorba_hl_headers()['X-Robots-Tag'] ?? null, 'noindex, nofollow', 'X-Robots-Tag on the hidden-language home' );
	devorba_test_go( home_url_raw( '/en/about-hl/' ) );
	devorba_assert( ! isset( devorba_hl_headers()['X-Robots-Tag'] ), 'no X-Robots-Tag on a visible language' );
	devorba_test_go( home_url_raw( '/despre-hl/' ) );
	devorba_assert( ! isset( devorba_hl_headers()['X-Robots-Tag'] ), 'no X-Robots-Tag on the default language' );
	devorba_hl_unhook();
}

function test_noindex_header_survives_removed_wp_robots() {
	global $wp_filter;
	devorba_hl_fixture();
	devorba_hl_editor();
	$saved = isset( $wp_filter['wp_robots'] ) ? clone $wp_filter['wp_robots'] : null;
	// What AIOSEO does on every front request.
	remove_all_filters( 'wp_robots' );
	try {
		devorba_test_go( home_url_raw( '/ru/o-nas-hl/' ) );
		devorba_assert_eq( apply_filters( 'wp_robots', array() ), array(), 'wp_robots no longer adds noindex' );
		devorba_assert_eq( devorba_hl_headers()['X-Robots-Tag'] ?? null, 'noindex, nofollow', 'the header still says noindex' );
	} finally {
		if ( null !== $saved ) {
			$wp_filter['wp_robots'] = $saved;
		}
	}
	devorba_hl_unhook();
}

function test_seo_plugin_robots_filters_get_noindex() {
	devorba_hl_fixture();
	devorba_hl_editor();
	devorba_test_go( home_url_raw( '/ru/o-nas-hl/' ) );
	$aioseo = apply_filters( 'aioseo_robots_meta', array( 'max-snippet' => 'max-snippet:-1' ) );
	devorba_assert( 'noindex' === ( $aioseo['noindex'] ?? '' ) && 'nofollow' === ( $aioseo['nofollow'] ?? '' ), 'AIOSEO robots meta gets noindex, nofollow' );
	devorba_assert_eq( $aioseo['max-snippet'] ?? '', 'max-snippet:-1', 'AIOSEO keeps its other directives' );
	devorba_assert_eq( apply_filters( 'wpseo_robots', 'index, follow, max-snippet:-1' ), 'noindex, nofollow', 'Yoast robots string' );
	$rank = apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index', 'follow' => 'follow', 'max-snippet' => 'max-snippet:-1' ) );
	devorba_assert( 'noindex' === ( $rank['index'] ?? '' ) && 'nofollow' === ( $rank['follow'] ?? '' ), 'Rank Math robots array' );

	devorba_test_go( home_url_raw( '/en/about-hl/' ) );
	devorba_assert_eq( apply_filters( 'wpseo_robots', 'index, follow' ), 'index, follow', 'Yoast untouched on a visible language' );
	devorba_assert_eq( apply_filters( 'aioseo_robots_meta', array( 'noindex' => '' ) ), array( 'noindex' => '' ), 'AIOSEO untouched on a visible language' );
	devorba_hl_unhook();
}
