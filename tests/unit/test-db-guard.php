<?php
/**
 * The integration runner refuses every database but the dedicated test ones.
 */
require_once __DIR__ . '/../db-guard.php';

foreach ( array( 'devorba_test', 'devorba_smoke', 'devorba_e2e', 'devorba_wp65' ) as $name ) {
	devorba_assert( devorba_test_db_allowed( $name ), 'test database allowed: ' . $name );
}
foreach ( array( 'shop_live', 'client_wp2', 'portal_on24', 'travel018', '', 'devorba_test2', 'DEVORBA_TEST', ' devorba_test', 'devorba_smoke ', 'devorba', 'devorba_e2e2', 'devorba_wp' ) as $name ) {
	devorba_assert( ! devorba_test_db_allowed( $name ), 'database refused: ' . json_encode( $name ) );
}

// The runner itself stops before loading any test file on another database.
$devorba_guard_out  = array();
$devorba_guard_exit = 0;
exec( 'php ' . escapeshellarg( dirname( __DIR__ ) . '/wp/run.php' ) . ' 2>&1', $devorba_guard_out, $devorba_guard_exit );
devorba_assert( 0 !== $devorba_guard_exit, 'the runner exits non-zero without a test database (exit ' . $devorba_guard_exit . ')' );
devorba_assert( false !== strpos( implode( "\n", $devorba_guard_out ), 'Refusing to run' ), 'the runner says why it refuses' );

// With a WordPress database that is not a test one (nothing is loaded or connected: the guard
// runs first).
$devorba_guard_out  = array();
$devorba_guard_exit = 0;
exec( 'php -r ' . escapeshellarg( 'define( "DB_NAME", "shop_live" ); require ' . var_export( dirname( __DIR__ ) . '/wp/run.php', true ) . ';' ) . ' 2>&1', $devorba_guard_out, $devorba_guard_exit );
devorba_assert( 0 !== $devorba_guard_exit && false !== strpos( implode( "\n", $devorba_guard_out ), '"shop_live"' ), 'the runner refuses a real site database: ' . implode( ' ', $devorba_guard_out ) );
