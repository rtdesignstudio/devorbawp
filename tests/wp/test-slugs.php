<?php
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;

/**
 * Link $id into the translation group of $source as $lang.
 */
function devorba_slugs_link( string $type, int $source, int $id, string $lang ): void {
	Translations::set( $type, $id, $lang, (int) Translations::row( $type, $source )['group_id'], 'ro' );
}

/**
 * Insert a post in $lang through the new-element language (as the editor does), not tagged afterwards.
 */
function devorba_slugs_insert_in( string $lang, array $args ): int {
	devorba_switch_language( $lang );
	try {
		$id = wp_insert_post( array_merge( array( 'post_status' => 'publish', 'post_type' => 'post', 'post_title' => 'T' ), $args ), true );
	} finally {
		devorba_switch_language( null );
	}
	if ( is_wp_error( $id ) ) {
		throw new \Exception( $id->get_error_message() );
	}
	return (int) $id;
}

function test_same_slug_allowed_across_languages() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre' ), 'ro' );
	$en = devorba_slugs_insert_in( 'en', array( 'post_type' => 'page', 'post_name' => 'despre' ) );
	devorba_assert_eq( devorba_get_element_language( $en, 'post_page' ), 'en', 'new page tagged en' );
	devorba_assert_eq( get_post( $en )->post_name, 'despre', 'en page keeps the ro slug (new post)' );
	devorba_slugs_link( 'post_page', $ro, $en, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'About', 'post_name' => 'despre' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'despre', 'en page keeps the slug on update' );
	$ro2 = devorba_slugs_insert_in( 'ro', array( 'post_type' => 'page', 'post_name' => 'despre' ) );
	devorba_assert_eq( get_post( $ro2 )->post_name, 'despre-2', 'second ro page gets despre-2' );
	$en2 = devorba_slugs_insert_in( 'en', array( 'post_type' => 'page', 'post_name' => 'despre' ) );
	devorba_assert_eq( get_post( $en2 )->post_name, 'despre-2', 'second en page gets despre-2 (suffix counted per language)' );

	// Flat types, and untagged posts counted as the default language.
	$p_ro = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'Stire', 'post_name' => 'stire' ) );
	Translations::remove( 'post_post', $p_ro );
	$p_ru = devorba_slugs_insert_in( 'ru', array( 'post_name' => 'stire' ) );
	devorba_assert_eq( get_post( $p_ru )->post_name, 'stire', 'ru post shares the slug of an untagged post' );
	$p_ro2 = devorba_slugs_insert_in( 'ro', array( 'post_name' => 'stire' ) );
	devorba_assert_eq( get_post( $p_ro2 )->post_name, 'stire-2', 'ro post clashes with the untagged (default-language) post' );

	// Reserved slugs keep the core behaviour.
	$feed = devorba_slugs_insert_in( 'en', array( 'post_type' => 'page', 'post_name' => 'feed' ) );
	devorba_assert( 'feed' !== get_post( $feed )->post_name, 'reserved slug still renamed' );

	// Direct call in the ro context.
	devorba_assert_eq( wp_unique_post_slug( 'despre', 0, 'publish', 'page', 0 ), 'despre-3', 'ro context: suffix skips ro slugs only' );
}

function test_same_slug_attachments_keep_core_behaviour() {
	devorba_test_langs();
	devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'poza' ), 'ro' );
	devorba_switch_language( 'en' );
	try {
		$att = wp_insert_attachment( array( 'post_title' => 'Poza', 'post_name' => 'poza', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ) );
	} finally {
		devorba_switch_language( null );
	}
	devorba_assert( 'poza' !== get_post( $att )->post_name, 'attachment slug stays globally unique' );
}

function test_duplicate_keeps_source_slug() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre', 'post_title' => 'Despre' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert( is_int( $en ) && $en > 0, 'duplicated' );
	devorba_assert_eq( get_post( $en )->post_name, 'despre', 'draft copy carries the source slug' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'despre', 'published with the original title: the source slug is kept' );
	devorba_assert_eq( get_permalink( $en ), home_url_raw( '/en/despre/' ), 'en permalink uses the shared slug' );
}

/**
 * ro page 'despre' with its en translation 'despre' (same slug); no ru.
 */
function devorba_slugs_pages(): array {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre', 'post_title' => 'Despre' ), 'ro' );
	$en = devorba_slugs_insert_in( 'en', array( 'post_type' => 'page', 'post_name' => 'despre', 'post_title' => 'About' ) );
	devorba_slugs_link( 'post_page', $ro, $en, 'en' );
	return array(
		'ro' => $ro,
		'en' => $en,
	);
}

function test_prefixed_request_resolves_same_slug_translation() {
	$ids = devorba_slugs_pages();
	devorba_assert_eq( get_post( $ids['en'] )->post_name, 'despre', 'fixture: shared slug' );
	devorba_test_go( home_url_raw( '/en/despre/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $ids['en'], '/en/despre/ resolves to the en page' );
	devorba_assert( have_posts() && (int) $GLOBALS['wp_query']->posts[0]->ID === $ids['en'], '/en/despre/ holds the en page' );
	devorba_assert( empty( redirect_canonical( home_url_raw( '/en/despre/' ), false ) ), '/en/despre/ is canonical' );
	devorba_test_go( home_url_raw( '/despre/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $ids['ro'], '/despre/ resolves to the ro page' );
	devorba_assert( empty( redirect_canonical( home_url_raw( '/despre/' ), false ) ), '/despre/ is canonical' );
	devorba_test_go( home_url_raw( '/ru/despre/' ) );
	devorba_assert( is_404() && null === get_queried_object(), '/ru/despre/ (no ru) is 404' );
	devorba_assert( empty( redirect_canonical( home_url_raw( '/ru/despre/' ), false ) ), '/ru/despre/ is not redirected to another language' );

	// Posts (name queries) too.
	$p_ro = devorba_test_post( array( 'post_name' => 'stire', 'post_title' => 'Stire' ), 'ro' );
	$p_en = devorba_slugs_insert_in( 'en', array( 'post_name' => 'stire', 'post_title' => 'News' ) );
	devorba_assert_eq( get_post( $p_en )->post_name, 'stire', 'fixture: shared post slug' );
	devorba_test_go( home_url_raw( '/en/stire/' ) );
	devorba_assert( is_single() && get_queried_object_id() === $p_en, '/en/stire/ resolves to the en post' );
	devorba_assert_eq( (int) $GLOBALS['wp_query']->post_count, 1, '/en/stire/ holds one post' );
	devorba_test_go( home_url_raw( '/stire/' ) );
	devorba_assert( is_single() && get_queried_object_id() === $p_ro, '/stire/ resolves to the ro post' );
	devorba_test_go( home_url_raw( '/ru/stire/' ) );
	devorba_assert( is_404(), '/ru/stire/ (no ru) is 404' );
	devorba_assert( empty( redirect_canonical( home_url_raw( '/ru/stire/' ), false ) ), '/ru/stire/ is not redirected to another language' );

	// Secondary queries follow the current language, or devorba_lang.
	devorba_test_go( home_url_raw( '/en/' ) );
	$q = new WP_Query( array( 'pagename' => 'despre' ) );
	devorba_assert( 1 === $q->post_count && (int) $q->posts[0]->ID === $ids['en'], 'secondary pagename query on /en/ gets the en page' );
	$q = new WP_Query( array( 'name' => 'stire' ) );
	devorba_assert( 1 === $q->post_count && (int) $q->posts[0]->ID === $p_en, 'secondary name query on /en/ gets the en post' );
	$q = new WP_Query( array( 'pagename' => 'despre', 'devorba_lang' => 'ro' ) );
	devorba_assert( 1 === $q->post_count && (int) $q->posts[0]->ID === $ids['ro'], 'devorba_lang=ro picks the ro page' );
}

function test_hierarchical_same_slugs() {
	devorba_test_langs();
	$parent_ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'servicii' ), 'ro' );
	$child_ro  = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'acte', 'post_parent' => $parent_ro ), 'ro' );
	$parent_en = devorba_duplicate_post( $parent_ro, 'en' );
	wp_update_post( array( 'ID' => $parent_en, 'post_status' => 'publish' ) );
	$child_en = devorba_duplicate_post( $child_ro, 'en' );
	wp_update_post( array( 'ID' => $child_en, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $child_en )->post_parent, $parent_en, 'en child under the en parent' );
	devorba_assert_eq( get_post( $child_en )->post_name, 'acte', 'en child keeps the slug' );
	devorba_assert_eq( get_post( $parent_en )->post_name, 'servicii', 'en parent keeps the slug' );
	devorba_assert_eq( get_permalink( $child_en ), home_url_raw( '/en/servicii/acte/' ), 'en child permalink' );

	devorba_test_go( home_url_raw( '/en/servicii/acte/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $child_en, '/en/servicii/acte/ is the en child' );
	devorba_test_go( home_url_raw( '/servicii/acte/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $child_ro, '/servicii/acte/ is the ro child' );
	devorba_test_go( home_url_raw( '/en/servicii/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $parent_en, '/en/servicii/ is the en parent' );
	devorba_test_go( home_url_raw( '/ru/servicii/acte/' ) );
	devorba_assert( is_404(), '/ru/servicii/acte/ is 404' );

	// An en child under an untranslated (ro) parent: the path follows the real parent.
	$orphan = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'taxe', 'post_parent' => $parent_ro ), 'en' );
	devorba_assert_eq( get_permalink( $orphan ), home_url_raw( '/en/servicii/taxe/' ), 'mixed-parent permalink' );
	devorba_test_go( home_url_raw( '/en/servicii/taxe/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $orphan, 'mixed-parent path resolves to the en leaf' );
}

function test_cpt_and_post_same_slugs() {
	devorba_test_langs();
	devorba_routing_register_cpt( 'proiect' );
	register_post_type( 'sectie', array( 'public' => true, 'label' => 'sectie', 'hierarchical' => true, 'rewrite' => array( 'slug' => 'sectie' ) ) );
	try {
		Settings::update(
			array_merge(
				Settings::get(),
				array(
					'post_types' => array_merge( Settings::get()['post_types'], array( 'proiect' => 1, 'sectie' => 1 ) ),
					'slugs'      => array(
						'post_type' => array( 'proiect' => array( 'en' => 'project' ) ),
						'taxonomy'  => array(),
					),
				)
			)
		);
		flush_rewrite_rules( false );
		$ro = devorba_test_post( array( 'post_type' => 'proiect', 'post_name' => 'x' ), 'ro' );
		$en = devorba_slugs_insert_in( 'en', array( 'post_type' => 'proiect', 'post_name' => 'x' ) );
		devorba_slugs_link( 'post_proiect', $ro, $en, 'en' );
		devorba_assert_eq( get_post( $en )->post_name, 'x', 'CPT translation keeps the slug' );
		devorba_assert_eq( get_permalink( $en ), home_url_raw( '/en/project/x/' ), 'en CPT permalink' );
		devorba_test_go( home_url_raw( '/en/project/x/' ) );
		devorba_assert( is_singular( 'proiect' ) && get_queried_object_id() === $en, '/en/project/x/ is the en item' );
		devorba_test_go( home_url_raw( '/proiect/x/' ) );
		devorba_assert( is_singular( 'proiect' ) && get_queried_object_id() === $ro, '/proiect/x/ is the ro item' );
		devorba_test_go( home_url_raw( '/ru/proiect/x/' ) );
		devorba_assert( is_404(), '/ru/proiect/x/ is 404' );

		// A post with the same slug as the CPT items does not interfere.
		$post_en = devorba_slugs_insert_in( 'en', array( 'post_name' => 'x' ) );
		devorba_assert_eq( get_post( $post_en )->post_name, 'x', 'post shares the slug with CPT items' );
		devorba_test_go( home_url_raw( '/en/x/' ) );
		devorba_assert( is_single() && get_queried_object_id() === $post_en, '/en/x/ is the en post' );
		devorba_test_go( home_url_raw( '/en/project/x/' ) );
		devorba_assert( is_singular( 'proiect' ) && get_queried_object_id() === $en, '/en/project/x/ still the en item' );

		// Hierarchical CPT.
		$s_ro = devorba_test_post( array( 'post_type' => 'sectie', 'post_name' => 'nord' ), 'ro' );
		$s_en = devorba_slugs_insert_in( 'en', array( 'post_type' => 'sectie', 'post_name' => 'nord' ) );
		devorba_assert_eq( get_post( $s_en )->post_name, 'nord', 'hierarchical CPT translation keeps the slug' );
		devorba_test_go( home_url_raw( '/en/sectie/nord/' ) );
		devorba_assert( is_singular( 'sectie' ) && get_queried_object_id() === $s_en, '/en/sectie/nord/ is the en item' );
		devorba_test_go( home_url_raw( '/sectie/nord/' ) );
		devorba_assert( is_singular( 'sectie' ) && get_queried_object_id() === $s_ro, '/sectie/nord/ is the ro item' );
		devorba_test_go( home_url_raw( '/ru/sectie/nord/' ) );
		devorba_assert( is_404(), '/ru/sectie/nord/ is 404' );
	} finally {
		unregister_post_type( 'proiect' );
		unregister_post_type( 'sectie' );
	}
}

function test_page_and_post_same_slug_in_other_languages() {
	devorba_test_langs();
	$page_ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'evenimente' ), 'ro' );
	$post_en = devorba_test_post( array( 'post_name' => 'evenimente' ), 'en' );
	devorba_test_go( home_url_raw( '/en/evenimente/' ) );
	devorba_assert( is_single() && get_queried_object_id() === $post_en, '/en/evenimente/ is the en post, not a ro page 404' );
	devorba_test_go( home_url_raw( '/evenimente/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $page_ro, '/evenimente/ is the ro page' );
}

function test_untagged_default_language_same_slug() {
	devorba_test_langs();
	$ro = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'X', 'post_name' => 'x' ) );
	Translations::remove( 'post_page', $ro );
	$en = devorba_slugs_insert_in( 'en', array( 'post_type' => 'page', 'post_name' => 'x' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'x', 'en page shares the slug of the untagged page' );
	devorba_test_go( home_url_raw( '/x/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $ro, '/x/ is the untagged page' );
	devorba_test_go( home_url_raw( '/en/x/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $en, '/en/x/ is the en page' );
}

function test_default_language_wins_when_translation_is_older() {
	devorba_test_langs();
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'contact' ), 'en' );
	$ro = devorba_slugs_insert_in( 'ro', array( 'post_type' => 'page', 'post_name' => 'contact' ) );
	devorba_assert_eq( get_post( $ro )->post_name, 'contact', 'ro page shares the slug of an older en page' );
	devorba_test_go( home_url_raw( '/contact/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $ro, '/contact/ is the ro page' );
	devorba_test_go( home_url_raw( '/en/contact/' ) );
	devorba_assert( is_page() && get_queried_object_id() === $en, '/en/contact/ is the en page' );
}

function test_posts_page_with_shared_slug() {
	devorba_test_langs();
	$post_ro = devorba_test_post( array( 'post_name' => 'a' ), 'ro' );
	$post_en = devorba_test_post( array( 'post_name' => 'b' ), 'en' );
	$blog_ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'blog' ), 'ro' );
	$blog_en = devorba_slugs_insert_in( 'en', array( 'post_type' => 'page', 'post_name' => 'blog' ) );
	devorba_slugs_link( 'post_page', $blog_ro, $blog_en, 'en' );
	$front = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'acasa' ), 'ro' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $front );
	update_option( 'page_for_posts', $blog_ro );
	devorba_test_go( home_url_raw( '/en/blog/' ) );
	devorba_assert( is_home() && ! is_page() && get_queried_object_id() === $blog_en, '/en/blog/ is the en posts page' );
	devorba_assert( in_array( $post_en, array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) ), true ), '/en/blog/ lists en posts' );
	devorba_test_go( home_url_raw( '/blog/' ) );
	devorba_assert( is_home() && get_queried_object_id() === $blog_ro, '/blog/ is the ro posts page' );
	devorba_assert( in_array( $post_ro, array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) ), true ), '/blog/ lists ro posts' );
}

function test_posts_page_older_translation_is_not_singular() {
	devorba_test_langs();
	update_option( 'posts_per_page', 1 );
	foreach ( array( 'a1', 'a2', 'a3' ) as $name ) {
		devorba_test_post( array( 'post_name' => $name ), 'ro' );
	}
	$blog_en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'zzblog' ), 'en' );
	$blog_ro = devorba_slugs_insert_in( 'ro', array( 'post_type' => 'page', 'post_name' => 'zzblog' ) );
	Translations::set( 'post_page', $blog_ro, 'ro', (int) Translations::row( 'post_page', $blog_en )['group_id'], 'en' );
	$front = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'acasa' ), 'ro' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $front );
	update_option( 'page_for_posts', $blog_ro );
	devorba_test_go( home_url_raw( '/zzblog/' ) );
	devorba_assert( is_home() && get_queried_object_id() === $blog_ro, '/zzblog/ is the ro posts page' );
	devorba_assert( ! is_singular(), 'posts page is not singular' );
	devorba_assert_eq( (int) $GLOBALS['wp_query']->post_count, 1, 'posts page is paginated (posts_per_page=1)' );
	$q = new WP_Query( array( 'pagename' => 'zzblog', 'devorba_lang' => 'ro' ) );
	devorba_assert( $q->is_home && ! $q->is_singular && 1 === $q->post_count, 'secondary query: posts page, not singular, paginated' );
}

function test_posts_page_candidate_switched_to_ordinary_page() {
	devorba_test_langs();
	devorba_test_post( array( 'post_name' => 'a1' ), 'ro' );
	$blog_en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'blog' ), 'en' );
	$page_ro = devorba_slugs_insert_in( 'ro', array( 'post_type' => 'page', 'post_name' => 'blog' ) );
	$front   = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'acasa' ), 'ro' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $front );
	update_option( 'page_for_posts', $blog_en );
	devorba_test_go( home_url_raw( '/blog/' ) );
	devorba_assert( is_page() && ! is_home() && get_queried_object_id() === $page_ro, '/blog/ is the ordinary ro page' );
	devorba_assert( is_singular(), 'ordinary page is singular' );
	devorba_assert( 1 === (int) $GLOBALS['wp_query']->post_count && (int) $GLOBALS['wp_query']->posts[0]->ID === $page_ro, 'holds only the ro page' );
}

function test_attachment_and_post_same_slug_prefers_post_in_language() {
	devorba_test_langs();
	devorba_switch_language( 'en' );
	try {
		$att = wp_insert_attachment( array( 'post_title' => 'X', 'post_name' => 'xatt', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ) );
	} finally {
		devorba_switch_language( null );
	}
	devorba_assert_eq( get_post( $att )->post_name, 'xatt', 'fixture: attachment slug' );
	$post_ro = devorba_test_post( array( 'post_name' => 'xatt' ), 'ro' );
	$post_en = devorba_slugs_insert_in( 'en', array( 'post_name' => 'xatt' ) );
	devorba_assert_eq( get_post( $post_en )->post_name, 'xatt', 'fixture: en post shares the slug' );
	devorba_test_go( home_url_raw( '/en/xatt/' ) );
	devorba_assert( is_single() && get_queried_object_id() === $post_en, '/en/xatt/ is the en post, not the attachment' );
	devorba_test_go( home_url_raw( '/xatt/' ) );
	devorba_assert( is_single() && get_queried_object_id() === $post_ro, '/xatt/ is the ro post' );
}

function test_post_fallback_ignores_unpublished_posts() {
	devorba_test_langs();
	devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'ascuns' ), 'ro' );
	$draft = devorba_test_post( array( 'post_name' => 'ascuns', 'post_status' => 'draft' ), 'en' );
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_name' => 'ascuns' ), array( 'ID' => $draft ) );
	clean_post_cache( $draft );
	$trash = devorba_test_post( array( 'post_name' => 'ascuns-t' ), 'en' );
	$wpdb->update( $wpdb->posts, array( 'post_name' => 'ascuns', 'post_status' => 'trash' ), array( 'ID' => $trash ) );
	clean_post_cache( $trash );
	devorba_test_go( home_url_raw( '/en/ascuns/' ) );
	devorba_assert( is_404(), '/en/ascuns/ with only a draft/trashed en post is 404' );
	devorba_assert( 0 === get_queried_object_id(), 'no queried object' );
}

function test_old_slug_redirect_follows_language() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_name' => 'old', 'post_title' => 'Vechi' ), 'ro' );
	$en = devorba_slugs_insert_in( 'en', array( 'post_name' => 'old', 'post_title' => 'Old' ) );
	wp_update_post( array( 'ID' => $ro, 'post_name' => 'nou' ) );
	wp_update_post( array( 'ID' => $en, 'post_name' => 'new' ) );
	devorba_assert_eq( get_post_meta( $en, '_wp_old_slug', true ), 'old', 'fixture: en old slug stored' );
	$captured = null;
	$capture  = static function ( $link ) use ( &$captured ) {
		$captured = $link;
		return '';
	};
	add_filter( 'old_slug_redirect_url', $capture );
	try {
		devorba_test_go( home_url_raw( '/en/old/' ) );
		$captured = null;
		wp_old_slug_redirect();
		devorba_assert_eq( $captured, get_permalink( $en ), '/en/old/ redirects to the en post' );
		devorba_test_go( home_url_raw( '/old/' ) );
		$captured = null;
		wp_old_slug_redirect();
		devorba_assert_eq( $captured, get_permalink( $ro ), '/old/ redirects to the ro post' );
		devorba_test_go( home_url_raw( '/ru/old/' ) );
		$captured = null;
		wp_old_slug_redirect();
		devorba_assert( null === $captured, '/ru/old/ (no ru) is not redirected' );
	} finally {
		remove_filter( 'old_slug_redirect_url', $capture );
	}
}

/**
 * A long slug with a suffix is cut like core cuts it, without core's _truncate_post_slug()
 * (deprecated in WordPress 7.2): on a character boundary when the slug is percent-encoded.
 */
function test_long_slug_suffix_is_truncated_without_the_deprecated_core_function() {
	devorba_assert( false === strpos( (string) file_get_contents( DEVORBA_PATH . 'includes/core/class-slugs.php' ), '_truncate_post_slug(' ), 'the deprecated core function is not called' );
	devorba_assert_eq( \DeVorba\Core\Slugs::truncate( str_repeat( 'a', 210 ), 198 ), str_repeat( 'a', 198 ), 'a plain slug is cut at the length' );
	devorba_assert_eq( \DeVorba\Core\Slugs::truncate( str_repeat( 'a', 197 ) . '-bc', 198 ), str_repeat( 'a', 197 ), 'no trailing dash' );
	devorba_assert_eq( \DeVorba\Core\Slugs::truncate( 'short', 198 ), 'short', 'a short slug is kept' );
	$encoded = str_repeat( '%d1%8f', 40 ); // 40 x "я", 240 bytes encoded.
	$cut     = \DeVorba\Core\Slugs::truncate( $encoded, 197 );
	devorba_assert( strlen( $cut ) <= 197 && 0 === strlen( $cut ) % 6, 'an encoded slug is cut between characters' );
	devorba_assert_eq( $cut, substr( $encoded, 0, strlen( $cut ) ), 'the start of the slug is kept' );

	devorba_test_langs();
	$deprecated = array();
	$watch      = static function ( $fn ) use ( &$deprecated ) {
		$deprecated[] = $fn;
	};
	add_action( 'deprecated_function_run', $watch );
	$long = str_repeat( 'x', 200 );
	devorba_test_post( array( 'post_type' => 'page', 'post_name' => $long ), 'en' );
	$en2 = devorba_slugs_insert_in( 'en', array( 'post_type' => 'page', 'post_name' => $long ) );
	remove_action( 'deprecated_function_run', $watch );
	devorba_assert_eq( get_post( $en2 )->post_name, str_repeat( 'x', 198 ) . '-2', 'the suffix fits in 200 characters' );
	devorba_assert_eq( $deprecated, array(), 'no deprecated function runs' );
}

/**
 * A pilot migration: a duplicated translation kept the original's slug (/en/despre-noi/). Its slug
 * now follows its translated title until it is published or set by hand.
 */
function test_translation_slug_follows_translated_title() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Despre noi', 'post_name' => 'despre-noi' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( get_post( $en )->post_name, 'despre-noi', 'setup: the duplicate starts with the original slug' );
	wp_update_post( array( 'ID' => $en, 'post_content' => 'x' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'despre-noi', 'title still the original\'s: slug kept' );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'About us' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'about-us', 'draft saved with a translated title: slug from it' );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'About our garage' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'about-our-garage', 'a draft follows its title' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'about-our-garage', 'published with it' );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'About' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'about-our-garage', 'a published translation keeps its slug when the title changes' );
	devorba_assert_eq( get_post( $ro )->post_name, 'despre-noi', 'the original is untouched' );

	// Cyrillic title, published through REST (block editor): WordPress percent-encodes it.
	wp_set_current_user( 1 );
	$ru      = devorba_duplicate_post( $ro, 'ru' );
	$request = new \WP_REST_Request( 'POST', '/wp/v2/pages/' . $ru );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( (string) wp_json_encode( array( 'status' => 'publish', 'title' => 'О нас' ) ) );
	devorba_assert_eq( rest_do_request( $request )->get_status(), 200, 'REST publish ok' );
	devorba_assert_eq( get_post( $ru )->post_name, sanitize_title( 'О нас' ), 'ru slug from the Cyrillic title, as sanitize_title() makes it' );
	devorba_assert_eq( get_post( $ru )->post_name, '%d0%be-%d0%bd%d0%b0%d1%81', 'percent-encoded' );
}

function test_translation_slug_set_by_hand_is_kept_and_unique_per_language() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_title' => 'Anvelope de iarnă', 'post_name' => 'anvelope-iarna' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_name' => 'my-own-slug' ) );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'Winter tyres', 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'my-own-slug', 'a slug set by hand is never replaced' );

	// A slug sent with the save (classic editor permalink field) wins too.
	$ro2 = devorba_test_post( array( 'post_title' => 'Frâne', 'post_name' => 'frane' ), 'ro' );
	$en2 = devorba_duplicate_post( $ro2, 'en' );
	wp_update_post( array( 'ID' => $en2, 'post_title' => 'Brakes', 'post_name' => 'brake-service' ) );
	devorba_assert_eq( get_post( $en2 )->post_name, 'brake-service', 'a slug changed in the same save wins' );

	// Unique among the posts of the language only.
	devorba_test_post( array( 'post_title' => 'Oil', 'post_name' => 'oil' ), 'ro' );
	devorba_test_post( array( 'post_title' => 'Oil', 'post_name' => 'oil-change' ), 'en' );
	$ro3 = devorba_test_post( array( 'post_title' => 'Ulei', 'post_name' => 'ulei' ), 'ro' );
	$en3 = devorba_duplicate_post( $ro3, 'en' );
	wp_update_post( array( 'ID' => $en3, 'post_title' => 'Oil change', 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en3 )->post_name, 'oil-change-2', 'unique among the en posts' );
	$en4 = devorba_duplicate_post( devorba_test_post( array( 'post_title' => 'Ulei 2', 'post_name' => 'ulei-2' ), 'ro' ), 'en' );
	wp_update_post( array( 'ID' => $en4, 'post_title' => 'Oil', 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en4 )->post_name, 'oil', 'a ro post with the same slug does not count' );
}

function test_legacy_translation_with_original_slug() {
	devorba_test_langs();
	// Translations from an older version carry the original's slug and no record.
	$ro = devorba_test_post( array( 'post_title' => 'Servicii', 'post_name' => 'servicii' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	delete_post_meta( $en, \DeVorba\Core\Slugs::AUTO_SLUG_META );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'Services', 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'services', 'an unpublished one gets its slug at its first publish' );

	$ru = devorba_duplicate_post( $ro, 'ru' );
	delete_post_meta( $ru, \DeVorba\Core\Slugs::AUTO_SLUG_META );
	wp_update_post( array( 'ID' => $ru, 'post_status' => 'publish' ) );
	wp_update_post( array( 'ID' => $ru, 'post_title' => 'Услуги' ) );
	devorba_assert_eq( get_post( $ru )->post_name, 'servicii', 'a published one keeps its address (it may be linked already)' );
}

/**
 * Review: a translation already published on the shared slug is never renamed (pages get no
 * old-slug redirect), neither by its own later saves nor by Sync's saves.
 */
function test_published_translation_on_shared_slug_keeps_it() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Contacte', 'post_name' => 'contacte' ), 'ro' );
	// As `wp devorba duplicate --status=publish`: published with the original's title.
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'contacte', 'setup: published on the shared slug' );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'Contacts' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'contacte', 'a later title translation keeps the published slug' );

	// Sync saves the translation after a change of the original.
	$ro2 = devorba_test_post( array( 'post_title' => 'Știri', 'post_name' => 'stiri', 'post_date' => '2020-01-01 10:00:00' ), 'ro' );
	$en2 = devorba_duplicate_post( $ro2, 'en' );
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_title' => 'News', 'post_status' => 'publish' ), array( 'ID' => $en2 ) );
	clean_post_cache( $en2 );
	wp_update_post( array( 'ID' => $ro2, 'post_title' => 'Știri noi', 'post_date' => '2021-02-02 10:00:00' ) );
	devorba_assert_eq( get_post( $en2 )->post_date, '2021-02-02 10:00:00', 'setup: the date was synced' );
	devorba_assert_eq( get_post( $en2 )->post_name, 'stiri', 'a Sync save does not rename the translation' );
}

function test_auto_slug_marker_written_after_the_save() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_title' => 'Prețuri', 'post_name' => 'preturi' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	$seen = null;
	$spy  = static function ( $data, $postarr ) use ( &$seen, $en ) {
		if ( (int) ( $postarr['ID'] ?? 0 ) === $en ) {
			$seen = get_post_meta( $en, \DeVorba\Core\Slugs::AUTO_SLUG_META, true );
		}
		return $data;
	};
	add_filter( 'wp_insert_post_data', $spy, 99, 2 );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'Prices' ) );
	remove_filter( 'wp_insert_post_data', $spy, 99 );
	devorba_assert_eq( $seen, 'preturi', 'the marker is not written before the post is saved' );
	devorba_assert_eq( get_post_meta( $en, \DeVorba\Core\Slugs::AUTO_SLUG_META, true ), 'prices', 'a saved slug is recorded' );
}

function test_translation_published_once_is_never_renamed() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Echipa', 'post_name' => 'echipa' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'draft' ) );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'Team' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'echipa', 'published once, back to draft, retitled: slug kept' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en )->post_name, 'echipa', 'and when published again' );
}
