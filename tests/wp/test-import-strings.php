<?php
/**
 * Import step "strings": icl_strings with complete translations become DeVorba strings and
 * string translations (domain = WPML context, name as is, context = gettext_context).
 */

use DeVorba\Import\Engine;
use DeVorba\Import\Steps\StringsStep;
use DeVorba\Strings\Store;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

function devorba_imps_site( array $langs = array( 'ro', 'en', 'ru' ) ): void {
	global $wpdb;
	Seed::site( $langs );
	devorba_test_langs( $langs );
	$wpdb->query( 'DELETE FROM ' . Store::translations_table() );
	$wpdb->query( 'DELETE FROM ' . Store::strings_table() );
	wp_cache_flush();
}

function devorba_imps_run( int $batch = 1000, array $state = array() ): array {
	$state = array() === $state ? Engine::defaults() : $state;
	for ( $i = 0; $i < 500; $i++ ) {
		$state = StringsStep::run( $state, $batch );
		if ( ! empty( $state['step_complete'] ) ) {
			return $state;
		}
	}
	throw new \Exception( 'step did not complete' );
}

/**
 * "domain|context|name" => [ lang => value ] of the DeVorba strings (lang of the original under '@').
 */
function devorba_imps_rows(): array {
	global $wpdb;
	$out = array();
	foreach ( $wpdb->get_results( 'SELECT id, domain, context, name, value, lang, key_hash FROM ' . Store::strings_table() . ' ORDER BY id', ARRAY_A ) as $r ) {
		$out[ $r['domain'] . '|' . $r['context'] . '|' . $r['name'] ] = array(
			'@'    => $r['lang'] . ':' . $r['value'],
			'hash' => $r['key_hash'],
			'id'   => (int) $r['id'],
		);
	}
	foreach ( $wpdb->get_results( 'SELECT s.domain, s.context, s.name, t.lang, t.value FROM ' . Store::translations_table() . ' t JOIN ' . Store::strings_table() . ' s ON s.id = t.string_id ORDER BY t.id', ARRAY_A ) as $t ) {
		$out[ $t['domain'] . '|' . $t['context'] . '|' . $t['name'] ][ $t['lang'] ] = $t['value'];
	}
	return $out;
}

function test_strings_imported_with_md5_names() {
	global $wpdb;
	devorba_imps_site();
	$name = md5( 'Hello' );
	Seed::string( 'my-theme', $name, 'Hello', array( 'ro' => 'Salut', 'ru' => 'Privet' ), array( 'language' => 'en', 'gettext_context' => null ) );
	Seed::string( 'my-theme', md5( 'Menu' ), 'Menu', array( 'ro' => 'Meniu' ), array( 'language' => 'en', 'gettext_context' => 'nav' ) );
	$icl = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Seed::table( 'strings' ) );

	$version = Store::version();
	$state   = devorba_imps_run();
	$rows    = devorba_imps_rows();
	devorba_assert_eq( count( $rows ), 2, 'both strings imported' );
	$one = $rows[ 'my-theme||' . $name ];
	devorba_assert_eq( $one['@'], 'en:Hello', 'value and lang kept as is, NULL gettext_context is empty' );
	devorba_assert_eq( $one['ro'] . '/' . $one['ru'], 'Salut/Privet', 'translations imported' );
	devorba_assert_eq( $one['hash'], Store::key_hash( 'my-theme', '', $name ), 'key_hash computed like the store' );
	devorba_assert( isset( $rows[ 'my-theme|nav|' . md5( 'Menu' ) ] ), 'gettext_context becomes the context' );
	devorba_assert_eq( Store::find( 'my-theme', $name )['value'], 'Hello', 'found through the store' );
	devorba_assert( Store::version() !== $version, 'the strings version moved' );
	devorba_assert_eq( Store::map( 'ro' )['my-theme']['nav'][ md5( 'Menu' ) ], 'Meniu', 'map serves the imported translation' );
	devorba_assert_eq( $state['report']['strings']['strings'], 2, 'report counts strings' );
	devorba_assert_eq( $state['report']['strings']['translations'], 3, 'report counts translations' );
	devorba_assert_eq( (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Seed::table( 'strings' ) ), (string) $icl, 'WPML data untouched' );
}

function test_only_complete_translations_active_languages() {
	devorba_imps_site( array( 'ro', 'en' ) );
	Seed::string(
		'd',
		'n1',
		'One',
		array(
			'en' => 'One EN',
			'ro' => array( 'Unu', 10 ),
			'ru' => 'Odin',
			'fr' => array( 'Un', 10 ),
			'de' => array( 'Eins', 2 ),
		)
	);
	Seed::string( 'd', 'n2', 'Two', array( 'ro' => array( 'Doi', 1 ), 'en' => array( '', 10 ) ) );
	$state = devorba_imps_run();
	$rows  = devorba_imps_rows();
	devorba_assert_eq( count( $rows ), 1, 'a string without a complete non-empty translation is not imported' );
	$r = $rows['d||n1'];
	devorba_assert_eq( array( $r['ro'] ?? null, $r['en'] ?? null, isset( $r['ru'] ), isset( $r['fr'] ), isset( $r['de'] ) ), array( 'Unu', 'One EN', false, false, false ), 'only active languages with status 10 (default included)' );
	devorba_assert_eq( $state['report']['strings']['skipped']['inactive_language'], 2, 'translations of inactive languages are counted' );
}

function test_admin_texts_and_blog_title_domains() {
	devorba_imps_site();
	Seed::string( 'admin_texts_widget_text', '[widget_text][2]title', 'Titlu', array( 'en' => 'Title' ) );
	Seed::string( 'Widgets', 'widget title - abc', 'Cautare', array( 'en' => 'Search' ), array( 'context' => 'Widgets' ) );
	Seed::string( 'admin_texts_theme_mods_x', '[mods]footer', 'Footer RO', array( 'en' => 'Footer EN' ) );
	Seed::string( 'admin_options_blogname', 'blogname', 'Blog', array( 'en' => 'Blog EN' ), array( 'context' => 'admin_texts_blogname' ) );
	devorba_imps_run();
	$rows = devorba_imps_rows();
	devorba_assert_eq( $rows['admin_texts_widget_text||[widget_text][2]title']['en'], 'Title', 'admin_texts domain kept' );
	devorba_assert_eq( $rows['Widgets||widget title - abc']['en'], 'Search', 'other domains kept' );
	devorba_assert_eq( $rows['admin_texts_blogname||blogname']['en'], 'Blog EN', 'blog title domain kept' );
	devorba_assert( isset( $rows['admin_texts_theme_mods_x||[mods]footer'] ), 'theme mods string kept' );
}

function test_packages_and_wordpress_context_skipped() {
	global $wpdb;
	devorba_imps_site();
	Seed::string( 'WordPress', 'URL slug: product', 'produs', array( 'en' => 'product' ) );
	Seed::string( 'acf-field-group-12', 'label', 'Eticheta', array( 'en' => 'Label' ) );
	Seed::string( 'acf-field-group-12', 'label2', 'Eticheta 2', array( 'en' => 'Label 2' ) );
	Seed::string( 'gutenberg-core', 'x', 'X', array( 'en' => 'X EN' ) );
	Seed::string( 'pkg', 'p', 'P', array( 'en' => 'P EN' ), array( 'string_package_id' => 5 ) );
	Seed::string( 'long', 'a', 'Long', array( 'en' => 'Long EN' ), array( 'gettext_context' => str_repeat( 'c', 191 ) ) );
	Seed::string( 'long', 'b', 'Long', array( 'en' => 'Long EN' ), array( 'gettext_context' => str_repeat( 'é', 191 ) ) );
	Seed::string( 'long', 'c', 'Fits', array( 'en' => 'Fits EN' ), array( 'gettext_context' => str_repeat( 'é', 190 ) ) );
	Seed::string( 'ok', 'ok', 'Ok', array( 'en' => 'Ok EN' ) );
	$state = devorba_imps_run();
	$rows  = devorba_imps_rows();
	devorba_assert_eq( array_keys( $rows ), array( 'long|' . str_repeat( 'é', 190 ) . '|c', 'ok||ok' ), 'only the plain string and the one that fits are imported' );
	$skipped = $state['report']['strings']['skipped'];
	devorba_assert_eq(
		array( $skipped['wordpress'] ?? 0, $skipped['acf_field_group'] ?? 0, $skipped['gutenberg'] ?? 0, $skipped['package'] ?? 0, $skipped['too_long'] ?? 0 ),
		array( 1, 2, 1, 1, 2 ),
		'skips reported by reason'
	);
}

function test_strings_resume_no_duplicates() {
	global $wpdb;
	devorba_imps_site();
	for ( $i = 1; $i <= 7; $i++ ) {
		Seed::string( 'd', 'n' . $i, 'V' . $i, array( 'en' => 'E' . $i, 'ro' => 'R' . $i ) );
	}
	// Batch of 3, interrupted after the first batch and resumed from the saved state.
	$state = StringsStep::run( Engine::defaults(), 3 );
	devorba_assert_eq( $state['cursor'] > 0 && empty( $state['step_complete'] ), true, 'first batch leaves the step open' );
	// Replay the same batch from the same state (a batch that died before the cursor moved).
	StringsStep::run( Engine::defaults(), 3 );
	$final = devorba_imps_run( 3, $state );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::strings_table() ), 7, 'no duplicate strings' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::translations_table() ), 14, 'no duplicate translations' );
	devorba_assert_eq( $final['report']['strings']['strings'], 7, 'report counts each string once' );
}

function test_failed_strings_write_throws_and_keeps_cursor() {
	global $wpdb;
	devorba_imps_site();
	Seed::string( 'd', 'n', 'V', array( 'en' => 'E' ) );
	$table  = Store::strings_table();
	$break  = static function ( $sql ) use ( $table ) {
		return 0 === strpos( ltrim( $sql ), "INSERT INTO {$table}" ) ? str_replace( 'INSERT INTO', 'INSERT INTOO', $sql ) : $sql;
	};
	add_filter( 'query', $break );
	$suppress = $wpdb->suppress_errors( true );
	$threw    = false;
	try {
		StringsStep::run( Engine::defaults(), 10 );
	} catch ( \RuntimeException $e ) {
		$threw = true;
	}
	$wpdb->suppress_errors( $suppress );
	remove_filter( 'query', $break );
	devorba_assert( $threw, 'a failed write throws' );
	devorba_imps_run();
	devorba_assert_eq( count( devorba_imps_rows() ), 1, 'the re-run imports the string' );
}

function test_strings_batch_of_1000_timing() {
	global $wpdb;
	devorba_imps_site();
	$s = array();
	for ( $i = 0; $i < 1000; $i++ ) {
		$s[] = $wpdb->prepare( "('ro', 'perf', %s, %s, '', 0, %s)", 'n' . $i, 'Value ' . $i, md5( 'perf' . $i ) );
	}
	$wpdb->query( 'INSERT INTO ' . Seed::table( 'strings' ) . ' (language, context, name, value, gettext_context, status, domain_name_context_md5) VALUES ' . implode( ',', $s ) );
	$first = (int) $wpdb->insert_id;
	$t     = array();
	for ( $i = 0; $i < 1000; $i++ ) {
		$t[] = $wpdb->prepare( "(%d, 'en', 10, %s)", $first + $i, 'Value EN ' . $i );
		$t[] = $wpdb->prepare( "(%d, 'ru', 10, %s)", $first + $i, 'Value RU ' . $i );
	}
	$wpdb->query( 'INSERT INTO ' . Seed::table( 'string_translations' ) . ' (string_id, language, status, value) VALUES ' . implode( ',', $t ) );

	$queries = $wpdb->num_queries;
	$start   = microtime( true );
	$state   = StringsStep::run( Engine::defaults(), 1000 );
	$elapsed = microtime( true ) - $start;
	$used    = $wpdb->num_queries - $queries;
	echo '# 1000-string batch: ' . round( $elapsed, 3 ) . " s, {$used} queries\n";
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::strings_table() ), 1000, '1000 strings imported' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::translations_table() ), 2000, '2000 translations imported' );
	devorba_assert( $used < 60, 'no per-row queries (' . $used . ')' );
	devorba_assert( $elapsed < 20, 'a 1000-string batch fits in 20 s' );
}

function test_strings_percent_and_multibyte_values_kept() {
	global $wpdb;
	devorba_imps_site();
	$values = array(
		'%s of %d (100%)'   => array( 'ro' => '%1$s din %2$d (100%)', 'ru' => '%s из %d — 100%' ),
		'Ünïcödé ț ș 日本 🎉' => array( 'ro' => 'Țară șí 日本 🎉 %%', 'ru' => 'Страна %' ),
		"Quote ' \" \\ %"  => array( 'ro' => "Ghilimele ' \" \\ %", 'ru' => '{%d}' ),
	);
	$i = 0;
	foreach ( $values as $value => $tr ) {
		Seed::string( 'd%', 'n%' . ( ++$i ) . 'ș', $value, $tr, array( 'language' => 'en', 'gettext_context' => 'c%' ) );
	}
	devorba_imps_run( 2 );
	$rows = devorba_imps_rows();
	devorba_assert_eq( count( $rows ), 3, 'every string imported once' );
	$i = 0;
	foreach ( $values as $value => $tr ) {
		$r = $rows[ 'd%|c%|n%' . ( ++$i ) . 'ș' ] ?? array();
		devorba_assert_eq( $r['@'] ?? null, 'en:' . $value, 'value kept byte for byte: ' . $value );
		devorba_assert_eq( array( $r['ro'] ?? null, $r['ru'] ?? null ), array( $tr['ro'], $tr['ru'] ), 'translations kept byte for byte: ' . $value );
	}
	devorba_assert_eq( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT key_hash FROM ' . Store::strings_table() . ' WHERE name = %s', 'n%1ș' ) ), Store::key_hash( 'd%', 'c%', 'n%1ș' ), 'keys with % hash like the store' );
}

function test_strings_rerun_updates_translation_value() {
	global $wpdb;
	devorba_imps_site();
	$id = Seed::string( 'd', 'n', 'V', array( 'en' => 'Old', 'ru' => 'Staryi' ) );
	devorba_imps_run();
	$wpdb->update( Seed::table( 'string_translations' ), array( 'value' => 'New 100%' ), array( 'string_id' => $id, 'language' => 'en' ) );
	$wpdb->update( Seed::table( 'string_translations' ), array( 'value' => 'Новый' ), array( 'string_id' => $id, 'language' => 'ru' ) );
	$state = devorba_imps_run();
	$rows  = devorba_imps_rows();
	devorba_assert_eq( array( $rows['d||n']['en'] ?? null, $rows['d||n']['ru'] ?? null ), array( 'New 100%', 'Новый' ), 'a re-run overwrites the translation values' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::translations_table() ), 2, 'no duplicate translations' );
	devorba_assert_eq( $state['report']['strings']['strings'], 0, 'the string itself is not new' );
	Store::reset_state();
	devorba_assert_eq( Store::map( 'ru' )['d']['']['n'] ?? null, 'Новый', 'the new value is served' );
}
