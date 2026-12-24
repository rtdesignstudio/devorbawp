<?php
/**
 * WPML import scenario for bin/smoke.sh, in two phases (after tests/smoke/setup.php):
 *
 *   wp --path=.dev/smoke eval-file tests/smoke/seed-wpml.php site
 *     Turns the smoke site into the stand-in for a WPML site with two shown languages (ro, en):
 *     the ru content is deleted and ru is no longer active (in WPML it stays active, hidden). A
 *     category "Știri" (stiri) with its en translation "News" (news) gets one post in each
 *     language (the [smoke_news] shortcode of tests/smoke/mu-integrations.php lists the posts of
 *     the category asked by its ro slug). capture-urls then reads its URLs.
 *
 *   wp --path=.dev/smoke eval-file tests/smoke/seed-wpml.php data
 *     Writes the WPML data of that site (the icl_* tables must exist, see
 *     tests/fixtures/wpml/schema.sql) with tests/fixtures/wpml/class-seed.php: languages and
 *     settings, one translation group per DeVorbaWP group (pages with a shared slug, the CPT
 *     item, the menu, the forms), one orphan row (its post is gone), strings with
 *     values that differ from the DeVorbaWP ones (so the HTTP checks prove they come from the
 *     import), the translated CPT slug, an untranslated string, a string of a plugin that is not
 *     installed (wordfence, skipped), ru active and hidden, and the dropdown switcher with a
 *     menu slot on the ro menu (converted into a DeVorbaWP switcher item in the menu and its
 *     translation). Then
 *     the DeVorbaWP settings are removed, as on a site where DeVorbaWP was just activated: what
 *     the site shows after the import comes from the WPML data only.
 *
 * WPML itself is not installed: only its tables and options exist.
 */

require_once dirname( __DIR__ ) . '/fixtures/wpml/class-seed.php';

use DeVorba\Tests\Wpml\Seed;

function devorba_smoke_wpml_fail( string $what ): void {
	fwrite( STDERR, 'smoke WPML seed failed: ' . $what . "\n" );
	exit( 1 );
}

global $wpdb;
$phase = isset( $args[0] ) ? (string) $args[0] : '';
$table = \DeVorba\Installer::table();

if ( 'site' === $phase ) {
	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT element_type, element_id FROM {$table} WHERE lang = %s", 'ru' ), ARRAY_A ) as $row ) {
		if ( 0 === strpos( $row['element_type'], 'post_' ) ) {
			wp_delete_post( (int) $row['element_id'], true ) || devorba_smoke_wpml_fail( 'delete ru post ' . $row['element_id'] );
		} else {
			$term = get_term_by( 'term_taxonomy_id', (int) $row['element_id'] );
			( $term && true === wp_delete_term( $term->term_id, $term->taxonomy ) ) || devorba_smoke_wpml_fail( 'delete ru term ' . $row['element_id'] );
		}
	}
	$settings              = \DeVorba\Core\Settings::get();
	$settings['languages'] = array( 'ro', 'en' );
	\DeVorba\Core\Settings::update( $settings );
	\DeVorba\Core\Context::reset();

	// A category asked by its ro slug in theme code ([smoke_news]): one post per language.
	devorba_switch_language( 'ro' );
	$cat_ro = wp_insert_term( 'Știri', 'category', array( 'slug' => 'stiri' ) );
	devorba_switch_language( null );
	is_array( $cat_ro ) || devorba_smoke_wpml_fail( 'category ro' );
	$cat_ro_tt = (int) get_term( (int) $cat_ro['term_id'], 'category' )->term_taxonomy_id;
	\DeVorba\Core\Translations::set( 'tax_category', $cat_ro_tt, 'ro' );
	$cat_en_tt = \DeVorba\Core\Duplicator::duplicate_term( $cat_ro_tt, 'en' );
	is_int( $cat_en_tt ) || devorba_smoke_wpml_fail( 'category en' );
	$cat_en = get_term_by( 'term_taxonomy_id', $cat_en_tt );
	wp_update_term( (int) $cat_en->term_id, 'category', array( 'name' => 'News', 'slug' => 'news' ) );
	'news' === get_term( (int) $cat_en->term_id, 'category' )->slug || devorba_smoke_wpml_fail( 'category en slug' );
	$news_ro = wp_insert_post( array( 'post_title' => 'Stire RO', 'post_name' => 'stire', 'post_status' => 'publish', 'post_category' => array( (int) $cat_ro['term_id'] ) ), true );
	is_int( $news_ro ) || devorba_smoke_wpml_fail( 'news ro' );
	\DeVorba\Core\Translations::set( 'post_post', $news_ro, 'ro' );
	$news_en = devorba_duplicate_post( $news_ro, 'en' );
	is_int( $news_en ) || devorba_smoke_wpml_fail( 'news en' );
	wp_update_post( array( 'ID' => $news_en, 'post_title' => 'News EN', 'post_name' => 'news-en', 'post_status' => 'publish' ) );
	wp_set_post_categories( $news_en, array( (int) $cat_en->term_id ) );

	if ( 0 !== (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE lang NOT IN (%s, %s)", 'ro', 'en' ) ) ) {
		devorba_smoke_wpml_fail( 'content in other languages is left' );
	}
	flush_rewrite_rules();
	echo "two-language site ready\n";
	return;
}

if ( 'data' !== $phase ) {
	devorba_smoke_wpml_fail( 'give the phase: site or data' );
}

$missing = ( new \DeVorba\Import\Source() )->missing_tables();
if ( $missing ) {
	devorba_smoke_wpml_fail( 'missing tables ' . implode( ', ', $missing ) );
}

// ru: active in WPML and hidden (no content left).
Seed::site(
	array( 'ro', 'en', 'ru' ),
	array(
		'hidden_languages'         => array( 'ru' ),
		'custom_posts_sync_option' => array(
			'post'               => '1',
			'page'               => '1',
			'proiect'            => '1',
			'wpcf7_contact_form' => '1',
		),
	)
);

// One WPML group per DeVorbaWP group, with the same original.
$groups = array();
foreach ( $wpdb->get_results( "SELECT group_id, element_type, element_id, lang, source_lang FROM {$table} ORDER BY group_id, id", ARRAY_A ) as $row ) {
	$g = (int) $row['group_id'];
	if ( ! isset( $groups[ $g ] ) ) {
		$groups[ $g ] = array(
			'type'     => (string) $row['element_type'],
			'members'  => array(),
			'original' => null,
		);
	}
	$groups[ $g ]['members'][ (string) $row['lang'] ] = (int) $row['element_id'];
	if ( null === $row['source_lang'] ) {
		$groups[ $g ]['original'] = (string) $row['lang'];
	}
}
$types = array();
foreach ( $groups as $group ) {
	Seed::group( $group['type'], $group['members'], $group['original'] );
	$types[ $group['type'] ] = true;
}
foreach ( array( 'post_page', 'post_proiect', 'tax_nav_menu', 'post_wpcf7_contact_form' ) as $type ) {
	isset( $types[ $type ] ) || devorba_smoke_wpml_fail( 'no ' . $type . ' group to mirror' );
}
// A row whose post was deleted: skipped and reported as missing.
Seed::group( 'post_page', array( 'ro' => 999999 ) );

// Strings: a theme gettext string and the site title (new en values), the translated CPT slug
// (the same as before, so the captured URLs still answer) and an untranslated string.
Seed::string( 'smoke-theme', md5( 'Hello from theme' ), 'Hello from theme', array( 'en' => 'Hello EN from WPML' ), array( 'language' => 'ro' ) );
Seed::string( 'WP', 'Blog Title', (string) get_option( 'blogname' ), array( 'en' => 'WPML Title EN' ) );
Seed::string( 'WordPress', 'URL slug: proiect', 'proiect', array( 'en' => 'project' ) );
Seed::string( 'smoke-theme', md5( 'Not translated' ), 'Not translated', array(), array( 'language' => 'en' ) );

// A string of a plugin that is not installed: skipped (missing_domain).
Seed::string( 'wordfence', md5( 'Wordfence text' ), 'Wordfence text', array( 'en' => 'Wordfence EN' ) );

// The dropdown for the shortcode, and a switcher slot on the ro menu.
$menu = get_term_by( 'name', 'Meniu', 'nav_menu' );
$menu || devorba_smoke_wpml_fail( 'no ro menu' );
Seed::switcher_menus( array( (int) $menu->term_id => array() ), array(), false, 'wpml-legacy-dropdown' );

// DeVorbaWP as just activated: no settings of its own.
delete_option( \DeVorba\Core\Settings::OPTION );
\DeVorba\Core\Settings::flush_cache();
\DeVorba\Core\Context::reset();

echo 'WPML data ready: ' . count( $groups ) . " groups\n";
