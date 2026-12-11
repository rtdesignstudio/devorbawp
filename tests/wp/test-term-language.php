<?php
/**
 * A pilot migration: a term created while it is assigned to a post gets the post's language.
 */
use DeVorba\Admin\ListScreens;
use DeVorba\Admin\Stats;
use DeVorba\Core\Translations;

function devorba_tl_lang( string $name, string $taxonomy ): ?string {
	global $wpdb;
	$tt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tt.term_taxonomy_id FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.name = %s AND tt.taxonomy = %s ORDER BY tt.term_taxonomy_id DESC LIMIT 1", $name, $taxonomy ) );
	return $tt ? devorba_get_element_language( $tt, 'tax_' . $taxonomy ) : null;
}

function test_term_created_on_a_translation_gets_its_language() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_title' => 'Anvelope' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	// WP-CLI / code: the request language is the default one (ro).
	wp_set_post_tags( $en, array( 'tyres' ) );
	devorba_assert_eq( devorba_tl_lang( 'tyres', 'post_tag' ), 'en', 'a tag created on the en post is en' );
	wp_set_object_terms( $en, array( 'Winter' ), 'category', true );
	devorba_assert_eq( devorba_tl_lang( 'Winter', 'category' ), 'en', 'a category created by name on the en post is en' );
	wp_set_post_tags( $ro, array( 'anvelope' ) );
	devorba_assert_eq( devorba_tl_lang( 'anvelope', 'post_tag' ), 'ro', 'a tag created on the ro post stays ro' );

	// An existing term (created before, elsewhere) is not re-tagged when assigned.
	$old = wp_insert_term( 'vechi', 'post_tag' );
	wp_set_post_tags( $en, array( (int) $old['term_id'] ), true );
	devorba_assert_eq( devorba_get_element_language( (int) $old['term_taxonomy_id'], 'tax_post_tag' ), 'ro', 'an existing term keeps its language' );

	// Duplication still duplicates and links the terms (slug-lang), unchanged.
	$ru   = devorba_duplicate_post( $ro, 'ru' );
	$tags = wp_get_object_terms( $ru, 'post_tag' );
	devorba_assert_eq( wp_list_pluck( $tags, 'slug' ), array( 'anvelope-ru' ), 'duplication creates the ru tag' );
	$ro_tt = devorba_test_tt( (int) get_term_by( 'slug', 'anvelope', 'post_tag' )->term_id, 'post_tag' );
	devorba_assert_eq( devorba_get_translation( $ro_tt, 'ru', 'tax_post_tag' ), (int) $tags[0]->term_taxonomy_id, 'and links it' );
}

function test_term_created_by_the_block_editor_gets_the_post_language() {
	devorba_test_langs();
	wp_set_current_user( 1 );
	$_SERVER['REQUEST_URI']         = '/wp-json/wp/v2/tags';
	$_SERVER['HTTP_X_DEVORBA_LANG'] = 'en';
	\DeVorba\Core\Context::reset();
	$request = new \WP_REST_Request( 'POST', '/wp/v2/tags' );
	$request->set_param( 'name', 'brakes' );
	$response = rest_do_request( $request );
	devorba_assert_eq( $response->get_status(), 201, 'REST tag created' );
	devorba_assert_eq( devorba_tl_lang( 'brakes', 'post_tag' ), 'en', 'a tag created from the en editor is en' );
}

function test_overview_links_missing_terms_to_a_filtered_term_list() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$done    = wp_insert_term( 'Zzt done', 'category' );
	$done_en = Translations::translation( 'tax_category', (int) $done['term_taxonomy_id'], 'en' );
	devorba_assert_eq( $done_en, null, 'setup' );
	\DeVorba\Core\Duplicator::duplicate_term( (int) $done['term_taxonomy_id'], 'en' );
	$missing = wp_insert_term( 'Zzt missing', 'category' );

	// Only terms are missing once there are no posts.
	$link  = '';
	$posts = get_posts( array( 'post_type' => 'any', 'numberposts' => -1, 'devorba_lang' => 'all', 'fields' => 'ids', 'post_status' => 'any' ) );
	foreach ( $posts as $id ) {
		wp_delete_post( $id, true );
	}
	delete_transient( Stats::TRANSIENT );
	foreach ( Stats::get()['todo'] as $item ) {
		if ( 'en' === ( $item['lang'] ?? '' ) ) {
			$link = (string) $item['link'];
		}
	}
	devorba_assert( false !== strpos( $link, 'edit-tags.php' ), 'the to-do links to a term list: ' . $link );
	$args = devorba_admin_args( $link );
	devorba_assert_eq( $args['devorba_missing'] ?? null, 'en', 'filtered to what is missing in en' );

	$found = get_terms(
		array(
			'taxonomy'                => 'category',
			'hide_empty'              => false,
			'fields'                  => 'ids',
			'devorba_lang'            => 'ro',
			ListScreens::MISSING_VAR  => 'en',
			'search'                  => 'Zzt',
		)
	);
	devorba_assert_eq( array_map( 'intval', $found ), array( (int) $missing['term_id'] ), 'the filtered term list holds only the terms without an en translation' );

	$_GET = array( 'devorba_missing' => 'en' );
	devorba_assert_eq( ListScreens::missing_term_language( 'category' ), 'en', 'term list accepts the filter' );
	$_GET = array( 'devorba_missing' => 'ro' );
	devorba_assert_eq( ListScreens::missing_term_language( 'category' ), null, 'not the default language' );
}

function test_term_language_only_for_a_taxonomy_of_the_post_type() {
	devorba_test_langs();
	register_taxonomy( 'zz_genre', 'page' );
	devorba_test_settings( array( 'taxonomies' => array( 'zz_genre' => 1 ) ) );
	try {
		$ro = devorba_test_post( array( 'post_title' => 'Zz' ), 'ro' );
		$en = devorba_duplicate_post( $ro, 'en' );
		wp_set_object_terms( $en, array( 'zz-wrong' ), 'zz_genre' );
		devorba_assert_eq( devorba_tl_lang( 'zz-wrong', 'zz_genre' ), 'ro', 'a taxonomy the post type does not use: the term keeps the request language' );
	} finally {
		unregister_taxonomy( 'zz_genre' );
	}
}
