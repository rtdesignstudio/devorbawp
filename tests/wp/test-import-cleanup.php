<?php
/**
 * Deleting the WPML data after a migration (Import\Cleanup, the REST routes of the import screen
 * and wp devorba cleanup-wpml): preconditions, confirmations, and that exactly the WPML data goes.
 *
 * DROP TABLE commits the test transaction, so the scenarios that really delete run without it:
 * they create what they need, and their finally block removes it again and recreates the empty
 * icl_* tables of bin/dev-setup.sh (tests/fixtures/wpml/schema.sql), so the suite stays
 * re-runnable. The tests that only check refusals never reach a DROP and stay in the transaction.
 */

use DeVorba\Admin\ImportPage;
use DeVorba\Cli\ImportCommand;
use DeVorba\Import\Checks;
use DeVorba\Import\Cleanup;
use DeVorba\Import\Engine;
use DeVorba\Import\ImportError;
use DeVorba\Import\Source;
use DeVorba\Installer;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';
require_once __DIR__ . '/test-admin.php';
require_once __DIR__ . '/lib-import.php';

/**
 * Reason of the ImportError thrown by $fn ('' when none).
 */
function devorba_cl_reason( callable $fn ): string {
	try {
		$fn();
	} catch ( ImportError $e ) {
		return $e->reason();
	}
	return '';
}

/**
 * Run $fn, a test that must not reach a DROP (it runs in the transaction): any DDL statement is
 * replaced by a failing query, so a regression fails the test instead of dropping the dev tables
 * and committing the test data. The guard is removed afterwards whatever happens.
 */
function devorba_cl_without_ddl( callable $fn ): void {
	$tried = array();
	$guard = static function ( $query ) use ( &$tried ) {
		if ( preg_match( '/^\s*(DROP|TRUNCATE|ALTER|CREATE|RENAME)\b/i', (string) $query ) ) {
			$tried[] = (string) $query;
			return 'SELECT 1 FROM `devorba_cl_ddl_blocked_in_this_test`';
		}
		return $query;
	};
	add_filter( 'query', $guard );
	try {
		$fn();
	} finally {
		remove_filter( 'query', $guard );
	}
	devorba_assert_eq( $tried, array(), 'no DDL was attempted in a test that must not delete' );
}

/**
 * Names of the tables that exist and start with $prefix (exact, no LIKE wildcards).
 */
function devorba_cl_tables( string $prefix ): array {
	global $wpdb;
	$out = array();
	foreach ( (array) $wpdb->get_col( 'SHOW TABLES' ) as $table ) {
		if ( 0 === strpos( (string) $table, $prefix ) ) {
			$out[] = (string) $table;
		}
	}
	sort( $out );
	return $out;
}

/**
 * Drop every {prefix}icl_* table and recreate the empty ones of bin/dev-setup.sh.
 */
function devorba_cl_restore_wpml_tables(): void {
	global $wpdb;
	foreach ( devorba_cl_tables( $wpdb->prefix . 'icl_' ) as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}
	$sql = str_replace( '{prefix}', $wpdb->prefix, (string) file_get_contents( __DIR__ . '/../fixtures/wpml/schema.sql' ) );
	$sql = (string) preg_replace( '/^--.*$/m', '', $sql );
	foreach ( explode( ';', $sql ) as $statement ) {
		if ( '' !== trim( $statement ) ) {
			$wpdb->query( $statement );
		}
	}
}

/**
 * Tables next to the WPML ones that must survive: same letters but no exact {prefix}icl_ prefix
 * (the _ of LIKE matches any character), another blog's prefix, and a DeVorba-like name.
 */
function devorba_cl_neighbour_tables(): array {
	global $wpdb;
	return array(
		$wpdb->prefix . 'iclXt7keep',
		$wpdb->prefix . 'icl',
		$wpdb->prefix . '2_icl_translations',
		str_replace( '_', 'X', $wpdb->prefix ) . 'icl_t7keep',
		$wpdb->prefix . 'devorba_t7keep',
	);
}

/**
 * WPML meta written by devorba_cl_site(), per type: [ key => rows ] deleted, and keys kept.
 */
function devorba_cl_meta_plan(): array {
	global $wpdb;
	$plan = array(
		'post' => array(
			'delete' => array(
				'_icl_lang_duplicate_of' => 1,
				'_wpml_media_featured'   => 1,
				'_wpml_word_count'       => 3,
				'wpml_media_processed'   => 1,
			),
			'keep'   => array( '_wpmlx', 'wpml_cf_preferences', 'devorba_translate', 'my_wpml_meta', 'wpml_media_processed_x', '_iclx' ),
		),
		'term' => array(
			'delete' => array(
				'_icl_t7'  => 1,
				'_wpml_t7' => 1,
			),
			'keep'   => array( 'wpml_t7_term', 'devorba_t7', '_wpmlx' ),
		),
		'user' => array(
			'delete' => array(
				$wpdb->prefix . 'WPML_TM_Wizard_For_Manager_Complete' => 1,
				'WPML_TM_Wizard_Only_I'                               => 1,
				'_wpml_user_dismissed_notices'                        => 1,
				'icl_admin_language'                                  => 1,
				'wpml-media-welcome-message'                          => 1,
				'wpml_block_new_email_notifications'                  => 1,
			),
			'keep'   => array( 'rml_wpml_lang', 'devorba_t7', 'my_icl_x', '2_wpml_x' ),
		),
	);
	foreach ( $plan as &$keys ) {
		ksort( $keys['delete'] ); // The order Cleanup reports (by key).
	}
	unset( $keys );
	return $plan;
}

/**
 * The WPML data of a migrated site, plus the neighbours that must be kept. Runs its DDL first
 * (that commits the open transaction while it is still empty). Returns what the test checks.
 */
function devorba_cl_site(): array {
	global $wpdb;
	foreach ( devorba_cl_neighbour_tables() as $table ) {
		$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$table}` ( id int NOT NULL, PRIMARY KEY (id) ) ENGINE=InnoDB" );
		$wpdb->query( "INSERT IGNORE INTO `{$table}` (id) VALUES (1)" );
	}
	$extra = $wpdb->prefix . 'icl_t7_extra';
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$extra}` ( id int NOT NULL, PRIMARY KEY (id) ) ENGINE=InnoDB" );
	$wpdb->query( "INSERT IGNORE INTO `{$extra}` (id) VALUES (1), (2), (3)" );

	$ids = devorba_impf_site();
	Seed::job();
	Seed::switcher( 'wpml-legacy-dropdown' );
	// Names seen on real WPML sites (every family), and look-alikes that are not WPML's.
	$delete = array(
		'icl_sitepress_settings',
		'icl_sitepress_version',
		'wpml_language_switcher',
		'wpml_t7_option',
		'_icl_cache',
		'icl_t7_option',
		'WPML_Group_Keys',
		'wpml_dependencies:valid_plugins',
		'WPML(TM)',
		'WPML(logs)',
		'WPML(TM\ATE\Log)',
		'wpml-gutenberg-config',
		'wpml-updates-log',
		'wpml.WPML\Media\Translate\Endpoint\PrepareForTranslation.lock',
		'_wpml_media',
		'_wpml_batch_report',
		'_transient_wpml-st-custom-mo-files-locales',
		'_transient_timeout_wpml-st-custom-mo-files-locales',
		'_transient_wpml_admin_text_import:parse_config:abc',
		'_site_transient_wpml_t7',
		'_site_transient_timeout_wpml_t7',
		// The term hierarchies per language (0.9.4).
		'category_children_ro',
		'category_children_all',
		'category_children_',
	);
	$keep = array(
		'widget_text_icl',
		'widget_icl_lang_sel_widget',
		'rank_math_wpml_data_converted',
		'polylang_wpml_strings',
		'devorba_t7_keep',
		'devorba_wpml_t7',
		'my_wpml_t7',
		'wpmlx_t7',
		'iclx_t7',
		'_transient_wpmlx_t7',
		'_transient_rank_math_wpml_t7',
		'_transient_devorba_t7',
		'category_children',
		'category_children_t7',
		'unknowntax_children_ro',
	);
	foreach ( array_merge( $delete, $keep ) as $name ) {
		$wpdb->replace( $wpdb->options, array( 'option_name' => $name, 'option_value' => 'v-' . $name, 'autoload' => 'no' ) );
	}
	wp_cache_flush();
	$plan = devorba_cl_meta_plan();
	// Post meta: three posts, so chunks of 1 row loop.
	$posts = array( $ids['post']['ro'], $ids['post']['en'], $ids['page']['ro'] );
	foreach ( $posts as $post ) {
		add_post_meta( $post, '_wpml_word_count', '5' );
	}
	foreach ( array( '_icl_lang_duplicate_of', '_wpml_media_featured', 'wpml_media_processed' ) as $key ) {
		add_post_meta( $ids['post']['ro'], $key, '1' );
	}
	foreach ( $plan['post']['keep'] as $key ) {
		add_post_meta( $ids['post']['ro'], $key, 'keep' );
	}
	$term = get_term_by( 'term_taxonomy_id', $ids['category']['ro'] );
	foreach ( array_keys( $plan['term']['delete'] ) as $key ) {
		add_term_meta( (int) $term->term_id, $key, '1' );
	}
	foreach ( $plan['term']['keep'] as $key ) {
		add_term_meta( (int) $term->term_id, $key, 'keep' );
	}
	$user = (int) wp_insert_user( array( 'user_login' => 't7' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	foreach ( array_keys( $plan['user']['delete'] ) as $key ) {
		add_user_meta( $user, $key, '1' );
	}
	foreach ( $plan['user']['keep'] as $key ) {
		add_user_meta( $user, $key, 'keep' );
	}
	// An ACF field whose settings hold the ACFML preference: compat still reads it (S7).
	$field        = (int) wp_insert_post(
		array(
			'post_type'    => 'acf-field',
			'post_status'  => 'publish',
			'post_title'   => 'T7 field',
			'post_content' => serialize( array( 'type' => 'text', 'wpml_cf_preferences' => 2 ) ),
		)
	);
	$ids['field'] = $field;
	$ids['term']  = (int) $term->term_id;
	$ids['user']  = $user;
	update_option( Checks::MIGRATED_OPTION, time() - 40 * DAY_IN_SECONDS );
	return array(
		'ids'     => $ids,
		'posts'   => array_merge( $posts, array( $field, $ids['draft'], $ids['page']['en'] ) ),
		'delete'  => $delete,
		'keep'    => $keep,
		'extra'   => $extra,
		'tables'  => devorba_cl_tables( $wpdb->prefix . 'icl_' ),
		'content' => (string) get_post_field( 'post_content', $field ),
	);
}

/**
 * Remove what devorba_cl_site() and the run left (everything was committed by the DROP).
 */
function devorba_cl_teardown( array $site, array $users = array() ): void {
	global $wpdb;
	foreach ( devorba_cl_neighbour_tables() as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}
	devorba_cl_restore_wpml_tables();
	// By the fixed titles too: devorba_cl_site() may have stopped before returning the ids.
	$posts = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE 'Impf %' OR post_title = 'T7 field'" );
	foreach ( array_merge( (array) ( $site['posts'] ?? array() ), $posts ) as $post ) {
		wp_delete_post( (int) $post, true );
	}
	foreach ( $wpdb->get_col( "SELECT term_id FROM {$wpdb->terms} WHERE name LIKE 'Impf cat %'" ) as $term ) {
		wp_delete_term( (int) $term, 'category' );
	}
	foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE 't7%'" ) as $user ) {
		$users[] = (int) $user;
	}
	foreach ( array( 'icl_sitepress_settings', 'icl_sitepress_version', 'wpml_language_switcher' ) as $name ) {
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
	}
	foreach ( array_merge( (array) ( $site['delete'] ?? array() ), (array) ( $site['keep'] ?? array() ) ) as $name ) {
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
	}
	// Literal names: the teardown must work even when the classes under test are broken.
	foreach ( array( 'devorba_migrated_at', 'devorba_wpml_cleanup', 'devorba_import_state' ) as $name ) {
		delete_option( $name );
	}
	$wpdb->query( 'DELETE FROM ' . Installer::import_log_table() );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%devorba\\_cleanup%' OR option_name LIKE '\\_transient\\_timeout\\_%devorba\\_cleanup%'" );
	$wpdb->query( 'DELETE FROM ' . Installer::table() . " WHERE element_type LIKE 'post\\_%' AND element_id NOT IN ( SELECT ID FROM {$wpdb->posts} )" );
	$wpdb->query( 'DELETE FROM ' . Installer::table() . " WHERE element_type LIKE 'tax\\_%' AND element_id NOT IN ( SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} )" );
	if ( ! function_exists( 'wp_delete_user' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
	}
	if ( ! empty( $site['ids']['user'] ) ) {
		$users[] = (int) $site['ids']['user'];
	}
	foreach ( array_unique( $users ) as $user ) {
		wp_delete_user( (int) $user );
	}
	remove_all_filters( 'devorba/import/cleanup_chunk' );
	remove_all_filters( 'devorba/import/cleanup_renew_interval' );
	wp_cache_flush();
}

/**
 * Checks shared by both deleting scenarios, after the deletion ($runs runs logged).
 */
function devorba_cl_assert_deleted( array $site, array $devorba_before, string $how, int $runs = 1 ): void {
	global $wpdb;
	devorba_assert_eq( devorba_cl_tables( $wpdb->prefix . 'icl_' ), array(), $how . ': every {prefix}icl_* table is gone' );
	foreach ( devorba_cl_neighbour_tables() as $table ) {
		devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ), $table, $how . ': neighbour table kept: ' . $table );
	}
	wp_cache_flush();
	foreach ( $site['delete'] as $name ) {
		devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name ) ), '0', $how . ': option deleted: ' . $name );
	}
	foreach ( $site['keep'] as $name ) {
		devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ), 'v-' . $name, $how . ': option kept: ' . $name );
	}
	$plan    = devorba_cl_meta_plan();
	$objects = array(
		'post' => $site['ids']['post']['ro'],
		'term' => $site['ids']['term'],
		'user' => $site['ids']['user'],
	);
	foreach ( $plan as $type => $keys ) {
		foreach ( array_keys( $keys['delete'] ) as $key ) {
			devorba_assert_eq( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . _get_meta_table( $type ) . ' WHERE meta_key = %s', $key ) ), 0, $how . ": no {$type} meta row left: {$key}" );
		}
		foreach ( $keys['keep'] as $key ) {
			devorba_assert_eq( get_metadata( $type, $objects[ $type ], $key, true ), 'keep', $how . ": {$type} meta kept: {$key}" );
		}
	}
	foreach ( $site['posts'] as $post ) {
		devorba_assert( null !== get_post( $post ), $how . ': content kept: post ' . $post );
	}
	devorba_assert( null !== get_term( $site['ids']['term'] ), $how . ': term kept' );
	devorba_assert( false !== get_userdata( $site['ids']['user'] ), $how . ': user kept' );
	devorba_assert_eq( (string) get_post_field( 'post_content', $site['ids']['field'] ), $site['content'], $how . ': the ACF field settings (with the ACFML preference) are untouched' );
	devorba_assert_eq( devorba_cl_devorba_counts(), $devorba_before, $how . ': DeVorba data untouched' );
	devorba_assert( false !== get_option( Checks::MIGRATED_OPTION, false ), $how . ': still migrated' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::import_log_table() . " WHERE kind = 'cleanup'" ), $runs, $how . ': one cleanup entry per run in the import log' );
	$last = get_option( Cleanup::OPTION, false );
	devorba_assert( is_array( $last ) && ! empty( $last['complete'] ) && $last['runs'] === $runs, $how . ': the record is complete' );
	devorba_assert_eq( array_keys( $last['tables'] ), $site['tables'], $how . ': the record lists every dropped table' );
	$options = $last['options'];
	sort( $options );
	$expected = $site['delete'];
	sort( $expected );
	devorba_assert_eq( $options, $expected, $how . ': the record lists every deleted option' );
	foreach ( $plan as $type => $keys ) {
		devorba_assert_eq( $last['meta'][ $type ], $keys['delete'], $how . ": the record counts the deleted {$type} meta" );
	}
	devorba_assert( ! ( new Source() )->has_wpml_data(), $how . ': no WPML data left' );
	devorba_assert( ! ( new Cleanup() )->has_data(), $how . ': has_data() is false' );
	$after = ( new Cleanup() )->preview();
	devorba_assert( $after['empty'] && array() === $after['tables'] && array() === $after['options'] && array() === array_filter( $after['meta'] ), $how . ': the preview is empty now' );
	devorba_assert_eq( devorba_cl_reason( static function () { ( new Cleanup() )->run( Cleanup::WORD, true ); } ), 'empty', $how . ': a second run has nothing to delete' );
	devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . Engine::LOCK ) ), '0', $how . ': the lock is released' );
}

function devorba_cl_devorba_counts(): array {
	global $wpdb;
	return array(
		'translations' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ),
		'settings'     => md5( (string) wp_json_encode( get_option( 'devorba_settings' ) ) ),
	);
}

function test_cleanup_word_variants() {
	// Decomposed forms (S + combining comma below / cedilla) are the same word once in NFC.
	foreach ( array( 'ȘTERGE', "\u{015E}TERGE", 'STERGE', "S\u{0326}TERGE", "S\u{0327}TERGE" ) as $ok ) {
		devorba_assert( Cleanup::word_ok( $ok ), 'accepted: ' . $ok );
	}
	devorba_assert_eq( Cleanup::WORD, "\u{0218}TERGE", 'the word uses the comma-below Ș (U+0218)' );
	foreach ( array( '', 'sterge', 'Șterge', 'șterge', ' ȘTERGE', 'ȘTERGE ', "ȘTERGE\n", 'ȘTERG', 'DELETE', 'IMPORT', "s\u{0326}TERGE", "S\u{0326}TERGE ", "\u{015F}TERGE", "S\u{0301}TERGE", 'ȘTERGEȘTERGE' ) as $bad ) {
		devorba_assert( ! Cleanup::word_ok( $bad ), 'refused: ' . json_encode( $bad ) );
	}
}

function test_cleanup_refuses_before_migration() {
	devorba_cl_without_ddl( 'devorba_cl_body_cleanup_refuses_before_migration' );
}

function devorba_cl_body_cleanup_refuses_before_migration(): void {
	global $wpdb;
	devorba_impf_site();
	Seed::job();
	add_post_meta( (int) wp_insert_post( array( 'post_title' => 'Cl meta', 'post_status' => 'publish' ) ), '_wpml_word_count', '3' );
	update_option( 'wpml_t7_option', 'x', false );
	$cleanup = new Cleanup();
	$wpml    = devorba_impf_wpml_checksum();

	$preview = $cleanup->preview();
	devorba_assert( ! $preview['empty'], 'the preview lists the WPML data on a site that is not migrated' );
	devorba_assert_eq( $preview['tables'][ Seed::table( 'translations' ) ], (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Seed::table( 'translations' ) ), 'the preview counts the rows of each table' );
	devorba_assert_eq( $preview['tables'][ Seed::table( 'translate_job' ) ], 1, 'every icl_* table is listed, not only the ones the importer reads' );
	devorba_assert( in_array( 'icl_sitepress_settings', $preview['options'], true ) && in_array( 'wpml_t7_option', $preview['options'], true ), 'the preview lists the options' );
	devorba_assert_eq( $preview['meta']['post']['_wpml_word_count'] ?? 0, 1, 'the preview counts the post meta' );

	$blockers = array_column( $cleanup->blockers(), 'reason' );
	devorba_assert( in_array( 'not_migrated', $blockers, true ), 'a site that is not migrated is blocked' );
	devorba_assert_eq( devorba_cl_reason( static function () use ( $cleanup ) { $cleanup->run( Cleanup::WORD, true ); } ), 'not_migrated', 'run refuses a site that is not migrated' );

	$cli = ( new ImportCommand() )->run_cleanup( array( 'yes' => true ) );
	devorba_assert_eq( $cli['exit'], 1, 'the CLI refuses a site that is not migrated (exit 1)' );
	$dry = ( new ImportCommand() )->run_cleanup( array( 'dry-run' => true ) );
	devorba_assert_eq( $dry['exit'], 1, 'the CLI dry run says the site is blocked (exit 1)' );
	devorba_assert( ! $dry['preview']['empty'], 'the CLI dry run still lists the data' );

	// Migrated, but an import is in progress.
	update_option( Checks::MIGRATED_OPTION, time() - DAY_IN_SECONDS );
	update_option( Engine::STATE, array_replace( Engine::defaults(), array( 'step' => 'strings', 'updated' => time() ) ), false );
	devorba_assert_eq( devorba_cl_reason( static function () use ( $cleanup ) { $cleanup->run( Cleanup::WORD, true ); } ), 'running', 'run refuses while an import is in progress' );
	update_option( Engine::STATE, array_replace( Engine::defaults(), array( 'step' => Engine::DONE, 'done' => true ) ), false );

	// A WPML plugin (or add-on) is still active.
	$saved = get_option( 'active_plugins', array() );
	foreach ( array( 'sitepress-multilingual-cms/sitepress.php', 'wpml-string-translation/plugin.php', 'wpml-media-translation/plugin.php', 'acfml/wpml-acf.php', 'woocommerce-multilingual/wpml-woocommerce.php', 'wpml-cms-nav/plugin.php', 'ld-multilingual/plugin.php', 'wp-seo-multilingual/plugin.php', 'gravityforms-multilingual/plugin.php', 'contact-form-7-multilingual/plugin.php', 'buddypress-multilingual/sitepress-bp.php' ) as $plugin ) {
		update_option( 'active_plugins', array_merge( (array) $saved, array( $plugin ) ) );
		devorba_assert_eq( Cleanup::active_wpml_plugins(), array( $plugin ), 'detected as WPML: ' . $plugin );
		devorba_assert_eq( devorba_cl_reason( static function () use ( $cleanup ) { $cleanup->run( Cleanup::WORD, true ); } ), 'wpml_active', 'run refuses while active: ' . $plugin );
	}
	foreach ( array( 'my-wpml-tools/x.php', 'acfml-extra/x.php', 'woocommerce/woocommerce.php', 'sitepressx/x.php', 'wp-seo/x.php', 'contact-form-7/wp-contact-form-7.php', 'gravityforms/gravityforms.php' ) as $plugin ) {
		update_option( 'active_plugins', array_merge( (array) $saved, array( $plugin ) ) );
		devorba_assert_eq( Cleanup::active_wpml_plugins(), array(), 'not WPML: ' . $plugin );
	}
	update_option( 'active_plugins', $saved );

	// Confirmations.
	devorba_assert_eq( devorba_cl_reason( static function () use ( $cleanup ) { $cleanup->run( 'sterge', true ); } ), 'confirm', 'run needs the word' );
	devorba_assert_eq( devorba_cl_reason( static function () use ( $cleanup ) { $cleanup->run( Cleanup::WORD, false ); } ), 'backup', 'run needs the backup confirmation' );

	// The engine lock is held (an import batch or another cleanup).
	( new Engine() )->exclusive(
		static function () use ( $cleanup ): void {
			devorba_assert_eq( devorba_cl_reason( static function () use ( $cleanup ) { $cleanup->run( Cleanup::WORD, true ); } ), 'locked', 'run refuses while the lock is held' );
		}
	);

	devorba_assert_eq( devorba_impf_wpml_checksum(), $wpml, 'nothing was deleted by the refused runs' );
	devorba_assert_eq( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_wpml_word_count'" ), 1, 'the post meta is still there' );
	devorba_assert_eq( get_option( 'wpml_t7_option' ), 'x', 'the options are still there' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::import_log_table() . " WHERE kind = 'cleanup'" ), 0, 'no cleanup entry was logged' );
}

function test_cleanup_requires_word_and_nonce() {
	devorba_cl_without_ddl( 'devorba_cl_body_cleanup_requires_word_and_nonce' );
}

function devorba_cl_body_cleanup_requires_word_and_nonce(): void {
	devorba_admin_with_globals(
		static function () {
			global $wpdb;
			devorba_admin_trap();
			devorba_impf_site();
			update_option( Checks::MIGRATED_OPTION, time() - 3 * DAY_IN_SECONDS );
			$wpml   = devorba_impf_wpml_checksum();
			$routes = array( 'cleanup-preview', 'cleanup' );
			$server = rest_get_server()->get_routes();
			foreach ( $routes as $route ) {
				devorba_assert( isset( $server[ '/' . ImportPage::REST_NS . '/import/' . $route ] ), 'route registered: ' . $route );
			}
			$confirmed = array(
				'backup'  => '1',
				'confirm' => Cleanup::WORD,
			);

			wp_set_current_user( 0 );
			foreach ( $routes as $route ) {
				devorba_assert_eq( devorba_ip_rest( 'POST', $route, $confirmed )->get_status(), 401, 'logged out is refused: ' . $route );
			}
			devorba_admin_user( 'editor' );
			foreach ( $routes as $route ) {
				devorba_assert_eq( devorba_ip_rest( 'POST', $route, $confirmed )->get_status(), 403, 'an editor is refused: ' . $route );
			}

			// Cookie authentication without the wp_rest nonce runs as logged out.
			$admin = devorba_admin_user( 'administrator' );
			global $wp_rest_auth_cookie;
			$saved_cookie        = $wp_rest_auth_cookie;
			$saved_server        = $_SERVER;
			$wp_rest_auth_cookie = true;
			try {
				unset( $_SERVER['HTTP_X_WP_NONCE'] );
				$_REQUEST = array();
				rest_get_server()->check_authentication();
				devorba_assert_eq( devorba_ip_rest( 'POST', 'cleanup', $confirmed )->get_status(), 401, 'no nonce: the delete is refused' );
				wp_set_current_user( $admin );
				$_SERVER['HTTP_X_WP_NONCE'] = 'bad-nonce';
				$auth                       = rest_get_server()->check_authentication();
				devorba_assert( is_wp_error( $auth ) && 'rest_cookie_invalid_nonce' === $auth->get_error_code(), 'a bad nonce is an authentication error' );
			} finally {
				$wp_rest_auth_cookie = $saved_cookie;
				$_SERVER             = $saved_server;
			}
			wp_set_current_user( $admin );

			$r = devorba_ip_rest( 'POST', 'cleanup', $confirmed );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_cleanup_preview', 'the preview is required before the delete' );
			devorba_assert_eq( $r->get_status(), 400, 'missing preview is a 400' );

			$r = devorba_ip_rest( 'POST', 'cleanup-preview' );
			devorba_assert_eq( $r->get_status(), 200, 'the preview runs' );
			$p = $r->get_data();
			devorba_assert( ! $p['empty'] && count( $p['rows'] ) > 0 && isset( $p['rows'][0]['section'], $p['rows'][0]['item'], $p['rows'][0]['value'] ), 'the preview rows come back' );
			devorba_assert_eq( $p['blockers'], array(), 'nothing blocks a migrated site without WPML active' );
			devorba_assert_eq( $p['days'], 3, 'days since the migration' );
			devorba_assert_eq( array_slice( array_column( $p['rows'], 'item' ), 0, 5 ), array( 'Tables', 'Options', 'Post meta', 'Term meta', 'User meta' ), 'the list starts with a summary of every family' );
			devorba_assert_eq( array_values( array_unique( array_slice( array_column( $p['rows'], 'section' ), 0, 5 ) ) ), array( 'Summary' ), 'in the Summary section' );
			devorba_assert_eq( $p['rows'][3]['value'], '0 rows in 0 keys', 'a family with nothing to delete still shows, with zero' );
			$what = implode( ' ', $p['what'] );
			foreach ( array( 'icl_', 'wpml(', 'transients', 'wpml_media_processed', '_icl_*', 'User meta' ) as $needle ) {
				devorba_assert( false !== stripos( $what, $needle ), 'the description says: ' . $needle );
			}

			foreach (
				array(
					'no backup'      => array( array( 'confirm' => Cleanup::WORD ), 'devorba_cleanup_backup' ),
					'backup=0'       => array( array( 'backup' => '0', 'confirm' => Cleanup::WORD ), 'devorba_cleanup_backup' ),
					'no word'        => array( array( 'backup' => '1' ), 'devorba_cleanup_confirm' ),
					'lowercase word' => array( array( 'backup' => '1', 'confirm' => 'ștergE' ), 'devorba_cleanup_confirm' ),
					'title case'     => array( array( 'backup' => '1', 'confirm' => 'Șterge' ), 'devorba_cleanup_confirm' ),
					'padded word'    => array( array( 'backup' => '1', 'confirm' => ' ȘTERGE' ), 'devorba_cleanup_confirm' ),
					'import word'    => array( array( 'backup' => '1', 'confirm' => 'IMPORT' ), 'devorba_cleanup_confirm' ),
				) as $case => $pair
			) {
				$r = devorba_ip_rest( 'POST', 'cleanup', $pair[0] );
				devorba_assert_eq( devorba_ip_code( $r ), $pair[1], 'refused: ' . $case );
				devorba_assert_eq( $r->get_status(), 400, 'a 400: ' . $case );
			}

			// A precondition that changed after the preview is checked again (WPML re-activated).
			$saved = get_option( 'active_plugins', array() );
			update_option( 'active_plugins', array_merge( (array) $saved, array( 'wpml-string-translation/plugin.php' ) ) );
			$r = devorba_ip_rest( 'POST', 'cleanup', $confirmed );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_cleanup_wpml_active', 'an active WPML add-on refuses the delete' );
			devorba_assert_eq( $r->get_status(), 409, 'wpml_active is a 409' );
			update_option( 'active_plugins', $saved );

			devorba_assert_eq( devorba_impf_wpml_checksum(), $wpml, 'nothing was deleted by the refused requests' );
			devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::import_log_table() . " WHERE kind = 'cleanup'" ), 0, 'no cleanup was logged' );
		}
	);
}

function test_cleanup_screen_section() {
	devorba_cl_without_ddl( 'devorba_cl_body_cleanup_screen_section' );
}

function devorba_cl_body_cleanup_screen_section(): void {
	devorba_admin_with_globals(
		static function () {
			devorba_admin_trap();
			devorba_admin_user( 'administrator' );
			devorba_impf_site();
			$html = devorba_ip_render();
			devorba_assert( false === strpos( $html, 'devorba-import-cleanup' ), 'no delete section before the migration' );

			update_option( Checks::MIGRATED_OPTION, time() - 3 * DAY_IN_SECONDS );
			update_option( Engine::STATE, array_replace( Engine::defaults(), array( 'step' => Engine::DONE, 'done' => true ) ), false );
			$html = devorba_ip_render();
			foreach (
				array(
					'id="devorba-import-cleanup"',
					'Delete the WPML data',
					'3 days ago',
					'at least 30 days',
					'cannot be undone',
					'id="devorba-import-cleanup-preview"',
					'id="devorba-import-cleanup-backup"',
					'id="devorba-import-cleanup-confirm"',
					'ȘTERGE',
					'id="devorba-import-cleanup-run" disabled="disabled"',
					'Exactly this is removed',
					'wpml_media_processed',
					'Advanced: start over',
				) as $needle
			) {
				devorba_assert( false !== strpos( $html, $needle ), 'the delete section shows: ' . $needle );
			}
			$data = ImportPage::script_data();
			devorba_assert_eq( $data['cleanupWord'], Cleanup::WORD, 'the script knows the word' );
			devorba_assert_eq( $data['cleanupWords'], Cleanup::WORDS, 'the script accepts the same spellings' );

			// On a multisite the user meta is skipped, and the list says so.
			$rows = Cleanup::rows(
				array(
					'tables'            => array(),
					'options'           => array(),
					'meta'              => array(
						'post' => array(),
						'term' => array(),
						'user' => array(),
					),
					'user_meta_skipped' => true,
					'empty'             => true,
				)
			);
			devorba_assert_eq( $rows[4]['value'], 'not deleted on a multisite (shared by every site)', 'skipped user meta is said in the list' );

			// A deletion that left data behind (it stopped): the note and the section again.
			update_option( Cleanup::OPTION, array( 'time' => time(), 'complete' => false, 'tables' => array(), 'options' => array(), 'meta' => array() ), false );
			$html = devorba_ip_render();
			devorba_assert( false !== strpos( $html, 'stopped before the end' ) && false !== strpos( $html, 'id="devorba-import-cleanup-run"' ), 'data left after a deletion that stopped: the note and the delete section' );
			devorba_assert( false !== strpos( $html, 'Advanced: start over' ), 'start over stays while the WPML data the import reads is still there' );
		}
	);
}

function test_cleanup_preview_and_run_only_wpml_data() {
	global $wpdb;
	$site  = array();
	$users = array();
	try {
		$site = devorba_cl_site();
		add_filter( 'devorba/import/cleanup_chunk', static function () { return 1; } );
		$before = devorba_cl_devorba_counts();

		$preview = ( new Cleanup() )->preview();
		$tables  = devorba_cl_tables( $wpdb->prefix . 'icl_' );
		devorba_assert_eq( array_keys( $preview['tables'] ), $tables, 'the preview lists exactly the {prefix}icl_* tables' );
		devorba_assert_eq( $preview['tables'][ $site['extra'] ], 3, 'with their row counts' );
		foreach ( devorba_cl_neighbour_tables() as $table ) {
			devorba_assert( ! isset( $preview['tables'][ $table ] ), 'neighbour table not listed: ' . $table );
		}
		foreach ( $site['delete'] as $name ) {
			devorba_assert( in_array( $name, $preview['options'], true ), 'option listed: ' . $name );
		}
		foreach ( $site['keep'] as $name ) {
			devorba_assert( ! in_array( $name, $preview['options'], true ), 'option not listed: ' . $name );
		}
		$plan = devorba_cl_meta_plan();
		foreach ( $plan as $type => $keys ) {
			devorba_assert_eq( $preview['meta'][ $type ], $keys['delete'], "the preview counts exactly the WPML {$type} meta keys" );
		}
		devorba_assert_eq( $preview['user_meta_skipped'], false, 'user meta is deleted on a single site' );

		// CLI: the dry run deletes nothing; a wrong typed word deletes nothing.
		$dry = ( new ImportCommand() )->run_cleanup( array( 'dry-run' => true ) );
		devorba_assert_eq( $dry['exit'], 0, 'the CLI dry run succeeds on a migrated site' );
		devorba_assert_eq( $dry['preview'], $preview, 'the CLI dry run shows the same list' );
		$asked = 0;
		$no    = ( new ImportCommand() )->run_cleanup(
			array(),
			array(
				'confirm' => static function () use ( &$asked ): string {
					$asked++;
					return 'y';
				},
			)
		);
		devorba_assert_eq( array( $no['exit'], $asked ), array( 1, 1 ), 'the CLI asks for the word and refuses y' );
		devorba_assert_eq( devorba_cl_tables( $wpdb->prefix . 'icl_' ), $tables, 'nothing was deleted by the refused CLI run' );

		// REST: preview, then the delete with the word and the backup box.
		$users[] = devorba_admin_user( 'administrator' );
		devorba_ip_rest( 'POST', 'cleanup-preview' );
		// The lock is renewed as the deletion goes (every item here: interval 0).
		add_filter( 'devorba/import/cleanup_renew_interval', '__return_zero' );
		$renewals = 0;
		$count    = static function ( $query ) use ( &$renewals ) {
			if ( 0 === strpos( $query, 'UPDATE' ) && false !== strpos( $query, "'_transient_timeout_" . Engine::LOCK . "'" ) ) {
				$renewals++;
			}
			return $query;
		};
		add_filter( 'query', $count );
		// The decomposed spelling (S + combining comma below) is accepted after NFC.
		$r = devorba_ip_rest( 'POST', 'cleanup', array( 'backup' => '1', 'confirm' => "S\u{0326}TERGE" ) );
		remove_filter( 'query', $count );
		devorba_assert( $renewals > count( $tables ) + count( $site['delete'] ), 'the lock was renewed between the items (' . $renewals . ')' );
		devorba_assert_eq( $r->get_status(), 200, 'the administrator deletes the WPML data' );
		$data = $r->get_data();
		devorba_assert_eq( array_keys( $data['summary']['tables'] ), $tables, 'the summary lists the dropped tables' );
		foreach ( $plan as $type => $keys ) {
			devorba_assert_eq( $data['summary']['meta'][ $type ], $keys['delete'], "the summary counts the deleted {$type} meta" );
		}
		devorba_cl_assert_deleted( $site, $before, 'REST' );

		// The screen: the report stays, the delete section is gone, the deletion date is shown.
		devorba_admin_with_globals(
			static function () {
				devorba_admin_trap();
				devorba_assert( ImportPage::visible(), 'the import screen stays (report) after the deletion' );
				$html = devorba_ip_render();
				devorba_assert( false === strpos( $html, 'id="devorba-import-cleanup"' ), 'no delete section once the data is gone' );
				devorba_assert( false !== strpos( $html, 'The WPML data was deleted on' ), 'the screen says when the WPML data was deleted' );
				devorba_assert( false !== strpos( $html, 'This site is migrated' ), 'the migrated section is still there' );
				devorba_assert( false === strpos( $html, 'Advanced: start over' ), 'no start over once the WPML data is deleted' );
			}
		);
	} finally {
		devorba_cl_teardown( $site, $users );
	}
}

function test_cleanup_cli_with_typed_word() {
	global $wpdb;
	$site = array();
	try {
		$site   = devorba_cl_site();
		$before = devorba_cl_devorba_counts();

		// A run that stops after the tables and two options: the record keeps what went.
		$ticks = 0;
		$stop  = count( $site['tables'] ) + 2;
		add_filter(
			'devorba/import/cleanup_renew_interval',
			static function () use ( &$ticks, $stop ) {
				if ( ++$ticks >= $stop ) {
					throw new \RuntimeException( 'simulated failure' );
				}
				return 3600;
			}
		);
		wp_load_alloptions();
		devorba_assert_eq( devorba_cl_reason( static function () { ( new Cleanup() )->run( Cleanup::WORD, true ); } ), 'failed', 'the interrupted run fails' );
		devorba_assert_eq( wp_cache_get( 'alloptions', 'options' ), false, 'the autoloaded options cache is dropped even though the run failed' );
		remove_all_filters( 'devorba/import/cleanup_renew_interval' );
		$partial = Cleanup::last();
		devorba_assert( is_array( $partial ) && empty( $partial['complete'] ) && 1 === $partial['runs'], 'the record says the run did not complete' );
		devorba_assert_eq( array_keys( $partial['tables'] ), $site['tables'], 'the record has every table dropped before the failure' );
		devorba_assert_eq( count( $partial['options'] ), 2, 'and the two options deleted before it' );
		devorba_assert_eq( $wpdb->get_col( 'SELECT reason FROM ' . Installer::import_log_table() . " WHERE kind = 'cleanup'" ), array( 'wpml_data_partial' ), 'the log says the run was partial' );
		devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . Engine::LOCK ) ), '0', 'the lock is released after the failure' );
		sleep( 1 ); // The next log entry gets another second (the entry key holds the time).

		$shown  = null;
		$result = ( new ImportCommand() )->run_cleanup(
			array(),
			array(
				'confirm' => static function ( array $preview ) use ( &$shown ): string {
					$shown = $preview;
					return "\u{015E}TERGE"; // The cedilla spelling of some Romanian keyboards.
				},
			)
		);
		devorba_assert_eq( $result['exit'], 0, 'the CLI deletes after the typed word: ' . $result['message'] );
		devorba_assert( is_array( $shown ) && ! $shown['empty'], 'the list was shown before asking' );
		devorba_assert( array() === $shown['tables'], 'the re-run lists only what is left' );
		devorba_cl_assert_deleted( $site, $before, 'CLI (re-run)', 2 );
		$again = ( new ImportCommand() )->run_cleanup( array( 'yes' => true ) );
		devorba_assert_eq( $again['exit'], 1, 'nothing left: exit 1' );
	} finally {
		devorba_cl_teardown( $site );
	}
	devorba_assert_eq( count( devorba_cl_tables( $wpdb->prefix . 'icl_' ) ), 6, 'the empty dev-setup tables are back' );
}

function test_engine_renew_lock() {
	devorba_cl_without_ddl( 'devorba_cl_body_engine_renew_lock' );
}

function devorba_cl_body_engine_renew_lock(): void {
	global $wpdb;
	$read = static function ( string $name ) use ( $wpdb ): string {
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	};
	( new Engine() )->exclusive(
		static function ( array $state, Engine $engine ) use ( $wpdb, $read ): void {
			$lock = '_transient_' . Engine::LOCK;
			$time = '_transient_timeout_' . Engine::LOCK;
			// Age the lock as if it was taken long ago.
			$old = (string) strstr( $read( $lock ), '|', true ) . '|' . ( time() - 250 );
			$wpdb->update( $wpdb->options, array( 'option_value' => $old ), array( 'option_name' => $lock ) );
			$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() + 50 ) ), array( 'option_name' => $time ) );
			$reflect = new \ReflectionProperty( Engine::class, 'token' );
			$reflect->setAccessible( true );
			$reflect->setValue( $engine, $old );

			$engine->renew_lock();
			devorba_assert( (int) substr( (string) strrchr( $read( $lock ), '|' ), 1 ) >= time() - 1, 'the lock row carries the time of the renewal' );
			devorba_assert( (int) $read( $time ) >= time() + Engine::LOCK_TTL - 1, 'the timeout is a full TTL away again' );
			devorba_assert_eq( devorba_cl_reason( static function () { ( new Engine() )->exclusive( '__return_null' ); } ), 'locked', 'the renewed lock still keeps others out' );

			// Another process took the lock meanwhile: renewing must fail, not steal it back.
			$wpdb->update( $wpdb->options, array( 'option_value' => 'other|' . time() ), array( 'option_name' => $lock ) );
			devorba_assert_eq( devorba_cl_reason( static function () use ( $engine ) { $engine->renew_lock(); } ), 'locked', 'a lost lock cannot be renewed' );
			devorba_assert_eq( $read( $lock ), 'other|' . time(), 'the other process keeps its lock' );
			$wpdb->update( $wpdb->options, array( 'option_value' => $reflect->getValue( $engine ) ), array( 'option_name' => $lock ) );
		}
	);
}

function test_cleanup_refuses_on_multisite() {
	devorba_cl_without_ddl( 'devorba_cl_body_cleanup_refuses_on_multisite' );
}

function devorba_cl_body_cleanup_refuses_on_multisite(): void {
	devorba_impf_site();
	update_option( Checks::MIGRATED_OPTION, time() - 40 * DAY_IN_SECONDS );
	$cleanup = new Cleanup();
	devorba_assert_eq( $cleanup->blockers(), array(), 'sanity: a migrated single site is not blocked' );
	$wpml = devorba_impf_wpml_checksum();
	\DeVorba\Import\Checks::$multisite_override = true;
	try {
		devorba_assert_eq( array_column( $cleanup->blockers(), 'reason' ), array( 'multisite' ), 'a multisite is blocked' );
		devorba_assert_eq( devorba_cl_reason( static function () use ( $cleanup ) { $cleanup->run( Cleanup::WORD, true ); } ), 'multisite', 'run refuses a multisite' );
		devorba_assert_eq( Cleanup::HTTP_STATUS['multisite'], 409, 'the REST route answers 409' );
		$cli = ( new ImportCommand() )->run_cleanup( array( 'yes' => true ) );
		devorba_assert_eq( $cli['exit'], 1, 'the CLI refuses a multisite (exit 1)' );
		devorba_assert( false !== strpos( $cli['message'], 'single sites only' ), 'the CLI says why' );
		devorba_assert_eq( ( new ImportCommand() )->run_cleanup( array( 'dry-run' => true ) )['exit'], 1, 'the dry run says it is blocked' );
		devorba_assert_eq( devorba_impf_wpml_checksum(), $wpml, 'the WPML data is untouched' );
		devorba_assert( false === get_option( Cleanup::OPTION, false ), 'nothing was recorded as deleted' );
	} finally {
		\DeVorba\Import\Checks::$multisite_override = null;
	}
}

function test_cleanup_renew_interval_is_clamped() {
	devorba_assert_eq( Cleanup::renew_interval(), Cleanup::RENEW_INTERVAL, 'the default interval' );
	$value  = 0;
	$filter = static function () use ( &$value ) {
		return $value;
	};
	add_filter( 'devorba/import/cleanup_renew_interval', $filter );
	try {
		$seen = array();
		foreach ( array( 3600, Engine::LOCK_TTL, Engine::LOCK_TTL / 2 + 1, 90, 0, -5 ) as $value ) {
			$seen[] = Cleanup::renew_interval();
		}
	} finally {
		remove_filter( 'devorba/import/cleanup_renew_interval', $filter );
	}
	$half = (int) ( Engine::LOCK_TTL / 2 );
	devorba_assert_eq( $seen, array( $half, $half, $half, 90, 0, 0 ), 'kept within 0 and half the lock TTL: the lock never expires between two renewals' );
}
