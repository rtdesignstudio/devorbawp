<?php
use DeVorba\Cli\ImportCommand;
use DeVorba\Import\Engine;
use DeVorba\Import\ImportError;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

/**
 * Run $fn and return the reason of the ImportError it throws ('' when it does not throw).
 */
function devorba_import_reason( callable $fn ): string {
	try {
		$fn();
	} catch ( ImportError $e ) {
		return $e->reason();
	}
	return '';
}

function test_engine_lock_prevents_parallel() {
	Seed::site();
	$engine = new Engine();
	$engine->start( array( 'batch' => 50 ) );
	devorba_assert_eq( get_transient( Engine::LOCK ), false, 'start releases the lock' );

	set_transient( Engine::LOCK, 'another-runner', 300 );
	devorba_assert_eq( devorba_import_reason( array( $engine, 'run_batch' ) ), 'locked', 'a batch refuses to run while another holds the lock' );
	devorba_assert_eq( $engine->state()['step'], 'settings', 'the refused batch changed nothing' );
	devorba_assert_eq( devorba_import_reason( array( $engine, 'cancel' ) ), 'locked', 'cancel refuses while a batch runs' );
	delete_transient( Engine::LOCK );

	$inner = null;
	$held  = null;
	Engine::register_step(
		'settings',
		static function ( array $state, int $batch ) use ( &$inner, &$held ): array {
			$held  = get_transient( Engine::LOCK );
			$inner = devorba_import_reason(
				static function () {
					( new Engine() )->run_batch();
				}
			);
			$state['step_complete'] = true;
			return $state;
		}
	);
	try {
		$state = $engine->run_batch();
	} finally {
		Engine::reset_steps();
	}
	devorba_assert( is_string( $held ) && '' !== $held, 'the lock is held while a batch runs' );
	devorba_assert_eq( $inner, 'locked', 'a parallel batch is refused' );
	devorba_assert_eq( $state['step'], 'translations', 'the batch ran and advanced' );
	devorba_assert_eq( get_transient( Engine::LOCK ), false, 'the lock is released after the batch' );

	// A failing step releases the lock and leaves the cursor where it was.
	Engine::register_step(
		'translations',
		static function ( array $state, int $batch ): array {
			throw new \RuntimeException( 'boom' );
		}
	);
	try {
		$reason = devorba_import_reason( array( $engine, 'run_batch' ) );
	} finally {
		Engine::reset_steps();
	}
	devorba_assert_eq( $reason, 'step_failed', 'a failing step is reported' );
	$state = $engine->state();
	devorba_assert_eq( array( $state['step'], $state['cursor'] ), array( 'translations', 0 ), 'the cursor does not move on failure' );
	devorba_assert( false !== strpos( end( $state['log'] ), 'boom' ), 'the failure is logged' );
	devorba_assert_eq( get_transient( Engine::LOCK ), false, 'the lock is released after a failure' );

	set_transient( Engine::LOCK, 'another-runner', 300 );
	devorba_assert_eq( devorba_import_reason( static function () { ( new Engine() )->start( array() ); } ), 'locked', 'start refuses while locked' );
	delete_transient( Engine::LOCK );
	devorba_assert_eq( devorba_import_reason( static function () { ( new Engine() )->start( array() ); } ), 'running', 'start refuses while an import is in progress' );
}

function test_engine_state_survives_reload() {
	global $wpdb;
	devorba_test_langs( array( 'ro', 'en' ) );
	Seed::site();
	$p = devorba_test_post( array( 'post_title' => 'X' ), 'ro' );
	$s = \DeVorba\Strings\Store::register( 'dom', 'n', 'v' );
	\DeVorba\Strings\Store::set_translation( $s, 'en', 'w' );
	$before = get_option( 'devorba_settings' );

	$engine = new Engine();
	devorba_assert_eq( $engine->state()['step'], '', 'idle before start' );
	devorba_assert_eq( devorba_import_reason( array( $engine, 'run_batch' ) ), 'not_started', 'run_batch needs start' );
	$engine->start( array( 'batch' => 10, 'maintenance' => 1 ) );
	$state = $engine->state();
	devorba_assert_eq( array( $state['step'], $state['cursor'], $state['done'] ), array( 'settings', 0, false ), 'starts at settings' );
	devorba_assert_eq( array( $state['opts']['batch'], $state['opts']['maintenance'] ), array( 10, 1 ), 'options kept' );
	devorba_assert( $state['started'] > 0 && $state['updated'] > 0, 'timestamps set' );
	devorba_assert_eq( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}devorba_translations" ), 0, 'start empties the translations table' );
	devorba_assert_eq( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}devorba_strings" ), 0, 'start empties the strings table' );
	devorba_assert_eq( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}devorba_string_translations" ), 0, 'start empties the string translations table' );
	devorba_assert_eq( \DeVorba\Strings\Store::map( 'en' ), array(), 'no cached string map survives' );
	devorba_assert_eq( \DeVorba\Core\Translations::row( 'post_post', $p ), null, 'no cached translation row survives' );
	devorba_assert_eq( get_option( Engine::SNAPSHOT )['settings'] ?? 'missing', $before, 'settings snapshot taken' );
	devorba_assert(
		in_array( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Engine::STATE ) ), array( 'no', 'off' ), true ),
		'the state is not autoloaded'
	);

	$seen = array();
	Engine::register_step(
		'translations',
		static function ( array $state, int $batch ) use ( &$seen ): array {
			$seen[] = $batch;
			$state['cursor'] += $batch;
			for ( $i = 1; $i <= 25; $i++ ) {
				$state['log'][] = 'line ' . $i;
			}
			$state['totals']['translations'] = $state['cursor'];
			$state['step_complete']          = $state['cursor'] >= 20;
			return $state;
		}
	);
	try {
		$engine->run_batch();
		$engine->run_batch();
		// Reload: a new request reads the stored state.
		wp_cache_flush();
		$state = ( new Engine() )->state();
		devorba_assert_eq( array( $state['step'], $state['cursor'] ), array( 'translations', 10 ), 'step and cursor survive a reload' );
		devorba_assert_eq( $state['totals']['translations'] ?? null, 10, 'totals survive a reload' );
		devorba_assert_eq( count( $state['log'] ), 20, 'the log keeps the last 20 lines' );
		devorba_assert_eq( end( $state['log'] ), 'line 25', 'the newest line is last' );
		( new Engine() )->run_batch();
	} finally {
		Engine::reset_steps();
	}
	devorba_assert_eq( $seen, array( 10, 10 ), 'the step gets the batch size' );
	$state = $engine->state();
	devorba_assert_eq( array( $state['step'], $state['cursor'] ), array( 'acf', 0 ), 'a complete step advances with a fresh cursor' );
	$engine->run_batch();
	$engine->run_batch();
	$state = $engine->run_batch();
	devorba_assert_eq( array( $state['step'], $state['done'] ), array( 'done', true ), 'acf, strings, verify, then done' );
	devorba_assert_eq( $engine->run_batch()['step'], 'done', 'a finished import stays done' );
	devorba_assert_eq( devorba_import_reason( array( $engine, 'cancel' ) ), 'finished', 'a finished import cannot be cancelled' );
	devorba_assert( (bool) get_option( 'devorba_migrated_at' ), 'a finished import marks the site migrated' );

	// Cancel (V7): settings back, DeVorba tables emptied, state removed.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name IN ('" . Engine::STATE . "', 'devorba_migrated_at')" );
	wp_cache_flush();
	$engine = new Engine();
	$engine->start( array() );
	devorba_assert_eq( $engine->state()['opts']['batch'], Engine::DEFAULT_BATCH, 'default batch size' );
	devorba_test_settings( array( 'hreflang' => 0 ) );
	\DeVorba\Core\Translations::set( 'post_post', $p, 'en' );
	$engine->cancel();
	devorba_assert_eq( get_option( 'devorba_settings' ), $before, 'cancel restores the settings snapshot' );
	devorba_assert_eq( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}devorba_translations" ), 0, 'cancel empties the DeVorba tables' );
	devorba_assert_eq( $engine->state()['step'], '', 'cancel removes the state' );
	devorba_assert_eq( get_option( Engine::SNAPSHOT ), false, 'cancel removes the snapshot' );
	devorba_assert_eq( get_option( 'icl_sitepress_version' ), '4.8.1', 'WPML data untouched' );

	// Migrated site: refused unless reset with confirmation.
	update_option( 'devorba_migrated_at', time() );
	devorba_assert_eq( devorba_import_reason( static function () { ( new Engine() )->start( array() ); } ), 'migrated', 'start refuses on a migrated site' );
	devorba_assert_eq( devorba_import_reason( static function () { ( new Engine() )->reset( false ); } ), 'confirm', 'reset needs an explicit confirmation' );
	devorba_assert( false !== get_option( 'devorba_migrated_at' ), 'an unconfirmed reset changes nothing' );
	( new Engine() )->reset( true );
	devorba_assert_eq( get_option( 'devorba_migrated_at' ), false, 'reset clears the migration marker' );
	( new Engine() )->start( array( 'batch' => 999999 ) );
	devorba_assert_eq( ( new Engine() )->state()['opts']['batch'], Engine::MAX_BATCH, 'the batch size is capped' );
}

function test_cli_dry_run_exit_code() {
	Seed::site();
	$cmd = new ImportCommand();
	$r   = $cmd->run_dry_run();
	devorba_assert_eq( $r['exit'], 0, 'a valid site exits 0' );
	devorba_assert( isset( $r['checks'], $r['analysis'] ) && count( $r['checks'] ) > 0, 'checks and analysis are returned' );
	devorba_assert( count( ImportCommand::analysis_rows( $r['analysis'] ) ) > 0, 'the analysis flattens into table rows' );

	update_option( 'icl_sitepress_version', '4.2.0' );
	devorba_assert_eq( $cmd->run_dry_run()['exit'], 1, 'a blocking check exits 1' );

	// The real command, in a fresh process: the committed test site has no WPML data.
	$wp  = 'wp --path=' . escapeshellarg( rtrim( ABSPATH, '/' ) );
	$out = array();
	exec( $wp . ' devorba import-wpml --dry-run 2>&1; echo "EXIT=$?"', $out );
	$out = implode( "\n", $out );
	devorba_assert( false !== strpos( $out, 'EXIT=1' ), 'the dry run exits non-zero when a check blocks' );
	devorba_assert( false !== strpos( $out, 'version' ), 'the checks are printed as a table' );
	devorba_assert( ! preg_match( '/(Fatal error|Warning|Notice|Deprecated): .* on line \d+/', $out ), 'no PHP errors' );
	$out = array();
	exec( $wp . ' devorba import-wpml 2>&1 </dev/null; echo "EXIT=$?"', $out );
	devorba_assert( false !== strpos( implode( "\n", $out ), 'EXIT=1' ), 'the full import refuses when a check blocks, before asking anything' );
}
