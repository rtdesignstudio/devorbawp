<?php
use DeVorba\Core\Translations;

/**
 * Pages ro (despre) + en (about) in one group, a ro-only page, and a ro/en category pair
 * whose term ids differ from their term_taxonomy ids.
 */
function devorba_compat_fixture(): array {
	global $wpdb;
	devorba_test_langs();
	$ro      = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre', 'post_title' => 'Despre' ), 'ro' );
	$en      = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'about', 'post_title' => 'About' ), 'en' );
	$group   = (int) Translations::row( 'post_page', $ro )['group_id'];
	Translations::set( 'post_page', $en, 'en', $group, 'ro' );
	$ro_only = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'contact', 'post_title' => 'Contact' ), 'ro' );

	// Push the term_taxonomy counter ahead so term ids and term_taxonomy ids differ.
	$wpdb->insert( $wpdb->term_taxonomy, array( 'term_id' => 0, 'taxonomy' => 'devorba_dummy', 'description' => '' ) );
	$wpdb->insert( $wpdb->term_taxonomy, array( 'term_id' => 0, 'taxonomy' => 'devorba_dummy2', 'description' => '' ) );
	$wpdb->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ( 'devorba_dummy', 'devorba_dummy2' )" );

	devorba_switch_language( 'ro' );
	$cat_ro = wp_insert_term( 'Stiri', 'category', array( 'slug' => 'stiri' ) );
	devorba_switch_language( null );
	devorba_switch_language( 'en' );
	$cat_en = wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) );
	devorba_switch_language( null );
	Translations::set( 'tax_category', (int) $cat_en['term_taxonomy_id'], 'en', (int) Translations::row( 'tax_category', (int) $cat_ro['term_taxonomy_id'] )['group_id'], 'ro' );

	return array(
		'ro'        => $ro,
		'en'        => $en,
		'group'     => $group,
		'ro_only'   => $ro_only,
		'cat_ro'    => (int) $cat_ro['term_id'],
		'cat_en'    => (int) $cat_en['term_id'],
		'cat_ro_tt' => (int) $cat_ro['term_taxonomy_id'],
		'cat_en_tt' => (int) $cat_en['term_taxonomy_id'],
	);
}

function test_inventory_complete() {
	foreach ( devorba_fixture( 'wpml-api-inventory.php' ) as $name => $kind ) {
		devorba_assert( 'const' === $kind ? defined( $name ) : ( 'func' === $kind ? function_exists( $name ) : ( has_filter( $name ) || has_action( $name ) ) ), "compat provides {$name}" );
	}
	devorba_assert( defined( 'ICL_LANGUAGE_NAME' ) && defined( 'ICL_LANGUAGE_NAME_EN' ), 'language name constants' );
	devorba_assert( 10 === ICL_TM_COMPLETE && defined( 'ICL_TM_NOT_TRANSLATED' ) && 0 === ICL_TM_NOT_TRANSLATED && defined( 'ICL_TM_NEEDS_UPDATE' ) && 3 === ICL_TM_NEEDS_UPDATE, 'status constants' );
}

function test_no_sitepress_identity() {
	devorba_assert( ! defined( 'ICL_SITEPRESS_VERSION' ) && ! class_exists( 'SitePress', false ) && ! isset( $GLOBALS['sitepress'] ), 'not pretending to be WPML' );
	devorba_assert( ! \DeVorba\Compat\Wpml\Guard::wpml_active(), 'guard does not detect the compat layer as WPML' );
}

function test_object_id_semantics() {
	$f = devorba_compat_fixture();
	devorba_assert( $f['cat_ro'] !== $f['cat_ro_tt'], 'fixture: term id differs from term_taxonomy id' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['ro'], 'page', false, 'en' ), $f['en'], 'translation' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['ro_only'], 'page', false, 'ru' ), null, 'missing -> null' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['ro_only'], 'page', true, 'ru' ), $f['ro_only'], 'return original' );
	devorba_assert_eq( icl_object_id( $f['cat_ro'], 'category', false, 'en' ), $f['cat_en'], 'term id (not tt_id) for categories' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['cat_en'], 'category', false, 'ro' ), $f['cat_ro'], 'term back to ro' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['cat_ro'], 'category', false, 'ru' ), null, 'missing term -> null' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['cat_ro'], 'category', true, 'ru' ), $f['cat_ro'], 'missing term, original' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', (string) $f['ro'], 'page', false, 'en' ), $f['en'], 'string id accepted, int returned' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['ro'], 'any', false, 'en' ), $f['en'], 'any resolves the post type' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['en'], 'page' ), $f['ro'], 'language defaults to the current one (ro)' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', 0, 'page', true, 'en' ), null, 'empty id -> null' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', 123456, 'devorba_unknown_type', false, 'en' ), 123456, 'unknown type returned as is' );

	$untagged = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Untagged' ) );
	Translations::remove( 'post_page', $untagged );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $untagged, 'page', false, 'ro' ), $untagged, 'untagged element counts as default language' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $untagged, 'page', false, 'en' ), null, 'untagged has no en translation' );

	add_filter( 'devorba/is_translatable_post_type', '__return_false' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['ro'], 'page', false, 'en' ), $f['ro'], 'non-translatable type returns the id' );
	remove_filter( 'devorba/is_translatable_post_type', '__return_false' );

	devorba_assert_eq( apply_filters( 'translate_object_id', $f['ro'], 'page', false, 'en' ), $f['en'], 'translate_object_id alias' );
}

function test_icl_get_languages_shape() {
	$f = devorba_compat_fixture();
	devorba_test_go( get_permalink( $f['en'] ) );
	$l = icl_get_languages( 'skip_missing=0' );
	devorba_assert_eq( array_keys( $l ), array( 'ro', 'en', 'ru' ), 'keyed by code' );
	devorba_assert_eq( $l['en']['active'], '1', 'active as string' );
	devorba_assert( empty( $l['ro']['active'] ), 'inactive is empty' );
	devorba_assert_eq( $l['ru']['missing'], 1, 'missing flag' );
	devorba_assert_eq( $l['ro']['missing'], 0, 'present flag' );
	foreach ( array( 'id', 'active', 'native_name', 'missing', 'translated_name', 'language_code', 'country_flag_url', 'url', 'default_locale', 'tag' ) as $key ) {
		devorba_assert( array_key_exists( $key, $l['en'] ), "item has {$key}" );
	}
	devorba_assert_eq( $l['ro']['url'], home_url_raw( '/despre/' ), 'url of the translation' );
	devorba_assert_eq( $l['ru']['url'], home_url_raw( '/ru/' ), 'missing links to the language home' );
	devorba_assert_eq( $l['ru']['native_name'], 'Русский', 'native name' );
	devorba_assert_eq( $l['ru']['language_code'], 'ru', 'language_code' );
	devorba_assert_eq( $l['ru']['default_locale'], 'ru_RU', 'default_locale' );
	devorba_assert_eq( $l['ru']['tag'], 'ru', 'tag' );
	devorba_assert_eq( $l['en']['translated_name'], 'English', 'translated name of the current language' );
	devorba_assert( is_int( $l['en']['id'] ) && $l['en']['id'] > 0 && $l['en']['id'] !== $l['ro']['id'], 'numeric language id' );

	devorba_assert_eq( array_keys( icl_get_languages( 'skip_missing=1' ) ), array( 'ro', 'en' ), 'skip_missing=1 drops ru' );
	devorba_assert_eq( array_keys( icl_get_languages( array( 'skip_missing' => 1 ) ) ), array( 'ro', 'en' ), 'array args' );
	devorba_assert_eq( array_keys( icl_get_languages() ), array( 'ro', 'en' ), 'no args skips missing languages by default' );
	add_filter( 'devorba/compat/skip_missing_default', '__return_false' );
	devorba_assert_eq( array_keys( icl_get_languages() ), array( 'ro', 'en', 'ru' ), 'default is filterable' );
	devorba_assert_eq( array_keys( icl_get_languages( 'skip_missing=1' ) ), array( 'ro', 'en' ), 'explicit skip_missing wins over the filter' );
	remove_filter( 'devorba/compat/skip_missing_default', '__return_false' );
}

function test_compat_active_languages_args() {
	$f = devorba_compat_fixture();
	devorba_test_go( get_permalink( $f['en'] ) );
	devorba_assert_eq( array_keys( (array) apply_filters( 'wpml_active_languages', null ) ), array( 'ro', 'en' ), 'one-argument call skips missing' );
	devorba_assert_eq( array_keys( (array) apply_filters( 'wpml_active_languages', array(), array( 'skip_missing' => 0 ) ) ), array( 'ro', 'en', 'ru' ), 'array args' );
	devorba_assert_eq( array_keys( (array) apply_filters( 'wpml_active_languages', null, 'skip_missing=1' ) ), array( 'ro', 'en' ), 'string args' );
	// orderby=code sorts codes in reverse, as the original API does.
	devorba_assert_eq( array_keys( (array) apply_filters( 'wpml_active_languages', null, 'skip_missing=0&orderby=code' ) ), array( 'ru', 'ro', 'en' ), 'orderby=code' );
	devorba_assert_eq( array_keys( (array) apply_filters( 'wpml_active_languages', null, 'skip_missing=0&orderby=code&order=desc' ) ), array( 'en', 'ro', 'ru' ), 'orderby=code&order=desc' );
	devorba_assert_eq( array_keys( (array) apply_filters( 'wpml_active_languages', null, 'skip_missing=0&orderby=name' ) ), array( 'en', 'ro', 'ru' ), 'orderby=name (translated name)' );
	devorba_assert_eq( array_keys( (array) apply_filters( 'wpml_active_languages', null, 'skip_missing=0&order=desc' ) ), array( 'ru', 'en', 'ro' ), 'custom order reversed' );
	$link = (array) apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0, 'link_empty_to' => 'https://example.org/{%lang}/none/' ) );
	devorba_assert_eq( $link['ru']['url'], 'https://example.org/ru/none/', 'link_empty_to for missing languages' );
	devorba_assert_eq( $link['ro']['url'], home_url_raw( '/despre/' ), 'link_empty_to leaves existing translations' );
}

function test_language_code_constant() {
	$boot = array(
		'settings' => array(
			'languages'        => array( 'ro', 'en', 'ru' ),
			'default_language' => 'ro',
			'compat_wpml'      => 1,
		),
	);
	$code = 'echo "[" . ICL_LANGUAGE_CODE . "|" . ICL_LANGUAGE_NAME . "|" . ICL_LANGUAGE_NAME_EN . "]";';
	devorba_assert_eq( devorba_test_subprocess( $code, $boot, home_url_raw( '/en/' ) ), '[en|English|English]', 'front request to /en/' );
	devorba_assert_eq( devorba_test_subprocess( $code, $boot, home_url_raw( '/ru/' ) ), '[ru|Русский|Russian]', 'native and English names' );
	devorba_assert_eq( devorba_test_subprocess( $code, $boot, home_url_raw( '/' ) ), '[ro|Română|Romanian]', 'default language without prefix' );
}

function test_set_element_language_details() {
	$f   = devorba_compat_fixture();
	$new = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'O nas' ) );
	do_action( 'wpml_set_element_language_details', array( 'element_id' => $new, 'element_type' => 'post_page', 'trid' => $f['group'], 'language_code' => 'ru', 'source_language_code' => 'ro' ) );
	devorba_assert_eq( devorba_get_translation( $f['ro'], 'ru', 'post_page' ), $new, 'linked via compat action' );
	devorba_assert_eq( Translations::row( 'post_page', $new )['source_lang'], 'ro', 'source language stored' );

	$solo = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Solo' ) );
	Translations::remove( 'post_page', $solo );
	do_action( 'wpml_set_element_language_details', array( 'element_id' => $solo, 'element_type' => 'post_page', 'trid' => null, 'language_code' => 'en' ) );
	$row = Translations::row( 'post_page', $solo );
	devorba_assert( null !== $row && 'en' === $row['lang'] && $row['group_id'] !== $f['group'], 'null trid starts a new group' );

	$stray = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Stray' ) );
	Translations::remove( 'post_page', $stray );
	do_action( 'wpml_set_element_language_details', array( 'element_id' => $stray, 'element_type' => 'post_page', 'trid' => 987654321, 'language_code' => 'en' ) );
	$row = Translations::row( 'post_page', $stray );
	devorba_assert( null !== $row && 'en' === $row['lang'] && 987654321 !== $row['group_id'] && $row['group_id'] > 0, 'unknown trid starts a new group' );

	$post = (int) wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Default type' ) );
	Translations::remove( 'post_post', $post );
	do_action( 'wpml_set_element_language_details', array( 'element_id' => $post, 'trid' => null, 'language_code' => 'ru' ) );
	devorba_assert_eq( devorba_get_element_language( $post, 'post_post' ), 'ru', 'element_type defaults to post_post' );

	do_action( 'wpml_set_element_language_details', array( 'element_id' => $f['cat_en_tt'], 'element_type' => 'tax_category', 'trid' => null, 'language_code' => 'ru' ) );
	devorba_assert_eq( devorba_get_element_language( $f['cat_en_tt'], 'tax_category' ), 'ru', 'terms by term_taxonomy_id' );
}

function test_disabled_module_defines_nothing() {
	$code = 'echo "[" . var_export( array( function_exists( "icl_get_languages" ), defined( "ICL_LANGUAGE_CODE" ), (bool) has_filter( "wpml_current_language" ) ), true ) . "]";';
	$on   = devorba_test_subprocess( $code, array( 'settings' => array( 'compat_wpml' => 1 ) ) );
	devorba_assert( false !== strpos( $on, 'true' ) && false === strpos( $on, 'false' ), 'control: enabled module defines the API' );
	$off = devorba_test_subprocess( $code, array( 'settings' => array( 'compat_wpml' => 0 ) ) );
	devorba_assert( false !== strpos( $off, 'false' ) && false === strpos( $off, 'true' ), 'compat_wpml=0 defines nothing' );
	$const = devorba_test_subprocess( $code, array( 'settings' => array( 'compat_wpml' => 1 ), 'consts' => array( 'DEVORBA_WPML_COMPAT' => false ) ) );
	devorba_assert( false !== strpos( $const, 'false' ) && false === strpos( $const, 'true' ), 'DEVORBA_WPML_COMPAT=false defines nothing' );
}

function test_compat_language_filters() {
	devorba_test_langs();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'en', 'current language' );
	devorba_assert_eq( apply_filters( 'wpml_default_language', null ), 'ro', 'default language' );
	devorba_assert_eq( apply_filters( 'wpml_get_default_language', null ), 'ro', 'default language alias' );
	devorba_assert_eq( wpml_get_default_language(), 'ro', 'default language function' );
	devorba_assert_eq( apply_filters( 'wpml_home_url', '' ), home_url_raw( '/en/' ), 'home url of the current language' );

	do_action( 'wpml_switch_language', 'ru' );
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'ru', 'switched' );
	do_action( 'wpml_switch_language', null );
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'en', 'null restores' );
	do_action( 'wpml_switch_language' );
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'en', 'no argument changes nothing' );
	do_action( 'wpml_switch_language', 'xx' );
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'en', 'inactive code ignored' );
	do_action( 'wpml_switch_language', null );
}

function test_compat_post_language_details() {
	$f = devorba_compat_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq(
		apply_filters( 'wpml_post_language_details', null, $f['ro'] ),
		array(
			'language_code'      => 'ro',
			'locale'             => 'ro_RO',
			'text_direction'     => false,
			'display_name'       => 'Romanian',
			'native_name'        => 'Română',
			'different_language' => true,
		),
		'details of a ro page in an en request'
	);
	$en = apply_filters( 'wpml_post_language_details', null, $f['en'] );
	devorba_assert( 'en' === $en['language_code'] && false === $en['different_language'] && 'English' === $en['display_name'], 'same language' );

	$untagged = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Untagged' ) );
	Translations::remove( 'post_page', $untagged );
	$d = apply_filters( 'wpml_post_language_details', null, $untagged );
	devorba_assert( is_array( $d ) && null === $d['language_code'], 'untagged post has no language code' );
	devorba_assert( is_wp_error( apply_filters( 'wpml_post_language_details', null, 99999999 ) ), 'unknown post -> WP_Error' );
}

function test_compat_permalink() {
	$f = devorba_compat_fixture();
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/en/about/' ), 'ru' ), home_url_raw( '/ru/about/' ), 'prefix only' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/contact/' ), 'en' ), home_url_raw( '/en/contact/' ), 'no translation: prefix only' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/en/nothing-here/' ), 'ro' ), home_url_raw( '/nothing-here/' ), 'prefix removed for default' );
	// 0.9.2: a URL of a post or term with a translation in the target language gives that
	// translation's URL (as WPML does), not the same slug under the other prefix (which redirects).
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/despre/' ), 'en' ), home_url_raw( '/en/about/' ), 'ro URL to en: the translation' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/en/about/?x=1' ), 'ro' ), home_url_raw( '/despre/?x=1' ), 'en URL to ro: the translation, query kept' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', get_term_link( $f['cat_ro'], 'category' ), 'en' ), get_term_link( $f['cat_en'], 'category' ), 'a term URL: its translation' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/en/about/' ), 'ro', true ), home_url_raw( '/despre/' ), 'full: translation url' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/en/about/' ), 'ru', true ), home_url_raw( '/ru/' ), 'full: missing goes home' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', 'https://other.example/x/', 'en' ), 'https://other.example/x/', 'foreign url untouched' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/contact/' ) ), home_url_raw( '/en/contact/' ), 'language defaults to current' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/despre/' ) ), home_url_raw( '/en/about/' ), 'language defaults to current, translation resolved' );
}

/**
 * wpml_permalink without $full maps only the element part of a URL: paged archives, feeds,
 * comment pages and paged posts keep their suffix. Repeated calls are memoized and make no
 * language switch.
 */
function test_compat_permalink_keeps_path_suffixes() {
	$f  = devorba_compat_fixture();
	$ro = devorba_test_post( array( 'post_name' => 'stire', 'post_title' => 'Stire' ), 'ro' );
	$en = devorba_test_post( array( 'post_name' => 'news-item', 'post_title' => 'News item' ), 'en' );
	Translations::set( 'post_post', $en, 'en', (int) Translations::row( 'post_post', $ro )['group_id'], 'ro' );
	$cat_ro  = get_term_link( $f['cat_ro'], 'category' );
	$cat_en  = get_term_link( $f['cat_en'], 'category' );
	$post_ro = get_permalink( $ro );
	$post_en = get_permalink( $en );
	devorba_assert( '' !== $cat_en && $cat_en !== $cat_ro && $post_en !== $post_ro, 'setup: links differ' );
	$cases = array(
		'paged term archive'       => array( $cat_ro . 'page/2/', $cat_en . 'page/2/' ),
		'term feed'                => array( $cat_ro . 'feed/', $cat_en . 'feed/' ),
		'post feed'                => array( $post_ro . 'feed/', $post_en . 'feed/' ),
		'comment page'             => array( $post_ro . 'comment-page-2/', $post_en . 'comment-page-2/' ),
		'paged post'               => array( $post_ro . '2/', $post_en . '2/' ),
		'paged archive with query' => array( $cat_ro . 'page/3/?x=1', $cat_en . 'page/3/?x=1' ),
		'the post itself'          => array( $post_ro, $post_en ),
		'without trailing slash'   => array( untrailingslashit( $post_ro ), $post_en ),
	);
	foreach ( $cases as $name => $case ) {
		devorba_assert_eq( apply_filters( 'wpml_permalink', $case[0], 'en' ), $case[1], $name . ': ro to en, suffix kept' );
	}
	devorba_assert_eq( apply_filters( 'wpml_permalink', $cat_en . 'page/2/', 'ro' ), $cat_ro . 'page/2/', 'paged term archive: en to ro' );

	devorba_test_go( home_url_raw( '/' ) );
	$switches = 0;
	$count    = static function () use ( &$switches ) {
		$switches++;
	};
	add_action( 'devorba/language_switched', $count );
	$url   = $cat_ro . 'page/2/';
	$first = apply_filters( 'wpml_permalink', $url, 'en' );
	devorba_assert_eq( $switches, 0, 'a URL in the current language: no language switch' );
	$queries = 0;
	$spy     = static function ( $sql ) use ( &$queries ) {
		$queries++;
		return $sql;
	};
	add_filter( 'query', $spy );
	for ( $i = 0; $i < 5; $i++ ) {
		apply_filters( 'wpml_permalink', $url, 'en' );
	}
	remove_filter( 'query', $spy );
	remove_action( 'devorba/language_switched', $count );
	devorba_assert_eq( $first, $cat_en . 'page/2/', 'resolved' );
	devorba_assert_eq( $queries, 0, 'the same URL again: memoized, no query' );
	devorba_assert_eq( $switches, 0, 'and no language switch' );
}

function test_compat_element_filters() {
	$f = devorba_compat_fixture();
	devorba_assert_eq( apply_filters( 'wpml_element_language_code', null, array( 'element_id' => $f['en'], 'element_type' => 'post_page' ) ), 'en', 'language of a post' );
	devorba_assert_eq( apply_filters( 'wpml_element_language_code', null, array( 'element_id' => $f['en'], 'element_type' => 'page' ) ), 'en', 'bare post type accepted' );
	devorba_assert_eq( apply_filters( 'wpml_element_language_code', null, array( 'element_id' => $f['cat_en_tt'], 'element_type' => 'category' ) ), 'en', 'term by term_taxonomy_id' );
	devorba_assert_eq( apply_filters( 'wpml_element_language_code', null, array( 'element_id' => 99999999, 'element_type' => 'post_page' ) ), null, 'unknown -> null' );

	devorba_assert_eq( apply_filters( 'wpml_element_trid', null, $f['en'], 'post_page' ), $f['group'], 'trid is the group id' );
	devorba_assert_eq( apply_filters( 'wpml_element_trid', null, 99999999, 'post_page' ), null, 'no trid -> null' );

	$t = apply_filters( 'wpml_get_element_translations', null, $f['group'], 'post_page' );
	devorba_assert_eq( array_keys( $t ), array( 'ro', 'en' ), 'keyed by language' );
	devorba_assert( is_object( $t['en'] ) && (int) $t['en']->element_id === $f['en'] && 'en' === $t['en']->language_code && 'ro' === $t['en']->source_language_code && (int) $t['en']->trid === $f['group'], 'translation object' );
	devorba_assert( ! $t['en']->original && $t['ro']->original && null === $t['ro']->source_language_code, 'original flag' );
	devorba_assert_eq( apply_filters( 'wpml_get_element_translations', null, 0, 'post_page' ), array(), 'empty trid -> empty array' );

	devorba_assert_eq( apply_filters( 'wpml_element_has_translations', null, $f['ro'], 'page' ), true, 'page has translations' );
	devorba_assert_eq( apply_filters( 'wpml_element_has_translations', null, $f['ro_only'], 'page' ), false, 'single page has none' );
	devorba_assert_eq( apply_filters( 'wpml_element_has_translations', null, $f['cat_ro'], 'category' ), true, 'term id for taxonomies' );
}

function test_compat_language_selector() {
	$f = devorba_compat_fixture();
	devorba_test_go( get_permalink( $f['en'] ) );
	ob_start();
	do_action( 'wpml_add_language_selector' );
	$h = (string) ob_get_clean();
	// Themes style and script the legacy list markup (e.g. .wpml-ls-statics-shortcode_actions,
	// .wpml-ls-current-language .wpml-ls-link, .wpml-ls-legacy-list-horizontal, .wpml-ls-item).
	devorba_assert( 1 === preg_match( '#^<div role="navigation" aria-label="[^"]+" class="wpml-ls-statics-shortcode_actions wpml-ls wpml-ls-legacy-list-horizontal"><ul>#', $h ), 'legacy list wrapper' );
	devorba_assert( false !== strpos( $h, '<li class="wpml-ls-slot-shortcode_actions wpml-ls-item wpml-ls-item-ro wpml-ls-first-item wpml-ls-item-legacy-list-horizontal">' ), 'first item classes' );
	devorba_assert( false !== strpos( $h, '<li class="wpml-ls-slot-shortcode_actions wpml-ls-item wpml-ls-item-en wpml-ls-current-language wpml-ls-last-item wpml-ls-item-legacy-list-horizontal">' ), 'current and last item classes' );
	devorba_assert( 1 === preg_match( '#<a href="[^"]+" hreflang="en" lang="en" class="wpml-ls-link" aria-current="page"[^>]*><span class="wpml-ls-native">English</span></a>#', $h ), 'link and native name markup' );
	devorba_assert( false === strpos( $h, 'hreflang="ru"' ), 'languages without a translation are skipped by default' );
	devorba_assert( false === strpos( $h, 'devorba-switcher' ), 'no DeVorba switcher markup' );
	devorba_assert( '</ul></div>' === substr( $h, -11 ), 'closed wrapper' );
	add_filter( 'devorba/compat/skip_missing_default', '__return_false' );
	ob_start();
	do_action( 'wpml_add_language_selector' );
	$all = (string) ob_get_clean();
	remove_filter( 'devorba/compat/skip_missing_default', '__return_false' );
	devorba_assert( false !== strpos( $all, 'wpml-ls-item-ru wpml-ls-last-item' ), 'skip_missing off: missing languages listed' );
}

function test_compat_switch_restores_all_language() {
	devorba_test_langs();
	$uid = wp_insert_user( array( 'user_login' => 'cmp' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	update_user_meta( $uid, 'devorba_admin_lang', 'all' );
	wp_set_current_user( $uid );
	set_current_screen( 'edit-page' );
	\DeVorba\Core\Context::reset();
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'all', 'admin shows all languages' );

	// Pattern from a theme's save_post handler.
	$previous = apply_filters( 'wpml_current_language', null );
	foreach ( array( 'ru', 'en' ) as $lang ) {
		do_action( 'wpml_switch_language', $lang );
		devorba_assert_eq( apply_filters( 'wpml_current_language', null ), $lang, "switched to {$lang}" );
	}
	do_action( 'wpml_switch_language', $previous );
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'all', 'restoring "all" unwinds every switch' );
	$after = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'After restore' ) );
	devorba_assert_eq( devorba_get_element_language( $after, 'post_page' ), 'ro', 'a post created afterwards gets the default language' );

	devorba_test_reset_request();
	devorba_test_go( home_url_raw( '/en/' ) );
	$previous = apply_filters( 'wpml_current_language', null );
	do_action( 'wpml_switch_language', 'ru' );
	do_action( 'wpml_switch_language', 'ro' );
	do_action( 'wpml_switch_language', $previous );
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'en', 'restoring the original code unwinds nested switches' );
	do_action( 'wpml_switch_language', 'ru' );
	do_action( 'wpml_switch_language', null );
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'en', 'null still restores' );
}

function test_compat_non_scalar_arguments() {
	$f   = devorba_compat_fixture();
	$obj = new \stdClass();
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['ro'], array( 'page' ), false, 'en' ), $f['ro'], 'array type: id unchanged' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['ro'], $obj, false, 'en' ), $f['ro'], 'object type: id unchanged' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', array( $f['ro'] ), 'page', false, 'en' ), null, 'array id: null' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', array( 'x' ), 'en' ), array( 'x' ), 'array url returned as is' );
	devorba_assert( apply_filters( 'wpml_permalink', $obj, 'en' ) === $obj, 'object url returned as is' );
	devorba_assert_eq( apply_filters( 'wpml_element_has_translations', null, array( 1 ), $obj ), false, 'has_translations with bad args' );
	devorba_assert_eq( apply_filters( 'wpml_element_language_code', null, array( 'element_id' => array( 1 ), 'element_type' => $obj ) ), null, 'language_code with bad args' );
	devorba_assert_eq( apply_filters( 'wpml_element_trid', null, array( 1 ), $obj ), null, 'trid with bad args' );
	devorba_assert_eq( apply_filters( 'wpml_get_element_translations', null, array( 1 ), $obj ), array(), 'translations with bad args' );
	devorba_assert( is_wp_error( apply_filters( 'wpml_post_language_details', null, array( 1 ) ) ), 'post details with array id' );
	do_action( 'wpml_set_element_language_details', array( 'element_id' => array( 1 ), 'element_type' => $obj, 'language_code' => 'en' ) );
	do_action( 'wpml_switch_language', array( 'en' ) );
	devorba_assert_eq( apply_filters( 'wpml_current_language', null ), 'ro', 'array language ignored' );
}

/**
 * Run $fn with ro_RO and ru_RU counted as installed (WP_Locale_Switcher switches only to installed
 * locales; the test site has no core language packs) and the core catalog of ru_RU read from
 * tests/fixtures/locale (a few day and month names).
 *
 * @return mixed What $fn returns.
 */
function devorba_test_with_locales( callable $fn ) {
	$switcher  = $GLOBALS['wp_locale_switcher'];
	$available = new \ReflectionProperty( \WP_Locale_Switcher::class, 'available_languages' );
	$available->setAccessible( true );
	$installed = $available->getValue( $switcher );
	$available->setValue( $switcher, array_values( array_unique( array_merge( (array) $installed, array( 'ro_RO', 'ru_RU' ) ) ) ) );
	$mofile = static function ( $file, $domain ) {
		return 'default' === $domain ? dirname( __DIR__ ) . '/fixtures/locale/' . basename( (string) $file ) : $file;
	};
	add_filter( 'load_textdomain_mofile', $mofile, 10, 2 );
	try {
		return $fn();
	} finally {
		while ( is_locale_switched() ) {
			restore_previous_locale();
		}
		remove_filter( 'load_textdomain_mofile', $mofile, 10 );
		$available->setValue( $switcher, $installed );
	}
}

/**
 * 0.9.2: a theme switches the language around a block (wpml_switch_language): under WPML, dates
 * printed inside the switch come out in that language. The switch changes the WordPress locale
 * too (only when it differs) and switching back restores it exactly, nested switches included.
 */
function test_compat_switch_language_switches_the_locale() {
	devorba_compat_fixture();
	devorba_test_go( home_url_raw( '/' ) );
	$monday = gmmktime( 12, 0, 0, 6, 6, 2022 );
	devorba_test_with_locales(
		static function () use ( $monday ) {
			$page = determine_locale();
			devorba_assert_eq( $page, 'ro_RO', 'setup: the page locale' );
			$english = date_i18n( 'l, F Y', $monday );

			do_action( 'wpml_switch_language', 'ro' );
			devorba_assert( ! is_locale_switched(), 'switching to the page language does not switch the locale' );
			do_action( 'wpml_switch_language', null );

			do_action( 'wpml_switch_language', 'ru' );
			devorba_assert_eq( determine_locale(), 'ru_RU', 'the locale follows the switch' );
			devorba_assert_eq( date_i18n( 'l, F Y', $monday ), 'Понедельник, Июнь 2022', 'date_i18n in the switched language' );
			devorba_assert_eq( wp_date( 'l', $monday ), 'Понедельник', 'wp_date too' );

			do_action( 'wpml_switch_language', 'en' );
			devorba_assert_eq( array( determine_locale(), date_i18n( 'l, F Y', $monday ) ), array( 'en_US', 'Monday, June 2022' ), 'a nested switch' );
			devorba_switch_language( 'ru' );
			devorba_switch_language( null );
			devorba_assert_eq( determine_locale(), 'en_US', 'devorba_switch_language inside leaves the locale alone' );

			do_action( 'wpml_switch_language', 'ro' );
			devorba_assert_eq( devorba_current_language(), 'ro', 'back to the page language' );
			devorba_assert( ! is_locale_switched(), 'every locale switch undone' );
			devorba_assert_eq( array( determine_locale(), date_i18n( 'l, F Y', $monday ) ), array( $page, $english ), 'the locale and the dates are restored' );

			do_action( 'wpml_switch_language', 'ru' );
			do_action( 'wpml_switch_language', null );
			devorba_assert( ! is_locale_switched(), 'null restores the locale too' );
			devorba_assert_eq( date_i18n( 'l', $monday ), 'Monday', 'dates back after null' );

			$previous = apply_filters( 'wpml_current_language', null );
			do_action( 'wpml_switch_language', 'all' );
			do_action( 'wpml_switch_language', 'ru' );
			do_action( 'wpml_switch_language', $previous );
			devorba_assert( ! is_locale_switched(), 'the previous/switch/back pattern restores the locale' );
		}
	);
}
