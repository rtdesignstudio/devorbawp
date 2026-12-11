<?php
require_once __DIR__ . '/../../includes/autoload.php';

$s = \DeVorba\Core\Settings::sanitize( array( 'languages' => array( 'ro', 'EN', 'xx', 'ru', 'ro' ), 'default_language' => 'de', 'fields' => array( 'price' => 'copy', 'x' => 'evil' ), 'sync' => array( 'delete' => '1' ) ) );
devorba_assert_eq( $s['languages'], array( 'ro', 'en', 'ru' ), 'unknown/duplicate codes dropped, lowercased' );
devorba_assert_eq( $s['default_language'], 'ro', 'default must be an active language, else first active' );
devorba_assert_eq( $s['fields'], array( 'price' => 'copy' ), 'invalid field mode dropped' );
devorba_assert_eq( $s['sync']['delete'], 1, 'sync flags cast to int' );
devorba_assert_eq( $s['sync']['parent'], 1, 'unspecified sync flags keep defaults' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array() )['languages'], array( 'ro' ), 'empty falls back to defaults' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array() ), \DeVorba\Core\Settings::defaults(), 'empty input equals defaults' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'languages' => array( 'xx' ) ) )['languages'], array( 'ro' ), 'only-invalid languages fall back to defaults' );

$d = \DeVorba\Core\Settings::defaults();
devorba_assert_eq( $d['compat_wpml'], 1, 'compat key is compat_wpml' );
devorba_assert( ! array_key_exists( 'wpml_compat', $d ), 'no wpml_compat key' );
devorba_assert_eq( $d['post_types']['wpcf7_contact_form'], 1, 'defaults list wpcf7_contact_form' );
devorba_assert_eq( $d['taxonomies'], array( 'category' => 1, 'post_tag' => 1, 'nav_menu' => 1 ), 'default taxonomies' );

$s = \DeVorba\Core\Settings::sanitize( array( 'default_language' => 'RU', 'languages' => array( 'ro', 'ru' ), 'post_types' => array( 'Book' => '1', 'page' => 0 ), 'url' => array( 'mode' => 'bogus', 'prefix_default' => '1' ) ) );
devorba_assert_eq( $s['default_language'], 'ru', 'default language lowercased and kept when active' );
devorba_assert_eq( $s['post_types'], array( 'book' => 1, 'page' => 0 ), 'post_types replaced, flags cast' );
devorba_assert_eq( $s['url'], array( 'mode' => 'directory', 'prefix_default' => 1 ), 'invalid url mode falls back' );
foreach ( array( 'domain', 'param' ) as $unsupported ) {
	$s = \DeVorba\Core\Settings::sanitize( array( 'url' => array( 'mode' => $unsupported ) ) );
	devorba_assert_eq( $s['url']['mode'], 'directory', "unsupported url mode {$unsupported} becomes directory" );
}

$s = \DeVorba\Core\Settings::sanitize( array( 'slugs' => array( 'post_type' => array( 'book' => array( 'ro' => 'Carte', 'xx' => 'x', 'en' => '' ) ) ) ) );
devorba_assert_eq( $s['slugs']['post_type'], array( 'book' => array( 'ro' => 'carte' ) ), 'slugs keep known languages and non-empty slugs' );

devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'compat_switcher_template' => 'dropdown', 'compat_skip_missing' => 0 ) )['compat_switcher_template'], 'dropdown', 'switcher template accepted' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'compat_switcher_template' => 'evil' ) )['compat_switcher_template'], '', 'unknown switcher template dropped' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'compat_skip_missing' => 0 ) )['compat_skip_missing'], 0, 'skip_missing stored as 0' );

// Switcher display options imported from WPML (pilot migration).
$s = \DeVorba\Core\Settings::sanitize( array( 'compat_switcher_template' => 'list_vertical', 'compat_switcher_current' => '0', 'compat_switcher_names' => 'both', 'compat_switcher_flags' => '1' ) );
devorba_assert_eq( array( $s['compat_switcher_template'], $s['compat_switcher_current'], $s['compat_switcher_names'], $s['compat_switcher_flags'] ), array( 'list_vertical', 0, 'both', 1 ), 'switcher options accepted' );
$s = \DeVorba\Core\Settings::sanitize( array( 'compat_switcher_names' => 'evil' ) );
devorba_assert_eq( $s['compat_switcher_names'], 'native', 'unknown names mode falls back to native' );

// The DeVorbaWP switcher (block, shortcode, PHP function, menu item): its defaults are the look
// the switcher had before these settings existed.
$d = \DeVorba\Core\Settings::defaults();
devorba_assert_eq(
	array( $d['switcher_layout'], $d['switcher_flags'], $d['switcher_names'], $d['switcher_current'], $d['switcher_skip_missing'] ),
	array( 'list', 1, 'native', 1, 0 ),
	'switcher defaults: list, flags, native names, current shown, missing kept'
);
$s = \DeVorba\Core\Settings::sanitize( array( 'switcher_layout' => 'dropdown', 'switcher_flags' => '0', 'switcher_names' => 'both', 'switcher_current' => '', 'switcher_skip_missing' => 'yes' ) );
devorba_assert_eq(
	array( $s['switcher_layout'], $s['switcher_flags'], $s['switcher_names'], $s['switcher_current'], $s['switcher_skip_missing'] ),
	array( 'dropdown', 0, 'both', 0, 1 ),
	'switcher settings accepted'
);
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'switcher_names' => 'code' ) )['switcher_names'], 'code', 'short codes accepted for the DeVorbaWP switcher' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'compat_switcher_names' => 'code' ) )['compat_switcher_names'], 'native', 'but not for the WPML-compatible one' );
devorba_assert_eq( $d['switcher_dropdown_open'], 'click', 'the dropdown opens on click by default (the <details> it always was)' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'switcher_dropdown_open' => 'hover' ) )['switcher_dropdown_open'], 'hover', 'hover accepted' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'switcher_dropdown_open' => 'focus' ) )['switcher_dropdown_open'], 'click', 'unknown opening falls back to click' );
$s = \DeVorba\Core\Settings::sanitize( array( 'switcher_layout' => 'carousel', 'switcher_names' => 'none' ) );
devorba_assert_eq( array( $s['switcher_layout'], $s['switcher_names'] ), array( 'list', 'native' ), 'unknown switcher layout and names fall back (no flags-only mode here)' );

// Custom native names of languages.
$s = \DeVorba\Core\Settings::sanitize(
	array(
		'languages'      => array( 'ro', 'en' ),
		'language_names' => array(
			'EN' => '  <b>En</b> ',
			'ro' => 'Română',
			'xx' => 'X',
			'ru' => '',
			'de' => str_repeat( 'ă', 80 ),
		),
	)
);
devorba_assert_eq( $s['language_names'], array( 'en' => 'En', 'de' => str_repeat( 'ă', 50 ) ), 'names: known codes, tags stripped, trimmed, default and empty dropped, 50 characters max' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'language_names' => 'x' ) )['language_names'], array(), 'names must be a map' );

// Names of languages in other languages (WPML's icl_languages_translations matrix).
$s = \DeVorba\Core\Settings::sanitize(
	array(
		'language_display_names' => array(
			'RO' => array( 'en' => ' <i>Engleză</i> ', 'ro' => 'Română', 'xx' => 'X', 'ru' => '' ),
			'xx' => array( 'en' => 'E' ),
			'ru' => 'bad',
		),
	)
);
devorba_assert_eq( $s['language_display_names'], array( 'ro' => array( 'en' => 'Engleză' ) ), 'matrix: known codes, no self names, sanitized' );
devorba_assert_eq( \DeVorba\Core\Settings::defaults()['language_display_names'], array(), 'matrix empty by default' );
devorba_assert_eq( \DeVorba\Core\Settings::sanitize( array( 'compat_switcher_template' => 'dropdown_click' ) )['compat_switcher_template'], 'dropdown_click', 'click dropdown template accepted' );
