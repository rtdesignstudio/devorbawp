<?php
/**
 * Import verification (V5), finish, cancel (V7), reset and maintenance (V6), and the full
 * WP-CLI import. HTTP never leaves the process: pre_http_request answers every loopback.
 */

use DeVorba\Cli\ImportCommand;
use DeVorba\Import\Checks;
use DeVorba\Import\Engine;
use DeVorba\Import\ImportError;
use DeVorba\Import\Maintenance;
use DeVorba\Import\Verify;
use DeVorba\Installer;
use DeVorba\Strings\Store;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';
require_once __DIR__ . '/lib-import.php';
require_once __DIR__ . '/lib-collation.php';

/**
 * Answer every HTTP request in-process: $handler( $url, $args ) returns [ code, body ] or a
 * code (or [ code, body, headers ]). Every request is recorded in $seen as [ url, args ]. Returns the filter to remove.
 */
function devorba_impf_http( array &$seen, ?callable $handler = null ): callable {
	$filter = static function ( $pre, $args, $url ) use ( &$seen, $handler ) {
		$seen[] = array( $url, $args );
		$answer = null === $handler ? 200 : $handler( $url, $args );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$answer = is_array( $answer ) ? $answer : array( $answer, '' );
		return array(
			'headers'  => isset( $answer[2] ) ? $answer[2] : array(),
			'body'     => (string) $answer[1],
			'response' => array(
				'code'    => (int) $answer[0],
				'message' => 'Mock',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	add_filter( 'pre_http_request', $filter, 10, 3 );
	return $filter;
}

/**
 * Run the engine to the end (at most 500 batches); returns the final state.
 */
function devorba_impf_finish( Engine $engine ): array {
	for ( $i = 0; $i < 500; $i++ ) {
		$state = $engine->run_batch();
		if ( ! empty( $state['done'] ) ) {
			return $state;
		}
	}
	throw new \Exception( 'the import did not finish' );
}

function devorba_impf_reason( callable $fn ): string {
	try {
		$fn();
	} catch ( ImportError $e ) {
		return $e->reason();
	}
	return '';
}

function devorba_impf_autoload( string $option ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );
}

function test_verify_counts_and_urls_report() {
	devorba_impf_steps();
	$ids = devorba_impf_site();
	// 55 more published ro posts: the sample stays at 50 per language.
	for ( $i = 0; $i < 55; $i++ ) {
		$p = (int) wp_insert_post( array( 'post_title' => 'Impf extra ' . $i, 'post_status' => 'publish' ) );
		Seed::group( 'post_post', array( 'ro' => $p ) );
	}
	// An orphan link (skipped, so not expected) and a link in an inactive language.
	Seed::group( 'post_post', array( 'ro' => 999999 ) );
	$home  = untrailingslashit( (string) get_option( 'home' ) );
	$file  = array( 'https://live.example/impf-post-ro/', 'http://live.example/gone-page', $home . '/en/old-page', '/old-redirect', '/offsite' );
	$seen  = array();
	$args  = static function ( $args, $url ) {
		$args['headers']['Authorization'] = 'Basic c3RhZ2luZw==';
		$args['redirection']              = 5;
		return $args;
	};
	add_filter( 'devorba/import/verify_request_args', $args, 10, 2 );
	$http  = devorba_impf_http(
		$seen,
		static function ( string $url ) use ( $home ) {
			if ( false !== strpos( $url, '/old-redirect' ) ) {
				return array( 301, '', array( 'location' => '/new-target/' ) );
			}
			if ( false !== strpos( $url, '/offsite' ) ) {
				return array( 301, '', array( 'location' => 'https://evil.example/x/' ) );
			}
			if ( false !== strpos( $url, '/wp-sitemap.xml' ) ) {
				return array( 200, '<?xml version="1.0"?><urlset><url><loc>' . $home . '/impf-post-ro/</loc></url><url><loc>' . $home . '/brand-new/</loc></url><url><loc>https://other.example/x/</loc></url></urlset>' );
			}
			if ( false !== strpos( $url, '/gone-page' ) ) {
				return 404;
			}
			if ( false !== strpos( $url, '/en/old-page' ) ) {
				return 500;
			}
			return 200;
		}
	);
	$engine = new Engine();
	try {
		$engine->start( array( 'batch' => 1000, 'compare_urls' => $file ) );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		remove_filter( 'devorba/import/verify_request_args', $args, 10 );
	}
	$v = $state['report']['verify'];

	// Counts.
	devorba_assert_eq( $v['counts']['links']['post_post']['ro'], array( 'expected' => 57, 'imported' => 57 ), 'post links: expected (orphan excluded) and imported' );
	devorba_assert_eq( $v['counts']['links']['tax_category']['en'], array( 'expected' => 1, 'imported' => 1 ), 'term links counted' );
	devorba_assert( $v['counts']['links_ok'], 'links match' );
	devorba_assert_eq( array( $v['counts']['strings']['expected'], $v['counts']['strings']['imported'], $v['counts']['strings']['ok'] ), array( 2, 2, true ), 'strings counted' );
	devorba_assert( isset( $v['counts']['slugs']['expected'], $v['counts']['slugs']['imported'] ), 'slugs counted' );

	// Sampled URLs (requested first): 50 per language at most, published only, loopback with the right args.
	$sample = array_slice( $seen, 0, 53 );
	devorba_assert_eq( $v['urls']['ro']['checked'], 50, 'ro sample capped at 50' );
	devorba_assert_eq( $v['urls']['en']['checked'], 3, 'en: post, page and category' );
	devorba_assert_eq( $v['urls']['en']['ok'], 3, 'all en URLs answered 200' );
	devorba_assert_eq( count( $seen ), 53 + 5 + 1 + 1, 'one request per sampled and listed URL, one same-host redirect hop, plus the sitemap' );
	devorba_assert_eq( $sample[0][1]['timeout'], 10, 'timeout 10 s' );
	devorba_assert_eq( $sample[0][1]['sslverify'], apply_filters( 'https_local_ssl_verify', false ), 'sslverify follows the site setting' );
	devorba_assert_eq( $sample[0][1]['redirection'], 0, 'redirects are not followed (a moved URL is reported)' );
	foreach ( $seen as $req ) {
		devorba_assert( ! isset( $req[1]['headers']['X-DeVorba-Verify'] ), 'no token header is sent: ' . $req[0] );
		devorba_assert_eq( $req[1]['headers']['Authorization'] ?? '', 'Basic c3RhZ2luZw==', 'the request args filter applies: ' . $req[0] );
		devorba_assert_eq( $req[1]['redirection'], 0, 'redirects are followed by hand only: ' . $req[0] );
		devorba_assert( false === strpos( $req[0], 'evil.example' ), 'off-host redirects are never followed' );
	}
	$urls = implode( ' ', array_column( $sample, 0 ) );
	devorba_assert( false === strpos( $urls, 'impf-draft' ) && false === strpos( $urls, 'p=' . $ids['draft'] ), 'drafts are not sampled' );
	devorba_assert( false !== strpos( $urls, get_permalink( $ids['page']['en'] ) ), 'the en page is sampled at its permalink' );
	devorba_assert( false !== strpos( $urls, (string) get_term_link( devorba_test_term_by_tt( $ids['category']['en'] ) ) ), 'the en category is sampled' );

	// Compare list: by path, scheme and host ignored; missing, non-200 and extra reported.
	$c = $v['compare'];
	devorba_assert_eq( array( $c['total'], $c['checked'], $c['ok'] ), array( 5, 5, 1 ), 'every listed URL checked' );
	devorba_assert_eq( $c['missing'], array( '/gone-page' ), 'a 404 is missing' );
	devorba_assert_eq( $c['non_200'], array( array( '/en/old-page', 500 ), array( '/offsite', 301 ) ), 'other codes (and off-host redirects) are reported with the code' );
	devorba_assert_eq( $c['redirected'], array( array( '/old-redirect', $home . '/new-target/' ) ), 'a same-host redirect to a 200 is reported as redirected, with the final URL' );
	devorba_assert_eq( $c['extra'], array( '/brand-new' ), 'URLs in the sitemap now but not in the list are extra (same host only)' );
	devorba_assert( ! $v['ok'], 'problems make the verification fail' );

	// Report saved, not autoloaded, JSON-encodable, with a text version.
	$report = get_option( Engine::REPORT );
	devorba_assert( is_array( $report ) && isset( $report['steps']['verify'], $report['text'] ), 'report saved with steps and text' );
	devorba_assert( in_array( devorba_impf_autoload( Engine::REPORT ), array( 'no', 'off' ), true ), 'the report is not autoloaded' );
	devorba_assert( false !== wp_json_encode( $report ), 'the report encodes as JSON' );
	devorba_assert( false !== strpos( $report['text'], '/gone-page' ) && false !== strpos( $report['text'], 'post_post' ), 'the text report lists counts and problems' );
	devorba_assert_eq( get_option( Verify::QUEUE ), false, 'the URL queue is removed at the end' );
	devorba_assert_eq( get_option( Verify::COMPARE ), false, 'the compare list is removed at the end' );
}

function test_verify_extra_urls_do_not_fail() {
	devorba_impf_steps();
	devorba_impf_site();
	$home = untrailingslashit( (string) get_option( 'home' ) );
	$seen = array();
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) use ( $home ) {
			if ( false !== strpos( $url, '/wp-sitemap.xml' ) ) {
				return array( 200, '<urlset><url><loc>' . $home . '/impf-post-ro/</loc></url><url><loc>' . $home . '/brand-new/</loc></url></urlset>' );
			}
			return 200;
		}
	);
	try {
		$engine = new Engine();
		$engine->start( array( 'compare_urls' => array( '/impf-post-ro/' ) ) );
		$v = devorba_impf_finish( $engine )['report']['verify'];
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $v['compare']['extra'], array( '/brand-new' ), 'extra URLs are reported' );
	devorba_assert( $v['ok'], 'but do not fail the verification' );
}

function test_verify_all_ok_and_time_boxed_batches() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	$engine = new Engine();
	try {
		$engine->start( array( 'batch' => 2 ) );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$v = $state['report']['verify'];
	devorba_assert( $v['ok'], 'a clean import verifies' );
	devorba_assert_eq( $v['compare'], null, 'no compare list, no comparison' );
	devorba_assert_eq( $v['urls']['ro']['checked'] + $v['urls']['en']['checked'], 6, 'both languages sampled' );
	devorba_assert_eq( count( $seen ), 6, 'no sitemap fetched without a compare list' );
}

function test_refuses_after_migration() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen   = array();
	$http   = devorba_impf_http( $seen );
	$engine = new Engine();
	try {
		$engine->start( array() );
		devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$migrated = get_option( Checks::MIGRATED_OPTION );
	devorba_assert( is_numeric( $migrated ) && abs( (int) $migrated - time() ) < 60, 'devorba_migrated_at is set to now' );
	devorba_assert_eq( devorba_impf_reason( static function () { ( new Engine() )->start( array() ); } ), 'migrated', 'a new start is refused' );
	devorba_assert( Checks::has_blocking( Checks::run() ), 'the checks block on a migrated site' );
	devorba_assert( ! Checks::has_blocking( Checks::run( array( 'reset' => true ) ) ), 'unless the caller resets' );
	devorba_assert_eq( devorba_impf_reason( array( $engine, 'cancel' ) ), 'finished', 'a finished import cannot be cancelled' );
	$r = ( new ImportCommand() )->run_import( array() );
	devorba_assert_eq( $r['exit'], 1, 'the CLI refuses on a migrated site' );
	devorba_assert( (bool) get_option( Checks::MIGRATED_OPTION ), 'the refusal changed nothing' );
}

function test_reset_allows_reimport() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array() );
		devorba_impf_finish( $engine );
		$links = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() );
		devorba_assert_eq( devorba_impf_reason( static function () { ( new Engine() )->reset( false ); } ), 'confirm', 'reset needs the confirmation' );
		( new Engine() )->reset( true );
		devorba_assert_eq( get_option( Checks::MIGRATED_OPTION ), false, 'reset clears the migration marker' );
		devorba_assert_eq( get_option( Engine::REPORT ), false, 'reset clears the old report' );
		devorba_assert_eq( ( new Engine() )->state()['step'], '', 'reset clears the state' );
		$engine = new Engine();
		$engine->start( array() );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert( $state['done'], 'the import runs again after a reset' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ), $links, 'no duplicate links after a re-import' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::strings_table() . " WHERE domain = 'theme'" ), 2, 'no duplicate strings after a re-import' );
	devorba_assert( (bool) get_option( Checks::MIGRATED_OPTION ), 'migrated again' );
}

function test_cancel_restores_snapshot_keeps_wpml() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	for ( $i = 0; $i < 5; $i++ ) {
		Seed::string( 'theme', 'more' . $i, 'Mai ' . $i, array( 'en' => 'More ' . $i ) );
	}
	devorba_test_langs( array( 'ro', 'ru' ) );
	$before = get_option( 'devorba_settings' );
	$wpml   = devorba_impf_wpml_checksum();
	$engine = new Engine();
	$engine->start( array( 'batch' => 2, 'maintenance' => 1, 'compare_urls' => array( '/a/' ) ) );
	for ( $i = 0; $i < 100 && 'strings' !== $engine->state()['step']; $i++ ) {
		$engine->run_batch();
	}
	$engine->run_batch();
	$state = $engine->state();
	devorba_assert_eq( $state['step'], 'strings', 'cancelled during the strings step' );
	devorba_assert( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::strings_table() ) > 0, 'some strings were imported' );
	devorba_assert( Maintenance::active(), 'maintenance on during the import' );

	$engine->cancel();
	devorba_assert_eq( get_option( 'devorba_settings' ), $before, 'settings restored from the snapshot' );
	devorba_assert_eq( \DeVorba\Core\Settings::get()['languages'], array( 'ro', 'ru' ), 'the restored settings are served' );
	foreach ( array( Installer::table(), Installer::import_log_table(), Store::translations_table() ) as $table ) {
		devorba_assert_eq( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), 0, "{$table} emptied" );
	}
	// Only what registration puts back from the current option values is left: the site strings,
	// plus the declared admin texts that have a value (WooCommerce's). Compared with a fresh
	// registration, so an imported string left behind still fails.
	$others = static function () use ( $wpdb ): array {
		return $wpdb->get_col( $wpdb->prepare( 'SELECT CONCAT( domain, \'|\', name ) FROM ' . Store::strings_table() . ' WHERE domain NOT IN ( %s, %s ) ORDER BY 1', \DeVorba\Strings\Options::SITE_DOMAIN, \DeVorba\Strings\Widgets::DOMAIN ) );
	};
	$left = $others();
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Store::strings_table() . ' WHERE domain NOT IN ( %s, %s )', \DeVorba\Strings\Options::SITE_DOMAIN, \DeVorba\Strings\Widgets::DOMAIN ) );
	\DeVorba\Strings\Options::register_all();
	devorba_assert_eq( $left, $others(), 'the imported strings are removed (only the site strings and declared options are registered again)' );
	devorba_assert_eq( devorba_impf_wpml_checksum(), $wpml, 'WPML data untouched' );
	devorba_assert( ! Maintenance::active(), 'cancel turns maintenance off' );
	devorba_assert_eq( array( $engine->state()['step'], get_option( Engine::SNAPSHOT ), get_option( Verify::COMPARE ) ), array( '', false, false ), 'state, snapshot and compare list removed' );
	devorba_assert_eq( get_option( Checks::MIGRATED_OPTION ), false, 'a cancelled import is not a migration' );
}

/**
 * 0.9.1 review: the settings step writes WPLANG (a core option): a cancel puts back what was there,
 * an empty value, no option at all, or a language already set. Returns the WPLANG rows after the
 * cancel (get_var() would read '' as null) and the value the import had set.
 */
function devorba_impf_cancel_site_language( callable $before ): array {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$before();
	$engine = new Engine();
	$engine->start( array( 'batch' => 2 ) );
	for ( $i = 0; $i < 100 && 'settings' === $engine->state()['step']; $i++ ) {
		$engine->run_batch();
	}
	$set = get_option( 'WPLANG' );
	$engine->cancel();
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	wp_cache_delete( 'WPLANG', 'options' );
	$rows = $wpdb->get_results( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'WPLANG'", ARRAY_A );
	return array( array_column( (array) $rows, 'option_value' ), $set );
}

function test_cancel_restores_an_empty_site_language() {
	list( $rows, $set ) = devorba_impf_cancel_site_language(
		static function () {
			update_option( 'WPLANG', '' );
		}
	);
	devorba_assert_eq( $set, 'ro_RO', 'setup: the import set the site language' );
	devorba_assert_eq( $rows, array( '' ), 'empty before: empty again after the cancel' );
}

function test_cancel_removes_a_site_language_that_was_absent() {
	list( $rows, $set ) = devorba_impf_cancel_site_language(
		static function () {
			delete_option( 'WPLANG' );
		}
	);
	devorba_assert_eq( $set, 'ro_RO', 'setup: the import set the site language' );
	devorba_assert_eq( $rows, array(), 'absent before: no WPLANG option after the cancel' );
}

function test_cancel_keeps_a_site_language_set_before() {
	list( $rows, $set ) = devorba_impf_cancel_site_language(
		static function () {
			$keep = static function ( $value, $option = '', $original = null ) {
				return $original;
			};
			add_filter( 'sanitize_option_WPLANG', $keep, 10, 3 );
			update_option( 'WPLANG', 'de_DE' );
			remove_filter( 'sanitize_option_WPLANG', $keep, 10 );
		}
	);
	devorba_assert_eq( array( $set, $rows ), array( 'de_DE', array( 'de_DE' ) ), 'a language set before: untouched by the import and the cancel' );
}

function test_cancel_rechecks_state_under_lock() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$engine = new Engine();
	$engine->start( array() );
	$engine->state(); // Cached: in progress.
	// Another process finishes the import meanwhile (written past this process's cache).
	$done         = $engine->state();
	$done['step'] = Engine::DONE;
	$done['done'] = true;
	$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $done ) ), array( 'option_name' => Engine::STATE ) );
	$snapshot = get_option( Engine::SNAPSHOT );
	devorba_assert_eq( devorba_impf_reason( array( $engine, 'cancel' ) ), 'finished', 'cancel re-reads the state under the lock and refuses a finished import' );
	devorba_assert_eq( get_option( Engine::SNAPSHOT ), $snapshot, 'nothing was restored' );
	devorba_assert_eq( get_transient( Engine::LOCK ), false, 'the lock is released' );
}

function test_lock_expired_row_deleted_only_if_still_expired() {
	global $wpdb;
	Seed::site();
	$lock    = '_transient_' . Engine::LOCK;
	$timeout = '_transient_timeout_' . Engine::LOCK;

	// An expired lock is taken over.
	set_transient( Engine::LOCK, 'crashed', 300 );
	$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() - 10 ) ), array( 'option_name' => $timeout ) );
	wp_cache_flush();
	( new Engine() )->start( array() );
	devorba_assert_eq( get_transient( Engine::LOCK ), false, 'an expired lock does not block' );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", Engine::STATE ) );
	wp_cache_flush();

	// Race: the lock expired, but another process renews it just before this one purges it.
	set_transient( Engine::LOCK, 'crashed', 300 );
	$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() - 10 ) ), array( 'option_name' => $timeout ) );
	wp_cache_flush();
	$fired = false;
	$race  = static function ( $sql ) use ( &$fired, $lock, $timeout ) {
		global $wpdb;
		if ( ! $fired && preg_match( '/^\s*DELETE\b/i', $sql ) && false !== strpos( $sql, $lock ) ) {
			$fired = true;
			// The other process: deletes the expired lock and takes it with a fresh timeout.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", 'other-process', $lock ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", (string) ( time() + 300 ), $timeout ) );
		}
		return $sql;
	};
	add_filter( 'query', $race );
	try {
		$reason = devorba_impf_reason( static function () { ( new Engine() )->start( array() ); } );
	} finally {
		remove_filter( 'query', $race );
	}
	devorba_assert( $fired, 'the purge ran' );
	devorba_assert_eq( $reason, 'locked', 'a lock renewed by another process is not deleted' );
	wp_cache_flush();
	devorba_assert_eq( get_transient( Engine::LOCK ), 'other-process', 'the other process keeps its lock' );
	delete_transient( Engine::LOCK );

	// A live lock blocks; this process never deletes a lock it does not hold.
	set_transient( Engine::LOCK, 'live', 300 );
	devorba_assert_eq( devorba_impf_reason( static function () { ( new Engine() )->start( array() ); } ), 'locked', 'a live lock blocks' );
	devorba_assert_eq( get_transient( Engine::LOCK ), 'live', 'the live lock is kept' );
	delete_transient( Engine::LOCK );
}

function test_maintenance_503_and_auto_off() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		// Off unless asked for.
		( new Engine() )->start( array( 'maintenance' => 0 ) );
		devorba_assert( ! Maintenance::active(), 'no maintenance unless asked' );
		( new Engine() )->cancel();

		$engine = new Engine();
		$engine->start( array( 'maintenance' => 1 ) );
		devorba_assert( Maintenance::active(), 'maintenance on at start' );
		devorba_assert_eq( has_action( 'template_redirect', array( Maintenance::class, 'maybe_block' ) ), 0, 'checked on template_redirect, priority 0' );

		// A visitor gets 503 + Retry-After; the response is a minimal page.
		wp_set_current_user( 0 );
		$r = Maintenance::response();
		devorba_assert_eq( array( $r['status'] ?? null, $r['headers']['Retry-After'] ?? null ), array( 503, '300' ), 'visitors get 503 with Retry-After: 300' );
		devorba_assert( '' !== $r['message'], 'with a message' );
		$died    = null;
		$handler = static function () use ( &$died ) {
			return static function ( $message, $title, $args ) use ( &$died ) {
				$died = array( $message, $args['response'] ?? 0 );
				throw new \RuntimeException( 'died' );
			};
		};
		add_filter( 'wp_die_handler', $handler );
		try {
			Maintenance::maybe_block();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		} finally {
			remove_filter( 'wp_die_handler', $handler );
		}
		devorba_assert_eq( $died[1] ?? null, 503, 'maybe_block stops the request with 503' );

		// An administrator sees the site.
		$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];
		wp_set_current_user( $admin );
		devorba_assert_eq( Maintenance::response(), null, 'administrators pass' );
		wp_set_current_user( 0 );

		// No header lets a visitor through.
		$_SERVER['HTTP_X_DEVORBA_VERIFY'] = 'anything';
		devorba_assert( null !== Maintenance::response(), 'a request header does not bypass maintenance' );
		unset( $_SERVER['HTTP_X_DEVORBA_VERIFY'] );

		// Auto-off after two hours without engine activity.
		$state            = get_option( Engine::STATE );
		$state['updated'] = time() - 2 * HOUR_IN_SECONDS - 5;
		update_option( Engine::STATE, $state, false );
		update_option( Maintenance::OPTION, time() - 3 * HOUR_IN_SECONDS, true );
		devorba_assert_eq( Maintenance::response(), null, 'stale maintenance is not served' );
		devorba_assert( ! Maintenance::active(), 'and is turned off' );

		// A successful batch turns it back on; a failing step turns it off.
		$engine->run_batch();
		devorba_assert( Maintenance::active(), 'a batch of a maintenance import turns it back on' );
		Engine::register_step(
			'translations',
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);
		devorba_assert_eq( devorba_impf_reason( array( $engine, 'run_batch' ) ), 'step_failed', 'the step fails' );
		devorba_assert( ! Maintenance::active(), 'a failure turns maintenance off' );

		// The data steps keep it on; it goes off when the verify step starts (URL checks can be
		// long, the data is in place) and a verify batch does not turn it back on.
		devorba_impf_steps();
		$engine->run_batch();
		devorba_assert( Maintenance::active(), 'resumed with maintenance' );
		for ( $i = 0; $i < 100 && 'verify' !== $engine->state()['step']; $i++ ) {
			devorba_assert( Maintenance::active(), 'on during ' . $engine->state()['step'] );
			$engine->run_batch();
		}
		devorba_assert_eq( $engine->state()['step'], 'verify', 'reached verify' );
		devorba_assert( ! Maintenance::active(), 'off as soon as the verify step starts' );
		$state = $engine->run_batch();
		devorba_assert( empty( $state['done'] ) && ! Maintenance::active(), 'a verify batch keeps it off' );
		devorba_impf_finish( $engine );
		devorba_assert( ! Maintenance::active(), 'off at the end' );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		devorba_impf_steps();
	}
}

function test_finish_flushes_rules_and_caches() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	update_option( 'rewrite_rules', array( 'stale/?$' => 'index.php' ) );
	update_option( 'category_children', array( 999991 => array( 999992 ) ) );
	$version = Store::version();
	try {
		$engine = new Engine();
		$engine->start( array() );
		devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$rules = get_option( 'rewrite_rules' );
	devorba_assert( ! is_array( $rules ) || ! isset( $rules['stale/?$'] ), 'the rewrite rules were regenerated' );
	devorba_assert( ! isset( ( (array) get_option( 'category_children', array() ) )[999991] ), 'the stored category hierarchy was cleared' );
	devorba_assert( Store::version() !== $version, 'the strings cache version moved' );
	devorba_assert_eq( Store::map( 'en' )['theme']['']['hello'] ?? null, 'Hello', 'imported strings are served' );
}

function test_cli_full_import_on_seed() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$file = wp_tempnam( 'devorba-urls' );
	file_put_contents( $file, "# captured\nhttps://live.example/impf-post-ro/\n\nhttp://live.example/impf-page-ro\n" );
	$seen      = array();
	$http      = devorba_impf_http( $seen );
	$confirmed = 0;
	$progress  = array();
	try {
		$cmd = new ImportCommand();
		$r   = $cmd->run_import(
			array(
				'batch'        => '1',
				'compare-urls' => $file,
			),
			array(
				'confirm'  => static function () use ( &$confirmed ) {
					$confirmed++;
				},
				'progress' => static function ( array $state ) use ( &$progress ) {
					$progress[] = $state['step'];
				},
			)
		);
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		unlink( $file );
	}
	devorba_assert_eq( $r['exit'], 0, 'the full import exits 0' );
	devorba_assert_eq( $confirmed, 1, 'the confirmation is asked once, after the checks' );
	devorba_assert_eq( end( $progress ), 'done', 'progress reported until done' );
	devorba_assert( count( $progress ) > 6, 'one progress call per batch (batch=1)' );
	devorba_assert_eq( $r['report']['steps']['verify']['compare']['ok'], 2, 'the compare file was used' );
	devorba_assert( (bool) get_option( Checks::MIGRATED_OPTION ), 'migrated' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ), 7, 'links imported' );
	devorba_assert( ! Maintenance::active(), 'maintenance off at the end' );
	$rules = (array) get_option( 'rewrite_rules' );
	devorba_assert( (bool) preg_grep( '/^\(?en/', array_keys( $rules ) ), 'rewrite rules have the language prefixes' );

	// Again: refused (migrated); --reset re-imports.
	devorba_assert_eq( $cmd->run_import( array() )['exit'], 1, 'a second import is refused' );
	$http = devorba_impf_http( $seen );
	try {
		$r = $cmd->run_import( array( 'reset' => true, 'no-maintenance' => true ) );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $r['exit'], 0, '--reset re-imports' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ), 7, 'no duplicates after --reset' );

	// A missing compare file fails before anything is written.
	( new Engine() )->reset( true );
	$r = $cmd->run_import( array( 'compare-urls' => '/nonexistent/devorba.txt' ) );
	devorba_assert_eq( array( $r['exit'], ( new Engine() )->state()['step'] ), array( 1, '' ), 'an unreadable compare file fails before the start' );

	// Verification problems: finished, exit 2.
	$http = devorba_impf_http(
		$seen,
		static function () {
			return 404;
		}
	);
	try {
		$r = $cmd->run_import( array() );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( array( $r['exit'], (bool) get_option( Checks::MIGRATED_OPTION ) ), array( 2, true ), 'verification problems exit 2, the import is finished' );

	// The real command in a fresh process: the committed test site has no WPML data.
	$wp  = 'wp --path=' . escapeshellarg( rtrim( ABSPATH, '/' ) );
	$out = array();
	exec( $wp . ' devorba import-wpml --yes 2>&1; echo "EXIT=$?"', $out );
	$out = implode( "\n", $out );
	devorba_assert( false !== strpos( $out, 'EXIT=1' ), 'the import exits non-zero when a check blocks' );
	devorba_assert( ! preg_match( '/(Fatal error|Warning|Notice|Deprecated): .* on line \d+/', $out ), 'no PHP errors' );
	$out = array();
	exec( $wp . ' devorba capture-urls 2>&1; echo "EXIT=$?"', $out );
	devorba_assert( false !== strpos( implode( "\n", $out ), 'EXIT=1' ), 'capture-urls needs --file' );
}

function test_capture_urls_from_sitemap() {
	$seen = array();
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) {
			switch ( $url ) {
				case 'https://src.example/wp-sitemap.xml':
					return 404;
				case 'https://src.example/sitemap_index.xml':
					return array( 200, '<?xml version="1.0"?><sitemapindex><sitemap><loc>https://src.example/post-sitemap.xml</loc></sitemap><sitemap><loc><![CDATA[https://src.example/page-sitemap.xml]]></loc></sitemap><sitemap><loc>https://evil.example/s.xml</loc></sitemap><sitemap><loc>https://src.example/sitemap_index.xml</loc></sitemap></sitemapindex>' );
				case 'https://src.example/post-sitemap.xml':
					return array( 200, '<urlset><url><loc>https://src.example/a/</loc></url><url><loc>https://src.example/en/a/?x=1&amp;y=2</loc></url><url><loc>https://other.example/z/</loc></url></urlset>' );
				case 'https://src.example/page-sitemap.xml':
					return array( 200, '<urlset><url><loc>https://src.example/a/</loc></url><url><loc>https://src.example/ru/%D0%B4/</loc></url></urlset>' );
			}
			return 500;
		}
	);
	try {
		$r     = Verify::capture( 'https://src.example/' );
		$small = Verify::capture( 'https://src.example', array( 'max' => 2 ) );
		$file  = wp_tempnam( 'devorba-capture' );
		$cli   = ( new ImportCommand() )->run_capture( array( 'file' => $file, 'from' => 'https://src.example' ) );
		$lines = file( $file, FILE_IGNORE_NEW_LINES );
		unlink( $file );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $r['urls'], array( 'https://src.example/a/', 'https://src.example/en/a/?x=1&y=2', 'https://src.example/ru/%D0%B4/' ), 'unique same-host URLs from every sitemap of the index' );
	devorba_assert( $r['complete'], 'complete' );
	foreach ( $seen as $req ) {
		devorba_assert( false === strpos( $req[0], 'evil.example' ), 'sitemaps on other hosts are never fetched' );
		devorba_assert_eq( $req[1]['timeout'], 10, 'timeout 10 s' );
	}
	devorba_assert_eq( array( count( $small['urls'] ), $small['complete'] ), array( 2, false ), 'max URLs respected and reported' );
	devorba_assert_eq( array( $cli['exit'], $lines ), array( 0, array_merge( array( '# home: https://src.example' ), $r['urls'] ) ), 'the command writes the source home, then one URL per line' );

	devorba_assert_eq( Verify::normalize_url( 'HTTP://Live.Example/En/Despre/#top' ), '/En/Despre', 'host, scheme, fragment and trailing slash ignored' );
	devorba_assert_eq( Verify::normalize_url( 'https://x.example' ), '/', 'the home is /' );
	devorba_assert_eq( Verify::normalize_url( '/ru/%d0%b4/?b=1' ), '/ru/%D0%B4?b=1', 'percent-encoding normalised (ASCII key), query kept' );
	devorba_assert_eq( Verify::normalize_url( '/ru/д/?b=1' ), '/ru/%D0%B4?b=1', 'the raw form gives the same key' );
	devorba_assert_eq( Verify::normalize_url( 'not a url at all' ), '', 'garbage is dropped' );

	$none = array();
	$http = devorba_impf_http(
		$none,
		static function () {
			return 404;
		}
	);
	try {
		$r = Verify::capture( 'https://src.example' );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( array( $r['urls'], $r['complete'] ), array( array(), false ), 'no sitemap: nothing captured, reported incomplete' );
}

/**
 * 0.9.1 (F4): a pilot's sitemap plugin answered the sitemap index for every sub-sitemap, and
 * capture-urls wrote "0 URLs" as a success. No URL, or only indexes: a clear warning, exit 1.
 */
function test_capture_urls_warns_on_an_empty_or_broken_sitemap() {
	$seen  = array();
	$index = '<sitemapindex><sitemap><loc>https://src.example/post-sitemap.xml</loc></sitemap><sitemap><loc>https://src.example/page-sitemap.xml</loc></sitemap></sitemapindex>';
	$http  = devorba_impf_http(
		$seen,
		static function ( string $url ) use ( $index ) {
			// Every sitemap URL answers the index itself.
			return false !== strpos( $url, 'sitemap' ) && false === strpos( $url, 'wp-sitemap' ) ? array( 200, $index ) : 404;
		}
	);
	$file = wp_tempnam( 'devorba-capture' );
	try {
		$r   = Verify::capture( 'https://src.example' );
		$cli = ( new ImportCommand() )->run_capture( array( 'file' => $file, 'from' => 'https://src.example' ) );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$written = (string) file_get_contents( $file );
	unlink( $file );
	devorba_assert_eq( array( $r['urls'], $r['indexes_only'] ), array( array(), true ), 'no URL, every sitemap was an index' );
	devorba_assert_eq( $cli['exit'], 1, 'exit 1' );
	devorba_assert( false !== strpos( $cli['message'], 'every sitemap answered a sitemap index' ) && false !== strpos( $cli['message'], 'from-db' ), 'the message says what happened and what to do: ' . $cli['message'] );
	devorba_assert_eq( $written, '', 'no list written' );

	$seen = array();
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) {
			return 'https://src.example/wp-sitemap.xml' === $url ? array( 200, '<urlset></urlset>' ) : 404;
		}
	);
	$file = wp_tempnam( 'devorba-capture' );
	try {
		$cli = ( new ImportCommand() )->run_capture( array( 'file' => $file, 'from' => 'https://src.example' ) );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	unlink( $file );
	devorba_assert_eq( $cli['exit'], 1, 'an empty sitemap: exit 1' );
	devorba_assert( false !== strpos( $cli['message'], 'no URL' ) && false !== strpos( $cli['message'], 'from-db' ), 'with a warning: ' . $cli['message'] );
}

/**
 * 0.9.1 (F4): --from-db builds the list from the database on the copy where WPML still runs: the
 * home of every active language, its published posts of the viewable types and its terms with
 * posts of the viewable taxonomies (the languages WPML gives them), read-only. The URLs come from
 * a resolver (WPML's own permalink functions on a real site; a stub here).
 */
function test_capture_urls_from_the_database() {
	Seed::site( array( 'ro', 'en', 'ru' ) );
	$page_ro  = (int) wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Db ro', 'post_status' => 'publish' ) );
	$page_en  = (int) wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Db en', 'post_status' => 'publish' ) );
	$draft    = (int) wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Db draft', 'post_status' => 'draft' ) );
	$locked   = (int) wp_insert_post( array( 'post_title' => 'Db locked', 'post_status' => 'publish', 'post_password' => 'x' ) );
	$post_ru  = (int) wp_insert_post( array( 'post_title' => 'Db ru', 'post_status' => 'publish' ) );
	$post_fr  = (int) wp_insert_post( array( 'post_title' => 'Db fr', 'post_status' => 'publish' ) );
	$media    = (int) wp_insert_post( array( 'post_type' => 'attachment', 'post_title' => 'Db media', 'post_status' => 'inherit' ) );
	$nav      = (int) wp_insert_post( array( 'post_type' => 'nav_menu_item', 'post_title' => 'Db nav', 'post_status' => 'publish' ) );
	$term     = wp_insert_term( 'Db cat', 'category' );
	$empty    = wp_insert_term( 'Db empty', 'category' );
	// A plugin's public post type that WPML does not translate (no icl_translations rows).
	register_post_type( 'devorba_quiz', array( 'public' => true ) );
	register_post_type( 'devorba_hidden', array( 'public' => false ) );
	$quiz     = (int) wp_insert_post( array( 'post_type' => 'devorba_quiz', 'post_title' => 'Db quiz', 'post_status' => 'publish' ) );
	$quiz_d   = (int) wp_insert_post( array( 'post_type' => 'devorba_quiz', 'post_title' => 'Db quiz draft', 'post_status' => 'draft' ) );
	$hidden   = (int) wp_insert_post( array( 'post_type' => 'devorba_hidden', 'post_title' => 'Db hidden', 'post_status' => 'publish' ) );
	$home     = untrailingslashit( (string) get_option( 'home' ) );
	wp_set_post_categories( $post_ru, array( (int) $term['term_id'] ) );
	Seed::group( 'post_page', array( 'ro' => $page_ro, 'en' => $page_en ) );
	Seed::group( 'post_page', array( 'ro' => $draft ) );
	Seed::group( 'post_post', array( 'ro' => $locked ) );
	Seed::group( 'post_post', array( 'ru' => $post_ru ) );
	Seed::group( 'post_post', array( 'fr' => $post_fr ) );
	Seed::group( 'post_attachment', array( 'ro' => $media ) );
	Seed::group( 'post_nav_menu_item', array( 'ro' => $nav ) );
	Seed::group( 'tax_category', array( 'ru' => (int) $term['term_taxonomy_id'] ) );
	Seed::group( 'tax_category', array( 'ro' => (int) $empty['term_taxonomy_id'] ) );

	$switched = array();
	$spy      = static function ( $lang = null ) use ( &$switched ) {
		$switched[] = $lang;
	};
	add_action( 'wpml_switch_language', $spy, 1 );
	try {
		$urls = \DeVorba\Import\DbUrls::build(
			static function ( string $kind, int $id, string $lang, string $taxonomy = '' ): string {
				return 'https://src.example/' . $lang . '/' . $kind . '-' . $id . ( '' === $taxonomy ? '' : '-' . $taxonomy ) . '/';
			}
		);
	} finally {
		remove_action( 'wpml_switch_language', $spy, 1 );
		unregister_post_type( 'devorba_quiz' );
		unregister_post_type( 'devorba_hidden' );
	}
	// Posts and terms the test database had before this test (no icl_translations rows) are left out
	// here, and so are the archives (test_capture_urls_from_the_database_lists_archives_and_untranslated_terms).
	$urls = array_values(
		array_filter(
			$urls,
			static function ( string $url ) use ( $page_ro, $term, $empty ): bool {
				if ( preg_match( '#/(archive|author)-#', $url ) ) {
					return false;
				}
				if ( preg_match( '#/term-(\d+)-#', $url, $m ) ) {
					return in_array( (int) $m[1], array( (int) $term['term_id'], (int) $empty['term_id'] ), true );
				}
				return ! preg_match( '#/post-(\d+)/$#', $url, $m ) || (int) $m[1] >= $page_ro;
			}
		)
	);
	devorba_assert_eq(
		$urls,
		array(
			'https://src.example/ro/home-0/',
			$home . '/',
			'https://src.example/ro/post-' . $page_ro . '/',
			'https://src.example/ro/term-' . $empty['term_id'] . '-category/',
			'https://src.example/en/home-0/',
			$home . '/en/',
			'https://src.example/en/post-' . $page_en . '/',
			'https://src.example/ru/home-0/',
			$home . '/ru/',
			'https://src.example/ru/post-' . $post_ru . '/',
			'https://src.example/ru/term-' . $term['term_id'] . '-category/',
			'https://src.example/ro/post-' . $quiz . '/',
		),
		'per active language: its home (WPML link and /{lang}/), its published posts, its terms (empty ones too); then the published posts WPML does not translate, in the default language; no draft, password, attachment, menu item or private post type'
	);
	devorba_assert( ! in_array( 'https://src.example/ro/post-' . $quiz_d . '/', $urls, true ) && ! in_array( 'https://src.example/ro/post-' . $hidden . '/', $urls, true ), 'no draft or non-public untranslated post' );
	devorba_assert_eq( $switched, array( 'ro', 'en', 'ru', 'ro', null ), 'WPML switched to each language, to the default one for untranslated posts, then back' );

	// Posts and terms are read in chunks (by ID, LIMIT), never all at once.
	$reads = array();
	$spy   = static function ( $sql ) use ( &$reads ) {
		if ( false !== strpos( (string) $sql, 'icl_translations' ) && preg_match( '/JOIN \S+(posts|term_taxonomy) /', (string) $sql, $m ) ) {
			$reads[] = array( $m[1], (bool) preg_match( '/ > \d+ ORDER BY \S+ LIMIT \d+$/', trim( (string) $sql ) ) );
		}
		return $sql;
	};
	add_filter( 'query', $spy );
	try {
		\DeVorba\Import\DbUrls::build( static function () { return ''; } );
	} finally {
		remove_filter( 'query', $spy );
	}
	devorba_assert( in_array( 'term_taxonomy', array_column( $reads, 0 ), true ) && in_array( 'posts', array_column( $reads, 0 ), true ), 'setup: posts and terms read' );
	devorba_assert_eq( array_unique( array_column( $reads, 1 ) ), array( true ), 'every read is a chunk after a cursor' );
	devorba_assert_eq( count( preg_grep( '#^https://src\.example/#', \DeVorba\Import\DbUrls::build( static function () { return 'https://src.example/same/'; } ) ) ), 1, 'duplicates are written once' );
	$slash = \DeVorba\Import\DbUrls::build(
		static function ( string $kind, int $id, string $lang ) use ( $home ): string {
			if ( 'home' === $kind ) {
				return 'ro' === $lang ? $home : $home . '/' . $lang;
			}
			return '';
		}
	);
	devorba_assert_eq( $slash, array( $home . '/', $home . '/en', $home . '/ru' ), 'a home with and without its trailing slash is listed once' );

	$file = wp_tempnam( 'devorba-capture' );
	$cli  = ( new ImportCommand() )->run_capture( array( 'file' => $file, 'from-db' => true ) );
	unlink( $file );
	devorba_assert_eq( $cli['exit'], 1, 'without WPML active: exit 1' );
	devorba_assert( false !== strpos( $cli['message'], 'WPML is active' ), 'it says --from-db needs WPML running: ' . $cli['message'] );

	// As on a copy where WPML runs: the list is written like the sitemap capture's.
	\DeVorba\Import\DbUrls::$running_override = true;
	$file = wp_tempnam( 'devorba-capture' );
	try {
		$cli = ( new ImportCommand() )->run_capture( array( 'file' => $file, 'from-db' => true ) );
	} finally {
		\DeVorba\Import\DbUrls::$running_override = null;
	}
	$lines = file( $file, FILE_IGNORE_NEW_LINES );
	unlink( $file );
	devorba_assert_eq( $cli['exit'], 0, 'with WPML running: exit 0' );
	devorba_assert_eq( $lines[0], '# home: ' . untrailingslashit( (string) get_option( 'home' ) ), 'the home line first' );
	devorba_assert( count( $lines ) - 1 === $cli['count'] && $cli['count'] >= 4, 'then the URLs (' . $cli['count'] . ')' );
	devorba_assert( false !== strpos( $cli['message'], 'from the database' ), 'the message says where they come from: ' . $cli['message'] );
}

/**
 * 0.9.1 review: `wp devorba capture-urls --from-db` can never read the URLs (DeVorbaWP never runs
 * next to WPML): it prints the script command to run on the copy where WPML runs, exit 1, and never
 * builds a list.
 */
function test_cli_capture_from_db_prints_the_script_command() {
	$file = wp_tempnam( 'devorba-capture' );
	$out  = array();
	exec( 'wp --path=' . escapeshellarg( rtrim( ABSPATH, '/' ) ) . ' devorba capture-urls --file=' . escapeshellarg( $file ) . ' --from-db 2>&1; echo "EXIT=$?"', $out );
	$written = (string) file_get_contents( $file );
	unlink( $file );
	$out = implode( "\n", $out );
	devorba_assert( false !== strpos( $out, 'EXIT=1' ), 'exit 1: ' . $out );
	devorba_assert( false !== strpos( $out, 'wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php ' . $file . ' from-db' ), 'the exact script command, with the file: ' . $out );
	devorba_assert_eq( $written, '', 'nothing written' );
}

/**
 * 0.8.2 pilot: DeVorbaWP refuses to activate next to WPML, so `wp devorba capture-urls` was not
 * there on the copy before the switch. includes/cli/capture-urls.php does the same with
 * `wp eval-file`, without the plugin being active (here: --skip-plugins=devorbawp), and writes the
 * same file.
 */
function test_capture_urls_script_runs_without_the_plugin_active() {
	$script = DEVORBA_PATH . 'includes/cli/capture-urls.php';
	$boot   = wp_tempnam( 'devorba-boot' ) . '.php';
	$file   = wp_tempnam( 'devorba-capture' );
	// The sitemap of https://src.example, answered before WordPress loads (no network).
	file_put_contents(
		$boot,
		'<?php $GLOBALS["wp_filter"]["pre_http_request"][10][] = array( "accepted_args" => 3, "function" => static function ( $pre, $args, $url ) {'
		. ' $ok = "https://src.example/wp-sitemap.xml" === $url;'
		. ' return array( "headers" => array(), "cookies" => array(), "filename" => null, "response" => array( "code" => $ok ? 200 : 404, "message" => "" ),'
		. ' "body" => $ok ? "<urlset><url><loc>https://src.example/a/</loc></url><url><loc>https://src.example/en/b/</loc></url></urlset>" : "" ); } );'
	);
	$wp  = 'wp --path=' . escapeshellarg( rtrim( ABSPATH, '/' ) ) . ' --skip-plugins=devorbawp --require=' . escapeshellarg( $boot );
	$out = array();
	exec( $wp . ' eval-file ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $file ) . ' https://src.example 2>&1; echo "EXIT=$?"', $out );
	$lines = file( $file, FILE_IGNORE_NEW_LINES );
	$status = array();
	exec( $wp . ' eval-file ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $file ) . ' https://src.example 1 status 2>&1; echo "EXIT=$?"', $status );
	$with_status = file( $file, FILE_IGNORE_NEW_LINES );
	$none  = array();
	exec( $wp . ' eval-file ' . escapeshellarg( $script ) . ' 2>&1; echo "EXIT=$?"', $none );
	$db = array();
	exec( $wp . ' eval-file ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $file ) . ' from-db 2>&1; echo "EXIT=$?"', $db );
	unlink( $boot );
	unlink( $file );
	$out  = implode( "\n", $out );
	$none = implode( "\n", $none );
	devorba_assert( false !== strpos( $out, 'EXIT=0' ) && false !== strpos( $out, 'Wrote 2 URLs' ), 'the script captures without the plugin: ' . $out );
	devorba_assert_eq( $lines, array( '# home: https://src.example', 'https://src.example/a/', 'https://src.example/en/b/' ), 'the same file as capture-urls' );
	devorba_assert_eq( $with_status, array( '# home: https://src.example', 'https://src.example/a/ 404' ), 'with "status": the status after each URL, the other arguments kept: ' . implode( "\n", $status ) );
	devorba_assert( false !== strpos( $none, 'EXIT=1' ) && false !== strpos( $none, 'capture-urls.php <file>' ), 'without a file: the usage, exit 1: ' . $none );
	$db = implode( "\n", $db );
	devorba_assert( false !== strpos( $db, 'EXIT=1' ) && false !== strpos( $db, 'WPML is active' ), 'from-db is passed on (here WPML is not active: refused, exit 1): ' . $db );
	devorba_assert( ! preg_match( '/(Fatal error|Warning|Notice|Deprecated): .* on line \d+/', $out . $none . $db ), 'no PHP errors' );
}

/**
 * A pilot migration (site in a sub folder): a WordPress in a sub folder serves its sitemap under that
 * folder, not at the root of the host.
 */
function test_capture_urls_of_a_site_in_a_sub_folder() {
	$seen = array();
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) {
			switch ( $url ) {
				case 'http://localhost:8888/site/sitemap_index.xml':
					return array( 200, '<sitemapindex><sitemap><loc>http://localhost:8888/site/page-sitemap.xml</loc></sitemap></sitemapindex>' );
				case 'http://localhost:8888/site/page-sitemap.xml':
					return array( 200, '<urlset><url><loc>http://localhost:8888/site/</loc></url><url><loc>http://localhost:8888/site/en/about/</loc></url></urlset>' );
			}
			return 404;
		}
	);
	try {
		$r     = Verify::capture( 'http://localhost:8888/site' );
		$slash = Verify::capture( 'http://localhost:8888/site/' );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $r['sitemap'], 'http://localhost:8888/site/sitemap_index.xml', 'the sitemap is looked up under the site folder' );
	devorba_assert_eq( $r['urls'], array( 'http://localhost:8888/site/', 'http://localhost:8888/site/en/about/' ), 'URLs of a sub folder site captured' );
	devorba_assert_eq( $slash['urls'], $r['urls'], 'trailing slash on --from makes no difference' );
}

function test_finish_failure_keeps_state_recoverable() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen  = array();
	$http  = devorba_impf_http( $seen );
	$boom  = static function () {
		throw new \RuntimeException( 'disk full' );
	};
	add_filter( 'pre_update_option_' . Engine::REPORT, $boom );
	try {
		$engine = new Engine();
		$engine->start( array( 'maintenance' => 1, 'compare_urls' => array( '/impf-post-ro/' ) ) );
		$reason = '';
		for ( $i = 0; $i < 100 && '' === $reason; $i++ ) {
			$reason = devorba_impf_reason( array( $engine, 'run_batch' ) );
		}
		devorba_assert_eq( $reason, 'finish_failed', 'a failing finish is reported' );
		$state = ( new Engine() )->state();
		devorba_assert_eq( array( $state['step'], $state['done'] ), array( 'verify', false ), 'the saved state is not done (recoverable)' );
		devorba_assert( false !== strpos( (string) end( $state['log'] ), 'disk full' ), 'the failure is logged' );
		devorba_assert( ! Maintenance::active(), 'maintenance is off' );
		devorba_assert_eq( get_option( Checks::MIGRATED_OPTION ), false, 'not marked migrated' );
		devorba_assert_eq( get_transient( Engine::LOCK ), false, 'the lock is released' );

		// The CLI reports it cleanly (exit 1), without a fatal.
		$r = ( new ImportCommand() )->run_import( array() );
		devorba_assert_eq( $r['exit'], 1, 'the CLI exits 1 when finishing fails' );
		devorba_assert( false !== strpos( $r['message'], 'disk full' ), 'with the reason' );

		remove_filter( 'pre_update_option_' . Engine::REPORT, $boom );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_update_option_' . Engine::REPORT, $boom );
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert( $state['done'] && (bool) get_option( Checks::MIGRATED_OPTION ), 'a resumed run finishes' );
	devorba_assert_eq( $state['report']['verify']['compare']['ok'] ?? null, 1, 'the compare list survived the failed finish' );
}

function test_cli_catches_any_error() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$r = ( new ImportCommand() )->run_import(
			array(),
			array(
				'progress' => static function () {
					throw new \LogicException( 'unexpected' );
				},
			)
		);
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $r['exit'], 1, 'any error exits 1' );
	devorba_assert( false !== strpos( $r['message'], 'unexpected' ), 'with its message' );
}

function test_cli_reset_after_checks_and_confirmations() {
	devorba_impf_steps();
	devorba_impf_site();
	update_option( Checks::MIGRATED_OPTION, 123 );
	update_option( Engine::REPORT, array( 'old' => 1 ), false );
	$cmd   = new ImportCommand();
	$asked = array();
	$hooks = array(
		'confirm_reset' => static function () use ( &$asked ) {
			$asked[] = 'reset:' . get_option( Checks::MIGRATED_OPTION );
		},
		'confirm'       => static function () use ( &$asked ) {
			$asked[] = 'backup:' . get_option( Checks::MIGRATED_OPTION );
		},
	);

	// A blocking check (other than "migrated"): nothing asked, nothing reset.
	update_option( 'icl_sitepress_version', '4.2.0' );
	$r = $cmd->run_import( array( 'reset' => true ), $hooks );
	devorba_assert_eq( array( $r['exit'], $asked, get_option( Checks::MIGRATED_OPTION ) ), array( 1, array(), 123 ), 'checks first: no question, no reset' );
	update_option( 'icl_sitepress_version', '4.8.1' );

	// The reset question declined (WP-CLI exits; here it throws): nothing reset.
	$decline = $hooks;
	$decline['confirm_reset'] = static function () {
		throw new \RuntimeException( 'declined' );
	};
	$r = $cmd->run_import( array( 'reset' => true ), $decline );
	devorba_assert_eq( array( $r['exit'], get_option( Checks::MIGRATED_OPTION ), get_option( Engine::REPORT ) ), array( 1, 123, array( 'old' => 1 ) ), 'a declined reset changes nothing' );

	// The backup question declined: nothing reset either.
	$decline                  = $hooks;
	$decline['confirm']       = static function () {
		throw new \RuntimeException( 'declined' );
	};
	$r = $cmd->run_import( array( 'reset' => true ), $decline );
	devorba_assert_eq( array( $r['exit'], get_option( Checks::MIGRATED_OPTION ) ), array( 1, 123 ), 'a declined backup confirmation changes nothing' );
	devorba_assert_eq( $asked, array( 'reset:123' ), 'the reset question comes before the backup one' );
	$asked = array();

	// Both given: reset just before the start.
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$r = $cmd->run_import( array( 'reset' => true ), $hooks );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $asked, array( 'reset:123', 'backup:123' ), 'both questions asked, in order, before the reset' );
	devorba_assert_eq( $r['exit'], 0, 'the re-import runs' );
	devorba_assert( (int) get_option( Checks::MIGRATED_OPTION ) > 123, 'migrated again, now' );
}

function test_lock_lone_expired_timeout_no_double_acquire() {
	global $wpdb;
	Seed::site();
	$lock    = '_transient_' . Engine::LOCK;
	$timeout = '_transient_timeout_' . Engine::LOCK;
	// A timeout row left alone by a crash, in the past; no lock row.
	$wpdb->insert( $wpdb->options, array( 'option_name' => $timeout, 'option_value' => (string) ( time() - 100 ), 'autoload' => 'no' ) );
	wp_cache_flush();
	// Right after this process inserts its lock row (its old timeout row still in the past),
	// another process tries to take the lock.
	$fired  = false;
	$second = null;
	$race   = static function ( $sql ) use ( &$fired, &$second, $lock ) {
		if ( ! $fired && 0 === strpos( ltrim( $sql ), 'SELECT option_value' ) && false !== strpos( $sql, "'" . $lock . "'" ) ) {
			$fired  = true;
			$second = devorba_impf_reason( static function () { ( new Engine() )->start( array() ); } );
		}
		return $sql;
	};
	add_filter( 'query', $race );
	try {
		$first = devorba_impf_reason( static function () { ( new Engine() )->start( array() ); } );
	} finally {
		remove_filter( 'query', $race );
	}
	devorba_assert( $fired, 'the race ran' );
	devorba_assert_eq( $second, 'locked', 'the other process does not purge a fresh lock row whose timeout row is old' );
	devorba_assert_eq( $first, '', 'this process keeps the lock it took' );
}

function test_capture_follows_same_host_redirects_only() {
	$seen = array();
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) {
			switch ( $url ) {
				case 'https://src.example/wp-sitemap.xml':
					return array( 301, '', array( 'location' => '/moved-index.xml' ) );
				case 'https://src.example/moved-index.xml':
					return array( 200, '<sitemapindex><sitemap><loc>https://src.example/a.xml</loc></sitemap><sitemap><loc>https://src.example/b.xml</loc></sitemap><sitemap><loc>https://src.example/loop.xml</loc></sitemap></sitemapindex>' );
				case 'https://src.example/a.xml':
					return array( 200, '<urlset><url><loc>https://src.example/a/</loc></url></urlset>' );
				case 'https://src.example/b.xml':
					return array( 302, '', array( 'location' => 'https://evil.example/b.xml' ) );
				case 'https://src.example/loop.xml':
					return array( 302, '', array( 'location' => 'https://src.example/loop.xml?n=' . wp_rand() ) );
			}
			if ( 0 === strpos( $url, 'https://src.example/loop.xml' ) ) {
				return array( 302, '', array( 'location' => 'https://src.example/loop.xml?n=' . wp_rand() ) );
			}
			return 500;
		}
	);
	try {
		$r = Verify::capture( 'https://src.example' );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $r['urls'], array( 'https://src.example/a/' ), 'same-host redirects followed' );
	devorba_assert( ! $r['complete'], 'a sitemap behind an off-host redirect or a redirect loop makes the list incomplete' );
	$loops = 0;
	foreach ( $seen as $req ) {
		devorba_assert( false === strpos( $req[0], 'evil.example' ), 'never requested off-host: ' . $req[0] );
		devorba_assert_eq( $req[1]['redirection'], 0, 'WordPress never follows redirects itself' );
		devorba_assert( ! isset( $req[1]['headers']['X-DeVorba-Verify'] ), 'no token header' );
		$loops += 0 === strpos( $req[0], 'https://src.example/loop.xml' ) ? 1 : 0;
	}
	devorba_assert_eq( $loops, 4, 'at most 3 redirect hops' );
}

/**
 * Run batches until the engine reaches $step (or is done).
 */
function devorba_impf_until( Engine $engine, string $step ): array {
	$state = $engine->state();
	for ( $i = 0; $i < 500 && $step !== $state['step'] && empty( $state['done'] ); $i++ ) {
		$state = $engine->run_batch();
	}
	devorba_assert_eq( $state['step'], $step, 'the import reached step ' . $step );
	return $state;
}

function test_verify_ignores_strings_and_links_added_during_import() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array( 'batch' => 1000 ) );
		// A plugin registers strings on every request (compat icl_register_string, site options):
		// one before the strings step with a key WPML also has, one unknown to WPML.
		Store::register( 'theme', 'hello', 'Salut' );
		Store::register( 'quiz-master-next', 'Quiz title', 'Titlu quiz' );
		devorba_impf_until( $engine, 'verify' );
		// More strings and an editor's new post (with its own link) before verify prepares.
		Store::register( 'quiz-master-next', 'Quiz button', 'Buton' );
		$post = (int) wp_insert_post( array( 'post_title' => 'Impf editor post', 'post_status' => 'draft' ) );
		\DeVorba\Core\Translations::set( 'post_post', $post, 'ro' );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$v = $state['report']['verify'];
	devorba_assert_eq( array( $v['counts']['strings']['expected'], $v['counts']['strings']['imported'] ), array( 2, 2 ), 'only the keys the strings step imported are counted' );
	devorba_assert( $v['counts']['strings']['ok'], 'strings registered during the import do not fail the counts' );
	devorba_assert_eq( $v['counts']['strings']['extra'], 2, 'they are reported as extra (informative)' );
	devorba_assert( $v['counts']['links_ok'], 'a link created during the import does not fail the counts' );
	devorba_assert_eq( $v['counts']['links']['post_post']['ro'], array( 'expected' => 2, 'imported' => 2 ), 'the editor post is not counted as imported' );
	devorba_assert_eq( $v['counts']['links_extra'], 1, 'it is reported as an extra link' );
	devorba_assert( $v['ok'], 'the verification passes' );
	$text = get_option( Engine::REPORT )['text'];
	devorba_assert( false !== strpos( $text, 'not from WPML' ), 'the text report mentions the extras' );
}

function test_verify_still_fails_on_a_missing_string() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array( 'batch' => 1000 ) );
		devorba_impf_until( $engine, 'verify' );
		// An imported string disappears, and another one is registered: the totals match, the keys do not.
		$wpdb->delete( Store::strings_table(), array( 'name' => 'bye' ) );
		Store::register( 'quiz-master-next', 'Quiz title', 'Titlu quiz' );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$v = $state['report']['verify'];
	devorba_assert_eq( array( $v['counts']['strings']['expected'], $v['counts']['strings']['imported'], $v['counts']['strings']['ok'] ), array( 2, 1, false ), 'a missing imported string still fails' );
	devorba_assert( ! $v['ok'], 'the verification fails' );
}

function test_site_strings_registered_after_finish_and_cancel() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	update_option( 'blogname', 'Impf Site' );
	update_option( 'blogdescription', 'Impf tagline' );
	$site = static function (): array {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT name FROM ' . Store::strings_table() . " WHERE domain = %s AND name IN ( 'Blog Title', 'Tagline' ) ORDER BY name", \DeVorba\Strings\Options::SITE_DOMAIN ) ) );
	};
	\DeVorba\Strings\Options::register_all();
	devorba_assert_eq( $site(), array( 'Blog Title', 'Tagline' ), 'sanity: the site strings are registered before the import' );
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array() );
		devorba_assert_eq( $site(), array(), 'sanity: start empties the strings table' );
		devorba_impf_finish( $engine );
		devorba_assert_eq( $site(), array( 'Blog Title', 'Tagline' ), 'the site title and tagline are registered again when the import finishes' );
		devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::strings_table() . " WHERE domain = 'theme'" ), 2, 'the imported strings are kept' );

		( new Engine() )->reset( true );
		$engine = new Engine();
		$engine->start( array() );
		devorba_assert_eq( $site(), array(), 'sanity: a new start empties the strings table' );
		$engine->cancel();
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $site(), array( 'Blog Title', 'Tagline' ), 'the site strings are registered again on cancel' );
}

function test_restart_resets_and_starts_under_one_lock() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array() );
		devorba_impf_finish( $engine );
		$migrated = get_option( Checks::MIGRATED_OPTION );
		$report   = get_option( Engine::REPORT );

		devorba_assert_eq( devorba_impf_reason( static function () { ( new Engine() )->restart( false, array() ); } ), 'confirm', 'restart needs the confirmation' );

		// The start part fails: the migration marker and the report survive.
		$boom = static function () {
			throw new \RuntimeException( 'disk full' );
		};
		add_filter( 'pre_update_option_' . Engine::SNAPSHOT, $boom );
		$failed = '';
		try {
			( new Engine() )->restart( true, array() );
		} catch ( \RuntimeException $e ) {
			$failed = $e->getMessage();
		} finally {
			remove_filter( 'pre_update_option_' . Engine::SNAPSHOT, $boom );
		}
		devorba_assert_eq( $failed, 'disk full', 'the failure reaches the caller' );
		devorba_assert_eq( get_option( Checks::MIGRATED_OPTION ), $migrated, 'the migration marker is kept' );
		devorba_assert_eq( get_option( Engine::REPORT ), $report, 'the report is kept' );
		devorba_assert( ( new Engine() )->state()['done'], 'the finished state is kept' );
		devorba_assert_eq( get_transient( Engine::LOCK ), false, 'the lock is released' );

		// Another process holds the lock: nothing is reset.
		set_transient( Engine::LOCK, 'another-runner', 300 );
		devorba_assert_eq( devorba_impf_reason( static function () { ( new Engine() )->restart( true, array() ); } ), 'locked', 'restart refuses while locked' );
		delete_transient( Engine::LOCK );
		devorba_assert_eq( get_option( Checks::MIGRATED_OPTION ), $migrated, 'a locked restart changes nothing' );

		( new Engine() )->restart( true, array( 'batch' => 7 ) );
		$state = ( new Engine() )->state();
		devorba_assert_eq( array( $state['step'], $state['done'], $state['opts']['batch'] ), array( 'settings', false, 7 ), 'restart starts a new import' );
		devorba_assert_eq( array( get_option( Checks::MIGRATED_OPTION ), get_option( Engine::REPORT ) ), array( false, false ), 'and clears the marker and the old report' );
		$state = devorba_impf_finish( new Engine() );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert( $state['done'] && (bool) get_option( Checks::MIGRATED_OPTION ), 'the restarted import finishes' );
}

function test_cli_reset_uses_restart() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array() );
		devorba_impf_finish( $engine );
		$migrated = get_option( Checks::MIGRATED_OPTION );
		$boom     = static function () {
			throw new \RuntimeException( 'disk full' );
		};
		add_filter( 'pre_update_option_' . Engine::SNAPSHOT, $boom );
		try {
			$r = ( new ImportCommand() )->run_import( array( 'reset' => true ) );
		} finally {
			remove_filter( 'pre_update_option_' . Engine::SNAPSHOT, $boom );
		}
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $r['exit'], 1, 'the CLI reports the failed start' );
	devorba_assert_eq( get_option( Checks::MIGRATED_OPTION ), $migrated, 'the CLI kept the migration marker' );
	devorba_assert( false !== get_option( Engine::REPORT ), 'and the report' );
}

function test_unregistered_step_fails_outside_tests() {
	Engine::reset_steps();
	try {
		$step = ( new \ReflectionMethod( Engine::class, 'step_callable' ) );
		$step->setAccessible( true );
		$state = call_user_func( $step->invoke( null, 'acf' ), array( 'cursor' => 0 ), 10 );
	} finally {
		devorba_impf_steps();
	}
	devorba_assert( ! empty( $state['step_complete'] ), 'under the test runner an unregistered step is a no-op' );
	$code = 'DeVorba\\Import\\Engine::reset_steps(); $m = new ReflectionMethod( "DeVorba\\\\Import\\\\Engine", "step_callable" ); $m->setAccessible( true ); try { $m->invoke( null, "acf" ); echo "[no-op]"; } catch ( \\Throwable $e ) { echo "[threw:" . get_class( $e ) . "]"; }';
	devorba_assert_eq( devorba_test_subprocess( $code ), '[threw:LogicException]', 'on a real site an unregistered step throws (never a silent "done")' );
}

function test_restart_drops_the_marker_before_emptying_the_tables() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array() );
		devorba_impf_finish( $engine );
		devorba_assert( (bool) get_option( Checks::MIGRATED_OPTION ), 'sanity: migrated' );
		// The request dies at the first DELETE of a DeVorba table.
		$table = Installer::table();
		$boom  = static function ( $query ) use ( $table ) {
			if ( 0 === strpos( $query, 'DELETE FROM ' . $table ) ) {
				throw new \RuntimeException( 'request killed' );
			}
			return $query;
		};
		add_filter( 'query', $boom );
		$failed = '';
		try {
			( new Engine() )->restart( true, array() );
		} catch ( \RuntimeException $e ) {
			$failed = $e->getMessage();
		} finally {
			remove_filter( 'query', $boom );
		}
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $failed, 'request killed', 'sanity: the restart died while emptying the tables' );
	devorba_assert_eq( get_option( Checks::MIGRATED_OPTION ), false, 'the site is no longer marked migrated once its DeVorba data may be gone' );
	devorba_assert_eq( get_option( Engine::REPORT ), false, 'the old report is gone too' );
	devorba_assert( in_array( 'not_migrated', array_column( ( new \DeVorba\Import\Cleanup() )->blockers(), 'reason' ), true ), 'the WPML data cannot be deleted' );
}

/**
 * The pilot (0.8.2): the core tables in another collation than the DeVorbaWP tables. The sample
 * query failed, an empty sample passed ("ro 0/0, en 0/0") and the verification said "passed".
 * Now the SQL errors are in the report and fail it, and so does an empty sample of a language
 * that has published items.
 */
function test_verify_fails_on_sql_errors_and_an_empty_sample() {
	devorba_coll_with(
		'devorba_coll_mismatch_core',
		static function () {
			devorba_impf_steps();
			devorba_impf_site();
			$seen   = array();
			$http   = devorba_impf_http( $seen );
			$engine = new Engine();
			try {
				$engine->start( array( 'batch' => 1000 ) );
				$state = devorba_impf_finish( $engine );
			} finally {
				remove_filter( 'pre_http_request', $http, 10 );
			}
			$v = $state['report']['verify'];
			devorba_assert( ! $v['ok'], 'the verification fails' );
			devorba_assert( array() !== $v['sql_errors'], 'the SQL errors are reported' );
			devorba_assert( false !== stripos( implode( ' ', $v['sql_errors'] ), 'Illegal mix of collations' ), 'with their text' );
			devorba_assert_eq( array( $v['urls']['ro']['checked'], $v['urls']['en']['checked'] ), array( 0, 0 ), 'the sample was empty (as in the pilot)' );
			devorba_assert( $v['urls']['ro']['unsampled'] > 0 && $v['urls']['en']['unsampled'] > 0, 'but each language has published items' );
			$text = Verify::build_report( $state )['text'];
			devorba_assert( false !== strpos( $text, 'Verification: problems found.' ), 'the report says problems found' );
			devorba_assert( false !== strpos( $text, 'Database errors during the verification' ) && false !== strpos( $text, 'Illegal mix of collations' ), 'the text report lists the database errors' );
			devorba_assert( false !== strpos( $text, 'nothing was checked' ), 'and the empty samples' );
		}
	);
}

/**
 * An empty sample alone fails too (no SQL error): a language with published items that yields no
 * URL checked nothing. A language without published items (drafts only) passes.
 */
function test_verify_empty_sample_fails_only_with_published_items() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	// The permalinks vanish: the sample finds the items, but no URL.
	$none = static function () {
		return '';
	};
	add_filter( 'post_link', $none );
	add_filter( 'page_link', $none );
	add_filter( 'term_link', $none );
	$engine = new Engine();
	try {
		$engine->start( array( 'batch' => 1000 ) );
		$v = devorba_impf_finish( $engine )['report']['verify'];
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		remove_filter( 'post_link', $none );
		remove_filter( 'page_link', $none );
		remove_filter( 'term_link', $none );
	}
	devorba_assert_eq( $v['sql_errors'], array(), 'no SQL error' );
	devorba_assert( $v['urls']['en']['unsampled'] > 0, 'en: published items, no URL sampled' );
	devorba_assert( ! $v['ok'], 'an empty sample of a language with published items fails' );
}

/**
 * A list of URLs given at the start must be compared: a list that is gone by the verification
 * (or compared only in part) fails it, with a line in the report.
 */
function test_verify_fails_when_the_given_list_is_not_compared() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen   = array();
	$http   = devorba_impf_http( $seen );
	$engine = new Engine();
	try {
		$engine->start( array( 'compare_urls' => array( '/impf-post-ro/', '/impf-page-ro/' ) ) );
		devorba_assert_eq( $engine->state()['opts']['compare'], 2, 'the engine remembers the list size' );
		delete_option( Verify::COMPARE );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$v = $state['report']['verify'];
	devorba_assert_eq( array( $v['compare'], $v['given'] ), array( null, 2 ), 'the list was given and not compared' );
	devorba_assert( ! $v['ok'], 'a list given but not compared fails' );
	devorba_assert( false !== strpos( Verify::build_report( $state )['text'], 'A list of 2 URLs captured before the migration was given, but it was not compared.' ), 'the report says so' );
}

/**
 * A resumed CLI import takes --compare-urls (it was silently ignored before 0.8.2); once the
 * verification queued its URLs the list is refused with a message.
 */
function test_cli_resume_takes_the_compare_list() {
	devorba_impf_steps();
	devorba_impf_site();
	$file = wp_tempnam( 'devorba-urls' );
	file_put_contents( $file, "https://live.example/impf-post-ro/\nhttps://live.example/impf-page-ro/\nhttps://live.example/impf-post-en/\n" );
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array( 'batch' => 1 ) );
		$engine->run_batch();
		$r = ( new ImportCommand() )->run_import( array( 'compare-urls' => $file ) );
		devorba_assert_eq( $r['exit'], 0, 'the resumed import finished: ' . $r['message'] );
		devorba_assert_eq( array( $r['report']['steps']['verify']['compare']['total'], $r['report']['steps']['verify']['compare']['checked'] ), array( 3, 3 ), 'the list given to the resumed import was compared' );

		// Too late: the verification already queued its URLs.
		( new Engine() )->reset( true );
		$engine = new Engine();
		$engine->start( array( 'batch' => 1000 ) );
		for ( $i = 0; $i < 50 && 'verify' !== $engine->state()['step']; $i++ ) {
			$engine->run_batch();
		}
		$engine->run_batch();
		devorba_assert( isset( $engine->state()[ Verify::PHASE ] ), 'the verification queued its URLs' );
		devorba_assert_eq( devorba_impf_reason( static function () use ( $engine, $file ) {
			$engine->attach_compare_list( array( 'https://live.example/x/' ) );
		} ), 'compare_late', 'a list is refused once the URLs are queued' );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		unlink( $file );
	}
}

/**
 * SQL errors of other code during the verification (another plugin hooked into the permalinks)
 * are reported, worded as such, and do not fail it.
 */
function test_verify_reports_other_sql_errors_without_failing() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$seen  = array();
	$http  = devorba_impf_http( $seen );
	$other = static function ( $link ) use ( $wpdb ) {
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( 'SELECT * FROM devorba_other_plugin_table' ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $suppress );
		return $link;
	};
	add_filter( 'post_link', $other );
	$engine = new Engine();
	try {
		$engine->start( array( 'batch' => 1000 ) );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		remove_filter( 'post_link', $other );
	}
	$v = $state['report']['verify'];
	devorba_assert_eq( $v['sql_errors'], array(), 'no error of the verification itself' );
	devorba_assert( false !== strpos( implode( ' ', $v['other_sql_errors'] ), 'devorba_other_plugin_table' ), 'the other error is reported' );
	devorba_assert( $v['ok'], 'and does not fail the verification' );
	devorba_assert( false !== strpos( Verify::build_report( $state )['text'], 'maybe another plugin' ), 'worded as another code\'s error' );
}

/**
 * The CLI import runs its checks without converting, and converts the translations table only
 * after the confirmation (the ALTER is replaced here by a no-op: DDL would commit the test).
 */
function test_cli_import_converts_only_after_the_confirmation() {
	devorba_coll_with(
		'devorba_coll_mismatch_core',
		static function () {
			devorba_impf_steps();
			devorba_impf_site();
			$order = array();
			$noop  = static function ( $query ) use ( &$order ) {
				if ( 0 === stripos( ltrim( (string) $query ), 'ALTER TABLE' ) ) {
					$order[] = 'alter';
					return 'SELECT 1';
				}
				return $query;
			};
			add_filter( 'query', $noop );
			try {
				$dry = ( new ImportCommand() )->run_dry_run();
				devorba_assert_eq( $order, array(), 'the dry run converts nothing' );
				$r = ( new ImportCommand() )->run_import(
					array(),
					array(
						'confirm' => static function () use ( &$order ) {
							$order[] = 'confirm';
						},
					)
				);
			} finally {
				remove_filter( 'query', $noop );
			}
			devorba_assert_eq( $order, array( 'confirm', 'alter' ), 'converted after the confirmation' );
			devorba_assert_eq( $r['exit'], 1, 'joins that still fail stop the import' );
			devorba_assert( false !== strpos( $r['message'], 'Illegal mix of collations' ), 'with the database error: ' . $r['message'] );
			devorba_assert_eq( ( new Engine() )->state()['step'], '', 'before the import started' );
			unset( $dry );
		}
	);
}

/**
 * Pilot (0.8.2): parse_url() turned the bytes 0x80-0x8F of raw (unencoded) non-ASCII URLs into
 * "_", the keys were invalid UTF-8 and the database refused the whole compare list. The keys
 * are now valid UTF-8, the same for the raw and the percent-encoded form of a URL.
 */
function test_normalize_url_keeps_non_ascii_urls() {
	$raw     = 'https://live.example/новости-и-события/';
	$encoded = 'https://live.example/' . rawurlencode( 'новости-и-события' ) . '/';
	$key     = Verify::normalize_url( $raw );
	devorba_assert_eq( $key, '/' . rawurlencode( 'новости-и-события' ), 'raw Cyrillic is kept intact, as an ASCII key' );
	devorba_assert_eq( Verify::display_path( $key ), '/новости-и-события', 'and shown decoded in the report' );
	devorba_assert_eq( Verify::normalize_url( $encoded ), $key, 'the encoded form gives the same key' );
	devorba_assert_eq( Verify::normalize_url( strtolower( $encoded ) ), $key, 'lowercase escapes too' );
	$nnbsp = "https://live.example/cariera/specialist\u{202F}-junior/";
	devorba_assert_eq( Verify::normalize_url( $nnbsp ), '/cariera/specialist%E2%80%AF-junior', 'U+202F is kept intact' );
	foreach ( array( 'https://live.example/a%FFb/', "https://live.example/emoji-\u{1F600}/" ) as $url ) {
		devorba_assert( (bool) preg_match( '/^[\x21-\x7E]+$/', Verify::normalize_url( $url ) ), 'a key is always ASCII: ' . $url );
	}
	devorba_assert_eq( Verify::display_path( Verify::normalize_url( "https://live.example/emoji-\u{1F600}/" ) ), '/emoji-%F0%9F%98%80', 'a 4-byte character stays encoded in the report (utf8mb3 options tables)' );
	devorba_assert_eq( Verify::normalize_url( '/x/?a=%d1%80' ), Verify::normalize_url( '/x/?a=%D1%80' ), 'escapes in the query compare case-insensitively' );
}

/**
 * The pilot's list with raw Cyrillic and U+202F URLs is stored and compared, each URL requested
 * percent-encoded.
 */
function test_compare_list_with_non_ascii_urls_is_compared() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array( 'compare_urls' => array( 'https://live.example/конкурс-р/', "https://live.example/cariera/specialist\u{202F}-junior/" ) ) );
		devorba_assert_eq( count( (array) get_option( Verify::COMPARE ) ), 2, 'the whole list is stored' );
		$v = devorba_impf_finish( $engine )['report']['verify'];
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( array( $v['compare']['total'], $v['compare']['checked'] ), array( 2, 2 ), 'both URLs compared' );
	$urls = implode( ' ', array_column( $seen, 0 ) );
	devorba_assert( false !== strpos( $urls, '/%D0%BA%D0%BE%D0%BD%D0%BA%D1%83%D1%80%D1%81-%D1%80/' ) && false !== strpos( $urls, 'specialist%E2%80%AF-junior' ), 'requested percent-encoded, intact' );
}

/**
 * Saves that the database refuses stop the import loudly: the compare list at the start (before
 * anything else is written) and the state of a batch.
 */
function test_refused_saves_fail_loudly() {
	devorba_impf_steps();
	devorba_impf_site();
	$break = static function ( $value ) {
		return array( "\xff\xfe" => $value );
	};
	add_filter( 'pre_update_option_' . Verify::COMPARE, $break );
	try {
		$reason = devorba_impf_reason(
			static function () {
				( new Engine() )->start( array( 'compare_urls' => array( '/impf-post-ro/' ) ) );
			}
		);
	} finally {
		remove_filter( 'pre_update_option_' . Verify::COMPARE, $break );
	}
	devorba_assert_eq( $reason, 'save_failed', 'a compare list the database refuses stops the start' );
	devorba_assert_eq( ( new Engine() )->state()['step'], '', 'nothing started' );

	$engine = new Engine();
	$engine->start( array() );
	add_filter( 'pre_update_option_' . Engine::STATE, $break );
	try {
		$reason = devorba_impf_reason(
			static function () use ( $engine ) {
				$engine->run_batch();
			}
		);
	} finally {
		remove_filter( 'pre_update_option_' . Engine::STATE, $break );
	}
	devorba_assert_eq( $reason, 'save_failed', 'a state the database refuses stops the batch' );
}

/**
 * Pilot: a site in a sub folder (/oldsite) compared on a copy in another folder: the
 * listed URLs were requested on the OLD site. The source home (header of capture-urls) is
 * replaced by this site's home; without a header, this site's own folder is not doubled.
 */
function test_compare_list_maps_the_source_home_to_this_home() {
	devorba_impf_steps();
	devorba_impf_site();
	$origin = untrailingslashit( (string) get_option( 'home' ) );
	update_option( 'home', $origin . '/copy' );
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start(
			array(
				'compare_urls' => array(
					'# home: http://localhost:8888/oldsite',
					'http://localhost:8888/oldsite/en/despre-noi/',
					'http://localhost:8888/oldsite/',
					'http://localhost:8888/oldsite?p=5',
				),
			)
		);
		devorba_impf_finish( $engine );
		$first = $seen;
		$seen  = array();
		( new Engine() )->reset( true );
		$engine = new Engine();
		$engine->start( array( 'compare_urls' => array( $origin . '/copy/impf-post-ro/' ) ) );
		devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$urls = array_column( $first, 0 );
	devorba_assert( in_array( $origin . '/copy/en/despre-noi/', $urls, true ) && in_array( $origin . '/copy/', $urls, true ) && in_array( $origin . '/copy/?p=5', $urls, true ), 'the listed URLs are requested under this home: ' . implode( ' ', $urls ) );
	devorba_assert( false === strpos( implode( ' ', $urls ), 'oldsite' ), 'never on the source site' );
	devorba_assert( in_array( $origin . '/copy/impf-post-ro/', array_column( $seen, 0 ), true ), 'without a header, this home\'s folder is not doubled' );
}

/**
 * 0.8.2 pilot: a list without the "# home:" line of capture-urls, none of whose URLs is under this
 * site's folder, came back as N "Missing" with no explanation. It is now warned about before the
 * comparison: by Verify::compare_warning(), in the engine log at the start, and by the CLI before
 * its confirmation.
 */
function test_compare_list_without_home_line_is_warned_about() {
	devorba_impf_steps();
	devorba_impf_site();
	$origin  = untrailingslashit( (string) get_option( 'home' ) );
	$foreign = array( 'http://localhost:8888/oldsite/en/despre-noi/', 'http://localhost:8888/oldsite/' );
	update_option( 'home', $origin . '/copy' );

	$warning = Verify::compare_warning( $foreign );
	devorba_assert( false !== strpos( $warning, '# home:' ) && false !== strpos( $warning, '/copy/' ), 'no home line, no URL under /copy/: warned (' . $warning . ')' );
	devorba_assert_eq( Verify::compare_warning( array_merge( array( '# home: http://localhost:8888/oldsite' ), $foreign ) ), '', 'with the home line: no warning' );
	devorba_assert_eq( Verify::compare_warning( array_merge( $foreign, array( $origin . '/copy/impf-post-ro/' ) ) ), '', 'one URL under this folder: no warning' );
	devorba_assert_eq( Verify::compare_warning( array( '/copy' ) ), '', 'this folder itself: no warning' );
	devorba_assert_eq( Verify::compare_warning( array() ), '', 'no list: no warning' );

	$seen = array();
	$http = devorba_impf_http( $seen );
	$file = wp_tempnam( 'devorba-urls' );
	file_put_contents( $file, implode( "\n", $foreign ) . "\n" );
	$warned = array();
	try {
		$engine = new Engine();
		$engine->start( array( 'compare_urls' => $foreign ) );
		devorba_assert( (bool) preg_grep( '/# home:/', $engine->state()['log'] ), 'the engine log says it at the start' );
		( new Engine() )->cancel();
		$r = ( new ImportCommand() )->run_import(
			array( 'compare-urls' => $file ),
			array(
				'warning' => static function ( string $message ) use ( &$warned ) {
					$warned[] = $message;
				},
				'confirm' => static function () use ( &$warned ) {
					$warned[] = 'confirm';
				},
			)
		);
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		unlink( $file );
	}
	devorba_assert_eq( $warned, array( $warning, 'confirm' ), 'the CLI warns once, before its confirmation' );
	devorba_assert( false !== strpos( (string) $r['report']['text'], '# home:' ), 'and the report keeps it (log)' );

	update_option( 'home', $origin );
	devorba_assert_eq( Verify::compare_warning( $foreign ), '', 'a site at the root of its host: every URL is under its folder' );
}

/**
 * Pilot: the "extra" phase restarted forever (its state could not be saved). It now runs at most
 * MAX_EXTRA_RUNS times, then ends without the sitemap.
 */
function test_extra_phase_is_bounded() {
	$seen  = array();
	$http  = devorba_impf_http( $seen, static function () {
		return 500;
	} );
	$state = array(
		Verify::PHASE => 'extra',
		'report'      => array(
			'verify' => array(
				'counts'           => array( 'links_ok' => true, 'strings' => array( 'ok' => true ) ),
				'urls'             => array(),
				'sql_errors'       => array(),
				'other_sql_errors' => array(),
				'given'            => 1,
				'compare'          => array( 'total' => 1, 'checked' => 1, 'ok' => 1, 'missing' => array(), 'missing_count' => 0, 'non_200' => array(), 'non_200_count' => 0, 'redirected' => array(), 'redirect_count' => 0, 'extra' => array(), 'extra_count' => 0, 'extra_complete' => false ),
				'ok'               => false,
			),
		),
		'log'         => array(),
	);
	try {
		// The state of each run is "lost" (not passed on): the phase starts again each time.
		for ( $i = 0; $i < Verify::MAX_EXTRA_RUNS + 2; $i++ ) {
			$out = Verify::run( $state );
		}
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$sitemaps = count( array_filter( array_column( $seen, 0 ), static function ( $u ) {
		return false !== strpos( $u, 'sitemap' );
	} ) );
	devorba_assert( $sitemaps <= Verify::MAX_EXTRA_RUNS * 6, 'the sitemap is read at most MAX_EXTRA_RUNS times' );
	devorba_assert( ! empty( $out['report']['verify']['compare']['extra_skipped'] ) && ! empty( $out['step_complete'] ), 'then the phase ends, without the sitemap' );
	Verify::cleanup();
}

/**
 * Pilot: cancel() while a batch held the lock threw an uncaught error, and the site stayed marked
 * migrated. cancel() never breaks a lock (a live batch would save over it): it throws 'locked'
 * with a clean message; lock() reclaims a lock older than LOCK_TTL. A cancel clears the marker.
 */
function test_cancel_while_locked_and_unmarks_the_site() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$engine = new Engine();
	$engine->start( array() );
	update_option( Checks::MIGRATED_OPTION, time() );
	$hold = static function ( int $taken ) use ( $wpdb ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", '_transient_' . Engine::LOCK, '_transient_timeout_' . Engine::LOCK ) );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no'), (%s, %s, 'no')", '_transient_' . Engine::LOCK, 'other|' . $taken, '_transient_timeout_' . Engine::LOCK, (string) ( $taken + Engine::LOCK_TTL ) ) );
		wp_cache_flush();
	};
	// A batch holds the lock (even one whose state is old): a clean "try again", no break.
	$state            = get_option( Engine::STATE );
	$state['updated'] = time() - 3600;
	update_option( Engine::STATE, $state, false );
	$hold( time() - 10 );
	$e = null;
	try {
		( new Engine() )->cancel();
	} catch ( ImportError $caught ) {
		$e = $caught;
	}
	devorba_assert( null !== $e && 'locked' === $e->reason() && false !== strpos( $e->getMessage(), 'try the cancel again in a few minutes (the lock expires after 5 minutes)' ), 'locked, with a message' );
	devorba_assert_eq( ( new Engine() )->state()['step'], 'settings', 'nothing cancelled, the lock kept' );

	// The lock is older than LOCK_TTL: lock() reclaims it, the cancel works.
	$hold( time() - Engine::LOCK_TTL - 5 );
	( new Engine() )->cancel();
	devorba_assert_eq( ( new Engine() )->state()['step'], '', 'cancelled' );
	devorba_assert_eq( get_option( Checks::MIGRATED_OPTION ), false, 'the site is no longer marked migrated' );
}

/**
 * A batch whose lock was taken over (it ran past LOCK_TTL) does not save its state over the
 * other process's: it throws 'locked'.
 */
function test_batch_that_lost_its_lock_does_not_save() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$engine = new Engine();
	$engine->start( array() );
	Engine::register_step(
		'settings',
		static function ( array $state ) use ( $wpdb ) {
			// Meanwhile another process took the lock.
			$wpdb->update( $wpdb->options, array( 'option_value' => 'other|' . time() ), array( 'option_name' => '_transient_' . Engine::LOCK ) );
			$state['step_complete'] = true;
			return $state;
		}
	);
	$reason = devorba_impf_reason(
		static function () use ( $engine ) {
			$engine->run_batch();
		}
	);
	devorba_assert_eq( $reason, 'locked', 'the batch stops' );
	devorba_assert_eq( ( new Engine() )->state()['step'], 'settings', 'without saving its state' );
	devorba_impf_steps();
}

/**
 * A new verification starts with no extra-phase runs counted.
 */
function test_verify_prepare_resets_the_extra_runs() {
	devorba_impf_steps();
	devorba_impf_site();
	update_option( Verify::EXTRA_RUNS, 9, false );
	Verify::run( array( 'log' => array(), 'opts' => array() ) );
	devorba_assert_eq( get_option( Verify::EXTRA_RUNS ), false, 'reset by prepare' );
	Verify::cleanup();
}

/**
 * A hidden language with published content (final review I1): visitors of its URLs get a 302 to
 * the default language, so the verification's anonymous loopbacks would all "fail". Its URLs are
 * not requested (sample and listed URLs): the report says the language is hidden, and the
 * verification passes.
 */
function test_verify_skips_hidden_languages() {
	devorba_impf_steps();
	Seed::site( array( 'ro', 'en', 'ru' ), array( 'hidden_languages' => array( 'ru' ), 'taxonomies_sync_option' => array( 'category' => '1' ) ) );
	$ids = array();
	foreach ( array( 'ro', 'en', 'ru' ) as $lang ) {
		$ids[ $lang ] = (int) wp_insert_post(
			array(
				'post_title'  => "Impf hidden {$lang}",
				'post_name'   => "impf-hidden-{$lang}",
				'post_status' => 'publish',
				'post_type'   => 'page',
			)
		);
	}
	Seed::group( 'post_page', $ids, 'ro' );
	$home = untrailingslashit( (string) get_option( 'home' ) );
	$seen = array();
	// What an anonymous visitor gets: a 302 to the default language for every ru URL.
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) use ( $home ) {
			if ( false !== strpos( $url, '/ru/' ) ) {
				return array( 302, '', array( 'location' => $home . '/' ) );
			}
			if ( false !== strpos( $url, '/wp-sitemap.xml' ) ) {
				return array( 200, '<urlset><url><loc>' . $home . '/impf-hidden-ro/</loc></url></urlset>' );
			}
			return 200;
		}
	);
	$engine = new Engine();
	try {
		$engine->start( array( 'batch' => 1000, 'compare_urls' => array( '/impf-hidden-ro/', '/ru/impf-hidden-ru/', '/ru/', '/rustic/' ) ) );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$v = $state['report']['verify'];
	devorba_assert_eq( \DeVorba\Core\Settings::get()['hidden_languages'], array( 'ru' ), 'ru is hidden after the import' );
	foreach ( $seen as $req ) {
		devorba_assert( false === strpos( $req[0], '/ru/' ), 'no URL of the hidden language is requested: ' . $req[0] );
	}
	devorba_assert( ! empty( $v['urls']['ru']['hidden'] ), 'ru is marked hidden' );
	devorba_assert_eq( array( $v['urls']['ru']['checked'], $v['urls']['ru']['ok'], $v['urls']['ru']['unsampled'] ), array( 0, 0, 0 ), 'ru: nothing checked, nothing unsampled' );
	devorba_assert( $v['urls']['en']['checked'] > 0 && $v['urls']['en']['ok'] === $v['urls']['en']['checked'], 'en is sampled as before' );
	$c = $v['compare'];
	devorba_assert_eq( array( $c['total'], $c['checked'], $c['ok'], $c['hidden_count'] ), array( 4, 2, 2, 2 ), 'listed URLs under /ru/ are skipped, /rustic/ is not' );
	devorba_assert_eq( $c['hidden'], array( '/ru/impf-hidden-ru', '/ru' ), 'the skipped URLs are listed' );
	devorba_assert_eq( array( $c['missing_count'], $c['non_200_count'] ), array( 0, 0 ), 'none counts as missing or failed' );
	devorba_assert( $v['ok'], 'the verification passes' );
	$text = Verify::build_report( $state )['text'];
	devorba_assert( false !== strpos( $text, 'Verification: passed.' ), 'the report says passed: ' . $text );
	devorba_assert( false !== strpos( $text, '  ru: hidden language, not requested (visitors are redirected to the default language)' ), 'the sample line says ru is hidden' );
	devorba_assert( false !== strpos( $text, 'Skipped, their language is hidden (visitors are redirected to the default language): 2' ), 'the compare part counts the skipped URLs' );
	devorba_assert( false !== strpos( $text, "\n  /ru/impf-hidden-ru\n" ), 'and lists them' );
}

/**
 * 0.9.1 (F1): with untranslated content redirected (WPML's behaviour, set by the import), a listed
 * URL of another language that now redirects to the default language (the language home of an
 * untranslated front page, a page only in the default language) is reported as such, apart from
 * the other redirects, and never as a failure.
 */
function test_verify_reports_redirects_to_the_default_language() {
	devorba_impf_steps();
	Seed::site( array( 'ro', 'en', 'ru' ) );
	$ro = (int) wp_insert_post( array( 'post_title' => 'Impf UT', 'post_name' => 'impf-ut-ro', 'post_status' => 'publish', 'post_type' => 'page' ) );
	Seed::group( 'post_page', array( 'ro' => $ro ), 'ro' );
	$home = untrailingslashit( (string) get_option( 'home' ) );
	$seen = array();
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) use ( $home ) {
			if ( preg_match( '#/ru/?$#', $url ) ) {
				return array( 301, '', array( 'location' => $home . '/' ) );
			}
			if ( false !== strpos( $url, '/ru/impf-ut-ro' ) ) {
				return array( 301, '', array( 'location' => $home . '/impf-ut-ro/' ) );
			}
			if ( false !== strpos( $url, '/en/impf-moved' ) ) {
				return array( 301, '', array( 'location' => $home . '/en/impf-new/' ) );
			}
			if ( false !== strpos( $url, '/wp-sitemap.xml' ) ) {
				return array( 200, '<urlset><url><loc>' . $home . '/impf-ut-ro/</loc></url></urlset>' );
			}
			return 200;
		}
	);
	$engine = new Engine();
	try {
		$engine->start( array( 'batch' => 1000, 'compare_urls' => array( '/impf-ut-ro/', '/ru/', '/ru/impf-ut-ro/', '/en/impf-moved/' ) ) );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( \DeVorba\Core\Settings::get()['untranslated'], 'redirect', 'setup: the import redirects untranslated content' );
	$c = $state['report']['verify']['compare'];
	devorba_assert_eq( array( $c['checked'], $c['ok'], $c['untranslated_count'], $c['redirect_count'] ), array( 4, 1, 2, 1 ), 'two redirects to the default language, one other redirect' );
	devorba_assert_eq( $c['untranslated'], array( array( '/ru', $home . '/' ), array( '/ru/impf-ut-ro', $home . '/impf-ut-ro/' ) ), 'listed with their target' );
	devorba_assert_eq( $c['redirected'], array( array( '/en/impf-moved', $home . '/en/impf-new/' ) ), 'a redirect within en stays a redirect' );
	devorba_assert( $state['report']['verify']['ok'], 'the verification passes' );
	$text = Verify::build_report( $state )['text'];
	devorba_assert( false !== strpos( $text, 'Redirects to the default language (untranslated): 2' ), 'the report says so: ' . $text );
	devorba_assert( false === strpos( $text, 'not translated, as with WPML)' ) && false === strpos( $text, '(as with WPML)' ), 'the list does not say WPML redirected them: not "as with WPML"' );
	devorba_assert( false !== strpos( $text, "\n  /ru -> " . $home . "/\n" ), 'and lists them' );
	devorba_assert( false !== strpos( $text, '1 of 4 answer 200 without a redirect, 2 redirect to the default language (not translated)' ), 'the summary counts them apart' );
}

/**
 * 0.9.1 pilot: "as with WPML" only for the URLs the list says WPML redirected too (a 3xx status
 * after the URL); a URL WPML answered with 200 (an untranslated category archive under /en/) is not.
 */
function test_verify_says_as_with_wpml_only_when_the_list_shows_wpml_redirected() {
	devorba_impf_steps();
	Seed::site( array( 'ro', 'en', 'ru' ) );
	$ro = (int) wp_insert_post( array( 'post_title' => 'Impf UW', 'post_name' => 'impf-uw-ro', 'post_status' => 'publish', 'post_type' => 'page' ) );
	Seed::group( 'post_page', array( 'ro' => $ro ), 'ro' );
	$home = untrailingslashit( (string) get_option( 'home' ) );
	$seen = array();
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) use ( $home ) {
			if ( preg_match( '#/ru/?$#', $url ) ) {
				return array( 301, '', array( 'location' => $home . '/' ) );
			}
			if ( false !== strpos( $url, '/en/impf-uw-ro' ) ) {
				return array( 301, '', array( 'location' => $home . '/impf-uw-ro/' ) );
			}
			if ( false !== strpos( $url, '/wp-sitemap.xml' ) ) {
				return array( 200, '<urlset><url><loc>' . $home . '/impf-uw-ro/</loc></url></urlset>' );
			}
			return 200;
		}
	);
	$engine = new Engine();
	try {
		$engine->start( array( 'batch' => 1000, 'compare_urls' => array( '/impf-uw-ro/ 200', '/ru/ 301', '/en/impf-uw-ro/ 200' ) ) );
		$state = devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	$c = $state['report']['verify']['compare'];
	devorba_assert_eq( array( $c['checked'], $c['ok'], $c['untranslated_count'], $c['untranslated_wpml_count'] ), array( 3, 1, 2, 1 ), 'statuses read from the lines: two redirects to the default language, one of them by WPML too' );
	$text = Verify::build_report( $state )['text'];
	devorba_assert( false !== strpos( $text, 'Redirects to the default language (untranslated): 2' ), 'not all redirected by WPML: neutral wording: ' . $text );
	devorba_assert( false !== strpos( $text, "\n  /ru -> " . $home . '/ (as with WPML)' ), 'the one WPML redirected is marked' );
	devorba_assert( false !== strpos( $text, "\n  /en/impf-uw-ro -> " . $home . "/impf-uw-ro/\n" ), 'the one WPML answered with 200 is not' );

	$c['untranslated_wpml_count'] = 2;
	$c['untranslated_wpml']       = array( '/ru', '/en/impf-uw-ro' );
	$state['report']['verify']['compare'] = $c;
	$text = Verify::build_report( $state )['text'];
	devorba_assert( false !== strpos( $text, 'Redirect to the default language (not translated, as with WPML): 2' ), 'all redirected by WPML too: "as with WPML": ' . $text );
	devorba_assert_eq( Verify::url_lines( array( 'https://www.example.com/en/x/ 301', 'https://www.example.com/a b/' ) ), array( 'https://www.example.com/en/x/ 301', 'https://www.example.com/a b/' ), 'lines with a status are URL lines' );
}

/**
 * 0.9.5 pilots: an address that answered the same error under WPML (a members' page: 404 for visitors;
 * an author archive the theme breaks: 500) is not a problem of the migration, when its line says so.
 */
function test_verify_does_not_fail_on_errors_wpml_answered_too() {
	devorba_impf_steps();
	devorba_impf_site();
	$codes = array(
		'/impf-account' => 404,
		'/impf-gone'    => 410,
		'/impf-author'  => 500,
		'/impf-lost'    => 404,
		'/impf-worse'   => 500,
	);
	$run   = static function ( array $lines ) use ( $codes ): array {
		$seen   = array();
		$http   = devorba_impf_http(
			$seen,
			static function ( string $url ) use ( $codes ) {
				foreach ( $codes as $path => $code ) {
					if ( false !== strpos( $url, $path ) ) {
						return $code;
					}
				}
				return false !== strpos( $url, '/wp-sitemap.xml' ) ? array( 200, '<urlset></urlset>' ) : 200;
			}
		);
		$engine = new Engine();
		try {
			$engine->start( array( 'batch' => 1000, 'compare_urls' => $lines ) );
			return devorba_impf_finish( $engine );
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
		}
	};
	$same  = array( '/impf-account/ 404', '/impf-gone/ 404', '/impf-author/ 500', '/fine/ 200' );

	$state = $run( $same );
	$v     = $state['report']['verify'];
	$c     = $v['compare'];
	devorba_assert_eq( array( $c['total'], $c['checked'], $c['ok'], $c['missing_count'], $c['non_200_count'] ), array( 4, 4, 1, 0, 0 ), 'none counts as missing or as another code' );
	devorba_assert_eq( $c['same_error'], array( array( '/impf-account', 404 ), array( '/impf-gone', 410 ), array( '/impf-author', 500 ) ), 'listed apart (404 and 410 count as one)' );
	devorba_assert( $v['ok'], 'the verification passes' );
	$text = Verify::build_report( $state )['text'];
	devorba_assert( false !== strpos( $text, "The same error as before the migration (not a problem of the migration): 3\n  404 /impf-account\n" ), 'said in the report: ' . $text );
	devorba_assert_eq( get_option( Verify::COMPARE_ERRORS ), false, 'the statuses are removed at the end' );

	// No status, a 200, or another error under WPML: still problems.
	( new Engine() )->reset( true );
	$state = $run( array_merge( $same, array( '/impf-lost/ 200', '/impf-worse/ 404', '/impf-lost/?a=1' ) ) );
	$c     = $state['report']['verify']['compare'];
	devorba_assert_eq( $c['missing'], array( '/impf-lost', '/impf-lost?a=1' ), 'a page WPML answered, or whose status is unknown, is missing' );
	devorba_assert_eq( $c['non_200'], array( array( '/impf-worse', 500 ) ), 'a 404 that became a 500 is reported' );
	devorba_assert( ! $state['report']['verify']['ok'], 'the verification fails' );
}

/**
 * capture-urls --status: each URL is asked once and its status written after it.
 */
function test_capture_urls_writes_the_status_of_each_url() {
	$seen = array();
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) {
			switch ( $url ) {
				case 'https://src.example/wp-sitemap.xml':
					return array( 200, '<urlset><url><loc>https://src.example/a/</loc></url><url><loc>https://src.example/account/</loc></url><url><loc>https://src.example/moved/</loc></url><url><loc>https://src.example/down/</loc></url><url><loc>https://src.example/end,</loc></url></urlset>' );
				case 'https://src.example/a/':
					return 200;
				case 'https://src.example/moved/':
					return array( 301, '', array( 'location' => '/a/' ) );
				case 'https://src.example/down/':
					return new WP_Error( 'http_request_failed', 'timeout' );
			}
			return 404;
		}
	);
	$args = static function ( $args ) {
		$args['headers']['Authorization'] = 'Basic c2VjcmV0';
		return $args;
	};
	add_filter( Verify::ARGS_FILTER, $args );
	$file = wp_tempnam( 'devorba-capture' );
	try {
		$cli = ( new ImportCommand() )->run_capture( array( 'file' => $file, 'from' => 'https://src.example', 'status' => true ) );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		remove_filter( Verify::ARGS_FILTER, $args );
	}
	$lines = file( $file, FILE_IGNORE_NEW_LINES );
	unlink( $file );
	devorba_assert_eq(
		$lines,
		array( '# home: https://src.example', 'https://src.example/a/ 200', 'https://src.example/account/ 404', 'https://src.example/moved/ 301', 'https://src.example/down/', 'https://src.example/end,' ),
		'the status after each URL; none when it did not answer or the line could not be read back'
	);
	devorba_assert( 0 === $cli['exit'] && false !== strpos( $cli['message'], 'Wrote 5 URLs' ), 'written: ' . $cli['message'] );
	$asked = array_count_values( array_column( $seen, 0 ) );
	devorba_assert_eq( $asked['https://src.example/a/'], 1, 'a redirect is not followed' );
	foreach ( $seen as $req ) {
		devorba_assert( ! isset( $req[1]['headers']['Authorization'] ), 'the credentials of this site are not sent to another one: ' . $req[0] );
	}
}

/**
 * The migration marker is autoloaded whatever the site's default (final review, Task 8 M1):
 * TermSlugs::active() reads it from the autoloaded options, so a marker written with
 * autoload off (a wp_default_autoload_value filter, an autoload-tuning plugin) would turn the
 * term slug compatibility off without a word.
 */
function test_migration_marker_is_autoloaded() {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen );
	$off  = static function ( $autoload, $option ) {
		return Checks::MIGRATED_OPTION === $option ? false : $autoload;
	};
	add_filter( 'wp_default_autoload_value', $off, 10, 2 );
	try {
		$engine = new Engine();
		$engine->start( array() );
		devorba_impf_finish( $engine );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		remove_filter( 'wp_default_autoload_value', $off, 10 );
	}
	devorba_assert( in_array( devorba_impf_autoload( Checks::MIGRATED_OPTION ), array( 'yes', 'on' ), true ), 'the marker is autoloaded: ' . devorba_impf_autoload( Checks::MIGRATED_OPTION ) );
	wp_cache_delete( 'alloptions', 'options' );
	devorba_assert( isset( wp_load_alloptions()[ Checks::MIGRATED_OPTION ] ), 'and found among the autoloaded options' );
}

/**
 * Review of 0.9.1 (ACF options fix): only whitespace separates a status from the URL of a list line,
 * so "," and ";" followed by three digits stay part of an ordinary URL.
 */
function test_compare_list_status_needs_whitespace() {
	delete_option( Verify::COMPARE );
	delete_option( Verify::COMPARE_REDIRECTS );
	$home = untrailingslashit( (string) get_option( 'home' ) );
	Verify::save_compare_list(
		array(
			'# home: ' . $home,
			$home . '/a/?ids=12,345',
			$home . '/b/?ids=4,301',
			$home . '/p;301',
			$home . '/c, 200',
			$home . '/d 301',
			$home . "/e/\t302",
			$home . '/page/2',
		)
	);
	$list = get_option( Verify::COMPARE );
	devorba_assert_eq(
		array_values( $list ),
		array( '/a/?ids=12,345', '/b/?ids=4,301', '/p;301', '/c,%20200', '/d', '/e/', '/page/2' ),
		'commas and semicolons stay in the URL; a space or tab before the status separates it'
	);
	devorba_assert_eq( array_keys( (array) get_option( Verify::COMPARE_REDIRECTS, array() ) ), array( '/d', '/e' ), 'only "url 301" and "url<tab>302" are marked as redirected by WPML' );
	Verify::cleanup();
}

/**
 * 0.9.2: under WPML, Yoast SEO serves a sitemap index per language in a directory
 * (/{lang}/sitemap_index.xml), and the root one lists only the default language. capture-urls reads
 * those of the languages in directories too and merges them; a language without one is no failure.
 */
function test_capture_urls_reads_the_sitemap_index_of_each_language() {
	$seen  = array();
	$index = static function ( string $prefix ): string {
		return '<sitemapindex><sitemap><loc>https://src.example' . $prefix . '/post-sitemap.xml</loc></sitemap></sitemapindex>';
	};
	$http  = devorba_impf_http(
		$seen,
		static function ( string $url ) use ( $index ) {
			switch ( $url ) {
				case 'https://src.example/sitemap_index.xml':
					return array( 200, $index( '' ) );
				case 'https://src.example/post-sitemap.xml':
					return array( 200, '<urlset><url><loc>https://src.example/a/</loc></url></urlset>' );
				case 'https://src.example/en/sitemap_index.xml':
					return array( 200, $index( '/en' ) );
				case 'https://src.example/en/post-sitemap.xml':
					return array( 200, '<urlset><url><loc>https://src.example/en/a/</loc></url><url><loc>https://src.example/a/</loc></url></urlset>' );
				case 'https://src.example/ru/sitemap_index.xml':
					// A page that is not a sitemap (a theme's 404 page answered 200).
					return array( 200, '<html>Not found</html>' );
			}
			return 404;
		}
	);
	try {
		$r     = Verify::capture( 'https://src.example', array( 'languages' => array( 'en', 'ru', '../x' ) ) );
		$plain = Verify::capture( 'https://src.example' );
		Seed::site( array( 'ro', 'en', 'ru' ) );
		$file = wp_tempnam( 'devorba-capture' );
		$cli  = ( new ImportCommand() )->run_capture( array( 'file' => $file, 'from' => 'https://src.example' ) );
		$list = file( $file, FILE_IGNORE_NEW_LINES );
		unlink( $file );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( $r['urls'], array( 'https://src.example/a/', 'https://src.example/en/a/' ), 'the URLs of the language sitemap indexes are merged, once each' );
	devorba_assert( $r['complete'], 'a language without its own sitemap index is not a failure' );
	devorba_assert( ! in_array( 'https://src.example/../x/sitemap_index.xml', array_column( $seen, 0 ), true ), 'only language codes are tried' );
	devorba_assert_eq( $plain['urls'], array( 'https://src.example/a/' ), 'setup: without languages, only the root index' );
	devorba_assert_eq( array( $cli['exit'], array_slice( $list, 1 ) ), array( 0, array( 'https://src.example/a/', 'https://src.example/en/a/' ) ), 'the command reads the sitemap index of the languages in directories' );
}

/**
 * The sitemap indexes of the languages do not use up the sitemap budget of the site's own index:
 * a root index listing MAX_SITEMAPS - 1 sitemaps is read whole.
 */
function test_capture_urls_language_indexes_outside_the_root_budget() {
	$seen = array();
	$n    = Verify::MAX_SITEMAPS - 1;
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) use ( $n ) {
			if ( 'https://src.example/sitemap_index.xml' === $url ) {
				$body = '<sitemapindex>';
				for ( $i = 1; $i <= $n; $i++ ) {
					$body .= '<sitemap><loc>https://src.example/s-' . $i . '.xml</loc></sitemap>';
				}
				return array( 200, $body . '</sitemapindex>' );
			}
			if ( preg_match( '#^https://src\.example/s-(\d+)\.xml$#', $url, $m ) ) {
				return array( 200, '<urlset><url><loc>https://src.example/p-' . $m[1] . '/</loc></url></urlset>' );
			}
			if ( 'https://src.example/en/sitemap_index.xml' === $url ) {
				return array( 200, '<urlset><url><loc>https://src.example/en/a/</loc></url></urlset>' );
			}
			return 404;
		}
	);
	try {
		$r = Verify::capture( 'https://src.example', array( 'languages' => array( 'en', 'ru' ) ) );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert( $r['complete'], 'complete: every sitemap of the root index was read' );
	devorba_assert_eq( count( $r['urls'] ), $n + 1, 'the URLs of every root sitemap and of the en index' );
}

/**
 * 0.9.2: from-db also lists the post type archives (has_archive) and the posts page of each
 * language (every one in every language: WPML answers them with 200 even without posts in that
 * language), the author archives of the authors of published posts in each language, and the terms
 * (empty ones too) of the public taxonomies WPML does not translate, in the default language.
 */
function test_capture_urls_from_the_database_lists_archives_and_untranslated_terms() {
	Seed::site( array( 'ro', 'en', 'ru' ) );
	register_post_type( 'devorba_event', array( 'public' => true, 'has_archive' => 'evenimente' ) );
	register_post_type( 'devorba_note', array( 'public' => true, 'has_archive' => true ) );
	register_taxonomy( 'devorba_place', 'post', array( 'public' => true ) );
	register_taxonomy( 'devorba_secret', 'post', array( 'public' => false ) );
	try {
		$ana     = wp_insert_user( array( 'user_login' => 'devorba_ana', 'user_pass' => wp_generate_password(), 'user_email' => 'ana@example.test' ) );
		$ion     = wp_insert_user( array( 'user_login' => 'devorba_ion', 'user_pass' => wp_generate_password(), 'user_email' => 'ion@example.test' ) );
		$nobody  = wp_insert_user( array( 'user_login' => 'devorba_nobody', 'user_pass' => wp_generate_password(), 'user_email' => 'nobody@example.test' ) );
		$post_ro = (int) wp_insert_post( array( 'post_title' => 'A ro', 'post_status' => 'publish', 'post_author' => $ana ) );
		$post_en = (int) wp_insert_post( array( 'post_title' => 'A en', 'post_status' => 'publish', 'post_author' => $ion ) );
		$draft   = (int) wp_insert_post( array( 'post_title' => 'A draft', 'post_status' => 'draft', 'post_author' => $nobody ) );
		$page_ru = (int) wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'P ru', 'post_status' => 'publish', 'post_author' => $nobody ) );
		$event   = (int) wp_insert_post( array( 'post_type' => 'devorba_event', 'post_title' => 'E en', 'post_status' => 'publish' ) );
		$place   = wp_insert_term( 'Chisinau', 'devorba_place' );
		$secret  = wp_insert_term( 'Secret', 'devorba_secret' );
		Seed::group( 'post_post', array( 'ro' => $post_ro, 'en' => $post_en ) );
		Seed::group( 'post_post', array( 'ru' => $draft ) );
		Seed::group( 'post_page', array( 'ru' => $page_ru ) );
		Seed::group( 'post_devorba_event', array( 'en' => $event ) );
		$blog = (int) wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Noutati', 'post_status' => 'publish', 'post_author' => $nobody ) );
		Seed::group( 'post_page', array( 'ro' => $blog ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', $blog );

		$urls = \DeVorba\Import\DbUrls::build(
			static function ( string $kind, int $id, string $lang, string $name = '' ): string {
				return 'https://src.example/' . $lang . '/' . $kind . '-' . ( 'archive' === $kind ? $name : $id . ( '' === $name ? '' : '-' . $name ) ) . '/';
			}
		);
	} finally {
		unregister_post_type( 'devorba_event' );
		unregister_post_type( 'devorba_note' );
		unregister_taxonomy( 'devorba_place' );
		unregister_taxonomy( 'devorba_secret' );
	}
	$of = static function ( string $pattern ) use ( $urls ): array {
		return array_values( preg_grep( $pattern, $urls ) );
	};
	devorba_assert_eq(
		$of( '#/archive-devorba_#' ),
		array(
			'https://src.example/ro/archive-devorba_event/',
			'https://src.example/ro/archive-devorba_note/',
			'https://src.example/en/archive-devorba_event/',
			'https://src.example/en/archive-devorba_note/',
			'https://src.example/ru/archive-devorba_event/',
			'https://src.example/ru/archive-devorba_note/',
		),
		'post type archives: every one in every language'
	);
	devorba_assert_eq(
		$of( '#/archive-post/#' ),
		array( 'https://src.example/ro/archive-post/', 'https://src.example/en/archive-post/', 'https://src.example/ru/archive-post/' ),
		'the posts page (the archive of post) in every language'
	);
	devorba_assert_eq(
		$of( '#/author-(' . $ana . '|' . $ion . '|' . $nobody . ')/#' ),
		array(
			'https://src.example/ro/author-' . $ana . '/',
			'https://src.example/ro/author-' . $ion . '/',
			'https://src.example/en/author-' . $ana . '/',
			'https://src.example/en/author-' . $ion . '/',
			'https://src.example/ru/author-' . $ana . '/',
			'https://src.example/ru/author-' . $ion . '/',
		),
		'author archives of the authors with published posts, in every language (no draft or page author)'
	);
	devorba_assert_eq( $of( '#-devorba_(place|secret)/$#' ), array( 'https://src.example/ro/term-' . $place['term_id'] . '-devorba_place/' ), 'the terms of a public taxonomy WPML does not translate, in the default language' );
	devorba_assert( ! in_array( 'https://src.example/ro/term-' . $secret['term_id'] . '-devorba_secret/', $urls, true ), 'never a private taxonomy' );
}

/**
 * 0.9.4 (a pilot migration): cancelling an import started again (--reset) left the site without
 * any translation. The earlier migration is put back.
 */
function test_cancel_of_a_restart_puts_the_earlier_migration_back() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$dump = static function () use ( $wpdb ): array {
		$out = array();
		foreach ( array( Installer::table(), Installer::import_log_table(), Store::strings_table(), Store::translations_table(), Store::locations_table() ) as $table ) {
			$out[ $table ] = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY 1, 2", ARRAY_A );
		}
		return $out;
	};
	$copies = static function () use ( $wpdb ): bool {
		$suppress = $wpdb->suppress_errors( true );
		$found    = null !== $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() . Engine::BACKUP_SUFFIX );
		$wpdb->suppress_errors( $suppress );
		return $found;
	};
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		$engine = new Engine();
		$engine->start( array() );
		devorba_impf_finish( $engine );
		$before = array( $dump(), get_option( Checks::MIGRATED_OPTION ), get_option( Engine::REPORT ), $engine->state(), get_option( 'devorba_settings' ) );
		devorba_assert( array() !== $before[0][ Installer::table() ] && array() !== $before[0][ Store::translations_table() ], 'the migration has links and strings' );
		devorba_assert( ! $copies(), 'a first import keeps no copies' );

		// Cancelled at once, then halfway through.
		foreach ( array( 0, 3 ) as $batches ) {
			( new Engine() )->restart( true, array( 'batch' => 2 ) );
			for ( $i = 0; $i < $batches; $i++ ) {
				( new Engine() )->run_batch();
			}
			devorba_assert_eq( get_option( Checks::MIGRATED_OPTION ), false, "after $batches batches: not migrated while it runs" );
			( new Engine() )->cancel();
			devorba_assert( $dump() === $before[0], "cancelled after $batches batches: every table is as before" );
			devorba_assert_eq( array( get_option( Checks::MIGRATED_OPTION ), get_option( Engine::REPORT ), ( new Engine() )->state(), get_option( 'devorba_settings' ) ), array_slice( $before, 1 ), 'the marker, report, state and settings too' );
			devorba_assert_eq( get_option( Engine::SNAPSHOT ), false, 'no snapshot left' );
			devorba_assert( ! $copies(), 'no copies left' );
		}

		// A restart that finishes drops the copies.
		( new Engine() )->restart( true, array() );
		devorba_assert( $copies(), 'the copies exist while it runs' );
		devorba_impf_finish( new Engine() );
		devorba_assert( ! $copies(), 'and are dropped when it finishes' );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
}

/**
 * A request that dies in the middle of a restart or of its cancel never loses the earlier
 * migration, and an import whose cancel stopped halfway cannot continue on emptied tables.
 */
function test_interrupted_restart_and_cancel_keep_the_earlier_migration() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$links = static function () use ( $wpdb ): array {
		return $wpdb->get_results( 'SELECT * FROM ' . Installer::table() . ' ORDER BY 1', ARRAY_A );
	};
	$die   = static function () {
		throw new \RuntimeException( 'killed' );
	};
	$dies  = static function ( callable $fn ): string {
		try {
			$fn();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	};
	$seen = array();
	$http = devorba_impf_http( $seen );
	try {
		( new Engine() )->start( array() );
		devorba_impf_finish( new Engine() );
		$before = array( $links(), get_option( Checks::MIGRATED_OPTION ), get_option( Engine::REPORT ) );

		// Killed while the marker goes (the state is saved, the tables are not emptied yet).
		add_action( 'delete_option_' . Checks::MIGRATED_OPTION, $die );
		devorba_assert_eq( $dies( static function () { ( new Engine() )->restart( true, array() ); } ), 'killed', 'the restart dies' );
		remove_action( 'delete_option_' . Checks::MIGRATED_OPTION, $die );
		$state = ( new Engine() )->state();
		devorba_assert( 'settings' === $state['step'] && ! $state['done'] && ! empty( $state['preparing'] ), 'an import in progress is left' );
		devorba_assert( (bool) get_option( Engine::ACTIVE ), 'with its flag (the admin notice shows it)' );
		devorba_assert_eq( devorba_impf_reason( static function () { ( new Engine() )->start( array() ); } ), 'running', 'a new start is refused: the copies stay' );
		( new Engine() )->cancel();
		devorba_assert_eq( array( $links(), get_option( Checks::MIGRATED_OPTION ), get_option( Engine::REPORT ) ), $before, 'cancelled: the earlier migration is back' );

		// Killed there again, then continued: the tables are emptied first.
		add_action( 'delete_option_' . Checks::MIGRATED_OPTION, $die );
		$dies( static function () { ( new Engine() )->restart( true, array() ); } );
		remove_action( 'delete_option_' . Checks::MIGRATED_OPTION, $die );
		( new Engine() )->run_batch();
		devorba_assert_eq( array( $links(), empty( ( new Engine() )->state()['preparing'] ) ), array( array(), true ), 'continued: the tables are emptied before the first step' );
		( new Engine() )->run_batch();

		// The cancel dies after it emptied and filled the tables.
		add_action( 'add_option_' . Checks::MIGRATED_OPTION, $die );
		devorba_assert_eq( $dies( static function () { ( new Engine() )->cancel(); } ), 'killed', 'the cancel dies' );
		remove_action( 'add_option_' . Checks::MIGRATED_OPTION, $die );
		devorba_assert( (bool) get_option( Engine::ACTIVE ), 'the import flag stays while the cancel is unfinished' );
		devorba_assert_eq( devorba_impf_reason( static function () { ( new Engine() )->run_batch(); } ), 'cancelling', 'the import cannot continue' );
		( new Engine() )->cancel();
		devorba_assert_eq( array( $links(), get_option( Checks::MIGRATED_OPTION ), get_option( Engine::REPORT ) ), $before, 'cancelled again: the earlier migration is back' );
		devorba_assert( ( new Engine() )->state()['done'], 'with its finished state' );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
}

/**
 * Import a small site whose sampled URLs answer what $handler says; returns the verification
 * and the text of the report.
 *
 * @return array{0:array,1:string}
 */
function devorba_impf_sampled( callable $handler ): array {
	devorba_impf_steps();
	devorba_impf_site();
	$seen = array();
	$http = devorba_impf_http( $seen, $handler );
	try {
		$engine = new Engine();
		$engine->start( array( 'batch' => 1000 ) );
		$v = devorba_impf_finish( $engine )['report']['verify'];
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	return array( $v, (string) get_option( Engine::REPORT )['text'] );
}

/**
 * Lessons of a course plugin send visitors to their course with a 302 (0.9.4 pilot).
 */
function test_verify_sample_accepts_temporary_redirects_of_the_site() {
	$home = untrailingslashit( (string) get_option( 'home' ) );
	list( $v, $text ) = devorba_impf_sampled(
		static function ( string $url ) use ( $home ) {
			if ( false !== strpos( $url, '/course-' ) ) {
				return 200;
			}
			$en = 0 === strpos( $url, $home . '/en/' );
			return array( 302, '', array( 'location' => $home . ( $en ? '/en' : '' ) . '/course-' . md5( $url ) . '/' ) );
		}
	);
	devorba_assert_eq( array( $v['urls']['ro']['ok'], $v['urls']['ro']['redirected'], $v['urls']['ro']['failed'] ), array( 0, $v['urls']['ro']['checked'], array() ), 'ro: temporary redirects to pages that answer 200 are counted apart' );
	devorba_assert_eq( $v['urls']['en']['redirected'], $v['urls']['en']['checked'], 'en: too' );
	devorba_assert( $v['ok'], 'they do not fail the verification' );
	$n = $v['urls']['ro']['checked'];
	devorba_assert( false !== strpos( $text, "  ro: 0 / {$n}, and {$n} redirected to a page that answers 200\n" ), 'the line of the language says so' );
	devorba_assert( false !== strpos( $text, 'Temporary redirects to another page' ), 'and why it is not a problem' );
}

function test_verify_sample_still_fails_on_other_redirects() {
	$home  = untrailingslashit( (string) get_option( 'home' ) );
	$cases = array(
		'permanent'     => array( 301, $home . '/en/other/', 200 ),
		'target is 404' => array( 302, $home . '/en/other/', 404 ),
		'other host'    => array( 302, 'https://evil.example/x/', 200 ),
		'other language' => array( 302, $home . '/other/', 200 ),
	);
	$case    = null;
	$handler = static function ( string $url ) use ( &$case, $home ) {
		if ( false !== strpos( $url, '/other/' ) ) {
			return $case[2];
		}
		return false !== strpos( $url, '/en/impf-post' ) || false !== strpos( $url, 'impf-post-en' ) ? array( $case[0], '', array( 'location' => $case[1] ) ) : 200;
	};
	devorba_impf_steps();
	devorba_impf_site();
	foreach ( $cases as $name => $case ) {
		$seen = array();
		$http = devorba_impf_http( $seen, $handler );
		try {
			$engine = new Engine();
			if ( 'permanent' !== $name ) {
				$engine->reset( true );
			}
			$engine->start( array( 'batch' => 1000 ) );
			$v = devorba_impf_finish( $engine )['report']['verify'];
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
		}
		devorba_assert_eq( count( $v['urls']['en']['failed'] ), 1, "{$name}: listed as a problem" );
		devorba_assert_eq( $v['urls']['en']['failed'][0][1], $case[0], "{$name}: with the code of the URL itself" );
		devorba_assert( ! $v['ok'], "{$name}: fails the verification" );
		if ( 'target is 404' === $name ) {
			devorba_assert( false !== strpos( (string) get_option( Engine::REPORT )['text'], '-> ' . $home . '/en/other/ (404)' ), 'the report says where the redirect leads' );
		}
	}
}

/**
 * A "coming soon" or login plugin that sends every page to one address: nothing was checked.
 */
function test_verify_sample_fails_when_every_url_goes_to_one_page() {
	$home = untrailingslashit( (string) get_option( 'home' ) );
	list( $v, $text ) = devorba_impf_sampled(
		static function ( string $url ) use ( $home ) {
			// Only ro is closed; en works.
			if ( false !== strpos( $url, '/coming-soon/' ) || 0 === strpos( $url, $home . '/en/' ) ) {
				return 200;
			}
			return array( 302, '', array( 'location' => $home . '/coming-soon/?from=' . rawurlencode( $url ) ) );
		}
	);
	devorba_assert_eq( array( $v['urls']['ro']['failed'], $v['urls']['en']['failed'] ), array( array(), array() ), 'no URL is a problem on its own' );
	devorba_assert( ! $v['ok'], 'every ro URL sent to the same page: the verification fails' );
	devorba_assert( false !== strpos( $text, 'nothing was checked: ' . $home . '/coming-soon/' ), 'the report names the page' );
}

/**
 * The page everything is sent to, and the home page, may be in the sample and answer 200.
 */
function test_verify_sample_fails_when_only_the_target_and_home_answer() {
	$home  = untrailingslashit( (string) get_option( 'home' ) );
	$login = '';
	$open  = array();
	devorba_impf_steps();
	$ids = devorba_impf_site();
	$login = get_permalink( $ids['page']['ro'] );
	$front = (int) wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Impf front', 'post_status' => 'publish' ) );
	Seed::group( 'post_page', array( 'ro' => $front ) );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $front );
	$open  = array( get_permalink( $front ) );
	$run   = static function ( bool $reset ) use ( &$open, &$login, $home ): array {
		$seen = array();
		$http = devorba_impf_http(
			$seen,
			static function ( string $url ) use ( &$open, &$login, $home ) {
				if ( 0 === strpos( $url, $home . '/en/' ) || 0 === strpos( $url, $login ) || in_array( $url, $open, true ) ) {
					return 200;
				}
				return array( 302, '', array( 'location' => $login . '?from=' . rawurlencode( $url ) ) );
			}
		);
		try {
			$engine = new Engine();
			if ( $reset ) {
				$engine->reset( true );
			}
			$engine->start( array( 'batch' => 1000 ) );
			return devorba_impf_finish( $engine )['report']['verify'];
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
		}
	};
	$v = $run( false );
	devorba_assert_eq( array( $v['urls']['ro']['ok'], $v['urls']['ro']['failed'] ), array( 2, array() ), 'the login page and the home page are sampled and answer 200' );
	devorba_assert( ! $v['ok'], 'but nothing else was checked: the verification fails' );
	$open[] = get_permalink( $ids['post']['ro'] );
	$v    = $run( true );
	devorba_assert_eq( $v['urls']['ro']['ok'], 3, 'another page answers 200 too' );
	devorba_assert( $v['ok'], 'then one common target is fine (a site with one course)' );
}

/**
 * A slow redirect whose target no longer fits the batch: the next batch asks only the target.
 */
function test_verify_sample_redirect_split_between_batches() {
	devorba_impf_steps();
	devorba_impf_site();
	$home   = untrailingslashit( (string) get_option( 'home' ) );
	$slow   = '';
	$budget = static function () {
		return 1;
	};
	$seen = array();
	$http = devorba_impf_http(
		$seen,
		static function ( string $url ) use ( $home, &$slow ) {
			if ( false !== strpos( $url, '/course/' ) ) {
				return 200;
			}
			if ( '' !== $slow ) {
				return 200;
			}
			// The first URL of a batch: its answer leaves less than MIN_REQUEST seconds.
			$slow = $url;
			usleep( 700000 );
			return array( 302, '', array( 'location' => $home . ( 0 === strpos( $url, $home . '/en/' ) ? '/en' : '' ) . '/course/' ) );
		}
	);
	add_filter( 'devorba/import/verify_budget', $budget );
	try {
		$engine = new Engine();
		$engine->start( array( 'batch' => 1000 ) );
		$v = devorba_impf_finish( $engine )['report']['verify'];
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		remove_filter( 'devorba/import/verify_budget', $budget );
	}
	$asked = array_count_values( array_column( $seen, 0 ) );
	devorba_assert_eq( $asked[ $slow ], 1, 'the slow URL is requested once' );
	devorba_assert_eq( $v['urls']['ro']['redirected'] + $v['urls']['en']['redirected'], 1, 'and counted as redirected' );
	devorba_assert_eq( array( $v['urls']['ro']['failed'], $v['urls']['en']['failed'] ), array( array(), array() ), 'not as a problem' );
	devorba_assert_eq( $v['urls']['ro']['checked'] + $v['urls']['en']['checked'], 6, 'every URL is counted once' );
	devorba_assert( ! isset( $v['hop'] ) && $v['ok'], 'nothing is left over, the verification passes' );
}

/**
 * 0.9.7: a server that limits the requests at the same time leaves some without an answer. Such a URL
 * is asked again once; one that never answers is reported as that, not as a status code.
 */
function test_verification_asks_again_when_there_is_no_answer() {
	devorba_test_langs( array( 'ro', 'en' ) );
	$request = new \ReflectionMethod( Verify::class, 'request' );
	$request->setAccessible( true );
	$count = array();
	$seen  = array();
	$http  = devorba_impf_http(
		$seen,
		static function ( $url ) use ( &$count ) {
			$count[ $url ] = ( $count[ $url ] ?? 0 ) + 1;
			if ( false !== strpos( $url, '/busy/' ) ) {
				return 1 === $count[ $url ] ? new \WP_Error( 'http_request_failed', 'busy' ) : 200;
			}
			return false !== strpos( $url, '/dead' ) ? new \WP_Error( 'http_request_failed', 'dead' ) : 200;
		}
	);
	$wait = static function () { return 0; };
	add_filter( Verify::RETRY_WAIT_FILTER, $wait );
	try {
		devorba_assert_eq( $request->invoke( null, home_url_raw( '/busy/' ), 3 )['code'], 200, 'answered the second time' );
		devorba_assert_eq( $count[ home_url_raw( '/busy/' ) ], 2, 'asked twice' );
		devorba_assert_eq( $request->invoke( null, home_url_raw( '/ok/' ), 3 )['code'], 200, 'an answer' );
		devorba_assert_eq( $count[ home_url_raw( '/ok/' ) ], 1, 'is not asked again' );
		list( $lines, $errors ) = Verify::with_status( array( home_url_raw( '/busy/x/' ) ) );
		devorba_assert_eq( array( $lines, $errors ), array( array( home_url_raw( '/busy/x/' ) . ' 200' ), 0 ), 'capture-urls --status too' );
		for ( $i = 1; $i <= 8; $i++ ) {
			devorba_assert_eq( $request->invoke( null, home_url_raw( "/dead{$i}/" ), 3 )['code'], 0, 'no answer' );
		}
		devorba_assert_eq( array( $count[ home_url_raw( '/dead5/' ) ], $count[ home_url_raw( '/dead6/' ) ] ), array( 2, 1 ), 'a site that never answers is not asked twice for every URL' );
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
		remove_filter( Verify::RETRY_WAIT_FILTER, $wait );
		$reset = new \ReflectionProperty( Verify::class, 'failed_retries' );
		$reset->setAccessible( true );
		$reset->setValue( null, 0 );
	}
}
