<?php
/**
 * A pilot migration: no CLI command to duplicate content, no public function for terms.
 */
function test_cli_duplicate_command() {
	devorba_test_langs();
	$ro  = devorba_test_post( array( 'post_title' => 'Zz cli' ), 'ro' );
	$cmd = new \DeVorba\Cli\DuplicateCommand();
	$out = $cmd->run( array( (string) $ro ), array( 'lang' => 'en' ) );
	devorba_assert( isset( $out['id'] ) && $out['id'] > 0, 'duplicated' );
	devorba_assert_eq( get_post_status( $out['id'] ), 'draft', 'draft by default' );
	devorba_assert_eq( devorba_get_translation( $ro, 'en', 'post_post' ), $out['id'], 'linked as the en translation' );

	$out = $cmd->run( array( (string) $ro ), array( 'lang' => 'ru', 'status' => 'publish' ) );
	devorba_assert_eq( get_post_status( $out['id'] ), 'publish', '--status=publish' );

	foreach ( array(
		array( array( (string) $ro ), array( 'lang' => 'en' ), 'A translation in this language already exists.' ),
		array( array( (string) $ro ), array( 'lang' => 'de' ), 'The language is not active.' ),
		array( array( (string) $ro ), array(), 'Missing --lang.' ),
		array( array( 'abc' ), array( 'lang' => 'en' ), 'The post id must be a positive number.' ),
		array( array( (string) $ro ), array( 'lang' => 'en', 'status' => 'trash' ), 'The status must be draft, pending, private or publish.' ),
	) as $case ) {
		$out = $cmd->run( $case[0], $case[1] );
		devorba_assert_eq( $out['error'] ?? null, $case[2], 'error: ' . $case[2] );
	}
}

function test_public_duplicate_term_function() {
	devorba_test_langs();
	$parent = wp_insert_term( 'Zz anvelope', 'category' );
	$child  = wp_insert_term( 'Zz iarnă', 'category', array( 'parent' => (int) $parent['term_id'] ) );
	$en     = devorba_duplicate_term( (int) $child['term_id'], 'category', 'en' );
	devorba_assert( is_int( $en ) && $en > 0, 'returns the new term id' );
	$term = get_term( $en, 'category' );
	devorba_assert_eq( $term->slug, 'zz-iarna-en', 'slug {slug}-{lang}' );
	devorba_assert_eq( devorba_get_translation( (int) $child['term_taxonomy_id'], 'en', 'tax_category' ), (int) $term->term_taxonomy_id, 'linked' );
	devorba_assert( $term->parent > 0 && $term->parent !== (int) $parent['term_id'], 'the parent is duplicated too' );
	devorba_assert_eq( devorba_duplicate_term( (int) $child['term_id'], 'category', 'en' )->get_error_code(), 'devorba_exists', 'twice: devorba_exists' );
	devorba_assert_eq( devorba_duplicate_term( 999999999, 'category', 'en' )->get_error_code(), 'devorba_not_translatable', 'unknown term' );
	devorba_assert_eq( devorba_duplicate_term( (int) $child['term_id'], 'post_tag', 'en' )->get_error_code(), 'devorba_not_translatable', 'wrong taxonomy' );
}
