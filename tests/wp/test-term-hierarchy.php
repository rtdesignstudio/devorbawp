<?php
/**
 * A pilot migration: WordPress stores the parent => children map of a hierarchical taxonomy in the
 * {taxonomy}_children option (_get_term_hierarchy()). When its query was language-filtered, the
 * map held the parents of whichever language rebuilt it last, so in the other languages
 * get_categories( child_of ) returned nothing and a category archive lost the posts of its
 * child categories.
 */
use DeVorba\Core\Translations;

/**
 * ro and en parent categories, each with one child, and an en post only in the en child.
 */
function devorba_th_fixture(): array {
	devorba_test_langs();
	$out = array();
	foreach ( array( 'ro' => 'Produse', 'en' => 'Products' ) as $lang => $name ) {
		$parent = wp_insert_term( $name, 'category' );
		$child  = wp_insert_term( $name . ' child', 'category', array( 'parent' => (int) $parent['term_id'] ) );
		Translations::set( 'tax_category', (int) $parent['term_taxonomy_id'], $lang );
		Translations::set( 'tax_category', (int) $child['term_taxonomy_id'], $lang );
		$out[ $lang ] = array(
			'parent' => (int) $parent['term_id'],
			'child'  => (int) $child['term_id'],
			'slug'   => get_term( (int) $parent['term_id'], 'category' )->slug,
		);
	}
	$out['post_en'] = devorba_test_post( array( 'post_title' => 'Only in the en child' ), 'en' );
	wp_set_object_terms( $out['post_en'], array( $out['en']['child'] ), 'category' );
	$out['post_ro'] = devorba_test_post( array( 'post_title' => 'Doar in copilul ro' ), 'ro' );
	wp_set_object_terms( $out['post_ro'], array( $out['ro']['child'] ), 'category' );
	return $out;
}

/**
 * Rebuild the stored hierarchy while $url is the request.
 */
function devorba_th_rebuild( string $url ): array {
	devorba_test_go( home_url_raw( $url ) );
	delete_option( 'category_children' );
	return _get_term_hierarchy( 'category' );
}

function test_term_hierarchy_holds_every_language() {
	$f = devorba_th_fixture();
	foreach ( array( '/' => 'ro', '/en/' => 'en' ) as $url => $built ) {
		$map = devorba_th_rebuild( $url );
		devorba_assert( isset( $map[ $f['ro']['parent'] ], $map[ $f['en']['parent'] ] ), "map rebuilt in $built holds both languages' parents" );
		devorba_assert_eq( array_map( 'intval', (array) get_option( 'category_children' )[ $f['ro']['parent'] ] ), array( $f['ro']['child'] ), "stored map (built in $built): ro children" );
		devorba_assert_eq( array_map( 'intval', (array) get_option( 'category_children' )[ $f['en']['parent'] ] ), array( $f['en']['child'] ), "stored map (built in $built): en children" );
	}
}

function test_child_categories_found_in_the_other_language() {
	$f = devorba_th_fixture();
	foreach ( array( array( '/', '/en/', 'en' ), array( '/en/', '/', 'ro' ) ) as $case ) {
		list( $built_on, $read_on, $lang ) = $case;
		devorba_th_rebuild( $built_on );
		devorba_test_go( home_url_raw( $read_on ) );
		$children = array_map( 'intval', wp_list_pluck( get_categories( array( 'child_of' => $f[ $lang ]['parent'], 'hide_empty' => false ) ), 'term_id' ) );
		devorba_assert_eq( $children, array( $f[ $lang ]['child'] ), "built on $built_on: get_categories( child_of ) in $lang" );
		$q   = new WP_Query( array( 'category_name' => $f[ $lang ]['slug'], 'suppress_filters' => false, 'fields' => 'ids' ) );
		$ids = array_map( 'intval', $q->posts );
		devorba_assert_eq( $ids, array( $f[ 'post_' . $lang ] ), "built on $built_on: category_name of the $lang parent lists the post of its child" );
		$q   = new WP_Query( array( 'cat' => $f[ $lang ]['parent'], 'suppress_filters' => false, 'fields' => 'ids' ) );
		devorba_assert_eq( array_map( 'intval', $q->posts ), array( $f[ 'post_' . $lang ] ), "built on $built_on: cat of the $lang parent lists the post of its child" );
	}
}

function test_other_term_queries_stay_language_filtered() {
	$f = devorba_th_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	$ids = array_map( 'intval', get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'ids' ) ) );
	devorba_assert( in_array( $f['en']['parent'], $ids, true ) && ! in_array( $f['ro']['parent'], $ids, true ), 'plain get_terms on /en/: only en' );
	$map = get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'id=>parent' ) );
	devorba_assert( isset( $map[ $f['en']['child'] ] ) && ! isset( $map[ $f['ro']['child'] ] ), 'id=>parent without get=all: still only en' );
}

function test_upgrade_clears_a_stale_term_hierarchy() {
	$f = devorba_th_fixture();
	// The stale single-language map stored by an older version.
	update_option( 'category_children', array( $f['ro']['parent'] => array( $f['ro']['child'] ) ) );
	update_option( 'post_tag_children', array( 7 => array( 8 ) ) );
	update_option( 'devorba_version', '0.8.9' );
	\DeVorba\Plugin::maybe_upgrade();
	devorba_assert_eq( get_option( 'category_children', 'gone' ), 'gone', 'upgrade deletes the stored category hierarchy' );
	devorba_assert_eq( get_option( 'post_tag_children' ), array( 7 => array( 8 ) ), 'a flat taxonomy option is left alone' );
	devorba_test_go( home_url_raw( '/en/' ) );
	$map = _get_term_hierarchy( 'category' );
	devorba_assert( isset( $map[ $f['ro']['parent'] ], $map[ $f['en']['parent'] ] ), 'rebuilt on demand with every language' );
	// Same version: nothing to clear.
	update_option( 'category_children', array( 1 => array( 2 ) ) );
	\DeVorba\Plugin::maybe_upgrade();
	devorba_assert_eq( get_option( 'category_children' ), array( 1 => array( 2 ) ), 'same version: left alone' );
}

function test_activation_clears_a_stale_term_hierarchy() {
	devorba_test_langs();
	update_option( 'category_children', array( 1 => array( 2 ) ) );
	\DeVorba\Plugin::activate();
	devorba_assert_eq( get_option( 'category_children', 'gone' ), 'gone', 'activation deletes the stored map' );
}

/**
 * 0.9.4 (a pilot migration): with Adjust IDs on, get_term() turned each term of the hierarchy query
 * into its translation, so the stored map held one language only. The fixture above has unlinked
 * terms, which hid it: here the terms are translations of each other.
 */
function test_term_hierarchy_with_linked_terms_and_adjust_ids() {
	$f = devorba_th_fixture();
	foreach ( array( 'parent', 'child' ) as $which ) {
		$ro = (int) get_term( $f['ro'][ $which ], 'category' )->term_taxonomy_id;
		$en = (int) get_term( $f['en'][ $which ], 'category' )->term_taxonomy_id;
		Translations::set( 'tax_category', $en, 'en', (int) Translations::row( 'tax_category', $ro )['group_id'], 'ro' );
	}
	\DeVorba\Core\Settings::update( array_merge( \DeVorba\Core\Settings::get(), array( 'adjust_ids' => 1 ) ) );
	foreach ( array( '/', '/en/' ) as $built_on ) {
		$map = devorba_th_rebuild( $built_on );
		devorba_assert( isset( $map[ $f['ro']['parent'] ], $map[ $f['en']['parent'] ] ), "adjust on, built on $built_on: both languages' parents" );
		foreach ( array( '/' => 'ro', '/en/' => 'en' ) as $read_on => $lang ) {
			devorba_test_go( home_url_raw( $read_on ) );
			foreach ( array( 'child_of', 'parent' ) as $arg ) {
				// The theme names the ro term: Adjust IDs gives its translation, and its children.
				$ids = get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'ids', $arg => $f['ro']['parent'] ) );
				devorba_assert_eq( array_map( 'intval', $ids ), array( $f[ $lang ]['child'] ), "adjust on, built on $built_on: $arg of the ro parent in $lang" );
			}
		}
	}
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( (int) get_term( $f['ro']['parent'], 'category' )->term_id, $f['en']['parent'], 'get_term outside that query is still adjusted' );
}

/**
 * A result cached by an earlier version (adjusted, marked per language) is not read again.
 */
function test_term_hierarchy_query_has_no_language_mark() {
	devorba_th_fixture();
	\DeVorba\Core\Settings::update( array_merge( \DeVorba\Core\Settings::get(), array( 'adjust_ids' => 1 ) ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	$args = array( 'taxonomy' => 'category', 'get' => 'all', 'fields' => 'id=>parent' );
	$sql  = static function ( array $args ): string {
		return (string) ( new \WP_Term_Query( $args ) )->request;
	};
	devorba_assert( false === strpos( $sql( $args ), 'devorba_adjust' ), 'the hierarchy query has no mark' );
	devorba_assert( false !== strpos( $sql( array( 'taxonomy' => 'category', 'hide_empty' => false ) ), 'devorba_adjust:en' ), 'the others keep it' );
}
