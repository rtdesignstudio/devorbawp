<?php
use DeVorba\Import\Analysis;
use DeVorba\Import\Checks;
use DeVorba\Import\Source;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

/**
 * Checks keyed by id.
 */
function devorba_import_checks( array $args = array() ): array {
	$out = array();
	foreach ( Checks::run( $args ) as $check ) {
		$out[ $check['id'] ] = $check;
	}
	return $out;
}

function test_checks_block_on_old_version_neg_mode_unknown_lang() {
	Seed::languages( array( 'ro', 'en', 'xx' ) );
	Seed::options(
		array(
			'default_language'          => 'ro',
			'language_negotiation_type' => '3',
		),
		'4.3.9'
	);
	$c = devorba_import_checks();
	foreach ( array( 'multisite', 'wpml_inactive', 'version', 'negotiation', 'languages', 'tables', 'memory', 'time', 'not_migrated', 'collation', 'theme' ) as $id ) {
		devorba_assert( isset( $c[ $id ] ), "check $id is reported" );
		devorba_assert( isset( $c[ $id ]['ok'], $c[ $id ]['blocking'], $c[ $id ]['message'], $c[ $id ]['details'] ), "check $id has the documented keys" );
	}
	devorba_assert( ! $c['version']['ok'] && $c['version']['blocking'], 'WPML older than 4.4 blocks' );
	devorba_assert( ! $c['negotiation']['ok'] && $c['negotiation']['blocking'], 'URL mode other than directories blocks' );
	devorba_assert( ! $c['languages']['ok'] && $c['languages']['blocking'], 'an unknown active language blocks' );
	devorba_assert( in_array( 'xx', $c['languages']['details'], true ), 'the unknown language is named' );
	devorba_assert( $c['wpml_inactive']['ok'], 'WPML is not active' );
	devorba_assert( $c['tables']['ok'], 'the icl tables exist' );
	devorba_assert( $c['not_migrated']['ok'], 'the site is not migrated' );
	devorba_assert( Checks::has_blocking( Checks::run() ), 'has_blocking sees the failures' );

	global $wpdb;
	$wpdb->update( Seed::table( 'languages' ), array( 'active' => 0 ), array( 'code' => 'xx' ) );
	Seed::options( array( 'language_negotiation_type' => '1' ), '4.4.10' );
	$c = devorba_import_checks();
	devorba_assert( $c['version']['ok'], '4.4.10 is accepted' );
	devorba_assert( $c['negotiation']['ok'], 'directories are accepted' );
	devorba_assert( $c['languages']['ok'], 'an inactive unknown language is ignored' );
	devorba_assert( ! Checks::has_blocking( array_values( $c ) ), 'nothing blocks a valid site' );

	Seed::options( array( 'default_language' => 'fr' ) );
	devorba_assert( ! devorba_import_checks()['languages']['ok'], 'a default language that is not active blocks' );
	Seed::options();

	update_option( 'icl_sitepress_version', '' );
	devorba_assert( ! devorba_import_checks()['version']['ok'], 'an unknown version blocks' );
	update_option( 'icl_sitepress_version', '5.0.0' );

	$plugins = get_option( 'active_plugins' );
	update_option( 'active_plugins', array_merge( (array) $plugins, array( \DeVorba\Compat\Wpml\Guard::PLUGIN_FILE ) ) );
	$c = devorba_import_checks();
	devorba_assert( ! $c['wpml_inactive']['ok'] && $c['wpml_inactive']['blocking'], 'an active WPML blocks' );
	update_option( 'active_plugins', $plugins );

	update_option( 'devorba_migrated_at', time() );
	$c = devorba_import_checks();
	devorba_assert( ! $c['not_migrated']['ok'] && $c['not_migrated']['blocking'], 'a migrated site blocks' );
	$c = devorba_import_checks( array( 'reset' => true ) );
	devorba_assert( ! $c['not_migrated']['blocking'], 'with reset, a migrated site does not block' );
	delete_option( 'devorba_migrated_at' );

	$c = devorba_import_checks( array( 'env' => array( 'memory_limit' => '64M', 'max_execution_time' => '10' ) ) );
	devorba_assert( ! $c['memory']['ok'] && $c['memory']['blocking'], '64M of memory blocks' );
	devorba_assert( ! $c['time']['ok'] && $c['time']['blocking'], '10 seconds block' );
	devorba_assert( false !== stripos( $c['memory']['message'] . $c['time']['message'], 'host' ), 'the message tells what to ask the host' );
	$c = devorba_import_checks( array( 'env' => array( 'memory_limit' => '-1', 'max_execution_time' => '0' ) ) );
	devorba_assert( $c['memory']['ok'] && $c['time']['ok'], 'unlimited memory and time pass' );
	$c = devorba_import_checks( array( 'env' => array( 'memory_limit' => '128M', 'max_execution_time' => '20' ) ) );
	devorba_assert( $c['memory']['ok'] && $c['time']['ok'], '128M and 20 seconds pass' );

	// No WPML data at all.
	$wpdb->query( 'DELETE FROM ' . Seed::table( 'languages' ) );
	delete_option( 'icl_sitepress_settings' );
	delete_option( 'icl_sitepress_version' );
	$c = devorba_import_checks();
	devorba_assert( ! $c['version']['ok'] && ! $c['languages']['ok'] && ! $c['negotiation']['ok'], 'no WPML data: version, URL mode and languages fail' );
	devorba_assert( ! ( new Source() )->has_wpml_data(), 'no WPML data detected' );
}

function test_checks_warn_theme_sitepress_usage() {
	Seed::site();
	$child  = DEVORBA_TEST_ROOT . '/tests/fixtures/wpml/theme-child';
	$parent = DEVORBA_TEST_ROOT . '/tests/fixtures/wpml/theme-parent';
	$big    = $child . '/big.php';
	$c_dir  = static function () use ( $child ) {
		return $child;
	};
	$p_dir  = static function () use ( $parent ) {
		return $parent;
	};
	add_filter( 'stylesheet_directory', $c_dir );
	add_filter( 'template_directory', $p_dir );
	// Over 1 MB: skipped.
	file_put_contents( $big, "<?php\n// SitePress\n" . str_repeat( '/' . str_repeat( 'x', 99 ) . "\n", 11000 ) );
	try {
		$c = devorba_import_checks();
	} finally {
		remove_filter( 'stylesheet_directory', $c_dir );
		remove_filter( 'template_directory', $p_dir );
		unlink( $big );
	}
	$theme = $c['theme'];
	devorba_assert( ! $theme['ok'] && ! $theme['blocking'], 'theme usage is a warning, not a blocker' );
	$found = array();
	foreach ( $theme['details'] as $hit ) {
		$found[] = $hit['file'] . ':' . $hit['line'];
		devorba_assert_eq( $hit['replacement'], "defined( 'ICL_LANGUAGE_CODE' )", 'replacement suggested for ' . $hit['file'] . ':' . $hit['line'] );
	}
	sort( $found );
	devorba_assert_eq(
		$found,
		array(
			'theme-child/functions.php:6',
			'theme-parent/inc/lang.php:4',
			'theme-parent/inc/lang.php:5',
			'theme-parent/inc/lang.php:6',
		),
		'hits in the child and parent theme, vendor, node_modules, non-PHP and large files skipped, no partial-word matches'
	);
	devorba_assert( false !== strpos( $theme['message'], "defined( 'ICL_LANGUAGE_CODE' )" ), 'the message names the replacement' );
	devorba_assert( ! Checks::has_blocking( array_values( $c ) ), 'the warning does not block' );

	$c = devorba_import_checks();
	devorba_assert( $c['theme']['ok'], 'the test theme has no WPML usage' );
}

function test_analysis_counts_and_not_imported() {
	global $wpdb;
	Seed::languages( array( 'ro', 'en' ), array( 'ru' ) );
	Seed::options(
		array(
			'translation-management' => array(
				'custom_fields_translation' => array(
					'plain_key'     => 2,
					'other_key'     => 1,
					'acf_db_key'    => 2,
					'acf_local_key' => 1,
				),
			),
		)
	);
	$p1 = wp_insert_post( array( 'post_title' => 'Unu', 'post_status' => 'publish' ) );
	$p2 = wp_insert_post( array( 'post_title' => 'One', 'post_status' => 'publish' ) );
	$p3 = wp_insert_post( array( 'post_title' => 'Doi', 'post_status' => 'publish' ) );
	$p4 = wp_insert_post( array( 'post_title' => 'Two', 'post_status' => 'publish' ) );
	$t1 = wp_insert_term( 'Cat RO', 'category' );
	$t2 = wp_insert_term( 'Cat EN', 'category' );

	Seed::group( 'post_post', array( 'ro' => $p1, 'en' => $p2 ) );
	// The English member is the original: V4 makes the default-language member the original.
	Seed::group( 'post_post', array( 'en' => $p4, 'ro' => $p3 ), 'en' );
	Seed::group( 'tax_category', array( 'ro' => (int) $t1['term_taxonomy_id'], 'en' => (int) $t2['term_taxonomy_id'] ) );
	Seed::group( 'post_page', array( 'ro' => 999999 ) );
	Seed::group( 'tax_category', array( 'ro' => 888888 ) );
	Seed::translation( 'post_page', null, 900, 'en', null );
	Seed::translation( 'package_gutenberg', 5, 901, 'ro', null );
	Seed::translation( 'comment', 1, 902, 'ro', null );

	Seed::string( 'theme', md5( 'Hello' ), 'Salut', array( 'en' => 'Hello' ) );
	Seed::string( 'theme', md5( 'Pending' ), 'In asteptare', array( 'en' => array( 'Pending', 3 ) ) );
	Seed::string( 'theme', md5( 'Empty' ), 'Gol', array( 'en' => '' ) );
	Seed::string( 'plugin', md5( 'Nothing' ), 'Nimic' );
	Seed::string( 'gutenberg-12', 'block-1', 'Bloc', array( 'en' => 'Block' ), array( 'string_package_id' => 7 ) );
	Seed::string( 'gutenberg-13', 'block-2', 'Bloc 2', array( 'en' => 'Block 2' ), array( 'string_package_id' => 8 ) );
	Seed::string( 'WordPress', 'URL slug: proiect', 'proiect', array( 'en' => 'project' ) );
	Seed::string( 'WordPress', 'URL category tax slug', 'categorie', array( 'en' => 'category' ) );
	Seed::string( 'WordPress', 'URL slug: eveniment', 'eveniment', array( 'en' => '' ) );

	add_post_meta( $p1, 'acf_db_key', 'x' );
	add_post_meta( $p1, '_acf_db_key', 'field_abc123' );
	add_post_meta( $p1, 'acf_local_key', 'y' );
	add_post_meta( $p1, '_acf_local_key', 'field_local99' );
	add_post_meta( $p1, '_plain_key', 'not-a-field-key' );
	wp_insert_post( array( 'post_type' => 'acf-field', 'post_name' => 'field_abc123', 'post_title' => 'DB field', 'post_status' => 'publish' ) );

	update_option(
		'widget_text',
		array(
			2              => array( 'title' => 'EN only', 'wpml_language' => 'en' ),
			3              => array( 'title' => 'All' ),
			4              => array( 'title' => 'All languages', 'wpml_language' => 'all' ),
			'_multiwidget' => 1,
		)
	);
	Seed::switcher( 'wpml-legacy-dropdown' );
	Seed::job();
	Seed::job();

	$a = Analysis::run();
	devorba_assert_eq( $a['links']['post_post'] ?? null, array( 'en' => 2, 'ro' => 2 ), 'links by element type and language' );
	devorba_assert_eq( $a['links']['tax_category'] ?? null, array( 'en' => 1, 'ro' => 2 ), 'term links counted' );
	devorba_assert_eq( $a['links']['post_page'] ?? null, array( 'en' => 1, 'ro' => 1 ), 'page links counted' );
	devorba_assert( ! isset( $a['links']['package_gutenberg'] ) && ! isset( $a['links']['comment'] ), 'packages and comments are not links' );
	devorba_assert_eq( $a['orphans'], 3, 'missing posts, terms and NULL elements are orphans' );
	devorba_assert_eq( $a['orphans_by_type'], array( 'post_page' => 2, 'tax_category' => 1 ), 'orphans by type' );
	devorba_assert_eq( $a['normalize_groups'], 1, 'one group needs a new original (V4)' );
	// 0.9.2: a translation that needs an update (status 3) counts: WPML still shows it.
	devorba_assert_eq( $a['strings'], array( 'WordPress' => 2, 'theme' => 2 ), 'importable strings by domain' );
	devorba_assert_eq( $a['slugs'], array( 'post_type' => 1, 'taxonomy' => 1 ), 'translated slugs' );
	devorba_assert_eq( $a['field_modes']['non_acf'], array( 'copy' => 1, 'translate' => 1 ), 'non-ACF field modes' );
	devorba_assert_eq( array( $a['field_modes']['acf_db'], $a['field_modes']['acf_local'] ), array( 1, 1 ), 'ACF fields in the database and local' );
	devorba_assert_eq( $a['widgets'], 2, 'widgets with a language' );
	devorba_assert_eq( $a['switcher_template'], 'wpml-legacy-dropdown', 'switcher template' );
	devorba_assert_eq( $a['not_imported'], array( 'packages' => 2, 'jobs' => 2, 'untranslated_strings' => 3, 'other_links' => 2 ), 'what is not imported (other links: packages and comments)' );

	// Source, read-only.
	$s    = new Source();
	$rows = $s->translations_batch( 0, 100 );
	$types = array_unique( array_column( $rows, 'element_type' ) );
	sort( $types );
	devorba_assert_eq( $types, array( 'post_page', 'post_post', 'tax_category' ), 'translations_batch reads post_ and tax_ rows only' );
	devorba_assert_eq( count( $rows ), $s->translations_count(), 'translations_count matches' );
	$ids = array_map( 'intval', array_column( $rows, 'translation_id' ) );
	$two = $s->translations_batch( $ids[1], 2 );
	devorba_assert_eq( array_map( 'intval', array_column( $two, 'translation_id' ) ), array( $ids[2], $ids[3] ), 'batches continue after the cursor' );
	devorba_assert_eq( $s->active_languages(), array( 'ro', 'en' ), 'active languages in WPML order' );
	devorba_assert_eq( $s->default_language(), 'ro', 'default language' );
	devorba_assert_eq( $s->version(), '4.8.1', 'version' );
	devorba_assert( $s->has_wpml_data(), 'WPML data detected' );

	$strings = $s->strings_batch( 0, 100 );
	$names   = array_column( $strings, 'name' );
	devorba_assert_eq( $names, array( md5( 'Hello' ), md5( 'Pending' ), 'URL slug: proiect', 'URL category tax slug' ), 'strings_batch: translated (complete or needing an update), not in a package' );
	devorba_assert_eq( $strings[0]['translations'], array( 'en' => 'Hello' ), 'with their complete translations' );
	devorba_assert_eq( array( $strings[1]['translations'], $strings[1]['needs_update'], $strings[0]['needs_update'] ), array( array( 'en' => 'Pending' ), array( 'en' => true ), array() ), 'and those needing an update, marked' );
	devorba_assert_eq( count( $s->strings_batch( (int) $strings[0]['id'], 1 ) ), 1, 'strings_batch honours the cursor and limit' );

	$w = $s->widget_languages();
	devorba_assert_eq(
		$w,
		array(
			array( 'option' => 'widget_text', 'number' => 2, 'lang' => 'en' ),
			array( 'option' => 'widget_text', 'number' => 4, 'lang' => 'all' ),
		),
		'widget languages'
	);

	Seed::switcher( 'wpml-legacy-horizontal-list', 'wpml-legacy-dropdown' );
	devorba_assert_eq( $s->switcher_template(), 'wpml-legacy-horizontal-list', 'the shortcode slot template, not the footer one' );
	$wpdb->update( $wpdb->options, array( 'option_value' => 'a:1:{s:4:"x";i:1;}' ), array( 'option_name' => 'wpml_language_switcher' ) );
	devorba_assert_eq( $s->switcher_template(), null, 'no shortcode slot: no template' );
	Seed::switcher( 'bad"; template' );
	devorba_assert_eq( $s->switcher_template(), null, 'an odd template value is rejected' );
}

function test_time_check_says_when_it_reflects_the_cli() {
	Seed::site();
	// Under WP-CLI max_execution_time is 0: the check must not pass that off as the web limit.
	$c = devorba_import_checks();
	devorba_assert( $c['time']['ok'], 'unlimited under WP-CLI' );
	devorba_assert( false !== strpos( $c['time']['message'], 'WP-CLI' ), 'the message says it is the WP-CLI value' );
	devorba_assert( false !== stripos( $c['time']['message'], 'web' ), 'and that the web import has its own limit' );
	$c = devorba_import_checks( array( 'env' => array( 'memory_limit' => '-1', 'max_execution_time' => '0' ) ) );
	devorba_assert( false === strpos( $c['time']['message'], 'WP-CLI' ), 'an explicit value is not called the WP-CLI one' );
}

function test_checks_block_on_multisite() {
	Seed::site();
	$c = devorba_import_checks();
	devorba_assert( $c['multisite']['ok'] && $c['multisite']['blocking'], 'a single site passes the multisite check' );
	\DeVorba\Import\Checks::$multisite_override = true;
	try {
		$c = devorba_import_checks();
		devorba_assert( ! $c['multisite']['ok'] && $c['multisite']['blocking'], 'a multisite blocks the import' );
		devorba_assert( false !== strpos( $c['multisite']['message'], 'single sites only' ), 'the message says why' );
		$state = get_option( \DeVorba\Import\Engine::STATE, false );
		$r     = ( new \DeVorba\Cli\ImportCommand() )->run_import( array( 'yes' => true ) );
		devorba_assert_eq( $r['exit'], 1, 'the CLI import refuses a multisite (exit 1)' );
		devorba_assert( false !== strpos( $r['message'], 'single sites only' ), 'the CLI says why' );
		devorba_assert_eq( get_option( \DeVorba\Import\Engine::STATE, false ), $state, 'nothing was started' );
		devorba_assert_eq( ( new \DeVorba\Cli\ImportCommand() )->run_dry_run()['exit'], 1, 'the dry run reports the block' );
	} finally {
		\DeVorba\Import\Checks::$multisite_override = null;
	}
}

function test_multisite_override_needs_the_test_constant() {
	devorba_assert( defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING, 'sanity: the runner defines DEVORBA_TESTING' );
	// A fresh process without DEVORBA_TESTING (a real site): the override is ignored.
	$code = '\\DeVorba\\Import\\Checks::$multisite_override = true; echo "[" . ( \\DeVorba\\Import\\Checks::is_multisite() ? "multi" : "single" ) . "|" . ( defined( "DEVORBA_TESTING" ) ? "testing" : "real" ) . "]";';
	devorba_assert_eq( devorba_test_subprocess( $code ), '[single|real]', 'without DEVORBA_TESTING the override cannot turn the refusal off (or on)' );
	devorba_assert_eq( devorba_test_subprocess( $code, array( 'consts' => array( 'DEVORBA_TESTING' => true ) ) ), '[multi|testing]', 'with DEVORBA_TESTING the override applies' );
}
