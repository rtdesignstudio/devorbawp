<?php
/**
 * Field mode resolution: settings > devorba/field_mode filter > XML config > copy_once.
 */

use DeVorba\Core\FieldModes;
use DeVorba\Core\Settings;

function test_field_mode_filter_between_settings_and_config() {
	$undo = devorba_config_use( array( __DIR__ . '/../fixtures/theme-config.xml' ) );
	devorba_assert_eq( FieldModes::mode( 'coords' ), 'copy', 'config value without a filter' );

	$seen = array();
	$cb   = static function ( $mode, $key, $post_id ) use ( &$seen ) {
		$seen[] = array( $key, $post_id );
		return 'coords' === $key || 'fresh_key' === $key ? 'translate' : $mode;
	};
	add_filter( 'devorba/field_mode', $cb, 10, 3 );

	devorba_assert_eq( FieldModes::mode( 'coords', 42 ), 'translate', 'filter beats the XML config' );
	devorba_assert_eq( FieldModes::mode( 'fresh_key', 7 ), 'translate', 'filter beats the default' );
	devorba_assert_eq( $seen[0], array( 'coords', 42 ), 'filter receives key and post id' );
	devorba_assert_eq( FieldModes::mode( 'other_key' ), 'copy_once', 'null from the filter falls through to the default' );

	Settings::update( array_merge( Settings::get(), array( 'fields' => array( 'coords' => 'ignore' ) ) ) );
	devorba_assert_eq( FieldModes::mode( 'coords', 42 ), 'ignore', 'settings beat the filter' );

	$before = count( $seen );
	devorba_assert_eq( FieldModes::mode( '_thumbnail_id', 42 ), 'ignore', 'internal keys are ignored' );
	devorba_assert_eq( count( $seen ), $before, 'filter not consulted for internal keys' );

	remove_filter( 'devorba/field_mode', $cb, 10 );
	$undo();
}

function test_field_mode_post_id_reaches_filter_from_duplicator() {
	devorba_test_langs();
	$ids = array();
	$cb  = static function ( $mode, $key, $post_id ) use ( &$ids ) {
		if ( 'devorba_fm_probe' === $key ) {
			$ids[] = $post_id;
		}
		return $mode;
	};
	add_filter( 'devorba/field_mode', $cb, 10, 3 );
	$src = devorba_test_post( array(), 'ro' );
	update_post_meta( $src, 'devorba_fm_probe', 'x' );
	devorba_duplicate_post( $src, 'en' );
	remove_filter( 'devorba/field_mode', $cb, 10 );
	devorba_assert( in_array( $src, $ids, true ), 'Duplicator passes the source post id to the filter' );
}
