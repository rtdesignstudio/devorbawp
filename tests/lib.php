<?php
/**
 * Minimal assertion library shared by unit (tests/run.php) and WordPress
 * integration (tests/wp/run.php) tests.
 */
if ( ! defined( 'DEVORBA_TEST_ROOT' ) ) {
	define( 'DEVORBA_TEST_ROOT', dirname( __DIR__ ) );
}

$GLOBALS['devorba_tests'] = array( 'pass' => 0, 'fail' => 0 );

function devorba_assert( $cond, $msg ) {
	if ( $cond ) {
		$GLOBALS['devorba_tests']['pass']++;
		echo "PASS: {$msg}\n";
	} else {
		$GLOBALS['devorba_tests']['fail']++;
		echo "FAIL: {$msg}\n";
	}
}

function devorba_assert_eq( $actual, $expected, $msg ) {
	$ok = ( $actual === $expected );
	if ( ! $ok ) {
		$msg .= ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')';
	}
	devorba_assert( $ok, $msg );
}

function devorba_test_summary() {
	$t = $GLOBALS['devorba_tests'];
	echo "\n{$t['pass']} passed, {$t['fail']} failed\n";
	exit( $t['fail'] > 0 ? 1 : 0 );
}
