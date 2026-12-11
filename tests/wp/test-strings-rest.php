<?php
/**
 * The behaviours the old Strings screen (StringsPage and its admin-post handlers) was tested
 * for, now through the strings REST routes and Store.
 */

use DeVorba\Admin\Rest;
use DeVorba\Core\Settings;
use DeVorba\Strings\Store;

require_once __DIR__ . '/test-admin-rest.php';

function devorba_stp_string( string $text, string $domain = 'th', string $context = '' ): int {
	return Store::register( $domain, md5( $text ), $text, $context );
}

function test_old_strings_page_is_retired() {
	devorba_assert( ! file_exists( DEVORBA_PATH . 'includes/admin/class-strings-page.php' ), 'the old strings screen is gone' );
	devorba_assert( ! file_exists( DEVORBA_PATH . 'assets/strings.css' ), 'with its stylesheet' );
	devorba_assert( ! class_exists( 'DeVorba\\Admin\\StringsPage' ), 'no StringsPage class' );
	foreach ( array( 'devorba_strings_save', 'devorba_strings_scan', 'devorba_strings_autoregister', 'devorba_strings_export', 'devorba_strings_import' ) as $action ) {
		devorba_assert_eq( has_action( 'admin_post_' . $action ), false, 'nothing answers the old form: ' . $action );
	}
}

function test_save_translations_rest() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$a = devorba_stp_string( 'Alpha' );
	$b = devorba_stp_string( 'Beta' );
	$c = devorba_stp_string( 'Gamma' );
	Store::set_translation( $b, 'en', 'Old beta' );
	Store::set_translation( $c, 'en', 'Untouched gamma' );

	$r = devorba_ar_rest( 'POST', '/strings/' . $a, array( 'translations' => array( 'en' => 'Alpha EN', 'ru' => 'Alfa RU', 'ro' => 'Alfa RO' ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'saved' );
	devorba_ar_rest( 'POST', '/strings/' . $b, array( 'translations' => array( 'en' => '' ) ) );
	$en = Store::map( 'en' );
	devorba_assert_eq( $en['th'][''][ md5( 'Alpha' ) ] ?? null, 'Alpha EN', 'translation saved' );
	devorba_assert_eq( Store::map( 'ru' )['th'][''][ md5( 'Alpha' ) ] ?? null, 'Alfa RU', 'second language saved' );
	devorba_assert_eq( Store::map( 'ro' )['th'][''][ md5( 'Alpha' ) ] ?? null, 'Alfa RO', 'the default language is a target too (U7)' );
	devorba_assert_eq( isset( $en['th'][''][ md5( 'Beta' ) ] ), false, 'an empty value deletes the translation' );
	devorba_assert_eq( $en['th'][''][ md5( 'Gamma' ) ] ?? null, 'Untouched gamma', 'other strings are untouched' );

	$r = devorba_ar_rest( 'POST', '/strings/' . $a, array( 'translations' => array( 'de' => 'inactive', 'en' => 'Changed' ) ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_invalid_lang', 'an inactive language is refused' );
	devorba_assert_eq( Store::map( 'de' ), array(), 'inactive language is never stored' );
	devorba_assert_eq( Store::map( 'en' )['th'][''][ md5( 'Alpha' ) ] ?? null, 'Alpha EN', 'nothing written by a refused request' );
	devorba_assert_eq( devorba_ar_rest( 'POST', '/strings/x', array( 'translations' => array( 'en' => 'x' ) ) )->get_status(), 404, 'an id that is not a number matches no route' );

	// JSON carries no added slashes: backslashes and quotes are stored as typed.
	devorba_ar_rest( 'POST', '/strings/' . $c, array( 'translations' => array( 'en' => "It's a \"test\" C:\\dir\r\nline 2" ) ) );
	devorba_assert_eq( Store::map( 'en' )['th'][''][ md5( 'Gamma' ) ] ?? null, "It's a \"test\" C:\\dir\nline 2", 'stored as typed, CRLF normalized' );
}

function test_store_filters_domain_status_search() {
	global $wpdb;
	devorba_test_langs();
	// Start from an empty store (the install registers the site title on activation/upgrade).
	$wpdb->query( 'DELETE FROM ' . Store::translations_table() );
	$wpdb->query( 'DELETE FROM ' . Store::strings_table() );
	$a = devorba_stp_string( 'Read more', 'th' );
	$b = devorba_stp_string( 'Contact us', 'th' );
	$c = devorba_stp_string( 'Cart total', 'shop' );
	$d = devorba_stp_string( '100% sure_', 'shop' );
	Store::set_translation( $a, 'en', 'Citeste mai mult' );
	Store::set_translation( $c, 'ru', 'Itogo' );

	$ids = static function ( array $args ): array {
		$q = Store::query( $args );
		return array_map( 'intval', wp_list_pluck( $q['rows'], 'id' ) );
	};
	devorba_assert_eq( $ids( array() ), array( $c, $d, $a, $b ), 'all, ordered by domain then id' );
	devorba_assert_eq( $ids( array( 'domain' => 'shop' ) ), array( $c, $d ), 'domain filter' );
	devorba_assert_eq( $ids( array( 'status' => 'untranslated', 'lang' => 'en' ) ), array( $c, $d, $b ), 'untranslated in en' );
	devorba_assert_eq( $ids( array( 'status' => 'translated', 'lang' => 'en' ) ), array( $a ), 'translated in en' );
	devorba_assert_eq( $ids( array( 'status' => 'translated', 'lang' => 'ru' ) ), array( $c ), 'translated in ru' );
	devorba_assert_eq( $ids( array( 'status' => 'untranslated', 'lang' => 'ru', 'domain' => 'th' ) ), array( $a, $b ), 'status + domain combine' );
	devorba_assert_eq( $ids( array( 'search' => 'contact' ) ), array( $b ), 'search in the original' );
	devorba_assert_eq( $ids( array( 'search' => 'mai mult' ) ), array( $a ), 'search in a translation' );
	devorba_assert_eq( $ids( array( 'search' => '100% sure_' ) ), array( $d ), 'LIKE wildcards are escaped' );
	devorba_assert_eq( $ids( array( 'search' => '%' ) ), array( $d ), 'a lone percent matches only literal percent signs' );
	devorba_assert_eq( $ids( array( 'search' => "' OR 1=1 -- " ) ), array(), 'quotes are prepared' );

	// Pagination in SQL.
	for ( $i = 0; $i < 7; $i++ ) {
		devorba_stp_string( 'Page string ' . $i, 'pg' );
	}
	$q1 = Store::query( array( 'domain' => 'pg', 'per_page' => 3, 'page' => 1 ) );
	$q3 = Store::query( array( 'domain' => 'pg', 'per_page' => 3, 'page' => 3 ) );
	devorba_assert_eq( $q1['total'], 7, 'total ignores the page' );
	devorba_assert_eq( count( $q1['rows'] ), 3, 'first page has per_page rows' );
	devorba_assert_eq( count( $q3['rows'] ), 1, 'last page has the remainder' );
	devorba_assert_eq( Store::domains(), array( 'pg', 'shop', 'th' ), 'domains list' );

	// The list route: the number of queries does not grow with the rows.
	devorba_admin_user( 'editor' );
	$count = static function ( int $per ) use ( $wpdb ): int {
		$before = $wpdb->num_queries;
		$r      = devorba_ar_get_url( '/strings?search=Page+string&per_page=' . $per );
		devorba_assert_eq( count( $r->get_data()['items'] ), $per, 'a page of ' . $per );
		return $wpdb->num_queries - $before;
	};
	$count( 2 ); // Warm the caches (sources, settings).
	$few  = $count( 2 );
	$many = $count( 7 );
	devorba_assert( $many <= $few, "no per-row queries ({$few} vs {$many})" );
}

function test_delete_strings_with_their_translations() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$a = devorba_stp_string( 'Del A' );
	$b = devorba_stp_string( 'Del B' );
	$c = devorba_stp_string( 'Keep C' );
	Store::set_translation( $a, 'en', 'Del A en' );
	foreach ( array( array( 'x' ), array( -3 ), array( $a, 'x' ) ) as $bad ) {
		devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'DELETE', '/strings', array( 'ids' => $bad ) ) ), 'rest_invalid_param', 'invalid ids refused: ' . wp_json_encode( $bad ) );
	}
	devorba_assert( null !== Store::find( 'th', md5( 'Del A' ) ), 'nothing deleted by a refused request' );
	$r = devorba_ar_rest( 'DELETE', '/strings', array( 'ids' => array( $a, $b, $a ) ) );
	devorba_assert_eq( $r->get_data()['deleted'] ?? null, 2, 'deleted' );
	devorba_assert_eq( Store::find( 'th', md5( 'Del A' ) ), null, 'string A deleted' );
	devorba_assert_eq( Store::find( 'th', md5( 'Del B' ) ), null, 'string B deleted' );
	devorba_assert_eq( Store::translations_of( array( $a ) ), array(), 'its translations deleted' );
	devorba_assert( null !== Store::find( 'th', md5( 'Keep C' ) ), 'unselected string kept' );
	devorba_admin_user( 'editor' );
	devorba_assert_eq( devorba_ar_rest( 'DELETE', '/strings', array( 'ids' => array( $c ) ) )->get_status(), 403, 'an editor cannot delete' );
	devorba_assert( null !== Store::find( 'th', md5( 'Keep C' ) ), 'still there' );
}

function test_scan_registers_then_finds_nothing_new() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$dir  = dirname( __DIR__ ) . '/fixtures/scan';
	$stub = static function () use ( $dir ) {
		return $dir;
	};
	add_filter( 'stylesheet_directory', $stub );
	add_filter( 'template_directory', $stub );
	try {
		$r = devorba_ar_rest( 'POST', '/strings/scan', array( 'source' => 'theme:' . get_stylesheet() ) );
		devorba_assert( (int) ( $r->get_data()['new'] ?? 0 ) > 0, 'the answer carries the number of new strings' );
		devorba_assert_eq( Store::find( 'other', md5( 'Other domain' ) )['value'] ?? null, 'Other domain', 'theme strings registered' );
		$r = devorba_ar_rest( 'POST', '/strings/scan', array( 'source' => 'theme:' . get_stylesheet() ) );
		devorba_assert_eq( $r->get_data()['new'] ?? null, 0, 'a second scan finds nothing new' );
	} finally {
		set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- the scan raised it; WP-CLI runs without one.
		remove_filter( 'stylesheet_directory', $stub );
		remove_filter( 'template_directory', $stub );
	}
}

function test_autoregister_settings_in_advanced_section() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$before = Settings::get();
	$r      = devorba_ar_rest( 'POST', '/settings/advanced', array( 'strings_autoregister' => true, 'strings_autoregister_domains' => "my-theme, woocommerce\n<b>x</b>" ) );
	devorba_assert_eq( $r->get_status(), 200, 'saved' );
	$s = Settings::get();
	devorba_assert_eq( $s['strings_autoregister'], 1, 'autoregister on' );
	devorba_assert_eq( $s['strings_autoregister_domains'], array( 'my-theme', 'woocommerce', 'x' ), 'domains split and sanitized' );
	devorba_assert_eq( $s['languages'], $before['languages'], 'other settings untouched' );
	devorba_ar_rest( 'POST', '/settings/advanced', array( 'strings_autoregister' => false, 'strings_autoregister_domains' => '' ) );
	$s = Settings::get();
	devorba_assert_eq( $s['strings_autoregister'], 0, 'turned off' );
	devorba_assert_eq( $s['strings_autoregister_domains'], array(), 'domains cleared' );
	devorba_admin_user( 'editor' );
	devorba_assert_eq( devorba_ar_rest( 'POST', '/settings/advanced', array( 'strings_autoregister' => true ) )->get_status(), 403, 'an editor cannot change it' );
}

function test_default_language_translation_from_rest_shown_on_front() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$id   = Store::register( 'devorba-u7', md5( 'Read more' ), 'Read more' );
	$item = devorba_ar_get_url( '/strings?search=Read+more' )->get_data()['items'][0] ?? array();
	devorba_assert_eq( $item['id'] ?? null, $id, 'listed' );
	$r = devorba_ar_rest( 'POST', '/strings/' . $id, array( 'translations' => array( 'ro' => 'Citește mai mult', 'en' => 'Read more EN' ) ) );
	devorba_assert_eq( array_keys( (array) ( $r->get_data()['translations'] ?? array() ) ), array( 'en', 'ro' ), 'the default language comes after the other languages' );
	devorba_test_reset_request();
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( \DeVorba\Core\Context::current(), 'ro', 'precondition: default-language page' );
	devorba_assert_eq( __( 'Read more', 'devorba-u7' ), 'Citește mai mult', 'an English plugin string translated into the default language is shown on /' );
}
