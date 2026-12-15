<?php
/**
 * WordPress integration test runner. Usage:
 *   wp --path=.dev/wp eval-file tests/wp/run.php
 *
 * Every test_* function defined by a tests/wp/test-*.php file runs between
 * START TRANSACTION and ROLLBACK, with the object cache flushed first.
 *
 * It refuses to run on any database but the dedicated test ones (tests/db-guard.php): some tests
 * really DROP {prefix}icl_* tables, and real WPML sites share the MySQL server.
 */
require_once __DIR__ . '/../db-guard.php';
if ( ! defined( 'DB_NAME' ) || ! devorba_test_db_allowed( (string) DB_NAME ) ) {
	fwrite( STDERR, 'Refusing to run the integration tests: the database is ' . ( defined( 'DB_NAME' ) ? '"' . DB_NAME . '"' : 'not configured' ) . ', not one of the dedicated test databases (' . implode( ', ', DEVORBA_TEST_DATABASES ) . "). They DROP tables. Run them with: wp --path=.dev/wp eval-file tests/wp/run.php\n" );
	exit( 1 );
}
require_once __DIR__ . '/lib.php';

// Enables the @internal test seams of the plugin (Checks::$multisite_override); never defined on a real site.
define( 'DEVORBA_TESTING', true );

// wp_head() reads SERVER_NAME once active plugins (SCF, CF7) enqueue assets; the CLI has none.
$_SERVER['SERVER_NAME'] = isset( $_SERVER['SERVER_NAME'] ) ? $_SERVER['SERVER_NAME'] : '127.0.0.1';

// Tests run under WP-CLI, where content translations are off by default.
add_filter( 'devorba/gettext_in_cli', '__return_true' );

// Messages are compared in English, but the test language context is ro, whose catalog would
// translate them: the plugin's own catalog is not loaded (also not just in time). The catalog
// tests (test-i18n.php) remove this filter while they run.
function devorba_test_skip_plugin_catalog( $override, $domain = '' ) {
	return 'devorba' === $domain ? true : $override;
}
add_filter( 'override_load_textdomain', 'devorba_test_skip_plugin_catalog', 1, 2 );
unload_textdomain( 'devorba', true );

// The WooCommerce integration (off by default) must be on at boot for the WooCommerce tests:
// bin/test.sh turns it on before running them.
if ( ! \DeVorba\Integrations\Woocommerce\Toggle::enabled() || 0 === \DeVorba\Integrations\Woocommerce\Module::$inits ) {
	devorba_test_enable_woo();
	fwrite( STDERR, "The WooCommerce integration was off when the test site booted; it is on now. Run the tests again (bin/test.sh turns it on first).\n" );
	exit( 1 );
}

// Optional filter (bin/test.sh --filter X): only the test files whose name contains X.
$devorba_filter = isset( $args[0] ) ? (string) $args[0] : '';

global $wpdb;
foreach ( glob( __DIR__ . '/test-*.php' ) as $file ) {
	if ( '' !== $devorba_filter && false === strpos( basename( $file ), $devorba_filter ) ) {
		continue;
	}
	$before = get_defined_functions()['user'];
	require_once $file;
	$new = array_diff( get_defined_functions()['user'], $before );
	foreach ( $new as $fn ) {
		if ( 0 !== strpos( $fn, 'test_' ) ) {
			continue;
		}
		wp_cache_flush();
		\DeVorba\Core\Settings::flush_cache();
		$wpdb->query( 'START TRANSACTION' );
		devorba_test_reset_request();
		\DeVorba\Core\Sync::reset();
		\DeVorba\Integrations\Acf\Fields::flush();
		\DeVorba\Integrations\Acf\LoadLinks::flush();
		$hooks = devorba_test_snapshot_hooks();
		echo '# ' . basename( $file ) . ' :: ' . $fn . "\n";
		try {
			$fn();
		} catch ( \Throwable $e ) {
			devorba_assert( false, $fn . ' threw ' . get_class( $e ) . ': ' . $e->getMessage() );
		}
		$wpdb->query( 'ROLLBACK' );
		// The rollback restores the stored settings without firing the option hooks.
		wp_cache_flush();
		\DeVorba\Core\Settings::flush_cache();
		devorba_test_restore_hooks( $hooks );
		devorba_test_reset_request();
		\DeVorba\Core\Sync::reset();
		\DeVorba\Integrations\Acf\Fields::flush();
		\DeVorba\Integrations\Acf\LoadLinks::flush();
	}
}
devorba_test_summary();
