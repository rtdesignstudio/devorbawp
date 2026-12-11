<?php
/** Unit test runner (no WordPress). Usage: php tests/run.php */
require __DIR__ . '/lib.php';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
foreach ( glob( __DIR__ . '/unit/test-*.php' ) as $file ) {
	require $file;
}
devorba_test_summary();
