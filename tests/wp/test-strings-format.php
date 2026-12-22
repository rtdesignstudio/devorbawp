<?php
/**
 * 0.9.3: a translation that would make the caller's sprintf() throw is stored but never served, on
 * any path; texts of the site itself are never held back.
 */
use DeVorba\Strings\Format;
use DeVorba\Strings\FormatGuard;
use DeVorba\Strings\Gettext;
use DeVorba\Strings\Options;
use DeVorba\Strings\Store;

const DEVORBA_SF_SOURCE = '%s complete. Results are being recorded.';
const DEVORBA_SF_UNSAFE = '%s: %s finalizat. Se înregistrează rezultatele.';

function devorba_sf_add( string $domain, string $name, string $source, string $value, string $context = '', string $lang = 'en' ): int {
	$id = Store::register( $domain, '' === $name ? md5( $source ) : $name, $source, $context );
	Store::set_translation( $id, $lang, $value );
	return $id;
}

function devorba_sf_front( string $path = '/en/' ): void {
	Gettext::reset();
	devorba_test_request( $path );
}

function test_unsafe_translation_is_not_served_by_gettext() {
	devorba_test_langs();
	devorba_sf_add( 'quiz', '', DEVORBA_SF_SOURCE, DEVORBA_SF_UNSAFE );
	devorba_sf_add( 'quiz', '', DEVORBA_SF_SOURCE, DEVORBA_SF_UNSAFE, 'placeholder: quiz' );
	devorba_sf_add( 'quiz', '', '%s safe', '%s sigur' );
	devorba_sf_add( 'quiz', '', '%1$s of %2$s', '%2$s din %1$s' );
	devorba_sf_add( 'quiz', '', '%s dropped', 'fara' );
	devorba_sf_add( 'quiz', '', 'Save 20% today', '20% de reducere %s' );
	devorba_sf_add( 'quiz', '', 'Posted by % s', 'Publicat de %s, %s' );
	devorba_sf_add( 'quiz', '', 'Page % d of % d', 'Pagina %d din %d, 100%' );
	devorba_sf_add( 'quiz', '', '%1$s: 20% discount', '%1$s: 20% reducere' );
	devorba_sf_front();
	devorba_assert_eq( sprintf( __( 'Posted by % s', 'quiz' ), 'Ana' ), 'Posted by Ana', 'a source written with a space flag is judged too' );
	devorba_assert_eq( sprintf( __( 'Page % d of % d', 'quiz' ), 1, 2 ), 'Page 1 of 2', 'also with a stray percent sign in the translation' );
	devorba_assert_eq( __( '%1$s: 20% discount', 'quiz' ), '%1$s: 20% discount', 'and one with a plain percent sign next to its placeholder' );
	devorba_assert_eq( count( FormatGuard::find( array( 'en' ) ) ), 5, 'all of them are listed' );
	devorba_assert_eq( sprintf( __( DEVORBA_SF_SOURCE, 'quiz' ), 'Quiz' ), 'Quiz complete. Results are being recorded.', 'gettext: the source is shown' );
	devorba_assert_eq( sprintf( esc_html_x( DEVORBA_SF_SOURCE, 'placeholder: quiz', 'quiz' ), 'Quiz' ), 'Quiz complete. Results are being recorded.', 'esc_html_x(): the source is shown (the pilot\'s call)' );
	devorba_assert_eq( __( '%s safe', 'quiz' ), '%s sigur', 'a safe translation is served' );
	devorba_assert_eq( __( '%1$s of %2$s', 'quiz' ), '%2$s din %1$s', 'a reordered one too' );
	devorba_assert_eq( __( '%s dropped', 'quiz' ), 'fara', 'one with fewer arguments too' );
	devorba_assert_eq( __( 'Save 20% today', 'quiz' ), '20% de reducere %s', 'the translation of a text that is no format too' );
	devorba_assert_eq( Store::translations_of( array( (int) Store::find( 'quiz', md5( DEVORBA_SF_SOURCE ) )['id'] ) ), array( (int) Store::find( 'quiz', md5( DEVORBA_SF_SOURCE ) )['id'] => array( 'en' => DEVORBA_SF_UNSAFE ) ), 'the stored translation is kept' );
}

function test_unsafe_translation_keeps_the_text_of_the_mo_file() {
	devorba_test_langs();
	devorba_sf_add( 'quiz', '', DEVORBA_SF_SOURCE, DEVORBA_SF_UNSAFE );
	$mo = static function ( $t, $text, $domain ) {
		return 'quiz' === $domain ? '%s din fișier' : $t;
	};
	add_filter( 'gettext', $mo, 10, 3 );
	devorba_sf_front();
	devorba_assert_eq( __( DEVORBA_SF_SOURCE, 'quiz' ), '%s din fișier', 'the translation file\'s text stays, as without a translation in DeVorbaWP' );
	remove_filter( 'gettext', $mo, 10 );
}

function test_ngettext_judges_with_both_forms() {
	devorba_test_langs();
	devorba_sf_add( 'quiz', '', 'One item', '%s element' );
	devorba_sf_add( 'quiz', '', '%s items', '%s din %s elemente' );
	devorba_sf_add( 'quiz', '', 'One lesson', '%s din %s lecții' );
	devorba_sf_add( 'quiz', '', '%s lessons', '%s lecții' );
	devorba_sf_add( 'quiz', '', '1 of %s', '%1$s din %2$s' );
	devorba_sf_add( 'quiz', '', '%1$s of %2$s', '%1$s din %2$s' );
	devorba_sf_add( 'quiz', '', '1 of %s', '%1$s din %2$s', 'ctx' );
	devorba_sf_front();
	devorba_assert_eq( _n( 'One item', '%s items', 1, 'quiz' ), '%s element', 'the singular may take the plural\'s argument' );
	devorba_assert_eq( _n( 'One item', '%s items', 5, 'quiz' ), '%s items', 'an unsafe plural is not served' );
	devorba_assert_eq( _n( 'One lesson', '%s lessons', 1, 'quiz' ), 'One lesson', 'a singular that takes more than both forms is not served' );
	devorba_assert_eq( _n( 'One lesson', '%s lessons', 2, 'quiz' ), '%s lecții', 'its plural is' );
	devorba_assert_eq( _n( '1 of %s', '%1$s of %2$s', 1, 'quiz' ), '%1$s din %2$s', 'a singular that needs the plural\'s arguments is served' );
	devorba_assert_eq( _nx( '1 of %s', '%1$s of %2$s', 1, 'ctx', 'quiz' ), '%1$s din %2$s', 'with a context too' );
	devorba_assert_eq( __( '1 of %s', 'quiz' ), '1 of %s', 'the same text outside a plural is judged alone' );
	// Only plural entries: the filters must stay (the map itself is empty).
	devorba_sf_add( 'quiz', '', '1 of %s', '%1$s din %2$s', '', 'ru' );
	devorba_sf_front( '/ru/' );
	devorba_assert_eq( __( 'Anything', 'quiz' ), 'Anything', 'setup: first lookup' );
	devorba_assert_eq( _n( '1 of %s', '%1$s of %2$s', 1, 'quiz' ), '%1$s din %2$s', 'served when it is the only translation of the language' );
	// A language switch must not leave the pairs of the previous language.
	devorba_switch_language( 'ro' );
	devorba_assert_eq( _n( '1 of %s', '%1$s of %2$s', 1, 'quiz' ), '1 of %s', 'another language has its own' );
	devorba_switch_language( null );
}

function test_unsafe_translation_is_not_served_by_the_other_apis() {
	devorba_test_langs();
	devorba_sf_add( 'quiz', 'done text', DEVORBA_SF_SOURCE, DEVORBA_SF_UNSAFE );
	devorba_sf_add( 'quiz', '', '%d points', '%d %d puncte' );
	devorba_sf_front();
	devorba_assert_eq( devorba_translate_string( DEVORBA_SF_SOURCE, 'quiz', 'done text', 'en' ), DEVORBA_SF_SOURCE, 'devorba_translate_string()' );
	$module = \DeVorba\Compat\Wpml\Module::class;
	$found  = true;
	devorba_assert_eq( $module::translate_string( 'quiz', 'done text', DEVORBA_SF_SOURCE, $found, 'en' ), DEVORBA_SF_SOURCE, 'icl_t()' );
	devorba_assert_eq( $found, false, 'icl_t() says there is no translation' );
	devorba_assert_eq( $module::translate_string( 'quiz', 'done text', false, $found, 'en' ), DEVORBA_SF_SOURCE, 'icl_t() without a value gives the registered source' );
	devorba_assert_eq( $module::translate_string_filter( DEVORBA_SF_SOURCE, 'quiz', 'done text', 'en' ), DEVORBA_SF_SOURCE, 'wpml_translate_single_string' );
	devorba_assert_eq( $module::translate_string_filter( '%d points', 'quiz', '', 'en' ), '%d points', 'wpml_translate_single_string by the text' );
}

function test_site_texts_are_never_held_back() {
	devorba_test_langs();
	foreach ( array( 'admin_texts_acme', 'WP', 'Widgets', 'WordPress', 'acf-field-group-12', 'WooCommerce' ) as $domain ) {
		devorba_sf_add( $domain, 'key', 'Up to %d%% off', 'Până la 50% %d %s' );
		devorba_assert_eq( Store::map( 'en' )[ $domain ]['']['key'] ?? null, 'Până la 50% %d %s', $domain . ': served as stored' );
	}
	update_option( 'blogname', '100%% %s' );
	devorba_sf_add( Options::SITE_DOMAIN, 'Blog Title', '100%% %s', '%s %s 100%' );
	devorba_sf_front();
	devorba_assert_eq( get_option( 'blogname' ), '%s %s 100%', 'the site title is translated whatever its percent signs' );
	devorba_assert_eq( FormatGuard::find(), array(), 'and none of them is listed' );
}

function test_maps_cached_before_the_check_are_not_served() {
	devorba_test_langs();
	$id = devorba_sf_add( 'quiz', '', DEVORBA_SF_SOURCE, DEVORBA_SF_UNSAFE );
	// A persistent object cache filled by 0.9.2: its key and shape, under the current version token.
	wp_cache_set( 'strings_map_en_' . Store::version(), array( 'quiz' => array( '' => array( md5( DEVORBA_SF_SOURCE ) => DEVORBA_SF_UNSAFE ) ) ), Store::CACHE_GROUP );
	$token = Store::version();
	devorba_sf_front();
	devorba_assert_eq( __( DEVORBA_SF_SOURCE, 'quiz' ), DEVORBA_SF_SOURCE, 'the first request after the update is protected, without an upgrade step' );
	devorba_assert_eq( Store::version(), $token, 'and without a write' );
	// Corrected: served at once.
	Store::set_translation( $id, 'en', '%s finalizat.' );
	devorba_sf_front();
	devorba_assert_eq( __( DEVORBA_SF_SOURCE, 'quiz' ), '%s finalizat.', 'the corrected translation is served' );
	// A source changed under a safe translation.
	$named = devorba_sf_add( 'quiz', 'named', '%s and %s', '%s și %s' );
	Store::reset_state();
	$_SERVER['REQUEST_URI'] = '';
	Store::register( 'quiz', 'named', '%s only' );
	devorba_assert( $named > 0 && ! isset( Store::map( 'en' )['quiz']['']['named'] ), 'a source that now takes fewer arguments holds the translation back' );
}

function test_find_lists_the_stored_ones() {
	devorba_test_langs();
	$bad   = devorba_sf_add( 'quiz', '', DEVORBA_SF_SOURCE, DEVORBA_SF_UNSAFE );
	$fewer = devorba_sf_add( 'quiz', '', '%s dropped', 'fara', 'ctx' );
	devorba_sf_add( 'quiz', '', '%s safe', '%s sigur' );
	Store::set_translation( $bad, 'ru', '%s %s' );
	devorba_assert_eq(
		FormatGuard::find( array( 'en' ) ),
		array( array( 'id' => $bad, 'domain' => 'quiz', 'context' => '', 'source' => DEVORBA_SF_SOURCE, 'lang' => 'en', 'translation' => DEVORBA_SF_UNSAFE, 'status' => Format::UNSAFE ) ),
		'the unsafe ones of a language'
	);
	devorba_assert_eq( array_column( FormatGuard::find(), 'lang' ), array( 'en', 'ru' ), 'of every language' );
	devorba_assert_eq( array_column( FormatGuard::find( array( 'en' ), array( Format::UNSAFE, Format::FEWER ) ), 'status', 'id' ), array( $bad => Format::UNSAFE, $fewer => Format::FEWER ), 'with those that drop arguments' );
}

function test_format_check_costs_nothing_per_lookup() {
	global $wpdb;
	devorba_test_langs();
	// 30,000 made-up translations, one in six with a conversion (one in 600 unsafe).
	$strings = Store::strings_table();
	$table   = Store::translations_table();
	$start   = (int) $wpdb->get_var( "SELECT COALESCE( MAX( id ), 0 ) FROM {$strings}" ) + 1000;
	for ( $chunk = 0; $chunk < 30; $chunk++ ) {
		$s = array();
		$t = array();
		for ( $i = $chunk * 1000; $i < ( $chunk + 1 ) * 1000; $i++ ) {
			$source = 0 === $i % 6 ? "Text %s number {$i} of %d" : "Text number {$i} of the made-up catalog";
			$value  = 0 === $i % 600 ? "Textul %s %s {$i} din %d" : ( 0 === $i % 6 ? "Textul %s numărul {$i} din %d" : "Textul numărul {$i} din catalog" );
			$id     = $start + $i;
			$s[]    = $wpdb->prepare( '(%d, %s, %s, %s, %s, %s, %s)', $id, 'big', '', md5( $source ), $source, 'ro', Store::key_hash( 'big', '', md5( $source ) ) );
			$t[]    = $wpdb->prepare( '(%d, %s, %s, %s)', $id, 'en', $value, '2026-01-01 00:00:00' );
		}
		$wpdb->query( "INSERT INTO {$strings} (id, domain, context, name, value, lang, key_hash) VALUES " . implode( ',', $s ) );
		$wpdb->query( "INSERT INTO {$table} (string_id, lang, value, updated) VALUES " . implode( ',', $t ) );
	}
	Store::invalidate();
	$best = array( 'plain' => INF, 'checked' => INF );
	for ( $run = 0; $run < 3; $run++ ) {
		// The query and loop of 0.9.2, to compare with.
		$from = microtime( true );
		$map  = array();
		foreach ( (array) $wpdb->get_results( "SELECT s.domain, s.context, s.name, t.value FROM {$table} t INNER JOIN {$strings} s ON s.id = t.string_id WHERE t.lang = 'en'", ARRAY_A ) as $row ) {
			$map[ $row['domain'] ][ $row['context'] ][ $row['name'] ] = $row['value'];
		}
		$best['plain'] = min( $best['plain'], microtime( true ) - $from );
		wp_cache_flush();
		$from            = microtime( true );
		$maps            = Store::maps( 'en' );
		$best['checked'] = min( $best['checked'], microtime( true ) - $from );
	}
	devorba_assert_eq( count( $map['big'][''] ) - count( $maps['map']['big'][''] ), 50, 'the 50 unsafe ones of 30,000 are left out' );
	$added = ( $best['checked'] - $best['plain'] ) * 1000;
	devorba_assert( $added < 150, sprintf( 'build of 30,000 strings: %.0f ms, %.0f ms more than without the check', $best['checked'] * 1000, $added ) );
	devorba_sf_front();
	__( 'warm', 'big' );
	$queries = $wpdb->num_queries;
	for ( $i = 0; $i < 600; $i++ ) {
		__( "Text %s number {$i} of %d", 'big' );
		_n( "Text %s number {$i} of %d", '%s texts', $i, 'big' );
	}
	devorba_assert_eq( $wpdb->num_queries - $queries, 0, 'no query per lookup' );
}

require_once __DIR__ . '/test-admin-rest.php';
require_once __DIR__ . '/lib-import.php';

function test_rest_saves_marks_and_filters_unsafe_translations() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$id    = Store::register( 'quiz', md5( DEVORBA_SF_SOURCE ), DEVORBA_SF_SOURCE );
	$ok    = devorba_sf_add( 'quiz', '', '%s safe', '%s sigur' );
	$fewer = devorba_sf_add( 'quiz', '', '%s dropped', 'fara' );
	$r     = devorba_ar_rest( 'POST', '/strings/' . $id, array( 'translations' => array( 'en' => DEVORBA_SF_UNSAFE, 'ru' => '%s готово' ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'saved' );
	devorba_assert_eq( $r->get_data()['translations'], array( 'en' => DEVORBA_SF_UNSAFE, 'ru' => '%s готово' ), 'both translations are stored' );
	devorba_assert_eq( $r->get_data()['format'], array( 'en' => 'unsafe' ), 'the answer marks the one that is not shown' );
	$list = devorba_ar_rest( 'GET', '/strings', array( 'status' => 'unsafe', 'lang' => 'en' ) )->get_data();
	devorba_assert_eq( array( array_column( $list['items'], 'id' ), $list['total'] ), array( array( $id ), 1 ), 'the filter finds it' );
	$list = devorba_ar_rest( 'GET', '/strings', array( 'status' => 'unsafe', 'lang' => 'ru' ) )->get_data();
	devorba_assert_eq( $list['total'], 0, 'per language' );
	$list = devorba_ar_rest( 'GET', '/strings', array( 'lang' => 'en', 'search' => '%s' ) )->get_data();
	$mark = array_column( $list['items'], 'format', 'id' );
	devorba_assert_eq( array( $mark[ $fewer ], (array) $mark[ $ok ] ), array( array( 'en' => 'fewer' ), array() ), 'dropped arguments are marked, a safe one is not' );
	devorba_assert_eq( (array) devorba_ar_rest( 'GET', '/strings/sources' )->get_data()['unsafe'], array( 'en' => 1 ), 'the sources count them per language' );
}

function test_po_import_reports_formats() {
	devorba_test_langs();
	foreach ( array( '%s done', '%s left', '1 of %s', '%1$s of %2$s', 'One item', '%s items' ) as $text ) {
		Store::register( 'quiz', md5( $text ), $text );
	}
	$po = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n"
		. "msgid \"%s done\"\nmsgstr \"%s %s gata\"\n\n"
		. "msgid \"%s left\"\nmsgstr \"ramas\"\n\n"
		. "msgid \"1 of %s\"\nmsgid_plural \"%1\$s of %2\$s\"\nmsgstr[0] \"%1\$s din %2\$s\"\nmsgstr[1] \"%1\$s din %2\$s\"\n\n"
		. "msgid \"One item\"\nmsgid_plural \"%s items\"\nmsgstr[0] \"%s %s element\"\nmsgstr[1] \"%s elemente\"\n";
	$r  = \DeVorba\Strings\Po::import( $po, 'quiz', 'en' );
	devorba_assert_eq( $r['updated'], 6, 'every translation is imported' );
	devorba_assert_eq( $r['not_shown'], array( '%s done', 'One item' ), 'the unsafe ones are reported, plural forms judged together' );
	devorba_assert_eq( $r['fewer'], array( '%s left' ), 'and the ones that drop an argument' );
	devorba_sf_front();
	devorba_assert_eq( _n( '1 of %s', '%1$s of %2$s', 1, 'quiz' ), '%1$s din %2$s', 'served as reported' );
	devorba_assert_eq( _n( 'One item', '%s items', 1, 'quiz' ), 'One item', 'not served as reported' );
	devorba_assert_eq( \DeVorba\Strings\Po::import( str_replace( '%s done', 'Up to 5%% off', $po ), 'admin_texts_acme', 'en', true )['not_shown'], array(), 'site texts are not judged' );
}

function test_cli_strings_subcommands() {
	$out = (string) shell_exec( 'WP_CLI_PAGER=cat wp --no-color --path=' . escapeshellarg( rtrim( ABSPATH, '/' ) ) . ' help devorba strings 2>/dev/null' );
	preg_match_all( '/^  ([a-z_-]+)  /m', (string) substr( $out, (int) strpos( $out, 'SUBCOMMANDS' ) ), $m );
	devorba_assert_eq( $m[1], array( 'export', 'import', 'scan', 'unsafe' ), 'only the documented subcommands: ' . $out );
}

function test_cli_lists_unsafe_translations() {
	devorba_test_langs();
	$cli = new \DeVorba\Cli\StringsCommand();
	devorba_sf_add( 'quiz', '', '%s dropped', 'fara' );
	devorba_assert_eq( $cli->run_unsafe( array() ), array( 'rows' => array(), 'exit' => 0 ), 'none: exit 0' );
	devorba_assert_eq( array( count( $cli->run_unsafe( array( 'fewer' => true ) )['rows'] ), $cli->run_unsafe( array( 'fewer' => true ) )['exit'] ), array( 1, 0 ), '--fewer lists the dropped arguments, exit still 0' );
	$id = devorba_sf_add( 'quiz', '', DEVORBA_SF_SOURCE, DEVORBA_SF_UNSAFE );
	$r  = $cli->run_unsafe( array( 'lang' => 'EN' ) );
	devorba_assert_eq( array( array_column( $r['rows'], 'id' ), $r['exit'] ), array( array( $id ), 1 ), 'one: listed, exit 1' );
	devorba_assert_eq( $cli->run_unsafe( array( 'lang' => 'ru' ) )['exit'], 0, '--lang' );
	$out = devorba_test_subprocess( '\WP_CLI::runcommand( "devorba strings unsafe --format=json", array( "exit_error" => false ) );' );
	devorba_assert( null !== json_decode( trim( $out ) ), '--format=json prints JSON only: ' . $out );
}

function test_wpml_import_and_dry_run_report_formats() {
	global $wpdb;
	\DeVorba\Tests\Wpml\Seed::site( array( 'ro', 'en', 'ru' ) );
	devorba_test_langs();
	devorba_test_present_domains( array( 'quiz' ) );
	$wpdb->query( 'DELETE FROM ' . Store::translations_table() );
	$wpdb->query( 'DELETE FROM ' . Store::strings_table() );
	$seed = array( \DeVorba\Tests\Wpml\Seed::class, 'string' );
	$seed( 'quiz', md5( DEVORBA_SF_SOURCE ), DEVORBA_SF_SOURCE, array( 'en' => DEVORBA_SF_UNSAFE, 'ru' => '%s готово', 'de' => '%s %s' ) );
	$seed( 'quiz', md5( '%s dropped' ), '%s dropped', array( 'en' => 'fara' ) );
	$seed( 'quiz', md5( 'Save 20% today' ), 'Save 20% today', array( 'en' => '20% de reducere' ) );
	$seed( 'admin_texts_acme', '[acme]k', '%d%%', array( 'en' => '%d % %s' ) );
	$seed( 'gone-plugin', md5( '%s gone' ), '%s gone', array( 'en' => '%s %s' ) );
	$seed( 'WordPress', md5( '%s core' ), '%s core', array( 'en' => '%s %s' ) );
	for ( $i = 0; $i < 60; $i++ ) {
		$seed( 'quiz', md5( "%s n{$i}" ), "%s n{$i}", array( 'ru' => '%s %s' ) );
	}
	$a = \DeVorba\Import\Analysis::run();
	devorba_assert_eq( array( $a['formats']['total'], $a['formats']['fewer'], count( $a['formats']['list'] ) ), array( 62, 1, 50 ), 'dry run: total, dropped arguments, a bounded list' );
	devorba_assert_eq( $a['formats']['list'][0], array( 'domain' => 'quiz', 'source' => DEVORBA_SF_SOURCE, 'lang' => 'en' ), 'domain, source and language' );
	devorba_assert_eq( \DeVorba\Import\Analysis::run( true )['formats']['total'], 63, 'with --all-string-domains the missing plugin counts too' );
	$rows = array_filter( \DeVorba\Cli\ImportCommand::analysis_rows( $a ), static function ( array $row ): bool {
		return DEVORBA_SF_SOURCE === $row['value'] && 'quiz / en' === $row['item'];
	} );
	devorba_assert_eq( count( $rows ), 1, 'a dry-run row names it' );
	devorba_assert_eq( $a['formats']['fewer_list'], array( array( 'domain' => 'quiz', 'source' => '%s dropped', 'lang' => 'en' ) ), 'the dropped arguments are listed too' );
	$rows = array_filter( \DeVorba\Cli\ImportCommand::analysis_rows( $a ), static function ( array $row ): bool {
		return '%s dropped' === $row['value'] && 'quiz / en' === $row['item'];
	} );
	devorba_assert_eq( count( $rows ), 1, 'with a dry-run row' );

	$state = array();
	do {
		$state = \DeVorba\Import\Steps\StringsStep::run( $state, 7 );
	} while ( empty( $state['step_complete'] ) );
	$got = $state['report']['strings']['formats'];
	devorba_assert_eq( array( $got['total'], $got['fewer'], count( $got['list'] ) ), array( 62, 1, 50 ), 'the import counts the same, over all batches' );
	devorba_assert_eq( $got['list'][1]['domain'], 'default', 'core strings under their own domain' );
	devorba_assert_eq( count( FormatGuard::find() ), 62, 'and they are the stored ones' );
	$id = (int) Store::find( 'quiz', md5( DEVORBA_SF_SOURCE ) )['id'];
	devorba_assert_eq( Store::translations_of( array( $id ) )[ $id ]['en'], DEVORBA_SF_UNSAFE, 'imported unchanged' );
	devorba_sf_front();
	devorba_assert_eq( __( DEVORBA_SF_SOURCE, 'quiz' ), DEVORBA_SF_SOURCE, 'and not shown' );
	$text = implode( "\n", \DeVorba\Import\ReportNotes::lines( $state['report'] ) );
	devorba_assert( false !== strpos( $text, 'not shown: 62' ) && false !== strpos( $text, 'quiz [en]: ' . DEVORBA_SF_SOURCE ) && false !== strpos( $text, 'and 12 more' ) && false !== strpos( $text, 'original: 1.' ), 'the report lists them: ' . $text );
	devorba_assert( false !== strpos( $text, 'quiz [en]: %s dropped' ) && 1 === substr_count( $text, '… and ' ), 'and the dropped arguments: ' . $text );
	$old = $got;
	unset( $old['fewer_list'] );
	$text = implode( "\n", \DeVorba\Import\ReportNotes::lines( array( 'strings' => array( 'formats' => $old ) ) ) );
	devorba_assert( false !== strpos( $text, 'original: 1.' ) && 1 === substr_count( $text, '… and ' ), 'a report made before 0.9.4 keeps the number alone: ' . $text );
	$old = \DeVorba\Import\FormatReport::add( $old, 'quiz', '%s late', 'en', 'tarziu' );
	devorba_assert_eq( array( $old['fewer'], count( $old['fewer_list'] ) ), array( 2, 1 ), 'an import continued after the update lists the rest' );
	devorba_assert_eq( \DeVorba\Import\ReportNotes::lines( array( 'strings' => array( 'strings' => 1 ) ) ), \DeVorba\Import\ReportNotes::lines( array() ), 'an older report without the count adds no line' );
}
