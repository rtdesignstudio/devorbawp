<?php
use DeVorba\Core\Translations;
use DeVorba\Core\Front;

/**
 * Link $b (language $b_lang) into the translation group of $a (language $a_lang).
 */
function devorba_front_link( string $type, int $a, string $a_lang, int $b, string $b_lang ): void {
	Translations::set( $type, $b, $b_lang, (int) Translations::row( $type, $a )['group_id'], $a_lang );
}

/**
 * Static front page and posts page, each with an en translation.
 */
function devorba_front_fixture(): array {
	devorba_test_langs();
	$f = array(
		'home_ro' => devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'acasa', 'post_title' => 'Acasa' ), 'ro' ),
		'home_en' => devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'home', 'post_title' => 'Home' ), 'en' ),
		'blog_ro' => devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'blog', 'post_title' => 'Blog' ), 'ro' ),
		'blog_en' => devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'news-blog', 'post_title' => 'News blog' ), 'en' ),
	);
	devorba_front_link( 'post_page', $f['home_ro'], 'ro', $f['home_en'], 'en' );
	devorba_front_link( 'post_page', $f['blog_ro'], 'ro', $f['blog_en'], 'en' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $f['home_ro'] );
	update_option( 'page_for_posts', $f['blog_ro'] );
	return $f;
}

function test_front_page_per_language() {
	$f = devorba_front_fixture();
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert( is_front_page() && get_queried_object_id() === $f['home_ro'], 'ro front page is the ro page' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert( ! is_404() && is_front_page(), '/en/ is the front page, not a 404' );
	devorba_assert_eq( get_queried_object_id(), $f['home_en'], '/en/ shows the en front page translation' );
	devorba_assert_eq( (int) get_option( 'page_on_front' ), $f['home_en'], 'page_on_front resolves per language on the front end' );
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert( ! is_404() && is_front_page(), '/ru/ without a translation is not a 404' );
	devorba_assert_eq( (int) get_option( 'page_on_front' ), $f['home_ro'], 'no translation keeps the original page' );
}

function test_front_page_option_unchanged_in_admin() {
	$f = devorba_front_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	set_current_screen( 'dashboard' );
	devorba_assert_eq( (int) get_option( 'page_on_front' ), $f['home_ro'], 'admin sees the stored option' );
	unset( $GLOBALS['current_screen'] );
}

function test_posts_page_per_language() {
	$f = devorba_front_fixture();
	devorba_test_go( home_url_raw( '/en/news-blog/' ) );
	devorba_assert( is_home() && ! is_404(), '/en/news-blog/ is the en posts page' );
	devorba_assert_eq( (int) get_option( 'page_for_posts' ), $f['blog_en'], 'page_for_posts resolves per language' );
	devorba_test_go( home_url_raw( '/blog/' ) );
	devorba_assert( is_home() && ! is_404(), '/blog/ is the ro posts page' );
	devorba_test_go( home_url_raw( '/en/blog/' ) );
	devorba_assert( ! is_home(), 'ro posts page slug under /en/ is no posts page' );
}

function test_html_lang() {
	devorba_test_langs();
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert( strpos( get_language_attributes(), 'lang="ru-RU"' ) !== false, 'html lang ru-RU' );
	devorba_assert_eq( get_locale(), 'ru_RU', 'locale is the language locale' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert( strpos( get_language_attributes(), 'lang="ro-RO"' ) !== false, 'html lang ro-RO' );
	set_current_screen( 'dashboard' );
	devorba_assert( 'ru_RU' !== get_locale() && 'ro_RO' !== get_locale(), 'admin locale untouched' );
	unset( $GLOBALS['current_screen'] );
}

function test_hreflang_skips_missing() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre', 'post_title' => 'Despre' ), 'ro' );
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'about', 'post_title' => 'About' ), 'en' );
	devorba_front_link( 'post_page', $ro, 'ro', $en, 'en' );
	devorba_test_go( home_url_raw( '/despre/' ) );
	$links = Front::hreflang_links();
	devorba_assert_eq( array_keys( $links ), array( 'ro', 'en', 'x-default' ), 'ru has no translation: keys' );
	devorba_assert_eq( $links['en'], home_url_raw( '/en/about/' ), 'en url' );
	devorba_assert_eq( $links['x-default'], home_url_raw( '/despre/' ), 'x-default is the default language url' );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	devorba_assert_eq( array_keys( Front::hreflang_links() ), array( 'ro', 'en', 'x-default' ), 'same set from the translation' );
}

function test_hreflang_skips_drafts() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre', 'post_title' => 'Despre' ), 'ro' );
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'about', 'post_title' => 'About', 'post_status' => 'draft' ), 'en' );
	devorba_front_link( 'post_page', $ro, 'ro', $en, 'en' );
	devorba_test_go( home_url_raw( '/despre/' ) );
	devorba_assert_eq( array_keys( Front::hreflang_links() ), array( 'ro', 'x-default' ), 'draft translation not listed' );
}

function test_hreflang_front_page_lists_its_languages() {
	$f = devorba_front_fixture();
	devorba_test_go( home_url_raw( '/' ) );
	$links = Front::hreflang_links();
	// 0.9.1: /ru/ is not the ru version of the home while the front page has no ru translation.
	devorba_assert_eq( array_keys( $links ), array( 'ro', 'en', 'x-default' ), 'static front page: the languages it is translated into' );
	$ru = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'glavnaya', 'post_title' => 'Glavnaya' ), 'ru' );
	devorba_front_link( 'post_page', $f['home_ro'], 'ro', $ru, 'ru' );
	devorba_test_go( home_url_raw( '/' ) );
	$links = Front::hreflang_links();
	devorba_assert_eq( array_keys( $links ), array( 'ro', 'en', 'ru', 'x-default' ), 'translated into every language: all of them' );
	devorba_assert_eq( $links['ru'], home_url_raw( '/ru/' ), 'ru home url' );
	devorba_assert_eq( $links['en'], home_url_raw( '/en/' ), 'en home url' );
	devorba_assert_eq( $links['x-default'], home_url_raw( '/' ), 'x-default home' );
}

function test_hreflang_posts_page_and_term() {
	$f = devorba_front_fixture();
	devorba_test_go( home_url_raw( '/blog/' ) );
	$links = Front::hreflang_links();
	devorba_assert_eq( array_keys( $links ), array( 'ro', 'en', 'x-default' ), 'posts page keys' );
	devorba_assert_eq( $links['en'], home_url_raw( '/en/news-blog/' ), 'posts page en url' );

	devorba_switch_language( 'ro' );
	$ro_term = wp_insert_term( 'Stiri', 'category', array( 'slug' => 'stiri' ) );
	devorba_switch_language( null );
	devorba_switch_language( 'en' );
	$en_term = wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) );
	devorba_switch_language( null );
	Translations::set( 'tax_category', (int) $en_term['term_taxonomy_id'], 'en', (int) Translations::row( 'tax_category', (int) $ro_term['term_taxonomy_id'] )['group_id'], 'ro' );
	devorba_test_go( home_url_raw( '/category/stiri/' ) );
	$links = Front::hreflang_links();
	devorba_assert_eq( array_keys( $links ), array( 'ro', 'en', 'x-default' ), 'term keys' );
	devorba_assert_eq( $links['en'], home_url_raw( '/en/category/news/' ), 'term en url' );
}

function test_hreflang_nothing_on_404_and_search() {
	devorba_front_fixture();
	devorba_test_go( home_url_raw( '/no-such-page/' ) );
	devorba_assert( is_404(), 'is 404' );
	devorba_assert_eq( Front::hreflang_links(), array(), 'nothing on 404' );
	devorba_test_go( home_url_raw( '/?s=abc' ) );
	devorba_assert( is_search(), 'is search' );
	devorba_assert_eq( Front::hreflang_links(), array(), 'nothing on search' );
}

function test_hreflang_head_output() {
	devorba_front_fixture();
	devorba_test_go( home_url_raw( '/' ) );
	ob_start();
	do_action( 'wp_head' );
	$html = ob_get_clean();
	devorba_assert( false !== strpos( $html, '<link rel="alternate" hreflang="en" href="' . esc_url( home_url_raw( '/en/' ) ) . '" />' ), 'wp_head prints hreflang links' );
	devorba_assert( false !== strpos( $html, 'hreflang="x-default"' ), 'wp_head prints x-default' );
	$original = \DeVorba\Core\Settings::get();
	try {
		$off             = $original;
		$off['hreflang'] = 0;
		\DeVorba\Core\Settings::update( $off );
		ob_start();
		do_action( 'wp_head' );
		$html = ob_get_clean();
		devorba_assert( false === strpos( $html, 'hreflang=' ), 'hreflang setting off prints nothing' );
	} finally {
		\DeVorba\Core\Settings::update( $original );
	}
}

function test_draft_translation_keeps_original_front_page() {
	$f = devorba_front_fixture();
	wp_update_post( array( 'ID' => $f['home_en'], 'post_status' => 'draft' ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert( ! is_404() && is_front_page(), '/en/ with a draft home translation is not a 404' );
	devorba_assert_eq( (int) get_option( 'page_on_front' ), $f['home_ro'], 'draft translation falls back to the original' );
	wp_update_post( array( 'ID' => $f['blog_en'], 'post_status' => 'trash' ) );
	devorba_assert_eq( (int) get_option( 'page_for_posts' ), $f['blog_ro'], 'trashed posts page translation falls back' );
}

function test_not_a_front_request_leaves_locale_and_options() {
	$f = devorba_front_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_locale(), 'en_US', 'sanity: en locale on the front end' );
	$uri = $_SERVER['REQUEST_URI'];

	$_SERVER['REQUEST_URI'] = '';
	devorba_assert( get_locale() !== 'ru_RU', 'CLI-like request (empty REQUEST_URI): locale untouched' );
	devorba_assert_eq( (int) get_option( 'page_on_front' ), $f['home_ro'], 'CLI-like request: option untouched' );
	devorba_assert_eq( \DeVorba\Core\Front::hreflang_links(), array(), 'CLI-like request: no hreflang' );
	$_SERVER['REQUEST_URI'] = $uri;

	$GLOBALS['pagenow'] = 'wp-login.php';
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert( get_locale() !== 'ru_RU', 'login screen keeps the site locale' );
	devorba_assert_eq( \DeVorba\Core\Front::hreflang_links(), array(), 'login screen: no hreflang' );
	$GLOBALS['pagenow'] = 'index.php';
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert_eq( get_locale(), 'ru_RU', 'normal request: language locale' );
}

function test_front_page_translation_permalink_is_language_home() {
	$f = devorba_front_fixture();
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( get_permalink( $f['home_en'] ), home_url_raw( '/en/' ), 'from a ro page, the en front page links to /en/ (not /en/home/, which redirects)' );
	devorba_assert_eq( get_permalink( $f['home_ro'] ), home_url_raw( '/' ), 'ro front page links to the home' );
	devorba_assert_eq( get_permalink( $f['blog_en'] ), home_url_raw( '/en/news-blog/' ), 'posts page keeps its own permalink' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_permalink( $f['home_ro'] ), home_url_raw( '/' ), 'from an en page, the ro front page links to the home' );
	devorba_assert_eq( get_permalink( $f['home_en'] ), home_url_raw( '/en/' ), 'en front page on /en/' );
	$uri                    = $_SERVER['REQUEST_URI'];
	$_SERVER['REQUEST_URI'] = '';
	devorba_assert_eq( get_permalink( $f['home_en'] ), home_url_raw( '/en/' ), 'CLI-like request (verification, sitemap): /en/' );
	$_SERVER['REQUEST_URI'] = $uri;
	wp_update_post( array( 'ID' => $f['home_en'], 'post_status' => 'draft' ) );
	devorba_assert( home_url_raw( '/en/' ) !== get_permalink( $f['home_en'] ), 'a draft translation is not the en front page' );
	// The runner rolls every test back (and devorba_front_fixture() rebuilds the pages); publish it
	// again anyway, so nothing later in this function or a copied snippet sees the draft.
	wp_update_post( array( 'ID' => $f['home_en'], 'post_status' => 'publish' ) );
}

/**
 * Posts for the archive tests: ro in 2024-02 and en in 2024-03, both by one author.
 */
function devorba_front_archive_fixture(): array {
	devorba_test_langs();
	foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'numberposts' => -1, 'suppress_filters' => true, 'post_status' => 'any' ) ) as $p ) {
		wp_delete_post( $p->ID, true );
	}
	$author = (int) wp_insert_user( array( 'user_login' => 'arch_author', 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
	return array(
		'author' => $author,
		'ro'     => devorba_test_post( array( 'post_title' => 'Stire', 'post_date' => '2024-02-10 10:00:00', 'post_author' => $author ), 'ro' ),
		'en'     => devorba_test_post( array( 'post_title' => 'News', 'post_date' => '2024-03-10 10:00:00', 'post_author' => $author ), 'en' ),
	);
}

function test_hreflang_on_date_archives() {
	// A pilot site: WPML printed hreflang="ro" and x-default on /2024/02/; DeVorbaWP printed none.
	devorba_front_archive_fixture();
	devorba_test_go( home_url_raw( '/2024/02/' ) );
	devorba_assert( is_month(), 'month archive' );
	devorba_assert_eq( Front::hreflang_links(), array( 'ro' => home_url_raw( '/2024/02/' ), 'x-default' => home_url_raw( '/2024/02/' ) ), 'only the languages with posts in that month' );
	devorba_test_go( home_url_raw( '/en/2024/03/' ) );
	devorba_assert_eq( Front::hreflang_links(), array( 'en' => home_url_raw( '/en/2024/03/' ) ), 'en month: no x-default without a default-language version' );
	devorba_test_go( home_url_raw( '/en/2024/' ) );
	devorba_assert_eq( Front::hreflang_links(), array( 'ro' => home_url_raw( '/2024/' ), 'en' => home_url_raw( '/en/2024/' ), 'x-default' => home_url_raw( '/2024/' ) ), 'year with posts in both languages' );
	devorba_test_go( home_url_raw( '/2024/02/10/' ) );
	devorba_assert_eq( array_keys( Front::hreflang_links() ), array( 'ro', 'x-default' ), 'day archive' );

	// The switcher links the languages that have the archive and marks the others missing.
	devorba_test_go( home_url_raw( '/2024/02/' ) );
	$items = array();
	foreach ( devorba_get_switcher_items() as $item ) {
		$items[ $item['code'] ] = $item;
	}
	devorba_assert( ! $items['ro']['missing'] && $items['en']['missing'], 'switcher: en has no posts in that month' );
	devorba_assert_eq( $items['en']['url'], home_url_raw( '/en/' ), 'switcher: a missing language links home' );
}

function test_hreflang_on_author_archive() {
	$f    = devorba_front_archive_fixture();
	$slug = get_userdata( $f['author'] )->user_nicename;
	devorba_test_go( home_url_raw( '/author/' . $slug . '/' ) );
	devorba_assert( is_author(), 'author archive' );
	devorba_assert_eq( Front::hreflang_links(), array( 'ro' => home_url_raw( '/author/' . $slug . '/' ), 'en' => home_url_raw( '/en/author/' . $slug . '/' ), 'x-default' => home_url_raw( '/author/' . $slug . '/' ) ), 'author with posts in both languages' );
	wp_update_post( array( 'ID' => $f['en'], 'post_status' => 'draft' ) );
	devorba_test_go( home_url_raw( '/author/' . $slug . '/' ) );
	devorba_assert_eq( array_keys( Front::hreflang_links() ), array( 'ro', 'x-default' ), 'unpublished posts do not count' );
}

function test_hreflang_on_post_type_archive() {
	devorba_test_langs();
	register_post_type( 'arch_book', array( 'public' => true, 'has_archive' => true, 'rewrite' => array( 'slug' => 'books' ) ) );
	devorba_test_settings( array( 'post_types' => array( 'arch_book' => 1 ) ) );
	flush_rewrite_rules( false );
	devorba_test_post( array( 'post_type' => 'arch_book', 'post_title' => 'Carte' ), 'ro' );
	devorba_test_go( home_url_raw( '/books/' ) );
	devorba_assert( is_post_type_archive( 'arch_book' ), 'post type archive' );
	devorba_assert_eq( Front::hreflang_links(), array( 'ro' => home_url_raw( '/books/' ), 'x-default' => home_url_raw( '/books/' ) ), 'only ro has books' );
	unregister_post_type( 'arch_book' );
	devorba_test_settings( array( 'post_types' => array( 'arch_book' => 0 ) ) );
	flush_rewrite_rules( false );
}

function test_archive_of_non_translatable_type_keeps_switcher_links() {
	// Review: archive_urls() returned array() for non-translatable types, so every language
	// (the current one included) was marked missing and the compat switcher printed nothing.
	devorba_test_langs();
	register_post_type( 'arch_local', array( 'public' => true, 'has_archive' => true, 'rewrite' => array( 'slug' => 'locals' ) ) );
	devorba_test_settings( array( 'post_types' => array( 'arch_local' => 0 ) ) );
	flush_rewrite_rules( false );
	wp_insert_post( array( 'post_type' => 'arch_local', 'post_status' => 'publish', 'post_title' => 'Local' ) );
	try {
		devorba_test_go( home_url_raw( '/en/locals/' ) );
		devorba_assert( is_post_type_archive( 'arch_local' ), 'post type archive' );
		devorba_assert( null === Front::archive_urls(), 'no per-language archive for a non-translatable type' );
		foreach ( devorba_get_switcher_items() as $item ) {
			devorba_assert( ! $item['missing'], 'not missing: ' . $item['code'] );
		}
		devorba_test_settings( array( 'compat_skip_missing' => 1 ) );
		ob_start();
		do_action( 'wpml_add_language_selector' );
		$h = (string) ob_get_clean();
		devorba_assert_eq( substr_count( $h, 'wpml-ls-item-' ) - substr_count( $h, 'wpml-ls-item-legacy' ), 3, 'compat switcher lists every language: ' . $h );
		devorba_assert_eq( Front::hreflang_links(), array(), 'no hreflang' );
	} finally {
		unregister_post_type( 'arch_local' );
	}
}

function test_hreflang_none_on_paged_requests() {
	// WPML_SEO_HeadLangs::must_render() prints nothing when is_paged().
	devorba_front_archive_fixture();
	update_option( 'posts_per_page', 1 );
	devorba_test_post( array( 'post_title' => 'Stire 2', 'post_date' => '2024-02-11 10:00:00' ), 'ro' );
	devorba_test_go( home_url_raw( '/2024/02/page/2/' ) );
	devorba_assert( is_paged() && is_month(), 'paged month archive' );
	devorba_assert_eq( Front::hreflang_links(), array(), 'no hreflang on page 2' );
	devorba_test_go( home_url_raw( '/2024/02/' ) );
	devorba_assert_eq( array_keys( Front::hreflang_links() ), array( 'ro', 'x-default' ), 'page 1 keeps them' );
}

function test_archive_urls_cost_one_query() {
	global $wpdb;
	$f = devorba_front_archive_fixture();
	devorba_test_go( home_url_raw( '/en/2024/' ) );
	$before = $wpdb->num_queries;
	$urls   = Front::archive_urls();
	devorba_assert_eq( array_keys( (array) $urls ), array( 'ro', 'en' ), 'both languages have posts in 2024' );
	devorba_assert_eq( $wpdb->num_queries - $before, 1, 'one query for every language' );
	$before = $wpdb->num_queries;
	Front::archive_urls();
	devorba_assert_eq( $wpdb->num_queries - $before, 0, 'memoised' );
	devorba_test_go( home_url_raw( '/2024/02/10/' ) );
	devorba_assert_eq( array_keys( (array) Front::archive_urls() ), array( 'ro' ), 'day archive: ro only' );
	$slug = get_userdata( $f['author'] )->user_nicename;
	devorba_test_go( home_url_raw( '/en/author/' . $slug . '/' ) );
	devorba_assert_eq( array_keys( (array) Front::archive_urls() ), array( 'ro', 'en' ), 'author archive: both' );
	devorba_test_go( home_url_raw( '/en/?m=202403' ) );
	devorba_assert_eq( array_keys( (array) Front::archive_urls() ), array( 'en' ), '?m= month archive' );
}
