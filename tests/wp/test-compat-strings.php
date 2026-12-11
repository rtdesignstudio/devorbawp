<?php
use DeVorba\Cli\StringsCommand;
use DeVorba\Strings\Scanner;
use DeVorba\Strings\Store;

function devorba_cs_scan_fixture_dir(): string {
	return dirname( __DIR__ ) . '/fixtures/scan';
}

function test_compat_register_and_translate() {
	devorba_test_langs();
	$id = icl_register_string( 'my-theme', 'greeting', 'Salut' );
	devorba_assert( is_int( $id ) && $id > 0, 'icl_register_string returns the string id' );
	devorba_assert_eq( icl_register_string( 'my-theme', 'greeting', 'Salut' ), $id, 'registering again returns the same id' );
	do_action( 'wpml_register_single_string', 'my-theme', 'farewell', 'La revedere' );
	devorba_assert_eq( Store::find( 'my-theme', 'farewell' )['value'] ?? null, 'La revedere', 'wpml_register_single_string action registers' );
	devorba_assert_eq( icl_register_string( array( 'domain' => 'my-theme', 'context' => 'ctx' ), 'withctx', 'Cu context' ) > 0, true, 'array context = [domain, gettext context]' );
	devorba_assert_eq( Store::find( 'my-theme', 'withctx', 'ctx' )['value'] ?? null, 'Cu context', 'array context stored as domain + context' );
	$noname = icl_register_string( 'my-theme', '', 'Fara nume' );
	devorba_assert_eq( Store::find( 'my-theme', md5( 'Fara nume' ) )['id'] ?? null, (string) $noname, 'empty name falls back to md5( value )' );

	Store::set_translation( $id, 'en', 'Hello' );
	Store::set_translation( $id, 'ru', 'Privet' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Salut', 'my-theme', 'greeting', 'en' ), 'Hello', 'filter: explicit language' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Salut', 'my-theme', 'greeting', 'ru' ), 'Privet', 'filter: other language' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Salut', 'my-theme', 'greeting' ), 'Salut', 'filter: current language is the default one' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Salut', 'my-theme', 'missing', 'en' ), 'Salut', 'filter: unknown string returns the original' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Salut', 'my-theme', 'greeting', 'de' ), 'Salut', 'filter: language without translation returns the original' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Fara nume', 'my-theme', '', 'en' ), 'Fara nume', 'filter: empty name, no translation' );
	Store::set_translation( $noname, 'en', 'No name' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Fara nume', 'my-theme', '', 'en' ), 'No name', 'filter: empty name looks up md5( original )' );

	devorba_switch_language( 'en' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Salut', 'my-theme', 'greeting' ), 'Hello', 'filter: current language' );
	devorba_assert_eq( icl_t( 'my-theme', 'greeting', 'Salut' ), 'Hello', 'icl_t translates in the current language' );
	devorba_assert_eq( icl_t( 'my-theme', 'greeting' ), 'Hello', 'icl_t without original' );
	devorba_assert_eq( icl_t( 'my-theme', 'greeting', 'Salut', $has, false, 'ru' ), 'Privet', 'icl_t language argument' );
	devorba_assert_eq( $has, true, 'icl_t sets has_translation' );
	devorba_assert_eq( icl_t( 'my-theme', 'nope', 'Original', $has ), 'Original', 'icl_t unknown string returns the original' );
	devorba_assert_eq( $has, false, 'has_translation false without translation' );
	devorba_assert_eq( icl_t( 'my-theme', 'farewell', false ), 'La revedere', 'icl_t with false original uses the registered value' );
	devorba_assert_eq( icl_t( 'my-theme', 'unknown', false ), false, 'icl_t with false original and unknown string returns false' );
	devorba_assert_eq( icl_translate( 'my-theme', 'greeting', 'Salut' ), 'Hello', 'icl_translate' );
	devorba_assert_eq( icl_translate( 'my-theme', 'greeting', 'Salut', false, $has2, 'ru' ), 'Privet', 'icl_translate target language' );
	devorba_switch_language( null );
	devorba_assert_eq( icl_t( 'my-theme', 'greeting', 'Salut' ), 'Salut', 'default language returns the original' );
}

function test_icl_add_string_translation_complete_only() {
	devorba_test_langs();
	$id = icl_register_string( 'my-theme', 'seed', 'Seed' );
	devorba_assert_eq( icl_add_string_translation( $id, 'en', 'Not done', 2 ), false, 'status other than complete is not applied (returns false)' );
	devorba_assert_eq( icl_add_string_translation( $id, 'en', 'Not done' ), false, 'no status (WPML default) is not applied' );
	devorba_assert_eq( Store::map( 'en' ), array(), 'nothing stored for a non-complete status' );
	devorba_assert_eq( icl_add_string_translation( $id, 'en', 'Done', ICL_TM_COMPLETE ), true, 'complete status is applied' );
	devorba_assert_eq( Store::map( 'en' )['my-theme']['']['seed'] ?? null, 'Done', 'translation stored' );
	devorba_assert_eq( icl_add_string_translation( $id, 'en', 'Done again', 10 ), true, 'complete again overwrites' );
	devorba_assert_eq( Store::map( 'en' )['my-theme']['']['seed'] ?? null, 'Done again', 'translation updated' );
	devorba_assert_eq( icl_add_string_translation( $id + 999999, 'en', 'x', 10 ), false, 'unknown string id' );
	do_action( 'wpml_add_string_translation', $id, 'ru', 'Gotovo', ICL_TM_COMPLETE );
	devorba_assert_eq( Store::map( 'ru' )['my-theme']['']['seed'] ?? null, 'Gotovo', 'wpml_add_string_translation action applies a complete translation' );
	do_action( 'wpml_add_string_translation', $id, 'ru', 'Nu', 3 );
	devorba_assert_eq( Store::map( 'ru' )['my-theme']['']['seed'] ?? null, 'Gotovo', 'action ignores a non-complete status' );
}

function test_wpml_string_id() {
	devorba_test_langs();
	$id = icl_register_string( 'my-theme', 'known', 'Known' );
	devorba_assert_eq( apply_filters( 'wpml_string_id', null, array( 'context' => 'my-theme', 'name' => 'known' ) ), $id, 'id of a registered string' );
	devorba_assert_eq( apply_filters( 'wpml_string_id', null, array( 'context' => 'my-theme', 'name' => 'unknown' ) ), null, 'unknown string returns the default' );
	devorba_assert_eq( apply_filters( 'wpml_string_id', 'dflt', array( 'context' => 'my-theme', 'name' => 'unknown' ) ), 'dflt', 'default is passed through' );
	devorba_assert_eq( apply_filters( 'wpml_string_id', null, array( 'context' => 'my-theme' ) ), null, 'name is required' );
	devorba_assert_eq( apply_filters( 'wpml_string_id', null, 'junk' ), null, 'bad arguments return the default' );
}

function test_cli_scan_registers_theme_strings() {
	devorba_test_langs();
	$dir = devorba_cs_scan_fixture_dir();

	$found   = Scanner::scan_dir( $dir );
	$summary = Scanner::register( $found, '', true );
	devorba_assert_eq( $summary['fx']['new'] > 0, true, 'dry run reports new strings' );
	devorba_assert_eq( Store::find( 'fx', md5( 'Plain' ) ), null, 'dry run writes nothing' );

	$summary = Scanner::register( $found );
	devorba_assert_eq( Store::find( 'fx', md5( 'Plain' ) )['value'] ?? null, 'Plain', 'string registered under md5( text )' );
	devorba_assert_eq( Store::find( 'fx', md5( 'Contextual' ), 'ctx a' )['value'] ?? null, 'Contextual', 'context kept' );
	devorba_assert_eq( Store::find( 'fx', md5( '%d items' ) )['value'] ?? null, '%d items', 'plural form registered' );
	devorba_assert_eq( Store::find( 'other', md5( 'Other domain' ) )['value'] ?? null, 'Other domain', 'second domain registered' );
	devorba_assert_eq( array_keys( $summary ), array( 'fx', 'other' ), 'summary per domain, sorted' );
	devorba_assert_eq( $summary['other'], array( 'found' => 1, 'new' => 1 ), 'summary counts' );
	$again = Scanner::register( $found );
	devorba_assert_eq( $again['fx']['new'], 0, 'second run adds nothing' );
	devorba_assert_eq( $again['fx']['found'], $summary['fx']['found'], 'found count is stable' );

	$only = Scanner::register( $found, 'other', true );
	devorba_assert_eq( array_keys( $only ), array( 'other' ), '--domain filter' );

	// The command, with the fixture directory standing in for the active theme.
	Store::delete( (int) Store::find( 'other', md5( 'Other domain' ) )['id'] );
	$stub = static function () use ( $dir ) {
		return $dir;
	};
	add_filter( 'stylesheet_directory', $stub );
	add_filter( 'template_directory', $stub );
	$result = ( new StringsCommand() )->run( array( 'dry-run' => true ) );
	devorba_assert_eq( $result['dirs'], array( $dir ), 'default target is the active theme (parent not repeated)' );
	devorba_assert_eq( $result['summary']['other'], array( 'found' => 1, 'new' => 1 ), 'dry run through the command' );
	devorba_assert_eq( Store::find( 'other', md5( 'Other domain' ) ), null, 'command dry run writes nothing' );
	$result = ( new StringsCommand() )->run( array( 'theme' => true, 'domain' => 'other' ) );
	devorba_assert_eq( array_keys( $result['summary'] ), array( 'other' ), 'command --domain' );
	devorba_assert_eq( Store::find( 'other', md5( 'Other domain' ) )['value'] ?? null, 'Other domain', 'command registers' );
	// Messages are compared in English: pin the locale (the site may run in ro_RO).
	switch_to_locale( 'en_US' );
	devorba_assert_eq( ( new StringsCommand() )->run( array( 'plugin' => 'no-such-plugin-here' ) )['error'] ?? '', 'Plugin not found: no-such-plugin-here', 'unknown plugin is an error' );
	restore_previous_locale();
	devorba_assert( isset( ( new StringsCommand() )->run( array( 'plugin' => '../etc' ) )['error'] ), 'plugin slug cannot leave the plugins directory' );
	remove_filter( 'stylesheet_directory', $stub );
	remove_filter( 'template_directory', $stub );

	// The printed command: runs without output surprises and summarises per domain.
	$logger = WP_CLI::get_logger();
	WP_CLI::set_logger( new WP_CLI\Loggers\Quiet( false ) );
	add_filter( 'stylesheet_directory', $stub );
	add_filter( 'template_directory', $stub );
	ob_start();
	( new StringsCommand() )->scan( array(), array( 'dry-run' => true ) );
	$printed = (string) ob_get_clean();
	remove_filter( 'stylesheet_directory', $stub );
	remove_filter( 'template_directory', $stub );
	WP_CLI::set_logger( $logger );
	devorba_assert( false !== strpos( $printed, 'fx' ) && false !== strpos( $printed, 'other' ), 'scan prints a row per domain' );
}

function test_compat_translate_retries_md5_lookup() {
	devorba_test_langs();
	// A gettext string: stored under md5( text ) by the scanner / gettext auto-registration.
	$id = Store::register( 'my-theme', md5( 'Salut lume' ), 'Salut lume' );
	Store::set_translation( $id, 'en', 'Hello world' );

	devorba_assert_eq( icl_t( 'my-theme', 'Salut lume', 'Salut lume', $has, false, 'en' ), 'Hello world', 'name = text: retried with md5( name )' );
	devorba_assert_eq( $has, true, 'has_translation after the md5( name ) retry' );
	devorba_assert_eq( icl_t( 'my-theme', 'some-label', 'Salut lume', $has, false, 'en' ), 'Hello world', 'unknown name: retried with md5( value )' );
	devorba_assert_eq( icl_translate( 'my-theme', 'some-label', 'Salut lume', false, $has, 'en' ), 'Hello world', 'icl_translate retries too' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Salut lume', 'my-theme', 'some-label', 'en' ), 'Hello world', 'filter retries too' );
	devorba_assert_eq( icl_t( 'my-theme', 'some-label', 'Altceva', $has, false, 'en' ), 'Altceva', 'no match anywhere returns the original' );
	devorba_assert_eq( $has, false, 'has_translation false without any match' );

	// A blank name (whitespace only) counts as empty, like the original.
	devorba_assert_eq( icl_t( 'my-theme', "  \t", 'Salut lume', $has, false, 'en' ), 'Hello world', 'whitespace-only name looks up md5( value )' );
	devorba_assert_eq( apply_filters( 'wpml_translate_single_string', 'Salut lume', 'my-theme', ' ', 'en' ), 'Hello world', 'filter: whitespace-only name' );

	// An exact name wins over the md5 fallbacks.
	$exact = Store::register( 'my-theme', 'some-label', 'Eticheta' );
	Store::set_translation( $exact, 'en', 'Label' );
	devorba_assert_eq( icl_t( 'my-theme', 'some-label', 'Salut lume', $has, false, 'en' ), 'Label', 'exact name has priority' );
}

function test_scanner_utf8_encoding_without_mbstring() {
	foreach ( array( 0x41, 0x7F, 0x80, 0xE9, 0x7FF, 0x800, 0x20AC, 0xFFFF, 0x10000, 0x1F600, 0x10FFFF ) as $cp ) {
		devorba_assert_eq( bin2hex( Scanner::utf8_encode_cp( $cp ) ), bin2hex( mb_chr( $cp, 'UTF-8' ) ), 'hand-encoded U+' . dechex( $cp ) );
	}
}

function devorba_cs_front( string $path = '/en/' ): void {
	unset( $GLOBALS['current_screen'] );
	devorba_test_request( $path );
	\DeVorba\Strings\Gettext::reset();
	devorba_assert( \DeVorba\Strings\Gettext::applies(), 'precondition: front request' );
}

function test_front_register_is_memoised() {
	global $wpdb;
	devorba_test_langs();
	set_current_screen( 'dashboard' );
	for ( $i = 0; $i < 50; $i++ ) {
		icl_register_string( 'front-theme', 'label ' . $i, 'Eticheta ' . $i );
	}
	devorba_cs_front();
	$first  = icl_register_string( 'front-theme', 'label 0', 'Eticheta 0' );
	$before = $wpdb->num_queries;
	for ( $i = 0; $i < 50; $i++ ) {
		icl_register_string( 'front-theme', 'label ' . $i, 'Eticheta ' . $i );
		do_action( 'wpml_register_single_string', 'front-theme', 'label ' . $i, 'Eticheta ' . $i );
	}
	devorba_assert_eq( $wpdb->num_queries - $before, 0, '100 front registrations of known strings run 0 queries after the first memo load' );
	devorba_assert_eq( icl_register_string( 'front-theme', 'label 0', 'Eticheta 0' ), $first, 'memoised registration returns the string id' );
	devorba_assert_eq( (int) Store::find( 'front-theme', 'label 0' )['id'], $first, 'the id is the stored one' );
}

function test_front_register_never_updates_original() {
	devorba_test_langs();
	set_current_screen( 'dashboard' );
	$id = icl_register_string( 'front-theme', 'cta', 'Suna-ne' );
	devorba_cs_front();
	devorba_assert_eq( icl_register_string( 'front-theme', 'cta', 'Call us' ), $id, 'front registration of a known key returns its id' );
	devorba_assert_eq( Store::find( 'front-theme', 'cta' )['value'] ?? null, 'Suna-ne', 'a front call with a different value does not change the original' );
	devorba_assert_eq( Store::register( 'front-theme', 'cta', 'Call us again' ), $id, 'Store::register on the front is insert-only' );
	devorba_assert_eq( Store::find( 'front-theme', 'cta' )['value'] ?? null, 'Suna-ne', 'original kept' );
	$new = icl_register_string( 'front-theme', 'brand-new', 'Nou' );
	devorba_assert( $new > 0, 'an unknown key is inserted on the front' );
	devorba_assert_eq( Store::find( 'front-theme', 'brand-new' )['value'] ?? null, 'Nou', 'inserted with its value' );
	devorba_assert_eq( icl_register_string( 'front-theme', 'brand-new', 'Nou' ), $new, 'the inserted key is memoised' );
	// Admin keeps updating the original.
	set_current_screen( 'dashboard' );
	Store::register( 'front-theme', 'cta', 'Suna-ne acum' );
	devorba_assert_eq( Store::find( 'front-theme', 'cta' )['value'] ?? null, 'Suna-ne acum', 'admin registration still updates the original' );
}

function test_compat_source_lang_validated() {
	devorba_test_langs();
	set_current_screen( 'dashboard' );
	icl_register_string( 'my-theme', 'upper', 'Sus', false, 'EN' );
	devorba_assert_eq( Store::find( 'my-theme', 'upper' )['lang'] ?? null, 'en', 'source language lowercased' );
	icl_register_string( 'my-theme', 'bogus', 'Nu', false, 'xx-bad lang' );
	devorba_assert_eq( Store::find( 'my-theme', 'bogus' )['lang'] ?? null, 'ro', 'unknown source language falls back to the default one' );
}

function test_compat_translate_memoised() {
	global $wpdb;
	devorba_test_langs();
	$id = icl_register_string( 'my-theme', 'memo', 'Memo' );
	Store::set_translation( $id, 'en', 'Memo EN' );
	devorba_cs_front();
	icl_t( 'my-theme', 'memo', 'Memo' );
	icl_t( 'my-theme', 'unknown-memo', false );
	$before = $wpdb->num_queries;
	for ( $i = 0; $i < 100; $i++ ) {
		icl_t( 'my-theme', 'memo', 'Memo' );
		icl_t( 'my-theme', 'unknown-memo', false );
		icl_t( 'my-theme', 'memo', false );
	}
	devorba_assert_eq( $wpdb->num_queries - $before, 0, 'repeated icl_t calls (also with a false original) run 0 queries' );
	devorba_assert_eq( icl_t( 'my-theme', 'memo', 'Memo' ), 'Memo EN', 'memoised translation' );
	Store::set_translation( $id, 'en', 'Memo EN 2' );
	devorba_assert_eq( icl_t( 'my-theme', 'memo', 'Memo' ), 'Memo EN 2', 'a write in the request is seen' );
}
