<?php
/**
 * Loaded with `wp --require` before WordPress, for tests that need a fresh request
 * (see devorba_test_subprocess()). Reads DEVORBA_TEST_BOOT (JSON):
 *   settings: array merged over the stored devorba_settings option,
 *   consts:   constants to define before the plugin boots.
 */
$devorba_boot = json_decode( (string) getenv( 'DEVORBA_TEST_BOOT' ), true );
if ( ! is_array( $devorba_boot ) ) {
	return;
}
foreach ( isset( $devorba_boot['consts'] ) ? (array) $devorba_boot['consts'] : array() as $devorba_name => $devorba_value ) {
	if ( ! defined( $devorba_name ) ) {
		define( $devorba_name, $devorba_value );
	}
}
if ( ! empty( $devorba_boot['settings'] ) ) {
	$devorba_patch = (array) $devorba_boot['settings'];
	// Hooks registered before WordPress loads are picked up by WP_Hook::build_preinitialized_hooks().
	$GLOBALS['wp_filter']['option_devorba_settings'][10][] = array(
		'function'      => static function ( $value ) use ( $devorba_patch ) {
			return array_replace( is_array( $value ) ? $value : array(), $devorba_patch );
		},
		'accepted_args' => 1,
	);
}
