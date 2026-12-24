<?php
/**
 * Import step "strings": icl_strings with complete translations become DeVorba strings and
 * string translations (domain = WPML context, name as is, context = gettext_context).
 */

use DeVorba\Cli\ImportCommand;
use DeVorba\Import\Analysis;
use DeVorba\Import\Engine;
use DeVorba\Import\StringDomains;
use DeVorba\Import\Steps\StringsStep;
use DeVorba\Import\Verify;
use DeVorba\Installer;
use DeVorba\Strings\Store;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';
require_once __DIR__ . '/lib-import.php';

function devorba_imps_site( array $langs = array( 'ro', 'en', 'ru' ) ): void {
	global $wpdb;
	Seed::site( $langs );
	devorba_test_langs( $langs );
	$wpdb->query( 'DELETE FROM ' . Store::translations_table() );
	$wpdb->query( 'DELETE FROM ' . Store::strings_table() );
	$wpdb->query( 'DELETE FROM ' . Installer::import_log_table() );
	wp_cache_flush();
	// The made-up domains of these fixtures stand for installed plugins and themes.
	devorba_test_present_domains( array( 'my-theme', 'd', 'd%', 'long', 'ok', 'perf' ) );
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
		),
		array( 'language' => 'it' )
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
	// 0.9.2: the ACF field group strings (ACFML) are imported too.
	devorba_assert_eq( array_keys( $rows ), array( 'acf-field-group-12||label', 'acf-field-group-12||label2', 'long|' . str_repeat( 'é', 190 ) . '|c', 'ok||ok' ), 'only the plain strings, the ACF field group ones and the one that fits are imported' );
	$skipped = $state['report']['strings']['skipped'];
	devorba_assert_eq(
		array( $skipped['wordpress'] ?? 0, $skipped['acf_field_group'] ?? 0, $skipped['gutenberg'] ?? 0, $skipped['package'] ?? 0, $skipped['too_long'] ?? 0 ),
		array( 1, 0, 1, 1, 2 ),
		'skips reported by reason'
	);
}

function test_strings_resume_no_duplicates() {
	global $wpdb;
	devorba_imps_site();
	for ( $i = 1; $i <= 7; $i++ ) {
		Seed::string( 'd', 'n' . $i, 'V' . $i, array( 'en' => 'E' . $i, 'ru' => 'R' . $i ) );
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

/**
 * Strings of two plugins that are not installed (wordfence, sucuri-scanner), one of the active
 * theme's domain.
 */
function devorba_imps_missing_seed(): void {
	Seed::string( 'wordfence', 'w1', 'Scanare', array( 'en' => 'Scan' ) );
	Seed::string( 'wordfence', 'w2', 'Blocat', array( 'en' => 'Blocked' ) );
	Seed::string( 'sucuri-scanner', 's1', 'Firewall RO', array( 'en' => 'Firewall' ) );
	Seed::string( get_stylesheet(), 't1', 'Tema', array( 'en' => 'Theme' ) );
}

function devorba_imps_domains(): array {
	global $wpdb;
	return array_map( 'strval', (array) $wpdb->get_col( 'SELECT DISTINCT domain FROM ' . Store::strings_table() . ' ORDER BY domain' ) );
}

function test_strings_of_missing_plugin_skipped() {
	devorba_imps_site();
	devorba_imps_missing_seed();
	$state = devorba_imps_run( 2 );
	$s     = $state['report']['strings'];
	devorba_assert_eq( $s['skipped']['missing_domain'] ?? null, 3, 'the strings of the plugins that are not installed are skipped' );
	devorba_assert_eq( $s['missing_domains'] ?? null, array( 'wordfence' => 2, 'sucuri-scanner' => 1 ), 'missing domains reported, most strings first' );
	devorba_assert_eq( devorba_imps_domains(), array( get_stylesheet() ), 'none of their strings is in the table; the active theme domain is imported' );
	devorba_assert_eq( $s['strings'], 1, 'one string imported' );
}

function test_inactive_installed_plugin_domain_kept() {
	devorba_imps_site();
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$inactive = '';
	foreach ( get_plugins() as $file => $data ) {
		if ( ! is_plugin_active( $file ) && '' !== (string) $data['TextDomain'] ) {
			$inactive = (string) $data['TextDomain'];
			$folder   = dirname( $file );
			break;
		}
	}
	devorba_assert( '' !== $inactive, 'sanity: the test site has an inactive plugin with a text domain' );
	Seed::string( $inactive, 'x', 'X RO', array( 'en' => 'X EN' ) );
	$state = devorba_imps_run();
	devorba_assert_eq( devorba_imps_domains(), array( $inactive ), 'the domain of an installed but inactive plugin is imported' );
	devorba_assert( ! isset( $state['report']['strings']['skipped']['missing_domain'] ), 'nothing skipped as missing' );
	$present = StringDomains::present();
	devorba_assert( isset( $present[ $inactive ], $present['default'] ), 'present: the text domain and default' );
	devorba_assert( '.' === $folder || isset( $present[ $folder ] ), 'present: the plugin folder' );
	devorba_assert( isset( $present[ get_stylesheet() ] ), 'present: the theme stylesheet' );
}

function test_special_contexts_never_missing() {
	devorba_imps_site();
	Seed::string( 'admin_texts_blogname', 'blogname', 'Blog', array( 'en' => 'Blog EN' ) );
	Seed::string( 'Widgets', 'widget title - x', 'Cautare', array( 'en' => 'Search' ) );
	Seed::string( 'plugin akismet', 'p', 'P RO', array( 'en' => 'P EN' ) );
	Seed::string( 'theme ' . get_stylesheet(), 't', 'T RO', array( 'en' => 'T EN' ) );
	Seed::string( 'wpml-string-translation', 'w', 'W RO', array( 'en' => 'W EN' ) );
	Seed::string( 'plugin gone-plugin', 'g', 'G RO', array( 'en' => 'G EN' ) );
	Seed::string( 'gone-plugin', 'g', 'G RO', array( 'en' => 'G EN' ) );
	$state = devorba_imps_run();
	devorba_assert_eq(
		devorba_imps_domains(),
		array( 'admin_texts_blogname', 'plugin akismet', 'plugin gone-plugin', 'theme ' . get_stylesheet(), 'Widgets', 'wpml-string-translation' ),
		'admin texts, widgets, wpml and the contexts that are not slugs (legacy plugin X / theme X included) are kept'
	);
	devorba_assert_eq( $state['report']['strings']['missing_domains'] ?? null, array( 'gone-plugin' => 1 ), 'a slug-like domain of no installed plugin is missing' );
	$present = StringDomains::present();
	devorba_assert_eq( StringDomains::is_missing( 'acf-options', $present ), false, 'acf- prefix kept' );
	devorba_assert_eq( StringDomains::is_missing( 'WordPress', $present ), false, 'WordPress kept' );
	devorba_assert_eq( StringDomains::is_missing( 'gutenberg-x', $present ), false, 'gutenberg- prefix kept' );
	devorba_assert_eq( StringDomains::is_missing( 'WP', $present ), false, 'the title and tagline domain kept' );
	devorba_assert_eq( StringDomains::is_missing( 'WooCommerce', $present ), false, 'the WooCommerce attribute domain kept' );
	devorba_assert_eq( StringDomains::missing( array( 'wordfence', 'default', 'akismet', 'theme gone', 'AKISMET' ) ), array( 'wordfence' ), 'missing() lists the missing ones' );
}

function test_all_string_domains_option_imports_them() {
	devorba_imps_site();
	devorba_imps_missing_seed();
	$state                              = Engine::defaults();
	$state['opts']['all_string_domains'] = 1;
	$state                              = devorba_imps_run( 1000, $state );
	devorba_assert( ! isset( $state['report']['strings']['skipped']['missing_domain'] ), '0 strings skipped' );
	devorba_assert_eq( count( devorba_imps_domains() ), 3, 'every domain imported' );
	devorba_assert_eq( $state['report']['strings']['strings'], 4, 'every string imported' );
}

function test_verification_counts_skipped_domains() {
	devorba_imps_site();
	devorba_imps_missing_seed();
	$state = devorba_imps_run();
	$m     = new \ReflectionMethod( Verify::class, 'counts' );
	$m->setAccessible( true );
	$counts = $m->invoke( null, $state );
	devorba_assert_eq( array( $counts['strings']['expected'], $counts['strings']['imported'] ), array( 1, 1 ), 'expected excludes the skipped domains' );
	devorba_assert( $counts['strings']['ok'], 'strings.ok' );
	devorba_assert( in_array( 'missing_domain', Verify::STRING_SKIPS, true ), 'missing_domain is an expected skip' );
}

function test_report_text_lists_missing_domains() {
	devorba_imps_site();
	devorba_imps_missing_seed();
	$state = devorba_imps_run();
	$state['report']['settings'] = array( 'hidden_languages' => array( 'ru' ) );
	$text  = Verify::build_report( $state )['text'];
	devorba_assert( false !== strpos( $text, "  wordfence: 2\n  sucuri-scanner: 1" ), 'the report lists each skipped domain with its count: ' . $text );
	devorba_assert( false !== strpos( $text, 'matches no installed plugin or theme: 3' ), 'with their total, without claiming the plugin was removed' );
	devorba_assert( false !== strpos( $text, 'Check the list' ), 'the owner is told to check the list' );
	devorba_assert( false !== strpos( $text, 'wp devorba import-wpml --reset --all-string-domains' ) && false !== strpos( $text, 'the whole import' ), 'and what to run, saying it re-runs the whole import' );
	devorba_assert( false !== strpos( $text, 'Hidden languages (visitors are redirected, editors see them): ru' ), 'hidden languages noted' );

	$lines = \DeVorba\Import\ReportNotes::lines( array( 'strings' => array( 'strings' => 1 ), 'settings' => array( 'hidden_languages' => array() ) ) );
	devorba_assert_eq( $lines, array(), 'no data, no lines' );
	$many = array();
	for ( $i = 1; $i <= 12; $i++ ) {
		$many[ 'p' . $i ] = 13 - $i;
	}
	$lines = \DeVorba\Import\ReportNotes::lines( array( 'strings' => array( 'missing_domains' => $many ) ) );
	devorba_assert_eq( count( $lines ), 13, 'one line, then one per domain' );
	devorba_assert_eq( $lines[12], '  p12: 1', 'every domain is listed' );
	devorba_assert( false !== strpos( $lines[0], ': 78' ), 'the total counts them all' );
}

function test_cli_all_string_domains_flag() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	Seed::string( 'wordfence', 'w1', 'Scanare', array( 'en' => 'Scan' ) );
	$http = static function () {
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	add_filter( 'pre_http_request', $http, 10, 3 );
	try {
		$r = ( new ImportCommand() )->run_import( array( 'all-string-domains' => true, 'yes' => true, 'no-maintenance' => true ) );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $r['exit'], 0, 'the import exits 0: ' . $r['message'] );
	devorba_assert_eq( $r['state']['opts']['all_string_domains'] ?? null, 1, 'the flag is kept in the state' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::strings_table() . " WHERE domain = 'wordfence'" ), 1, 'the strings of the missing plugin are imported' );
	devorba_assert_eq( Engine::defaults()['opts']['all_string_domains'] ?? null, 0, 'off by default' );
}

function test_analysis_lists_missing_domains() {
	devorba_imps_site();
	devorba_imps_missing_seed();
	$a = Analysis::run();
	devorba_assert_eq( $a['missing_domains'] ?? null, array( 'wordfence' => 2, 'sucuri-scanner' => 1 ), 'missing domains in the analysis' );
	$rows = ImportCommand::analysis_rows( $a );
	$hits = array_values(
		array_filter(
			$rows,
			static function ( $row ) {
				return 'Strings skipped (text domain matches no installed plugin or theme: check the list)' === $row['section'];
			}
		)
	);
	devorba_assert_eq( array_map( static function ( $row ) { return $row['item'] . '=' . $row['value']; }, $hits ), array( 'wordfence=2', 'sucuri-scanner=1' ), 'the dry run lists them' );
}

/**
 * The dry run with --all-string-domains does not say the strings will be skipped: their domains
 * are listed as imported (final review m1).
 */
function test_dry_run_all_string_domains_says_imported() {
	devorba_imps_site();
	devorba_imps_missing_seed();
	$r        = ( new ImportCommand() )->run_dry_run( array( 'all-string-domains' => true ) );
	$sections = array_unique( array_column( ImportCommand::analysis_rows( $r['analysis'], ! empty( $r['all_string_domains'] ) ), 'section' ) );
	devorba_assert( ! in_array( 'Strings skipped (text domain matches no installed plugin or theme: check the list)', $sections, true ), 'nothing is said to be skipped: ' . implode( ' | ', $sections ) );
	$rows = array_values(
		array_filter(
			ImportCommand::analysis_rows( $r['analysis'], true ),
			static function ( $row ) {
				return 'Strings of text domains that match no installed plugin or theme (imported: --all-string-domains)' === $row['section'];
			}
		)
	);
	devorba_assert_eq( array_map( static function ( $row ) { return $row['item'] . '=' . $row['value']; }, $rows ), array( 'wordfence=2', 'sucuri-scanner=1' ), 'they are listed as imported' );
	$plain = ( new ImportCommand() )->run_dry_run();
	devorba_assert( empty( $plain['all_string_domains'] ), 'without the flag, the dry run is as before' );
}

function test_present_domains_filter() {
	devorba_imps_site();
	devorba_imps_missing_seed();
	add_filter(
		'devorba/import/present_string_domains',
		static function ( array $present ) {
			$present['wordfence'] = true;
			return $present;
		}
	);
	$state = devorba_imps_run();
	devorba_assert_eq( devorba_imps_domains(), array( get_stylesheet(), 'wordfence' ), 'a domain added by the filter is imported' );
	devorba_assert_eq( $state['report']['strings']['missing_domains'] ?? null, array( 'sucuri-scanner' => 1 ), 'the other one is still missing' );
}

function test_custom_api_contexts_kept() {
	devorba_imps_site();
	Seed::string( 'Theme Options', 'footer_text', 'Subsol', array( 'en' => 'Footer text' ) );
	Seed::string( 'Footer', 'copyright', 'Drepturi', array( 'en' => 'Rights' ) );
	Seed::string( 'My Site Code', 'x', 'X', array( 'en' => 'X EN' ) );
	Seed::string( 'wordfence', 'w1', 'Scanare', array( 'en' => 'Scan' ) );
	$state = devorba_imps_run();
	devorba_assert_eq( devorba_imps_domains(), array( 'Footer', 'My Site Code', 'Theme Options' ), 'contexts that are not slugs (custom WPML API contexts) are kept' );
	devorba_assert_eq( $state['report']['strings']['missing_domains'] ?? null, array( 'wordfence' => 1 ), 'a slug-like domain of no installed plugin is still skipped' );
	devorba_assert_eq( Store::map( 'en' )['Theme Options']['']['footer_text'] ?? null, 'Footer text', 'the compat layer can serve it' );
}

function test_domains_compared_case_insensitively() {
	devorba_imps_site();
	devorba_test_present_domains( array( 'Site-Core' ) );
	Seed::string( 'site-core', 'x', 'X', array( 'en' => 'X EN' ) );
	Seed::string( strtolower( get_stylesheet() ), 'y', 'Y', array( 'en' => 'Y EN' ) );
	$state = devorba_imps_run();
	devorba_assert_eq( count( devorba_imps_domains() ), 2, 'a domain present in another case is imported' );
	devorba_assert( empty( $state['report']['strings']['missing_domains'] ), 'nothing missing' );
}

function test_mu_plugin_subfolder_domain_present() {
	$dir     = WPMU_PLUGIN_DIR;
	$created = ! is_dir( $dir );
	$sub     = $dir . '/devorba-test-sub';
	try {
		if ( $created ) {
			mkdir( $dir );
		}
		mkdir( $sub );
		file_put_contents( $sub . '/main.php', "<?php\n/**\n * Plugin Name: DeVorba test sub\n * Text Domain: devorba-sub-domain\n */\n" );
		$present = StringDomains::present();
		devorba_assert( isset( $present['devorba-sub-domain'] ), 'the Text Domain of a plugin in an mu-plugins subfolder is present' );
		devorba_assert( isset( $present['devorba-test-sub'] ), 'and its folder' );
	} finally {
		@unlink( $sub . '/main.php' );
		@rmdir( $sub );
		if ( $created ) {
			@rmdir( $dir );
		}
	}
}

function test_cleanup_warns_about_skipped_strings() {
	update_option( Engine::REPORT, array( 'steps' => array( 'strings' => array( 'missing_domains' => array( 'wordfence' => 2, 'sucuri-scanner' => 1 ) ) ) ), false );
	$text = implode( "\n", \DeVorba\Import\Cleanup::description() );
	devorba_assert( false !== strpos( $text, 'skipped 3 strings' ), 'the cleanup says how many skipped strings are lost: ' . $text );
	devorba_assert( false !== strpos( $text, 'wordfence 2, sucuri-scanner 1' ), 'with each domain' );
	devorba_assert( false !== strpos( $text, 'wp devorba import-wpml --reset --all-string-domains' ), 'and what to run first' );
	devorba_assert( false !== strpos( $text, 'string translations edited in DeVorbaWP since the migration are lost' ), 'and what the reset costs (final review m2)' );
	update_option( Engine::REPORT, array( 'steps' => array( 'strings' => array( 'strings' => 4 ) ) ), false );
	devorba_assert( false === strpos( implode( "\n", \DeVorba\Import\Cleanup::description() ), 'skipped' ), 'no warning when nothing was skipped' );
}

/* ------------------------------------------------ Pilot fix: text domains used in the active code */

/**
 * Write $files ([ relative path => contents ]) under $dir.
 */
function devorba_imps_write_tree( string $dir, array $files ): void {
	foreach ( $files as $path => $contents ) {
		$file = $dir . '/' . $path;
		if ( ! is_dir( dirname( $file ) ) ) {
			mkdir( dirname( $file ), 0777, true );
		}
		file_put_contents( $file, $contents );
	}
}

function devorba_imps_remove_tree( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $item ) {
		$item->isDir() ? rmdir( (string) $item ) : unlink( (string) $item );
	}
	rmdir( $dir );
}

/**
 * Run $fn with a made-up active theme whose code uses text domains unlike its folder and header.
 */
function devorba_imps_with_fixture_theme( callable $fn ): void {
	$slug  = 'devorba-acme-theme';
	$dir   = get_theme_root() . '/' . $slug;
	$theme = static function () use ( $slug ) {
		return $slug;
	};
	devorba_imps_write_tree(
		$dir,
		array(
			'style.css'                 => "/*\nTheme Name: Acme test\nText Domain: acme-theme-header\n*/\n",
			'functions.php'             => "<?php\n__( 'Select the activity', 'acme-found' );\nesc_html_e( \"Donate\", \"acme_fund\" );\necho _x( 'Post', 'noun', 'acme_pl' );\nprintf( _n( '%d item', '%d items', \$n, 'acme-fnd', ), \$n );\n\$o->__( 'Method', 'acme-method' );\n__( 'only-text-acme' );\n__( 'Dynamic', \$domain );\n__( 'Concat', 'acme-' . 'cat' );\n",
			'inc/parts/footer.php'      => "<?php echo \\esc_attr__( 'Footer', 'acme-deep' ); ?>\n<p><?php _e( 'Inline', 'acme-inline' ); ?></p>\n",
			'node_modules/pkg/x.php'    => "<?php __( 'Node', 'acme-node' );\n",
			'vendor/lib/y.php'          => "<?php __( 'Vendor', 'acme-vendor' );\n",
			'big.php'                   => "<?php __( 'Big', 'acme-big' );\n/*" . str_repeat( 'x', 1100000 ) . "*/\n",
		)
	);
	add_filter( 'stylesheet', $theme );
	add_filter( 'template', $theme );
	StringDomains::reset();
	try {
		$fn();
	} finally {
		remove_filter( 'stylesheet', $theme );
		remove_filter( 'template', $theme );
		StringDomains::reset();
		devorba_imps_remove_tree( $dir );
	}
}

function test_active_theme_code_domains_imported() {
	devorba_imps_with_fixture_theme(
		static function () {
			devorba_imps_site();
			Seed::string( 'acme-found', 'Select the activity', 'Selectează activitatea', array( 'en' => 'Select the activity' ) );
			Seed::string( 'acme_fund', 'Donate', 'Donează', array( 'en' => 'Donate' ) );
			Seed::string( 'acme-nowhere', 'x', 'X RO', array( 'en' => 'X EN' ) );
			$state = devorba_imps_run();
			$domains = devorba_imps_domains();
			sort( $domains );
			devorba_assert_eq( $domains, array( 'acme-found', 'acme_fund' ), 'the domains used by the active theme code are imported' );
			devorba_assert_eq( $state['report']['strings']['missing_domains'] ?? null, array( 'acme-nowhere' => 1 ), 'a domain used nowhere is still skipped' );
			devorba_assert_eq( Store::map( 'en' )['acme-found']['']['Select the activity'] ?? null, 'Select the activity', 'and translated' );
		}
	);
}

function test_code_domain_scan_rules() {
	devorba_imps_with_fixture_theme(
		static function () {
			$candidates = array( 'acme-found', 'acme_fund', 'acme_pl', 'acme-fnd', 'acme-deep', 'acme-inline', 'acme-method', 'only-text-acme', 'acme-cat', 'acme-node', 'acme-vendor', 'acme-big', 'acme-nowhere' );
			devorba_assert_eq(
				StringDomains::missing( $candidates ),
				array( 'acme-method', 'only-text-acme', 'acme-cat', 'acme-node', 'acme-vendor', 'acme-big', 'acme-nowhere' ),
				'gettext domain literals count (subfolders, double quotes, trailing comma, namespaced call); methods, text arguments, expressions, node_modules, vendor and files over 1 MB do not'
			);
			$present = StringDomains::present( array( 'acme-found' ) );
			devorba_assert( isset( $present['acme-found'], $present['acme-deep'] ), 'every domain of a scanned file counts as present' );
			devorba_assert( ! isset( StringDomains::present()['acme-found'] ), 'without candidates, no code is scanned' );
		}
	);
}

function test_code_domains_of_mu_plugin_present() {
	$dir     = WPMU_PLUGIN_DIR;
	$created = ! is_dir( $dir );
	try {
		if ( $created ) {
			mkdir( $dir );
		}
		devorba_imps_write_tree(
			$dir,
			array(
				'devorba-acme-loader.php'        => "<?php\n__( 'Loader', 'acme-mu-root' );\n",
				'devorba-acme-sub/main.php'      => "<?php\n/**\n * Plugin Name: Acme sub\n */\n",
				'devorba-acme-sub/inc/texts.php' => "<?php\n_e( 'Sub', 'acme-mu-sub' );\n",
			)
		);
		StringDomains::reset();
		devorba_assert_eq( StringDomains::missing( array( 'acme-mu-root', 'acme-mu-sub', 'acme-mu-none' ) ), array( 'acme-mu-none' ), 'domains used by must-use plugin code (root and one folder down) are present' );
	} finally {
		@unlink( $dir . '/devorba-acme-loader.php' );
		devorba_imps_remove_tree( $dir . '/devorba-acme-sub' );
		if ( $created ) {
			@rmdir( $dir );
		}
		StringDomains::reset();
	}
}

/* ------------------------------------------------ Review minors: a new run reads the code again */

function test_new_run_reads_the_code_again() {
	devorba_imps_with_fixture_theme(
		static function () {
			$file = get_theme_root() . '/devorba-acme-theme/inc/later.php';
			devorba_assert_eq( StringDomains::missing( array( 'acme-later' ) ), array( 'acme-later' ), 'not used yet' );
			devorba_assert( false !== get_transient( StringDomains::CACHE ), 'the lookup is cached across requests' );
			file_put_contents( $file, "<?php\n__( 'Later', 'acme-later' );\n" );
			devorba_assert_eq( StringDomains::missing( array( 'acme-later' ) ), array( 'acme-later' ), 'within a run the cache is kept' );

			Seed::site( array( 'ro', 'en' ) );
			devorba_test_langs( array( 'ro', 'en' ) );
			Seed::string( 'acme-later', 'Later', 'Mai tarziu', array( 'en' => 'Later' ) );
			$analysis = Analysis::run();
			devorba_assert( ! isset( $analysis['missing_domains']['acme-later'] ), 'a new analysis or dry run reads the code again' );

			set_transient( StringDomains::CACHE, array( 'stale' ), HOUR_IN_SECONDS );
			( new Engine() )->start( array() );
			devorba_assert_eq( get_transient( StringDomains::CACHE ), false, 'an import start forgets the cache' );
			set_transient( StringDomains::CACHE, array( 'stale' ), HOUR_IN_SECONDS );
			( new Engine() )->cancel();
			( new Engine() )->reset( true );
			devorba_assert_eq( get_transient( StringDomains::CACHE ), false, 'a reset forgets the cache' );
		}
	);
}

function test_code_scan_skips_only_an_unreadable_folder() {
	devorba_imps_with_fixture_theme(
		static function () {
			$root = get_theme_root() . '/devorba-acme-theme';
			devorba_imps_write_tree(
				$root,
				array(
					'a-locked/x.php' => "<?php __( 'Locked', 'acme-locked' );\n",
					'b-open/y.php'   => "<?php __( 'Open', 'acme-open-b' );\n",
					'z-open/z.php'   => "<?php __( 'Open', 'acme-open-z' );\n",
				)
			);
			chmod( $root . '/a-locked', 0000 );
			try {
				devorba_assert_eq( StringDomains::missing( array( 'acme-open-b', 'acme-open-z', 'acme-found', 'acme-deep' ) ), array(), 'the other folders of the theme are still read' );
			} finally {
				chmod( $root . '/a-locked', 0755 );
			}
		}
	);
}

/**
 * 0.9.2: WPML keeps the gettext strings of the default text domain (`__( 'Statut' )` with no
 * domain in a theme) in the context "WordPress", named md5 of the text. They were skipped with
 * the slugs; they are imported into the default domain, so the front shows them. The slugs (the
 * settings step reads them) and the taxonomy labels stay skipped.
 */
function test_wordpress_context_gettext_strings_imported() {
	devorba_imps_site();
	Seed::string( 'WordPress', md5( 'Statut' ), 'Statut', array( 'en' => 'Status' ) );
	Seed::string( 'WordPress', md5( 'Post' ), 'Post', array( 'en' => 'Verb EN' ), array( 'gettext_context' => 'verb' ) );
	Seed::string( 'WordPress', 'URL slug: product', 'produs', array( 'en' => 'product' ) );
	Seed::string( 'WordPress', 'URL category tax slug', 'categorie', array( 'en' => 'category' ) );
	Seed::string( 'WordPress', 'taxonomy singular name: Regiune', 'Regiune', array( 'en' => 'Region' ) );
	$state = devorba_imps_run();
	$rows  = devorba_imps_rows();
	devorba_assert_eq( array_keys( $rows ), array( 'default||' . md5( 'Statut' ), 'default|verb|' . md5( 'Post' ) ), 'the gettext strings of the context WordPress land in the default domain' );
	devorba_assert_eq( $rows[ 'default||' . md5( 'Statut' ) ]['en'], 'Status', 'with their translation' );
	devorba_assert_eq( $state['report']['strings']['skipped']['wordpress'] ?? 0, 3, 'slugs and taxonomy labels still skipped' );
	devorba_assert_eq( $state['report']['strings']['core_gettext'] ?? null, 2, 'the report counts them' );
	devorba_assert( false !== strpos( Verify::build_report( $state )['text'], 'Texts of the WordPress context (default text domain): 2' ), 'the report text says so' );
	$verify = devorba_imps_counts( $state );
	devorba_assert( $verify['strings']['ok'], 'the verification counts them (expected ' . $verify['strings']['expected'] . ', imported ' . $verify['strings']['imported'] . ')' );

	devorba_gt_front_after_import( '/en/' );
	devorba_assert_eq( __( 'Statut' ), 'Status', 'the front shows the translation' );
	devorba_assert_eq( _x( 'Post', 'verb' ), 'Verb EN', 'with its gettext context' );
}

/**
 * 0.9.2: WPML still shows a string translation whose status is 3 ("needs update": the original
 * changed since). Imported as translated; the report counts them.
 */
function test_needs_update_translations_imported() {
	devorba_imps_site();
	Seed::string( 'admin_texts_theme_mods_x', '[theme_mods_x]copyright', '© Fundația', array( 'en' => array( '© Foundation', 3 ), 'ru' => array( '© Фонд', 10 ) ) );
	Seed::string( 'd', 'only-old', 'Vechi', array( 'en' => array( 'Old', 3 ) ) );
	Seed::string( 'd', 'waiting', 'Asteapta', array( 'en' => array( 'Waiting', 1 ) ) );
	Seed::string( 'd', 'progress', 'Lucru', array( 'en' => array( 'Work', 2 ) ) );
	$state = devorba_imps_run();
	$rows  = devorba_imps_rows();
	devorba_assert_eq( array_keys( $rows ), array( 'admin_texts_theme_mods_x||[theme_mods_x]copyright', 'd||only-old' ), 'strings whose only translation needs an update are imported; other statuses are not' );
	devorba_assert_eq( array( $rows['admin_texts_theme_mods_x||[theme_mods_x]copyright']['en'], $rows['admin_texts_theme_mods_x||[theme_mods_x]copyright']['ru'], $rows['d||only-old']['en'] ), array( '© Foundation', '© Фонд', 'Old' ), 'status 3 imported as translated' );
	devorba_assert_eq( array( $state['report']['strings']['translations'], $state['report']['strings']['needs_update'] ?? null ), array( 3, 2 ), 'the report counts them' );
	$verify = devorba_imps_counts( $state );
	devorba_assert( $verify['strings']['ok'], 'the verification expects them' );
	devorba_assert( false !== strpos( Verify::build_report( $state )['text'], 'imported as translated (WPML shows them): 2' ), 'the report text says so' );
	$analysis = Analysis::run();
	devorba_assert_eq( $analysis['strings']['d'] ?? 0, 1, 'the analysis counts them as importable' );
}

/**
 * 0.9.6: WPML ignores a translation into the string's own language (its queries ask for
 * `s.language != st.language`); imported, it replaced the original text on the site.
 */
function test_translations_into_the_own_language_skipped() {
	devorba_imps_site( array( 'ro', 'en' ) );
	Seed::string( 'my-theme', md5( 'Cont bancar' ), 'Cont bancar', array( 'ro' => 'Bank account', 'en' => 'Bank account' ), array( 'gettext_context' => null ) );
	Seed::string( 'd', 'only-own', 'Oferta', array( 'ro' => 'The offer' ) );
	Seed::string( 'd', 'other-source', 'Category', array( 'ro' => 'Categorie', 'en' => array( 'Wrong', 3 ) ), array( 'language' => 'en' ) );
	Seed::string( 'd', 'pct', '%s zile', array( 'ro' => '%d %d days', 'en' => '%s days' ) );
	$formats = \DeVorba\Import\FormatReport::from_wpml( new \DeVorba\Import\Source() );
	devorba_assert_eq( $formats['total'], 0, 'the dry run does not check a translation that is not imported' );
	$state = devorba_imps_run();
	$rows  = devorba_imps_rows();
	$one   = $rows[ 'my-theme||' . md5( 'Cont bancar' ) ];
	devorba_assert_eq( array( $one['ro'] ?? null, $one['en'] ), array( null, 'Bank account' ), 'only the translation into another language is imported' );
	devorba_assert( ! isset( $rows['d||only-own'] ), 'a string with nothing else is not imported' );
	devorba_assert_eq( array( $rows['d||other-source']['ro'], $rows['d||other-source']['en'] ?? null ), array( 'Categorie', null ), 'the own language is that of the string, not the default one' );
	devorba_assert_eq( array( $state['report']['strings']['translations'], $state['report']['strings']['needs_update'] ), array( 3, 0 ), 'the skipped ones are not counted as imported' );
	devorba_assert_eq( $state['report']['strings']['skipped']['own_language'] ?? 0, 4, 'the report counts them' );
	$verify = devorba_imps_counts( $state );
	devorba_assert_eq( array( $verify['strings']['expected'], $verify['strings']['imported'] ), array( 3, 3 ), 'the verification does not expect them' );
	$analysis = Analysis::run();
	devorba_assert_eq( $analysis['strings']['d'] ?? 0, 2, 'nor does the analysis' );
}

/**
 * The front end after an import: translations apply to the request at $path.
 */
function devorba_gt_front_after_import( string $path ): void {
	\DeVorba\Strings\Gettext::reset();
	devorba_test_request( $path );
}

/**
 * The verification's counts (Verify::counts) for a finished strings step.
 */
function devorba_imps_counts( array $state ): array {
	$m = new \ReflectionMethod( Verify::class, 'counts' );
	$m->setAccessible( true );
	return $m->invoke( null, $state );
}
