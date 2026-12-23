<?php
/**
 * Yoast SEO prints the address of the element in its own language, whatever its table stores
 * (Yoast is not installed here: the objects it passes to its filters are made up).
 */

use DeVorba\Core\Translations;
use DeVorba\Integrations\Loader;
use DeVorba\Integrations\Yoast\Addresses;
use DeVorba\Integrations\Yoast\Module;

function devorba_yoast_indexable( string $type, string $sub_type, int $id, ?string $permalink ): object {
	return (object) array( 'object_type' => $type, 'object_sub_type' => $sub_type, 'object_id' => $id, 'permalink' => $permalink );
}

/** What Yoast would print: [ address, site_url ]. */
function devorba_yoast_printed( object $indexable ): array {
	$context = (object) array( 'site_url' => 'https://stored.example/' );
	$out     = apply_filters( 'wpseo_frontend_presentation', (object) array( 'model' => $indexable ), $context );
	return array( $out->model->permalink, $context->site_url );
}

function devorba_yoast_fixture(): array {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Termeni', 'post_name' => 'yo-termeni' ), 'ro' );
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Terms', 'post_name' => 'yo-terms' ), 'en' );
	Translations::set( 'post_page', $en, 'en', (int) Translations::row( 'post_page', $ro )['group_id'], 'ro' );
	$cat = wp_insert_term( 'Yo cat', 'category', array( 'slug' => 'yo-cat' ) );
	Translations::set( 'tax_category', (int) $cat['term_taxonomy_id'], 'en' );
	Addresses::init();
	return array( 'ro' => $ro, 'en' => $en, 'cat' => (int) $cat['term_id'] );
}

function test_yoast_loaded_only_when_active() {
	$n = Module::$inits;
	devorba_assert_eq( Loader::load( array( 'yoast' => false ) ), array(), 'not loaded without Yoast' );
	devorba_assert_eq( Module::$inits, $n, 'not initialised' );
	devorba_assert_eq( Loader::load( array( 'yoast' => true ) ), array( 'yoast' ), 'loaded with it' );
	devorba_assert_eq( Module::$inits, $n + 1, 'initialised' );
}

function test_yoast_prints_the_address_of_the_element() {
	$f = devorba_yoast_fixture();
	foreach ( array( 0, 1 ) as $adjust ) {
		devorba_test_settings( array( 'adjust_ids' => $adjust ) );
		devorba_test_go( home_url_raw( '/en/yo-terms/' ) );
		// Stored: the address of the original, a slug that is a 404, nothing.
		foreach ( array( home_url_raw( '/yo-termeni/' ), home_url_raw( '/yo-terms-2/' ), null ) as $stored ) {
			devorba_assert_eq( devorba_yoast_printed( devorba_yoast_indexable( 'post', 'page', $f['en'], $stored ) ), array( home_url_raw( '/en/yo-terms/' ), home_url_raw( '/en/' ) ), "en page (adjust {$adjust}, stored " . var_export( $stored, true ) . ')' );
		}
		// Another element asked on an en page (Yoast's API) keeps its own language.
		devorba_assert_eq( devorba_yoast_printed( devorba_yoast_indexable( 'post', 'page', $f['ro'], 'x' ) )[0], home_url_raw( '/yo-termeni/' ), "the ro page keeps its address (adjust {$adjust})" );
		devorba_assert_eq( devorba_yoast_printed( devorba_yoast_indexable( 'term', 'category', $f['cat'], 'x' ) )[0], home_url_raw( '/en/category/yo-cat/' ), "term (adjust {$adjust})" );
	}
	devorba_assert_eq( devorba_yoast_printed( devorba_yoast_indexable( 'user', '', 1, home_url_raw( '/author/x/' ) ) )[0], get_author_posts_url( 1 ), 'author archive of the language' );
	devorba_assert( false !== strpos( get_author_posts_url( 1 ), '/en/' ), 'which is under /en/' );
	devorba_assert_eq( devorba_yoast_printed( devorba_yoast_indexable( 'home-page', '', 0, home_url_raw( '/' ) ) )[0], home_url_raw( '/en/' ), 'home of the language' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_yoast_printed( devorba_yoast_indexable( 'home-page', '', 0, home_url_raw( '/' ) ) ), array( home_url_raw( '/' ), home_url_raw( '/' ) ), 'default language' );
}

function test_yoast_keeps_what_has_no_address_of_its_own() {
	devorba_yoast_fixture();
	devorba_test_go( home_url_raw( '/en/yo-terms/' ) );
	foreach ( array( array( 'system-page', '404', 0 ), array( 'date-archive', '', 0 ), array( 'post', 'attachment', 5 ), array( 'post', 'page', 99999999 ), array( 'term', 'category', 99999999 ), array( 'post-type-archive', 'post', 0 ) ) as $case ) {
		$stored = 'post-type-archive' === $case[0] ? get_post_type_archive_link( 'post' ) : 'https://stored.example/x/';
		devorba_assert_eq( devorba_yoast_printed( devorba_yoast_indexable( $case[0], $case[1], $case[2], $stored ) )[0], $stored, implode( ' ', $case ) . ': the stored address stays' );
	}
	devorba_assert_eq( apply_filters( 'wpseo_frontend_presentation', null, null ), null, 'an unexpected value passes through' );
}

function test_yoast_breadcrumbs() {
	$f = devorba_yoast_fixture();
	devorba_test_go( home_url_raw( '/en/yo-terms/' ) );
	$steps = apply_filters( 'wpseo_breadcrumb_indexables', array( devorba_yoast_indexable( 'home-page', '', 0, home_url_raw( '/' ) ), devorba_yoast_indexable( 'post', 'page', $f['en'], home_url_raw( '/yo-termeni/' ) ) ), null );
	devorba_assert_eq( array_map( static function ( $s ) { return $s->permalink; }, $steps ), array( home_url_raw( '/en/' ), home_url_raw( '/en/yo-terms/' ) ), 'every step in the language of the page' );

	// Yoast adds its WooCommerce callback on init, after ours: the shop page it puts in counts too.
	$shop = static function ( $steps ) use ( $f ) {
		$steps[0] = devorba_yoast_indexable( 'post', 'page', $f['en'], home_url_raw( '/magazin/' ) );
		return $steps;
	};
	add_filter( 'wpseo_breadcrumb_indexables', $shop );
	$steps = apply_filters( 'wpseo_breadcrumb_indexables', array( devorba_yoast_indexable( 'post-type-archive', 'post', 0, 'x' ) ), null );
	devorba_assert_eq( $steps[0]->permalink, home_url_raw( '/en/yo-terms/' ), 'a step another callback put in is corrected' );
}
