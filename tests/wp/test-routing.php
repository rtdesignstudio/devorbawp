<?php
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;

/**
 * Languages ro, en, ru; page "despre" (ro) linked to its en translation "about".
 */
function devorba_routing_fixture(): array {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre', 'post_title' => 'Despre' ), 'ro' );
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'about', 'post_title' => 'About' ), 'en' );
	Translations::set( 'post_page', $en, 'en', (int) Translations::row( 'post_page', $ro )['group_id'], 'ro' );
	return array(
		'ro' => $ro,
		'en' => $en,
	);
}

function devorba_routing_register_cpt( string $type ): void {
	register_post_type(
		$type,
		array(
			'public'      => true,
			'label'       => $type,
			'has_archive' => true,
			'rewrite'     => array( 'slug' => $type ),
		)
	);
}

/**
 * Update settings on top of the current ones.
 */
function devorba_routing_settings( array $changes ): void {
	Settings::update( array_merge( Settings::get(), $changes ) );
}

function test_en_page_resolves() {
	$ids = devorba_routing_fixture();
	devorba_test_go( home_url( '/en/about/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $ids['en'], '/en/about/ resolves to en page' );
	devorba_test_go( home_url_raw( '/despre/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $ids['ro'], '/despre/ resolves to ro page' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert( ! is_404() && is_front_page(), '/en/ is the language home' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $ids['ro'] );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert( ! is_404() && is_front_page(), '/en/ is the static front page, not a 404' );
}

function test_permalinks_have_prefix() {
	$ids = devorba_routing_fixture();
	devorba_assert_eq( get_permalink( $ids['en'] ), home_url_raw( '/en/about/' ), 'en permalink prefixed' );
	devorba_assert_eq( get_permalink( $ids['ro'] ), home_url_raw( '/despre/' ), 'default has no prefix' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_permalink( $ids['ro'] ), home_url_raw( '/despre/' ), 'ro permalink has no prefix on an en request' );
	devorba_assert_eq( get_permalink( $ids['en'] ), home_url_raw( '/en/about/' ), 'en permalink not double-prefixed on an en request' );
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert_eq( get_permalink( $ids['en'] ), home_url_raw( '/en/about/' ), 'en permalink keeps en prefix on a ru request' );

	$post = devorba_test_post( array( 'post_name' => 'stire' ), 'ru' );
	devorba_assert_eq( get_permalink( $post ), home_url_raw( '/ru/stire/' ), 'post_link prefixed' );

	devorba_switch_language( 'ro' );
	$ro_term = wp_insert_term( 'Stiri', 'category', array( 'slug' => 'stiri' ) );
	devorba_switch_language( null );
	devorba_switch_language( 'en' );
	$en_term = wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) );
	devorba_switch_language( null );
	devorba_assert_eq( get_term_link( (int) $en_term['term_id'], 'category' ), home_url_raw( '/en/category/news/' ), 'term_link prefixed' );
	devorba_assert_eq( get_term_link( (int) $ro_term['term_id'], 'category' ), home_url_raw( '/category/stiri/' ), 'default term link has no prefix' );
	devorba_test_go( home_url_raw( '/en/category/news/' ) );
	devorba_assert( is_category() && get_queried_object_id() === (int) $en_term['term_id'], 'en term archive resolves' );
	devorba_test_go( home_url_raw( '/en/category/stiri/' ) );
	devorba_assert( is_404(), 'ro term archive under /en/ is 404' );
}

function test_translated_cpt_slug() {
	devorba_test_langs();
	devorba_routing_register_cpt( 'proiect' );
	try {
		devorba_routing_settings(
			array(
				'post_types' => array_merge( Settings::get()['post_types'], array( 'proiect' => 1 ) ),
				'slugs'      => array(
					'post_type' => array( 'proiect' => array( 'en' => 'project' ) ),
					'taxonomy'  => array(),
				),
			)
		);
		$en = devorba_test_post( array( 'post_type' => 'proiect', 'post_name' => 'x' ), 'en' );
		$ro = devorba_test_post( array( 'post_type' => 'proiect', 'post_name' => 'y' ), 'ro' );
		$ru = devorba_test_post( array( 'post_type' => 'proiect', 'post_name' => 'z' ), 'ru' );
		devorba_assert_eq( get_permalink( $en ), home_url_raw( '/en/project/x/' ), 'en CPT permalink uses translated slug' );
		devorba_assert_eq( get_permalink( $ro ), home_url_raw( '/proiect/y/' ), 'default CPT permalink keeps original slug' );
		devorba_assert_eq( get_permalink( $ru ), home_url_raw( '/ru/proiect/z/' ), 'language without translated slug keeps original slug' );
		devorba_test_go( get_permalink( $en ) );
		devorba_assert( is_singular( 'proiect' ) && get_queried_object_id() === $en, '/en/project/x/ resolves' );
		devorba_test_go( get_permalink( $ru ) );
		devorba_assert( is_singular( 'proiect' ) && get_queried_object_id() === $ru, '/ru/proiect/z/ resolves' );
		devorba_test_go( home_url_raw( '/proiect/y/' ) );
		devorba_assert( is_singular( 'proiect' ) && get_queried_object_id() === $ro, '/proiect/y/ resolves' );
		devorba_test_go( home_url_raw( '/en/proiect/x/' ) );
		devorba_assert( is_404(), 'original slug under /en/ does not resolve' );
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq( get_post_type_archive_link( 'proiect' ), home_url_raw( '/en/project/' ), 'archive link on en request uses translated slug' );
		devorba_test_go( home_url_raw( '/en/project/' ) );
		devorba_assert( is_post_type_archive( 'proiect' ), '/en/project/ is the CPT archive' );
	} finally {
		unregister_post_type( 'proiect' );
	}
}

function test_wrong_language_slug_404() {
	devorba_routing_fixture();
	devorba_test_go( home_url_raw( '/en/despre/' ) );
	devorba_assert( is_404(), 'ro page under /en/ is 404' );
	devorba_test_go( home_url_raw( '/ru/about/' ) );
	devorba_assert( is_404(), 'en page under /ru/ is 404' );

	$untagged = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Fara', 'post_name' => 'fara' ) );
	Translations::remove( 'post_page', $untagged );
	devorba_test_go( home_url_raw( '/fara/' ) );
	devorba_assert( ! is_404() && get_queried_object_id() === $untagged, 'untagged element resolves without prefix' );
	devorba_test_go( home_url_raw( '/en/fara/' ) );
	devorba_assert( is_404(), 'untagged (default-language) element under /en/ is 404' );
}

function test_rest_under_language_prefix() {
	devorba_test_langs();
	devorba_test_go( home_url_raw( '/en/' ) );
	$url = rest_url( 'wp/v2/posts' );
	devorba_assert( false !== strpos( $url, '/en/wp-json/' ), 'rest_url on an en request is prefixed: ' . $url );

	devorba_test_request( $url );
	global $wp;
	remove_action( 'parse_request', 'rest_api_loaded' );
	try {
		$wp->parse_request();
	} finally {
		add_action( 'parse_request', 'rest_api_loaded' );
	}
	devorba_assert_eq( isset( $wp->query_vars['rest_route'] ) ? $wp->query_vars['rest_route'] : null, '/wp/v2/posts', 'prefixed REST URL routes to the REST API' );
	devorba_assert_eq( devorba_current_language(), 'en', 'prefixed REST request is en' );

	devorba_test_request( home_url_raw( '/en/wp-json/wp/v2/posts?lang=ru' ) );
	devorba_assert_eq( devorba_current_language(), 'ru', 'lang param honoured on a prefixed REST path' );
	devorba_test_request( home_url_raw( '/en/about/?lang=ru' ) );
	devorba_assert_eq( devorba_current_language(), 'en', 'lang param ignored on a normal front-end path' );
}

function test_translate_url_falls_back_home() {
	$ids     = devorba_routing_fixture();
	$ro_only = devorba_test_post( array( 'post_name' => 'doar-ro' ), 'ro' );
	devorba_assert_eq( devorba_translate_url( get_permalink( $ro_only ), 'ru' ), home_url_raw( '/ru/' ), 'missing translation -> language home' );
	devorba_assert_eq( devorba_translate_url( get_permalink( $ids['ro'] ), 'en' ), home_url_raw( '/en/about/' ), 'ro page -> en translation' );
	devorba_assert_eq( devorba_translate_url( get_permalink( $ids['en'] ), 'ro' ), home_url_raw( '/despre/' ), 'en page -> ro translation' );
	devorba_assert_eq( devorba_translate_url( home_url_raw( '/en/' ), 'ru' ), home_url_raw( '/ru/' ), 'language home -> language home' );
	devorba_assert_eq( devorba_translate_url( home_url_raw( '/en/some/unknown/?a=1' ), 'ro' ), home_url_raw( '/some/unknown/?a=1' ), 'other URL: prefix swapped only' );
	devorba_assert_eq( devorba_translate_url( 'https://example.org/en/x/', 'ru' ), 'https://example.org/en/x/', 'foreign URL unchanged' );
	devorba_assert_eq( devorba_home_url( 'ro' ), home_url_raw( '/' ), 'default home' );
	devorba_assert_eq( devorba_home_url( 'en' ), home_url_raw( '/en/' ), 'en home' );

	$ro_term = wp_insert_term( 'Stiri', 'category', array( 'slug' => 'stiri' ) );
	$en_term = wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) );
	$ro_tt   = (int) $ro_term['term_taxonomy_id'];
	Translations::set( 'tax_category', (int) $en_term['term_taxonomy_id'], 'en', (int) Translations::row( 'tax_category', $ro_tt )['group_id'], 'ro' );
	devorba_assert_eq( devorba_translate_url( get_term_link( (int) $ro_term['term_id'], 'category' ), 'en' ), home_url_raw( '/en/category/news/' ), 'term URL -> translated term URL' );
	devorba_assert_eq( devorba_translate_url( get_term_link( (int) $ro_term['term_id'], 'category' ), 'ru' ), home_url_raw( '/ru/' ), 'term without translation -> language home' );
}

function test_non_translatable_permalink_follows_current_language() {
	devorba_test_langs();
	devorba_routing_register_cpt( 'act_local' );
	flush_rewrite_rules( false );
	try {
		$id = wp_insert_post( array( 'post_type' => 'act_local', 'post_status' => 'publish', 'post_title' => 'X', 'post_name' => 'x' ) );
		devorba_assert_eq( devorba_get_element_language( $id, 'post_act_local' ), null, 'non-translatable post is not tagged' );
		devorba_test_go( home_url_raw( '/en/' ) );
		$link = get_permalink( $id );
		devorba_assert_eq( $link, home_url_raw( '/en/act_local/x/' ), 'non-translatable permalink follows current language' );
		devorba_test_go( $link );
		devorba_assert( is_singular( 'act_local' ) && get_queried_object_id() === $id, '/en/act_local/x/ resolves' );
		devorba_test_go( home_url_raw( '/act_local/x/' ) );
		devorba_assert( is_singular( 'act_local' ) && get_queried_object_id() === $id, '/act_local/x/ resolves' );
		devorba_assert_eq( get_permalink( $id ), home_url_raw( '/act_local/x/' ), 'no prefix on a default-language request' );
	} finally {
		unregister_post_type( 'act_local' );
	}
}

function test_home_url_filter_scope() {
	devorba_test_langs();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( home_url( '/' ), home_url_raw( '/en/' ), 'front-end home_url prefixed' );
	// A pilot migration: themes echo home_url() with no path; WPML gives the language home
	// with its trailing slash, so the link answers 200 instead of redirecting.
	devorba_assert_eq( home_url(), home_url_raw( '/en/' ), 'home_url() without a path is the language home' );
	devorba_assert_eq( home_url( '/ru/x/' ), home_url_raw( '/ru/x/' ), 'explicit language path left alone' );
	devorba_assert_eq( home_url( 'wp-admin/x.php' ), home_url_raw( '/wp-admin/x.php' ), 'wp-admin not prefixed' );
	devorba_assert_eq( home_url( '/wp-login.php' ), home_url_raw( '/wp-login.php' ), 'wp-login.php not prefixed' );
	devorba_assert_eq( home_url( 'wp-content/uploads/a.jpg' ), home_url_raw( '/wp-content/uploads/a.jpg' ), 'wp-content not prefixed' );
	set_current_screen( 'dashboard' );
	devorba_assert_eq( home_url( '/' ), home_url_raw( '/' ), 'admin home_url not prefixed' );
}

function test_home_url_in_the_default_language_stays_unslashed() {
	devorba_test_langs();
	devorba_test_go( home_url_raw( '/' ) );
	$home = (string) get_option( 'home' );
	devorba_assert_eq( home_url(), $home, 'default language: home_url() is the home option unchanged (no slash added)' );
	devorba_assert_eq( home_url( '/' ), trailingslashit( $home ), 'default language: home_url( "/" ) keeps its slash' );
	devorba_test_settings( array( 'url' => array( 'prefix_default' => 1 ) ) );
	devorba_test_go( home_url_raw( '/ro/' ) );
	devorba_assert_eq( home_url(), home_url_raw( '/ro/' ), 'prefixed default language: the language home with its slash' );
}

function test_settings_update_flushes_rules_and_resets_context() {
	devorba_test_langs( array( 'ro', 'en' ) );
	$rules = get_option( 'rewrite_rules' );
	devorba_assert( isset( $rules['^(en)/?$'] ), 'rules carry the en prefix' );
	devorba_test_request( home_url_raw( '/ru/' ) );
	devorba_assert_eq( devorba_current_language(), 'ro', 'ru inactive -> default' );
	devorba_routing_settings( array( 'languages' => array( 'ro', 'en', 'ru' ) ) );
	$rules = get_option( 'rewrite_rules' );
	devorba_assert( isset( $rules['^(en|ru)/?$'] ), 'rules flushed after languages change' );
	devorba_assert_eq( devorba_current_language(), 'ru', 'Settings::update re-establishes the current language' );
}

function test_wrong_language_404_is_not_redirected_and_holds_no_post() {
	devorba_routing_fixture();
	devorba_test_post( array( 'post_name' => 'stire' ), 'ro' );
	devorba_test_go( home_url_raw( '/en/stire/' ) );
	devorba_assert( is_404(), 'ro post under /en/ is 404' );
	devorba_assert( null === get_queried_object(), 'language 404 has no queried object' );
	devorba_assert( null === $GLOBALS['post'] && ! have_posts(), 'language 404 holds no post' );
	$redirect = redirect_canonical( home_url_raw( '/en/stire/' ), false );
	devorba_assert( empty( $redirect ), 'language 404 is not redirected by redirect_canonical (got ' . var_export( $redirect, true ) . ')' );
}

function test_child_page_under_prefix() {
	devorba_test_langs();
	$parent = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'parent' ), 'en' );
	$child  = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'child', 'post_parent' => $parent ), 'en' );
	devorba_assert_eq( get_permalink( $child ), home_url_raw( '/en/parent/child/' ), 'child page permalink prefixed' );
	devorba_test_go( home_url_raw( '/en/parent/child/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $child, '/en/parent/child/ resolves to the child page' );
}

function test_posts_index_pagination_under_prefix() {
	devorba_test_langs();
	update_option( 'posts_per_page', 1 );
	devorba_test_post( array( 'post_name' => 'p-one' ), 'en' );
	devorba_test_post( array( 'post_name' => 'p-two' ), 'en' );
	devorba_test_go( home_url_raw( '/en/page/2/' ) );
	devorba_assert( ! is_404() && is_home() && is_paged() && 2 === (int) get_query_var( 'paged' ), '/en/page/2/ is page 2 of the posts index' );
	devorba_assert_eq( get_pagenum_link( 2 ), home_url_raw( '/en/page/2/' ), 'pagination link keeps the prefix' );
}

function test_settings_cache_follows_option_writes() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_assert_eq( Settings::get()['languages'], array( 'ro', 'en' ), 'settings read' );
	$generation = Settings::generation();
	Settings::get();
	home_url( '/' );
	devorba_assert_eq( Settings::generation(), $generation, 'repeated reads are memoised (no re-sanitize)' );
	$raw              = get_option( Settings::OPTION );
	$raw['languages'] = array( 'ro', 'en', 'ru' );
	update_option( Settings::OPTION, $raw );
	devorba_assert_eq( Settings::get()['languages'], array( 'ro', 'en', 'ru' ), 'direct update_option is seen' );
	delete_option( Settings::OPTION );
	devorba_assert_eq( Settings::get(), Settings::defaults(), 'deleted option gives defaults' );
}

function test_slug_map_follows_post_type_registration() {
	devorba_test_langs();
	devorba_routing_settings(
		array(
			'post_types' => array_merge( Settings::get()['post_types'], array( 'proiect' => 1 ) ),
			'slugs'      => array(
				'post_type' => array( 'proiect' => array( 'en' => 'project' ) ),
				'taxonomy'  => array(),
			),
		)
	);
	devorba_assert_eq( \DeVorba\Core\Links::slug_map(), array(), 'no slug map before the post type exists' );
	devorba_routing_register_cpt( 'proiect' );
	try {
		devorba_assert_eq( \DeVorba\Core\Links::slug_map(), array( 'en' => array( 'proiect' => 'project' ) ), 'slug map rebuilt after register_post_type' );
		$en = devorba_test_post( array( 'post_type' => 'proiect', 'post_name' => 'x' ), 'en' );
		devorba_assert_eq( get_permalink( $en ), home_url_raw( '/en/project/x/' ), 'permalink uses the rebuilt slug map' );
	} finally {
		unregister_post_type( 'proiect' );
	}
	devorba_assert_eq( \DeVorba\Core\Links::slug_map(), array(), 'slug map rebuilt after unregister_post_type' );
}

/**
 * Extra slugs from devorba/slug_map (a translated page used as an archive, like the WooCommerce
 * Shop page) route and link the same way as the translated rewrite slugs.
 */
function test_slug_map_filter_routes_archive_at_translated_slug() {
	devorba_test_langs();
	register_post_type(
		'proiect',
		array(
			'public'      => true,
			'label'       => 'proiect',
			'has_archive' => 'lucrari',
			'rewrite'     => array( 'slug' => 'proiect', 'with_front' => false ),
		)
	);
	$extra = static function ( $map ) {
		$map['en']['lucrari'] = 'works';
		return $map;
	};
	add_filter( 'devorba/slug_map', $extra );
	try {
		\DeVorba\Core\Links::flush_slug_cache();
		flush_rewrite_rules( false );
		devorba_assert_eq( \DeVorba\Core\Links::slug_map(), array( 'en' => array( 'lucrari' => 'works' ) ), 'the filter adds to the slug map' );
		devorba_test_go( home_url_raw( '/en/works/' ) );
		devorba_assert( is_post_type_archive( 'proiect' ), '/en/works/ is the archive' );
		devorba_assert_eq( get_post_type_archive_link( 'proiect' ), home_url_raw( '/en/works/' ), 'en archive link uses the extra slug' );
		devorba_test_go( home_url_raw( '/ru/lucrari/' ) );
		devorba_assert( is_post_type_archive( 'proiect' ), '/ru/lucrari/ keeps the original slug' );
		devorba_test_go( home_url_raw( '/lucrari/' ) );
		devorba_assert( is_post_type_archive( 'proiect' ), '/lucrari/ is the default-language archive' );
	} finally {
		remove_filter( 'devorba/slug_map', $extra );
		unregister_post_type( 'proiect' );
		\DeVorba\Core\Links::flush_slug_cache();
		flush_rewrite_rules( false );
	}
}
