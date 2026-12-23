<?php
use DeVorba\Core\Translations;

/**
 * ro (default), en, ru; one post and one page per language, plus an untagged-able extra.
 */
function devorba_query_fixture(): array {
	devorba_test_langs();
	// Drop the untagged sample content so counts are exact.
	foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'numberposts' => -1, 'suppress_filters' => true ) ) as $p ) {
		wp_delete_post( $p->ID, true );
	}
	return array(
		'post_ro' => devorba_test_post( array( 'post_title' => 'Stire' ), 'ro' ),
		'post_en' => devorba_test_post( array( 'post_title' => 'News' ), 'en' ),
		'post_ru' => devorba_test_post( array( 'post_title' => 'Novosti' ), 'ru' ),
		'page_ro' => devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Despre' ), 'ro' ),
		'page_en' => devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'About' ), 'en' ),
		'page_ru' => devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'O nas' ), 'ru' ),
	);
}

function devorba_query_ids( array $args = array() ): array {
	$ids = wp_list_pluck( get_posts( array_merge( array( 'post_type' => 'post', 'numberposts' => -1, 'suppress_filters' => false, 'orderby' => 'ID', 'order' => 'ASC' ), $args ) ), 'ID' );
	return array_map( 'intval', $ids );
}

function test_front_lists_only_current_language() {
	$f = devorba_query_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_query_ids(), array( $f['post_en'] ), 'only en posts on /en/' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_query_ids(), array( $f['post_ro'] ), 'only ro posts on /' );
	$ids = wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );
	devorba_assert_eq( array_map( 'intval', $ids ), array( $f['post_ro'] ), 'main query filtered too' );
}

function test_untagged_post_is_default_language() {
	global $wpdb;
	$f = devorba_query_fixture();
	$wpdb->delete( \DeVorba\Installer::table(), array( 'element_type' => 'post_post', 'element_id' => $f['post_ro'] ) );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_query_ids(), array( $f['post_ro'] ), 'untagged post listed on default language' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_query_ids(), array( $f['post_en'] ), 'untagged post not listed on /en/' );
}

function test_non_translatable_type_visible_in_all_languages() {
	devorba_query_fixture();
	register_post_type( 'act_local', array( 'public' => true ) );
	$id = wp_insert_post( array( 'post_type' => 'act_local', 'post_status' => 'publish', 'post_title' => 'x' ) );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_query_ids( array( 'post_type' => 'act_local' ) ), array( $id ), 'listed on /' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_query_ids( array( 'post_type' => 'act_local' ) ), array( $id ), 'listed on /en/' );
	devorba_assert( in_array( $id, devorba_query_ids( array( 'post_type' => 'any' ) ), true ), 'any includes non-translatable' );
	devorba_assert_eq( count( devorba_query_ids( array( 'post_type' => array( 'post', 'act_local' ) ) ) ), 2, 'array of types: en post + act_local' );
	unregister_post_type( 'act_local' );
}

function test_lang_all_disables_filter() {
	devorba_query_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( count( devorba_query_ids( array( 'devorba_lang' => 'all' ) ) ), 3, 'all languages' );
	devorba_assert_eq( count( devorba_query_ids( array( 'devorba_lang' => 'ru' ) ) ), 1, 'explicit language' );
	devorba_assert_eq( count( devorba_query_ids( array( 'suppress_filters' => true ) ) ), 3, 'suppress_filters disables filter' );
	add_filter( 'devorba/filter_query', '__return_false' );
	devorba_assert_eq( count( devorba_query_ids() ), 3, 'devorba/filter_query can disable' );
}

function test_admin_all_language_not_filtered() {
	devorba_query_fixture();
	set_current_screen( 'edit-post' );
	wp_set_current_user( 1 );
	add_filter( 'devorba/current_language', static function () { return 'all'; } );
	devorba_assert_eq( count( devorba_query_ids() ), 3, 'admin language all: no filtering' );
	unset( $GLOBALS['current_screen'] );
}

function test_terms_filtered() {
	devorba_test_langs();
	devorba_switch_language( 'ro' );
	$ro = wp_insert_term( 'Știri', 'category' );
	devorba_switch_language( null );
	devorba_switch_language( 'en' );
	$en = wp_insert_term( 'News', 'category' );
	devorba_switch_language( null );
	$get = static function ( array $args = array() ) {
		return array_map( 'intval', get_terms( array_merge( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'ids' ), $args ) ) );
	};
	devorba_test_go( home_url_raw( '/en/' ) );
	$ids = $get();
	devorba_assert( in_array( (int) $en['term_id'], $ids, true ) && ! in_array( (int) $ro['term_id'], $ids, true ), 'en request: only en terms' );
	devorba_assert( ! in_array( 1, $ids, true ), 'untagged/ro Uncategorized hidden on /en/' );
	devorba_assert( in_array( (int) $ro['term_id'], $get( array( 'devorba_lang' => 'all' ) ), true ), 'devorba_lang all' );
	devorba_test_go( home_url_raw( '/' ) );
	$ids = $get();
	devorba_assert( in_array( (int) $ro['term_id'], $ids, true ) && ! in_array( (int) $en['term_id'], $ids, true ), 'default request: only ro terms' );
	$post = devorba_test_post( array(), 'ro' );
	wp_set_object_terms( $post, array( (int) $en['term_id'] ), 'category' );
	devorba_assert_eq( array_map( 'intval', wp_get_object_terms( $post, 'category', array( 'fields' => 'ids' ) ) ), array( (int) $en['term_id'] ), 'terms of a post are not language-filtered' );
}

function test_get_pages_filtered() {
	$f = devorba_query_fixture();
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( get_pages(), 'ID' ) ), array( $f['page_ru'] ), 'get_pages on /ru/' );
	devorba_switch_language( 'en' );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( get_pages(), 'ID' ) ), array( $f['page_en'] ), 'get_pages follows a switched language' );
	devorba_switch_language( null );
	add_filter( 'devorba/current_language', static function () { return 'all'; } );
	devorba_assert_eq( count( get_pages() ), 3, 'get_pages with language all' );
	remove_all_filters( 'devorba/current_language' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( get_pages(), 'ID' ) ), array( $f['page_ro'] ), 'get_pages on /' );
}

function test_search_filtered() {
	devorba_query_fixture();
	$en = devorba_test_post( array( 'post_title' => 'Needle en' ), 'en' );
	devorba_test_post( array( 'post_title' => 'Needle ro' ), 'ro' );
	devorba_test_go( home_url_raw( '/en/?s=Needle' ) );
	devorba_assert( is_search(), 'is search' );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) ), array( $en ), 'search on /en/ only en' );
}

function test_archives_filtered() {
	$f = devorba_query_fixture();
	devorba_test_go( home_url_raw( '/en/' . gmdate( 'Y' ) . '/' ) );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) ), array( $f['post_en'] ), 'date archive only en' );
}

/**
 * A pilot migration: the Archives widget on /en/ listed months that only have posts in
 * another language, linking to an /en/YYYY/MM/ archive that answers 404. WPML lists only the
 * months of the current language.
 */
function test_archives_widget_lists_current_language_months_only() {
	devorba_test_langs();
	foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'numberposts' => -1, 'suppress_filters' => true ) ) as $p ) {
		wp_delete_post( $p->ID, true );
	}
	devorba_test_post( array( 'post_title' => 'Stire veche', 'post_date' => '2024-02-10 10:00:00' ), 'ro' );
	devorba_test_post( array( 'post_title' => 'News', 'post_date' => '2024-03-10 10:00:00' ), 'en' );
	devorba_test_go( home_url_raw( '/en/' ) );
	$en = (string) wp_get_archives( array( 'type' => 'monthly', 'echo' => false ) );
	devorba_test_go( home_url_raw( '/' ) );
	$ro = (string) wp_get_archives( array( 'type' => 'monthly', 'echo' => false ) );
	devorba_assert( false !== strpos( $en, '/2024/03/' ) && false === strpos( $en, '/2024/02/' ), 'on /en/ only the month with an en post' );
	devorba_assert( false !== strpos( $ro, '/2024/02/' ) && false === strpos( $ro, '/2024/03/' ), 'on / only the month with a ro post' );
}

function test_single_requests_keep_router_behaviour() {
	$f = devorba_query_fixture();
	$ro = get_post( $f['page_ro'] );
	$en = get_post( $f['page_en'] );
	devorba_test_go( home_url_raw( '/en/' . $en->post_name . '/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $f['page_en'], 'en page resolves under /en/' );
	devorba_test_go( home_url_raw( '/en/' . $ro->post_name . '/' ) );
	devorba_assert( is_404(), 'ro page under /en/ is 404' );
	devorba_test_go( home_url_raw( '/' . $ro->post_name . '/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $f['page_ro'], 'ro page resolves without prefix' );
}

function test_menus_not_filtered() {
	devorba_query_fixture();
	$menu = wp_create_nav_menu( 'Main' );
	wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Home', 'menu-item-url' => 'http://example.org/', 'menu-item-status' => 'publish' ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	$items = wp_get_nav_menu_items( $menu );
	devorba_assert_eq( is_array( $items ) ? count( $items ) : 0, 1, 'menu items visible on /en/' );
	devorba_assert( false !== strpos( (string) wp_nav_menu( array( 'menu' => $menu, 'echo' => false ) ), 'Home' ), 'wp_nav_menu renders' );
}

function test_one_join_per_query() {
	global $wpdb;
	devorba_query_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	$q = new WP_Query( array( 'post_type' => 'any', 'suppress_filters' => false ) );
	devorba_assert_eq( substr_count( $q->request, 'devorba_translations' ), 1, 'single join' );
}

function test_posts_page_is_filtered() {
	$f = devorba_query_fixture();
	$blog_ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'blog', 'post_title' => 'Blog' ), 'ro' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $f['page_ro'] );
	update_option( 'page_for_posts', $blog_ro );
	devorba_test_go( home_url_raw( '/blog/' ) );
	devorba_assert( is_home() && ! is_front_page(), 'posts page is a listing' );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) ), array( $f['post_ro'] ), 'posts page on / lists only ro posts' );
	$blog_en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'blog-en', 'post_title' => 'Blog en' ), 'en' );
	update_option( 'page_for_posts', $blog_en );
	devorba_test_go( home_url_raw( '/en/blog-en/' ) );
	devorba_assert( is_home(), 'en posts page is a listing' );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) ), array( $f['post_en'] ), 'posts page on /en/ lists only en posts' );
}

function test_get_pages_filter_without_wp_query_path() {
	$f = devorba_query_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	// Simulate an older core: the unfiltered list reaches the get_pages filter.
	$all   = array_map( 'get_post', array( $f['page_ro'], $f['page_en'], $f['page_ru'] ) );
	$out   = apply_filters( 'get_pages', $all, array( 'post_type' => 'page' ) );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( $out, 'ID' ) ), array( $f['page_en'] ), 'get_pages result filter keeps current language' );
	$out = apply_filters( 'get_pages', $all, array( 'post_type' => 'page', 'devorba_lang' => 'all' ) );
	devorba_assert_eq( count( $out ), 3, 'get_pages result filter honours devorba_lang all' );
}

function test_feed_filtered() {
	$f = devorba_query_fixture();
	devorba_test_go( home_url_raw( '/en/feed/' ) );
	devorba_assert( is_feed(), 'is feed' );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) ), array( $f['post_en'] ), 'feed lists only en posts' );
}

function test_sitemap_lists_all_languages() {
	$f = devorba_query_fixture();
	devorba_test_go( home_url_raw( '/' ) );
	$provider = new WP_Sitemaps_Posts();
	$urls     = wp_list_pluck( $provider->get_url_list( 1, 'post' ), 'loc' );
	sort( $urls );
	$want = array( get_permalink( $f['post_en'] ), get_permalink( $f['post_ro'] ), get_permalink( $f['post_ru'] ) );
	sort( $want );
	devorba_assert_eq( $urls, $want, 'post sitemap lists every language, each with its own URL' );
	devorba_assert( false !== strpos( (string) get_permalink( $f['post_en'] ), '/en/' ), 'en URL carries its prefix' );
	devorba_assert_eq( $provider->get_max_num_pages( 'post' ), 1, 'post sitemap page count' );

	devorba_switch_language( 'en' );
	$cat_en = wp_insert_term( 'News', 'category', array( 'slug' => 'news-sm' ) );
	devorba_switch_language( null );
	$cat_ro = wp_insert_term( 'Stiri', 'category', array( 'slug' => 'stiri-sm' ) );
	wp_set_object_terms( $f['post_en'], array( (int) $cat_en['term_id'] ), 'category' );
	wp_set_object_terms( $f['post_ro'], array( (int) $cat_ro['term_id'] ), 'category' );
	$terms = new WP_Sitemaps_Taxonomies();
	$locs  = wp_list_pluck( $terms->get_url_list( 1, 'category' ), 'loc' );
	devorba_assert( in_array( get_term_link( (int) $cat_en['term_id'], 'category' ), $locs, true ), 'taxonomy sitemap lists the en term' );
	devorba_assert( in_array( get_term_link( (int) $cat_ro['term_id'], 'category' ), $locs, true ), 'taxonomy sitemap lists the ro term' );
}

/**
 * Comments on: the ro and en posts, an untagged post, a post of a non-translatable type.
 */
function devorba_comments_fixture(): array {
	global $wpdb;
	$f = devorba_query_fixture();
	$wpdb->query( "DELETE FROM {$wpdb->comments}" );
	register_post_type( 'act_cmt', array( 'public' => true ) );
	$f['untagged'] = (int) wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'Untagged' ) );
	$wpdb->delete( \DeVorba\Installer::table(), array( 'element_type' => 'post_post', 'element_id' => $f['untagged'] ) );
	$f['local'] = (int) wp_insert_post( array( 'post_type' => 'act_cmt', 'post_status' => 'publish', 'post_title' => 'Local' ) );
	foreach ( array( 'post_ro', 'post_en', 'untagged', 'local' ) as $k ) {
		$f[ 'c_' . $k ] = (int) wp_insert_comment( array( 'comment_post_ID' => $f[ $k ], 'comment_content' => 'On ' . $k, 'comment_approved' => 1 ) );
	}
	return $f;
}

function devorba_comment_ids( array $args = array() ): array {
	$ids = array_map( 'intval', get_comments( array_merge( array( 'fields' => 'ids', 'orderby' => 'comment_ID', 'order' => 'ASC' ), $args ) ) );
	sort( $ids );
	return $ids;
}

function test_comments_filtered_by_post_language() {
	// A pilot site: the Recent Comments widget on /en/ listed the comment of a Romanian post.
	$f = devorba_comments_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_comment_ids(), array( $f['c_post_en'], $f['c_local'] ), 'on /en/: en posts and non-translatable types' );
	devorba_assert_eq( (int) get_comments( array( 'count' => true ) ), 2, 'counts filtered too' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_comment_ids(), array( $f['c_post_ro'], $f['c_untagged'], $f['c_local'] ), 'on /: ro, untagged (default language) and non-translatable' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_comment_ids(), array( $f['c_post_en'], $f['c_local'] ), 'same arguments in another language are not served from the cache' );

	devorba_assert_eq( devorba_comment_ids( array( 'post_id' => $f['post_ro'] ) ), array( $f['c_post_ro'] ), 'explicit post_id: not filtered' );
	devorba_assert_eq( devorba_comment_ids( array( 'devorba_lang' => 'all' ) ), array( $f['c_post_ro'], $f['c_post_en'], $f['c_untagged'], $f['c_local'] ), 'devorba_lang all' );
	devorba_assert_eq( devorba_comment_ids( array( 'post_type' => 'post' ) ), array( $f['c_post_en'] ), 'with the posts table already joined by core' );
	add_filter( 'devorba/filter_comments', '__return_false' );
	devorba_assert_eq( count( devorba_comment_ids() ), 4, 'devorba/filter_comments can disable' );
	remove_filter( 'devorba/filter_comments', '__return_false' );

	ob_start();
	the_widget( 'WP_Widget_Recent_Comments', array( 'number' => 5 ), array( 'before_widget' => '', 'after_widget' => '', 'before_title' => '', 'after_title' => '' ) );
	$widget = (string) ob_get_clean();
	devorba_assert( false !== strpos( $widget, (string) get_the_title( $f['post_en'] ) ) && false === strpos( $widget, (string) get_the_title( $f['post_ro'] ) ), 'Recent Comments widget lists the current language only' );

	set_current_screen( 'edit-comments' );
	devorba_assert_eq( count( devorba_comment_ids() ), 4, 'admin: not filtered' );
	devorba_assert_eq( devorba_comment_ids( array( 'devorba_lang' => 'en' ) ), array( $f['c_post_en'], $f['c_local'] ), 'admin: an explicit language applies' );
	unset( $GLOBALS['current_screen'] );
	unregister_post_type( 'act_cmt' );
}

function test_comment_filter_joins_through_the_post_type() {
	// Review: a stale row of the same post id under another post type must not duplicate comments,
	// and the join must use the (element_type, element_id) key, like the posts filter.
	global $wpdb;
	$f = devorba_comments_fixture();
	Translations::set( 'post_page', $f['post_en'], 'en' ); // stale row: post_en is a post, not a page
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( count( get_comments() ), 2, 'no duplicate from the stale row' );
	$sql = '';
	$grab = static function ( $clauses ) use ( &$sql ) {
		$sql = $clauses['join'] . ' WHERE ' . $clauses['where'];
		return $clauses;
	};
	add_filter( 'comments_clauses', $grab, 99 );
	get_comments( array( 'number' => 3 ) );
	remove_filter( 'comments_clauses', $grab, 99 );
	devorba_assert( false !== strpos( $sql, "CONCAT('post_', devorba_cp.post_type)" ), 'translations joined on the post type of the commented post: ' . $sql );
	devorba_assert( false === stripos( $sql, 'SELECT ID' ), 'no subquery' );
	unregister_post_type( 'act_cmt' );
}

/**
 * Six posts one day apart, ro and en in turns; each ro post is linked to the en one after it.
 *
 * @return array{ro:int[],en:int[]}
 */
function devorba_adjacent_fixture(): array {
	devorba_query_fixture();
	$out = array( 'ro' => array(), 'en' => array() );
	for ( $i = 1; $i <= 6; $i++ ) {
		$lang          = $i % 2 ? 'ro' : 'en';
		$out[ $lang ][] = devorba_test_post( array( 'post_title' => "Adj {$lang} {$i}", 'post_date' => "2020-01-0{$i} 10:00:00" ), $lang );
	}
	foreach ( $out['ro'] as $n => $id ) {
		Translations::set( 'post_post', $out['en'][ $n ], 'en', (int) Translations::row( 'post_post', $id )['group_id'], 'ro' );
	}
	return $out;
}

/**
 * IDs of the previous and next posts of $id (0 when there is none).
 *
 * @return int[]
 */
function devorba_adjacent_ids( int $id ): array {
	$GLOBALS['post'] = get_post( $id );
	$prev            = get_previous_post();
	$next            = get_next_post();
	return array( $prev instanceof \WP_Post ? (int) $prev->ID : 0, $next instanceof \WP_Post ? (int) $next->ID : 0 );
}

function test_adjacent_posts_stay_in_the_current_language() {
	$f = devorba_adjacent_fixture();
	foreach ( array( 0, 1 ) as $adjust ) {
		devorba_test_settings( array( 'adjust_ids' => $adjust ) );
		devorba_test_go( home_url_raw( '/' ) );
		devorba_assert_eq( devorba_adjacent_ids( $f['ro'][1] ), array( $f['ro'][0], $f['ro'][2] ), "ro: previous and next are ro (adjust {$adjust})" );
		devorba_assert_eq( devorba_adjacent_ids( $f['ro'][0] )[0], 0, "ro: nothing before the first (adjust {$adjust})" );
		$GLOBALS['post'] = get_post( $f['ro'][1] );
		$html            = get_the_post_navigation();
		devorba_assert( false !== strpos( $html, 'Adj ro 1' ) && false !== strpos( $html, 'Adj ro 5' ) && false === strpos( $html, 'Adj en' ), "ro: the navigation shows ro titles only (adjust {$adjust})" );
		devorba_assert( false === strpos( $html, 'href="' . get_permalink( $f['ro'][1] ) . '"' ), "ro: no link to the page itself (adjust {$adjust})" );
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq( devorba_adjacent_ids( $f['en'][1] ), array( $f['en'][0], $f['en'][2] ), "en: previous and next are en (adjust {$adjust})" );
	}
}

function test_adjacent_posts_untagged_all_and_untranslatable() {
	global $wpdb;
	$f = devorba_adjacent_fixture();
	// Without a row, a post is in the default language.
	$wpdb->delete( \DeVorba\Installer::table(), array( 'element_type' => 'post_post', 'element_id' => $f['ro'][0] ) );
	Translations::forget( 'post_post', array( $f['ro'][0] ) );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_adjacent_ids( $f['ro'][1] )[0], $f['ro'][0], 'an untagged post is a neighbour in the default language' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_adjacent_ids( $f['en'][0] )[0], 0, 'and not in another language' );

	// "All languages": not filtered.
	$all = static function () {
		return 'all';
	};
	add_filter( 'devorba/current_language', $all );
	devorba_assert_eq( devorba_adjacent_ids( $f['ro'][1] ), array( $f['en'][0], $f['en'][1] ), 'all languages: every post' );
	remove_filter( 'devorba/current_language', $all );

	// A type that is not translatable is not filtered.
	register_post_type( 'adj_local', array( 'public' => true ) );
	$ids = array();
	foreach ( array( 1, 2, 3 ) as $i ) {
		$ids[] = (int) wp_insert_post( array( 'post_type' => 'adj_local', 'post_status' => 'publish', 'post_title' => "L{$i}", 'post_date' => "2020-02-0{$i} 10:00:00" ) );
	}
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_adjacent_ids( $ids[1] ), array( $ids[0], $ids[2] ), 'a type that is not translatable keeps its neighbours' );
	unregister_post_type( 'adj_local' );
}

function test_adjacent_posts_in_same_term() {
	$f = devorba_adjacent_fixture();
	devorba_test_settings( array( 'adjust_ids' => 0 ) );
	$cat = (int) wp_insert_term( 'Adj shared', 'category' )['term_id'];
	foreach ( array_merge( $f['ro'], $f['en'] ) as $id ) {
		wp_set_object_terms( $id, array( $cat ), 'category' );
	}
	devorba_test_go( home_url_raw( '/' ) );
	$GLOBALS['post'] = get_post( $f['ro'][1] );
	$next            = get_next_post( true );
	devorba_assert( $next instanceof \WP_Post, 'a neighbour in the same category' );
	devorba_assert_eq( (int) $next->ID, $f['ro'][2], 'in the same category, the next post is ro' );
}
