<?php
/**
 * Import steps "translations" (icl_translations rows become DeVorba translation groups, V4
 * normalisation) and "acf" (V3: wpml_cf_preferences of database ACF fields become their
 * devorba_translate setting).
 */

use DeVorba\Core\Translations;
use DeVorba\Import\Engine;
use DeVorba\Import\Steps\AcfStep;
use DeVorba\Import\Steps\SettingsStep;
use DeVorba\Import\Steps\TranslationsStep;
use DeVorba\Installer;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

/**
 * A WPML site in $langs and the same DeVorba languages (what the settings step leaves), with
 * the DeVorba tables empty (what Engine::start leaves: inserting posts tags them).
 */
function devorba_imp_site( array $langs = array( 'ro', 'en', 'ru' ) ): void {
	Seed::site( $langs );
	devorba_test_langs( $langs );
	devorba_imp_empty();
}

function devorba_imp_empty(): void {
	global $wpdb;
	$wpdb->query( 'DELETE FROM ' . Installer::table() );
	$wpdb->query( 'DELETE FROM ' . Installer::import_log_table() );
	wp_cache_flush();
}

function devorba_imp_post( string $type = 'post' ): int {
	return (int) wp_insert_post(
		array(
			'post_title'  => 'Import ' . wp_generate_password( 6, false ),
			'post_status' => 'publish',
			'post_type'   => $type,
		)
	);
}

/**
 * Run a step callable from a fresh state until it completes; returns the final state.
 */
function devorba_imp_run( callable $step, int $batch, array $state = array() ): array {
	$state = array() === $state ? Engine::defaults() : $state;
	for ( $i = 0; $i < 500; $i++ ) {
		$state = $step( $state, $batch );
		if ( ! empty( $state['step_complete'] ) ) {
			return $state;
		}
	}
	throw new \Exception( 'step did not complete' );
}

function devorba_imp_translations( int $batch = 1000 ): array {
	return devorba_imp_run( array( TranslationsStep::class, 'run' ), $batch );
}

/**
 * DeVorba rows by element: "type:id" => [ id, group_id, lang, source_lang ].
 */
function devorba_imp_rows(): array {
	global $wpdb;
	$out = array();
	foreach ( $wpdb->get_results( 'SELECT id, group_id, element_type, element_id, lang, source_lang FROM ' . Installer::table() . ' ORDER BY id', ARRAY_A ) as $r ) {
		$out[ $r['element_type'] . ':' . $r['element_id'] ] = array( (int) $r['id'], (int) $r['group_id'], $r['lang'], $r['source_lang'] );
	}
	return $out;
}

/**
 * Checksum of every icl_* table the importer reads (it must never write to them).
 */
function devorba_imp_icl_checksum(): string {
	global $wpdb;
	$out = '';
	foreach ( array( 'translations', 'languages', 'strings', 'string_translations' ) as $t ) {
		$out .= md5( wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Seed::table( $t ) . ' ORDER BY 1', ARRAY_N ) ) );
	}
	return $out . md5( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'icl_sitepress_settings'" ) );
}

/**
 * Every group has exactly one original (NULL source) and the others point to its language.
 */
function devorba_imp_assert_single_originals( string $msg ): void {
	$groups = array();
	foreach ( devorba_imp_rows() as $row ) {
		$groups[ $row[1] ][] = $row;
	}
	$ok = true;
	foreach ( $groups as $members ) {
		$originals = array_values(
			array_filter(
				$members,
				static function ( $m ) {
					return null === $m[3];
				}
			)
		);
		if ( 1 !== count( $originals ) ) {
			$ok = false;
			continue;
		}
		foreach ( $members as $m ) {
			if ( null !== $m[3] && $m[3] !== $originals[0][2] ) {
				$ok = false;
			}
		}
	}
	devorba_assert( $ok && array() !== $groups, $msg );
}

function test_groups_imported_with_new_ids_and_languages() {
	global $wpdb;
	devorba_imp_site();
	$p   = array( 'ro' => devorba_imp_post(), 'en' => devorba_imp_post(), 'ru' => devorba_imp_post() );
	$g   = array( 'ro' => devorba_imp_post( 'page' ), 'en' => devorba_imp_post( 'page' ) );
	$one = devorba_imp_post();
	// A comment row (not imported) with a high trid: the next trids are far from any DeVorba id.
	$wpdb->query( 'INSERT INTO ' . Seed::table( 'translations' ) . " (element_type, element_id, trid, language_code) VALUES ('comment', 1, 900000, 'ro')" );
	$t1 = Seed::group( 'post_post', $p );
	$t2 = Seed::group( 'post_page', $g, 'en' );
	$t3 = Seed::group( 'post_post', array( 'en' => $one ) );
	$icl = devorba_imp_icl_checksum();

	// Through the engine (settings step first), 2 rows per batch so groups span batches.
	SettingsStep::register();
	TranslationsStep::register();
	$engine = new Engine();
	$wpdb->query( 'INSERT INTO ' . Installer::import_log_table() . " (kind, trid, group_id) VALUES ('group', 77777, 1)" );
	$engine->start( array( 'batch' => 2 ) );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::import_log_table() ), 0, 'start empties the import log' );
	$state = $engine->state();
	for ( $i = 0; $i < 50 && 'translations' !== $state['step']; $i++ ) {
		$state = $engine->run_batch();
	}
	$batches = 0;
	for ( $i = 0; $i < 50 && 'translations' === $state['step']; $i++ ) {
		$state = $engine->run_batch();
		$batches++;
	}
	Engine::reset_steps();
	devorba_assert_eq( $state['step'], 'acf', 'the translations step completes and the engine moves on' );
	devorba_assert( $batches >= 4, 'the rows are imported in several batches (' . $batches . ')' );

	$rows = devorba_imp_rows();
	devorba_assert_eq( count( $rows ), 6, 'one DeVorba row per WPML row' );
	$gp = $rows[ 'post_post:' . $p['ro'] ][1];
	devorba_assert(
		$gp === $rows[ 'post_post:' . $p['en'] ][1] && $gp === $rows[ 'post_post:' . $p['ru'] ][1],
		'the members of a WPML group share one group'
	);
	devorba_assert_eq( $gp, $rows[ 'post_post:' . $p['ro'] ][0], 'the group id is the id of its first row' );
	devorba_assert( $gp !== $t1 && $rows[ 'post_page:' . $g['ro'] ][1] !== $t2, 'group ids are new ids, not trids' );
	devorba_assert_eq( $rows[ 'post_page:' . $g['ro'] ][1], $rows[ 'post_page:' . $g['en'] ][1], 'page group' );
	devorba_assert( $rows[ 'post_page:' . $g['ro'] ][1] !== $gp && $rows[ 'post_post:' . $one ][1] !== $gp, 'groups stay apart' );
	devorba_assert_eq(
		array( $rows[ 'post_post:' . $p['ro'] ][2], $rows[ 'post_post:' . $p['en'] ][2], $rows[ 'post_post:' . $p['ru'] ][2], $rows[ 'post_page:' . $g['en'] ][2] ),
		array( 'ro', 'en', 'ru', 'en' ),
		'lang = language_code'
	);
	devorba_assert_eq( Translations::translation( 'post_post', $p['ro'], 'ru' ), $p['ru'], 'the public API sees the imported group' );
	devorba_assert_eq( devorba_get_element_language( $p['en'], 'post_post' ), 'en', 'language of an imported post' );
	$logged = $wpdb->get_results( 'SELECT trid, group_id FROM ' . Installer::import_log_table() . " WHERE kind = 'group' ORDER BY trid", ARRAY_A );
	devorba_assert_eq(
		array_map(
			static function ( $r ) {
				return array( (int) $r['trid'], (int) $r['group_id'] );
			},
			$logged
		),
		array( array( $t1, $gp ), array( $t2, $rows[ 'post_page:' . $g['ro'] ][1] ), array( $t3, $rows[ 'post_post:' . $one ][1] ) ),
		'the import log maps each trid to its group'
	);
	devorba_assert_eq( $state['report']['translations']['imported'] ?? null, 6, 'imported rows reported' );
	devorba_assert_eq( devorba_imp_icl_checksum(), $icl, 'WPML tables and options are not modified' );
}

function test_terms_by_term_taxonomy_id() {
	global $wpdb;
	devorba_imp_site();
	// Make term_id and term_taxonomy_id diverge, as on real sites.
	$wpdb->insert( $wpdb->term_taxonomy, array( 'term_id' => 1, 'taxonomy' => 'devorba_imp_dummy', 'description' => '' ) );
	$wpdb->insert( $wpdb->term_taxonomy, array( 'term_id' => 1, 'taxonomy' => 'devorba_imp_dummy2', 'description' => '' ) );
	$ro = wp_insert_term( 'Imp RO ' . wp_generate_password( 4, false ), 'category' );
	$en = wp_insert_term( 'Imp EN ' . wp_generate_password( 4, false ), 'category' );
	devorba_imp_empty();
	devorba_assert( $ro['term_id'] !== $ro['term_taxonomy_id'], 'setup: term_id differs from term_taxonomy_id' );
	Seed::group( 'tax_category', array( 'ro' => (int) $ro['term_taxonomy_id'], 'en' => (int) $en['term_taxonomy_id'] ) );
	devorba_imp_translations();

	$row_ro = Translations::row( 'tax_category', (int) $ro['term_taxonomy_id'] );
	$row_en = Translations::row( 'tax_category', (int) $en['term_taxonomy_id'] );
	devorba_assert( null !== $row_ro && null !== $row_en, 'term rows keyed by term_taxonomy_id' );
	devorba_assert_eq( array( $row_ro['lang'], $row_en['lang'] ), array( 'ro', 'en' ), 'term languages' );
	devorba_assert_eq( $row_ro['group_id'], $row_en['group_id'], 'terms grouped' );
	devorba_assert_eq( Translations::row( 'tax_category', (int) $ro['term_id'] ), null, 'no row keyed by term_id' );
	devorba_assert_eq( Translations::translation( 'tax_category', (int) $ro['term_taxonomy_id'], 'en' ), (int) $en['term_taxonomy_id'], 'term translation found' );
}

function test_v4_single_original_per_group() {
	devorba_imp_site();
	$a = array( 'ro' => devorba_imp_post(), 'en' => devorba_imp_post() );
	$b = array( 'en' => devorba_imp_post(), 'ru' => devorba_imp_post() );
	$c = array( 'en' => devorba_imp_post(), 'ru' => devorba_imp_post() );
	$d = array( 'ro' => devorba_imp_post(), 'en' => devorba_imp_post(), 'ru' => devorba_imp_post() );
	$e = array( 'en' => devorba_imp_post(), 'ru' => devorba_imp_post(), 'ro' => devorba_imp_post() );
	// A: the default-language member has a source; WPML's original is en.
	Seed::group( 'post_post', $a, 'en' );
	// B: no default member, two NULL sources: the lowest id wins.
	$tb = 1 + (int) $GLOBALS['wpdb']->get_var( 'SELECT MAX(trid) FROM ' . Seed::table( 'translations' ) );
	Seed::translation( 'post_post', $b['en'], $tb, 'en' );
	Seed::translation( 'post_post', $b['ru'], $tb, 'ru' );
	// C: no NULL source at all.
	$tc = $tb + 1;
	Seed::translation( 'post_post', $c['en'], $tc, 'en', 'ru' );
	Seed::translation( 'post_post', $c['ru'], $tc, 'ru', 'en' );
	// D: a chained source (ru from en, en from ro).
	$td = $tc + 1;
	Seed::translation( 'post_post', $d['ro'], $td, 'ro' );
	Seed::translation( 'post_post', $d['en'], $td, 'en', 'ro' );
	Seed::translation( 'post_post', $d['ru'], $td, 'ru', 'en' );
	// E: several NULL sources, the default member is not the first one.
	$te = $td + 1;
	Seed::translation( 'post_post', $e['en'], $te, 'en' );
	Seed::translation( 'post_post', $e['ru'], $te, 'ru' );
	Seed::translation( 'post_post', $e['ro'], $te, 'ro' );

	$state = devorba_imp_translations( 2 );
	$rows  = devorba_imp_rows();
	$src   = static function ( int $id ) use ( $rows ) {
		return $rows[ 'post_post:' . $id ][3];
	};
	devorba_imp_assert_single_originals( 'every group has exactly one original and the others point to it' );
	devorba_assert_eq( array( $src( $a['ro'] ), $src( $a['en'] ) ), array( null, 'ro' ), 'A: the default-language member becomes the original' );
	devorba_assert_eq( array( $src( $b['en'] ), $src( $b['ru'] ) ), array( null, 'en' ), 'B: several NULL sources, no default member: the lowest id' );
	devorba_assert_eq( array( $src( $c['en'] ), $src( $c['ru'] ) ), array( null, 'en' ), 'C: no NULL source, no default member: the lowest id' );
	devorba_assert_eq( array( $src( $d['ro'] ), $src( $d['en'] ), $src( $d['ru'] ) ), array( null, 'ro', 'ro' ), 'D: chained sources point to the original' );
	devorba_assert_eq( array( $src( $e['ro'] ), $src( $e['en'] ), $src( $e['ru'] ) ), array( null, 'ro', 'ro' ), 'E: several NULL sources: the default member wins' );
	devorba_assert_eq( $state['report']['translations']['normalized'] ?? null, 7, 'rows whose source changed are counted' );
}

function test_orphan_rows_skipped_and_reported() {
	global $wpdb;
	devorba_imp_site();
	$ro      = devorba_imp_post();
	$en      = devorba_imp_post();
	$deleted = devorba_imp_post();
	$it      = devorba_imp_post();
	$page    = devorba_imp_post();
	$gone    = devorba_imp_post();
	wp_delete_post( $deleted, true );
	devorba_imp_empty();
	$max_tt = (int) $wpdb->get_var( "SELECT MAX(term_taxonomy_id) FROM {$wpdb->term_taxonomy}" );

	// The WPML original (ro) was deleted: the group keeps en and ru, with one original.
	$t1 = Seed::group( 'post_post', array( 'ro' => $deleted, 'en' => $en, 'it' => $it ) );
	$t2 = 1 + $t1;
	Seed::translation( 'post_post', $ro, $t2, 'ro' );
	Seed::translation( 'post_post', null, $t2, 'en', 'ro' );
	Seed::translation( 'tax_category', $max_tt + 50, $t2 + 1, 'ro' );
	Seed::translation( 'post_mt_gone', $gone, $t2 + 2, 'ro' );
	Seed::translation( 'tax_translation_priority', $max_tt + 51, $t2 + 3, 'ro' );
	Seed::translation( 'post_page', $page, $t2 + 4, 'ro' );

	$state = devorba_imp_translations( 3 );
	$rows  = devorba_imp_rows();
	devorba_assert_eq( array_keys( $rows ), array( 'post_post:' . $en, 'post_post:' . $ro ), 'only the rows whose element exists, of a registered type, in an active language' );
	devorba_assert_eq( $rows[ 'post_post:' . $en ][3], null, 'the surviving member of a group whose original is gone becomes the original' );
	$log = array();
	foreach ( $wpdb->get_results( 'SELECT trid, translation_id, element_type, element_id, lang, reason FROM ' . Installer::import_log_table() . " WHERE kind = 'skip' ORDER BY translation_id", ARRAY_A ) as $r ) {
		$log[] = array( $r['element_type'], (int) $r['element_id'], $r['lang'], $r['reason'] );
	}
	devorba_assert_eq(
		$log,
		array(
			array( 'post_post', $deleted, 'ro', 'missing' ),
			array( 'post_post', $it, 'it', 'inactive_language' ),
			array( 'post_post', 0, 'en', 'missing' ),
			array( 'tax_category', $max_tt + 50, 'ro', 'missing' ),
			array( 'post_mt_gone', $gone, 'ro', 'unregistered_type' ),
			array( 'tax_translation_priority', $max_tt + 51, 'ro', 'unregistered_type' ),
			array( 'post_page', $page, 'ro', 'type_mismatch' ),
		),
		'each skipped row is logged with its reason'
	);
	devorba_assert_eq(
		$state['report']['translations']['skipped'] ?? null,
		array( 'inactive_language' => 1, 'missing' => 3, 'type_mismatch' => 1, 'unregistered_type' => 2 ),
		'skipped rows are counted by reason'
	);
	devorba_assert_eq( $state['report']['translations']['imported'] ?? null, 2, 'imported rows counted' );
	devorba_assert( false !== strpos( implode( "\n", $state['log'] ), '7 skipped' ), 'the summary line mentions the skipped rows' );
}

function test_resume_after_interrupted_batch_no_duplicates() {
	global $wpdb;
	devorba_imp_site();
	$trids = array();
	$ids   = array();
	for ( $i = 0; $i < 4; $i++ ) {
		$m       = array( 'ro' => devorba_imp_post(), 'en' => devorba_imp_post(), 'ru' => devorba_imp_post() );
		$ids     = array_merge( $ids, array_values( $m ) );
		$trids[] = Seed::group( 'post_post', $m, 0 === $i % 2 ? 'ro' : 'en' );
	}
	devorba_imp_empty();

	$state = TranslationsStep::run( Engine::defaults(), 4 );
	devorba_assert_eq( $state['cursor'] > 0 && empty( $state['step_complete'] ), true, 'first batch committed, more to do' );

	// Batch 2 runs, then the process dies before the engine saves the state...
	TranslationsStep::run( $state, 4 );
	// ...and, worse, in the middle of the batch: group ids not set yet and the trid map not logged.
	$wpdb->query( 'UPDATE ' . Installer::table() . ' SET group_id = 0, source_lang = NULL ORDER BY id DESC LIMIT 2' );
	$wpdb->query( 'DELETE FROM ' . Installer::import_log_table() . " WHERE kind = 'group' ORDER BY id DESC LIMIT 1" );
	// The engine runs batch 2 again from the saved state.
	$final = devorba_imp_run( array( TranslationsStep::class, 'run' ), 4, $state );

	$rows = devorba_imp_rows();
	devorba_assert_eq( count( $rows ), 12, 'no duplicated rows' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() . ' WHERE group_id = 0' ), 0, 'every row has a group' );
	$groups = array();
	foreach ( $rows as $r ) {
		$groups[ $r[1] ][] = $r[2];
	}
	devorba_assert_eq( count( $groups ), 4, 'four groups, none split' );
	foreach ( $groups as $gid => $langs ) {
		sort( $langs );
		if ( array( 'en', 'ro', 'ru' ) !== $langs ) {
			devorba_assert( false, 'group ' . $gid . ' holds ro, en, ru' );
		}
	}
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::import_log_table() . " WHERE kind = 'group'" ), 4, 'one log entry per trid' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT trid) FROM ' . Installer::import_log_table() . " WHERE kind = 'group'" ), 4, 'log entries are distinct trids' );
	devorba_imp_assert_single_originals( 'one original per group after the resume' );
	devorba_assert( ! empty( $final['step_complete'] ), 'the step completes after the resume' );

	// Running the whole step again changes nothing.
	$before = devorba_imp_rows();
	devorba_imp_translations( 5 );
	devorba_assert_eq( devorba_imp_rows(), $before, 'a second full run is a no-op' );
}

/**
 * Create a database ACF field (in group $group) with extra settings; returns its ID.
 */
function devorba_imp_acf_field( int $group, string $name, array $extra ): int {
	$field = acf_update_field(
		array_merge(
			array(
				'key'    => 'field_devorba_imp_' . $name,
				'label'  => ucfirst( $name ),
				'name'   => $name,
				'type'   => 'text',
				'parent' => $group,
			),
			$extra
		)
	);
	return (int) $field['ID'];
}

/**
 * The stored (database) settings of a field post.
 */
function devorba_imp_acf_stored( int $id ): array {
	$post = get_post( $id );
	return $post ? (array) maybe_unserialize( $post->post_content ) : array();
}

function test_acf_preferences_copied_db_fields_only() {
	devorba_imp_site();
	$group = acf_update_field_group(
		array(
			'key'      => 'group_devorba_imp',
			'title'    => 'Imp',
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	$gid   = (int) $group['ID'];
	$f     = array(
		'translate' => devorba_imp_acf_field( $gid, 'translate', array( 'wpml_cf_preferences' => 2 ) ),
		'copy'      => devorba_imp_acf_field( $gid, 'copy', array( 'wpml_cf_preferences' => 1 ) ),
		'ignore'    => devorba_imp_acf_field( $gid, 'ignore', array( 'wpml_cf_preferences' => 0 ) ),
		'once'      => devorba_imp_acf_field( $gid, 'once', array( 'wpml_cf_preferences' => '3' ) ),
		'set'       => devorba_imp_acf_field( $gid, 'set', array( 'wpml_cf_preferences' => 2, 'devorba_translate' => 'ignore' ) ),
		'none'      => devorba_imp_acf_field( $gid, 'none', array() ),
		'bad'       => devorba_imp_acf_field( $gid, 'bad', array( 'wpml_cf_preferences' => 7 ) ),
	);
	$local_before = AcfStep::local_fields();
	acf_add_local_field_group(
		array(
			'key'      => 'group_devorba_imp_local',
			'title'    => 'Imp local',
			'fields'   => array(
				array( 'key' => 'field_devorba_imp_local', 'label' => 'Local', 'name' => 'imp_local', 'type' => 'text', 'wpml_cf_preferences' => 2 ),
				array( 'key' => 'field_devorba_imp_local_set', 'label' => 'Local set', 'name' => 'imp_local_set', 'type' => 'text', 'wpml_cf_preferences' => 2, 'devorba_translate' => 'copy' ),
			),
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	$title_before = get_post( $f['translate'] )->post_title;

	$state = devorba_imp_run( array( AcfStep::class, 'run' ), 2 );
	acf_get_store( 'fields' )->reset();

	$mode = static function ( string $name ) use ( $f ) {
		$stored = devorba_imp_acf_stored( $f[ $name ] );
		return isset( $stored['devorba_translate'] ) ? $stored['devorba_translate'] : '';
	};
	devorba_assert_eq(
		array( $mode( 'translate' ), $mode( 'copy' ), $mode( 'ignore' ), $mode( 'once' ) ),
		array( 'translate', 'copy', 'ignore', 'copy_once' ),
		'the preference of database fields is copied to devorba_translate (0 ignore, 1 copy, 2 translate, 3 copy_once)'
	);
	devorba_assert_eq( $mode( 'set' ), 'ignore', 'a field that already has a mode keeps it' );
	devorba_assert_eq( array( $mode( 'none' ), $mode( 'bad' ) ), array( '', '' ), 'fields without a valid preference are left alone' );
	devorba_assert_eq( devorba_imp_acf_stored( $f['translate'] )['wpml_cf_preferences'] ?? null, 2, 'the WPML preference stays in the field' );
	devorba_assert_eq( get_post( $f['translate'] )->post_title, $title_before, 'the rest of the field is untouched' );
	devorba_assert_eq( acf_get_field( 'field_devorba_imp_translate' )['devorba_translate'] ?? null, 'translate', 'ACF reads the new mode' );
	devorba_assert_eq( acf_get_field( 'field_devorba_imp_local' )['devorba_translate'] ?? '', '', 'local fields are not modified' );
	devorba_assert_eq(
		$state['report']['acf'] ?? null,
		array( 'updated' => 4, 'kept' => 1, 'local' => $local_before + 1 ),
		'updated, kept and local fields are reported'
	);
	acf_remove_local_field_group( 'group_devorba_imp_local' );
}

/**
 * 0.9.1 (F5): the dry run counted the ACF names of WPML's custom field settings (in the database or
 * not), the import counts the field settings it updates, keeps and leaves local: a pilot read "32 in
 * the database, 0 local" before and "0 updated, 81 local" after (its database fields were also in
 * acf-json, so ACF uses the local copy). The dry run now counts what the import will do.
 */
function test_dry_run_counts_acf_fields_as_the_import_does() {
	devorba_imp_site();
	$group = acf_update_field_group(
		array(
			'key'      => 'group_devorba_imp_dry',
			'title'    => 'Imp dry',
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	$gid = (int) $group['ID'];
	devorba_imp_acf_field( $gid, 'dry_a', array( 'wpml_cf_preferences' => 2 ) );
	devorba_imp_acf_field( $gid, 'dry_b', array( 'wpml_cf_preferences' => 1, 'devorba_translate' => 'ignore' ) );
	// Also defined locally (acf-json synced to the database): ACF uses the local copy.
	devorba_imp_acf_field( $gid, 'dry_synced', array( 'wpml_cf_preferences' => 2 ) );
	acf_add_local_field_group(
		array(
			'key'      => 'group_devorba_imp_dry_local',
			'title'    => 'Imp dry local',
			'fields'   => array(
				array( 'key' => 'field_devorba_imp_dry_synced', 'label' => 'Synced', 'name' => 'dry_synced', 'type' => 'text', 'wpml_cf_preferences' => 2 ),
				array( 'key' => 'field_devorba_imp_dry_local', 'label' => 'Local', 'name' => 'dry_local', 'type' => 'text', 'wpml_cf_preferences' => 0 ),
			),
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	try {
		$preview = AcfStep::preview();
		$rows    = array();
		foreach ( \DeVorba\Cli\ImportCommand::analysis_rows( \DeVorba\Import\Analysis::run() ) as $row ) {
			if ( 0 === strpos( $row['item'], 'ACF fields' ) ) {
				$rows[ $row['item'] ] = $row['value'];
			}
		}
		$state = devorba_imp_run( array( AcfStep::class, 'run' ), 2 );
	} finally {
		acf_remove_local_field_group( 'group_devorba_imp_dry_local' );
	}
	$report = $state['report']['acf'];
	devorba_assert_eq( $preview, array( 'active' => true, 'updated' => $report['updated'], 'kept' => $report['kept'], 'local' => $report['local'] ), 'the preview counts what the import does' );
	devorba_assert( $report['updated'] >= 1 && $report['kept'] >= 1 && $report['local'] >= 2, 'setup: one of each at least' );
	devorba_assert_eq(
		$rows,
		array(
			'ACF fields: updated with their WPML mode'                         => (string) $report['updated'],
			'ACF fields: keep their own mode'                                  => (string) $report['kept'],
			'ACF fields, local (JSON or PHP): left on the compatibility fallback' => (string) $report['local'],
		),
		'the dry run rows show the same numbers, with the labels of the import'
	);
}

function test_translations_batch_of_1000_timing() {
	global $wpdb;
	devorba_imp_site();
	$now    = current_time( 'mysql' );
	$values = array();
	for ( $i = 0; $i < 1000; $i++ ) {
		$values[] = $wpdb->prepare( "(1, %s, %s, %s, %s, '', 'publish', %s, '', '', '', 'post')", $now, $now, 'perf', 'Perf ' . $i, 'perf-' . $i );
	}
	$wpdb->query( "INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, post_content_filtered, post_type) VALUES " . implode( ',', $values ) );
	$first = (int) $wpdb->insert_id;
	$langs = array( 'ro', 'en', 'ru' );
	$trid  = 1 + (int) $wpdb->get_var( 'SELECT MAX(trid) FROM ' . Seed::table( 'translations' ) );
	$rows  = array();
	for ( $i = 0; $i < 1000; $i++ ) {
		$lang   = $langs[ $i % 3 ];
		$rows[] = $wpdb->prepare( "('post_post', %d, %d, %s, ", $first + $i, $trid + intdiv( $i, 3 ), $lang ) . ( 'ro' === $lang ? 'NULL' : "'ro'" ) . ')';
	}
	$wpdb->query( 'INSERT INTO ' . Seed::table( 'translations' ) . ' (element_type, element_id, trid, language_code, source_language_code) VALUES ' . implode( ',', $rows ) );

	$queries = $wpdb->num_queries;
	$start   = microtime( true );
	$state   = TranslationsStep::run( Engine::defaults(), 1000 );
	$elapsed = microtime( true ) - $start;
	$used    = $wpdb->num_queries - $queries;
	$start2  = microtime( true );
	devorba_imp_run( array( TranslationsStep::class, 'run' ), 1000, $state );
	echo '# 1000-row translations batch: ' . round( $elapsed, 3 ) . " s, {$used} queries; rest of the step (normalisation): " . round( microtime( true ) - $start2, 3 ) . " s\n";
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ), 1000, '1000 rows imported in one batch' );
	devorba_assert( $used < 40, 'a 1000-row batch needs no per-row queries (' . $used . ')' );
	devorba_assert( $elapsed < 20, 'a 1000-row batch fits in 20 s' );
}

function test_acf_step_keeps_field_settings_intact() {
	global $wpdb;
	devorba_imp_site();
	$group = acf_update_field_group(
		array(
			'key'      => 'group_devorba_imp_kses',
			'title'    => 'Imp kses',
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	$id = devorba_imp_acf_field( (int) $group['ID'], 'kses', array( 'type' => 'select', 'wpml_cf_preferences' => 2 ) );
	// Settings that kses or unslashing would damage, stored as the ACF UI stores them.
	$stored                 = devorba_imp_acf_stored( $id );
	$stored['choices']      = array( 'r&d' => 'R&D', 'emb' => '<iframe src="https://example.com/x"></iframe>' );
	$stored['instructions'] = 'a < b \\d+ "quoted" C:\\path';
	$wpdb->update( $wpdb->posts, array( 'post_content' => serialize( $stored ) ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	$user = get_current_user_id();
	wp_set_current_user( 0 );
	kses_init();
	try {
		devorba_imp_run( array( AcfStep::class, 'run' ), 50 );
	} finally {
		wp_set_current_user( $user );
		kses_init();
	}
	$raw   = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) );
	$after = @unserialize( $raw ); // phpcs:ignore
	devorba_assert( is_array( $after ), 'the stored field still unserializes' );
	$expect                      = $stored;
	$expect['devorba_translate'] = 'translate';
	devorba_assert_eq( $after, $expect, 'only devorba_translate is added: &, <, tags and backslashes are intact' );
	acf_get_store( 'fields' )->reset();
	$field = acf_get_field( 'field_devorba_imp_kses' );
	devorba_assert_eq( array( $field['devorba_translate'] ?? null, $field['instructions'] ?? null ), array( 'translate', 'a < b \\d+ "quoted" C:\\path' ), 'ACF reads the field with the new mode' );
}

function test_failed_write_fails_step_and_keeps_cursor() {
	global $wpdb;
	devorba_imp_site();
	$a = array( 'ro' => devorba_imp_post(), 'en' => devorba_imp_post() );
	devorba_imp_empty();
	Seed::group( 'post_post', $a );
	SettingsStep::register();
	TranslationsStep::register();
	$engine = new Engine();
	$engine->start( array( 'batch' => 1 ) );
	$state = $engine->run_batch();
	devorba_assert_eq( $state['step'], 'translations', 'setup: at the translations step' );

	$table  = Installer::table();
	$broken = 0;
	$break  = static function ( $sql ) use ( $table, &$broken ) {
		if ( 0 === $broken && 0 === strpos( ltrim( $sql ), "INSERT INTO {$table}" ) ) {
			$broken++;
			return str_replace( 'INSERT INTO', 'INSERT INTOO', $sql );
		}
		return $sql;
	};
	add_filter( 'query', $break );
	$suppress = $wpdb->suppress_errors( true );
	$reason   = '';
	try {
		$engine->run_batch();
	} catch ( \DeVorba\Import\ImportError $e ) {
		$reason = $e->reason();
	}
	$wpdb->suppress_errors( $suppress );
	remove_filter( 'query', $break );
	$after = $engine->state();
	devorba_assert_eq( $reason, 'step_failed', 'a failed write fails the step' );
	devorba_assert_eq( array( $after['step'], $after['cursor'], $after['translations_phase'] ?? 'links' ), array( 'translations', 0, 'links' ), 'the cursor does not move' );

	for ( $i = 0; $i < 10 && 'translations' === $after['step']; $i++ ) {
		$after = $engine->run_batch();
	}
	Engine::reset_steps();
	$rows = devorba_imp_rows();
	devorba_assert_eq( count( $rows ), 2, 'the re-run imports the rows' );
	devorba_assert_eq( $rows[ 'post_post:' . $a['ro'] ][1], $rows[ 'post_post:' . $a['en'] ][1], 'grouped after the re-run' );
}

function test_mixed_types_trid_keeps_majority() {
	global $wpdb;
	devorba_imp_site();
	$p1   = devorba_imp_post();
	$p2   = devorba_imp_post();
	$pg   = devorba_imp_post( 'page' );
	$q1   = devorba_imp_post( 'page' );
	$q2   = devorba_imp_post();
	devorba_imp_empty();
	$trid = 1 + (int) $wpdb->get_var( 'SELECT MAX(trid) FROM ' . Seed::table( 'translations' ) );
	// Majority post_post; the page in the same trid comes first and is in the default language.
	Seed::translation( 'post_page', $pg, $trid, 'ro' );
	Seed::translation( 'post_post', $p1, $trid, 'en', 'ro' );
	Seed::translation( 'post_post', $p2, $trid, 'ru', 'ro' );
	// A tie: the type of the first row wins.
	Seed::translation( 'post_page', $q1, $trid + 1, 'ro' );
	Seed::translation( 'post_post', $q2, $trid + 1, 'en', 'ro' );

	$state = devorba_imp_translations( 2 );
	$rows  = devorba_imp_rows();
	devorba_assert_eq( array_keys( $rows ), array( 'post_post:' . $p1, 'post_post:' . $p2, 'post_page:' . $q1 ), 'only the majority type of each trid is imported' );
	devorba_assert_eq( $rows[ 'post_post:' . $p1 ][1], $rows[ 'post_post:' . $p2 ][1], 'the majority members share a group' );
	devorba_assert_eq( $rows[ 'post_post:' . $p1 ][3], null, 'the group has one original' );
	$log = $wpdb->get_results( 'SELECT element_type, element_id, reason FROM ' . Installer::import_log_table() . " WHERE kind = 'skip' ORDER BY translation_id", ARRAY_A );
	devorba_assert_eq(
		array_map(
			static function ( $r ) {
				return array( $r['element_type'], (int) $r['element_id'], $r['reason'] );
			},
			$log
		),
		array( array( 'post_page', $pg, 'mixed_types' ), array( 'post_post', $q2, 'mixed_types' ) ),
		'the other types are skipped and logged as mixed_types'
	);
	devorba_assert_eq( $state['report']['translations']['skipped'] ?? null, array( 'mixed_types' => 2 ), 'mixed types counted' );
}
