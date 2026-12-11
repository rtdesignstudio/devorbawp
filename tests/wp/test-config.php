<?php
use DeVorba\Config\Reader;
use DeVorba\Core\FieldModes;
use DeVorba\Core\Settings;

function devorba_config_use( array $files ): callable {
	$cb = static function () use ( $files ) {
		return $files;
	};
	add_filter( 'devorba/config_files', $cb );
	Reader::flush();
	return static function () use ( $cb ) {
		remove_filter( 'devorba/config_files', $cb );
		Reader::flush();
	};
}

function devorba_config_tmp( string $xml ): string {
	$path = wp_tempnam( 'devorba-config.xml' );
	file_put_contents( $path, $xml );
	return $path;
}

function test_theme_overrides_plugin() {
	$fix   = __DIR__ . '/../fixtures';
	$undo  = devorba_config_use( array( $fix . '/plugin-config.xml', $fix . '/theme-config.xml' ) );
	$conf  = Reader::load();
	devorba_assert_eq( $conf['custom_fields']['_yoast_wpseo_title'], 'translate', 'theme (later) overrides plugin' );
	devorba_assert_eq( $conf['custom_fields']['_yoast_wpseo_metadesc'], 'translate', 'plugin-only field kept' );
	devorba_assert_eq( $conf['admin_texts']['theme_opts'], array( 'email' => true, 'phone' => true ), 'admin texts deep-merged' );
	devorba_assert_eq( FieldModes::mode( '_yoast_wpseo_title' ), 'translate', 'FieldModes reads config' );
	devorba_assert_eq( FieldModes::mode( 'unknown_key' ), 'copy_once', 'default mode copy_once' );
	devorba_assert_eq( FieldModes::mode( '_thumbnail_id' ), 'ignore', 'internal key never copied' );
	$undo();
}

function test_settings_override_config() {
	$undo = devorba_config_use( array( __DIR__ . '/../fixtures/theme-config.xml' ) );
	devorba_assert_eq( FieldModes::mode( 'coords' ), 'copy', 'config value' );
	Settings::update( array_merge( Settings::get(), array( 'fields' => array( 'coords' => 'ignore' ) ) ) );
	devorba_assert_eq( FieldModes::mode( 'coords' ), 'ignore', 'settings fields beat config' );

	devorba_assert( devorba_is_translatable_post_type( 'serviciu' ), 'config type translatable' );
	devorba_assert( ! devorba_is_translatable_post_type( 'act_local' ), 'config translate=0' );
	devorba_assert( devorba_is_translatable_taxonomy( 'localitate' ), 'config taxonomy translatable' );
	devorba_assert( ! devorba_is_translatable_post_type( 'nothing_here' ), 'unlisted type not translatable' );
	Settings::update( array_merge( Settings::get(), array( 'post_types' => array( 'serviciu' => 0, 'act_local' => 1 ), 'taxonomies' => array( 'localitate' => 0 ) ) ) );
	devorba_assert( ! devorba_is_translatable_post_type( 'serviciu' ), 'settings 0 beats config 1' );
	devorba_assert( devorba_is_translatable_post_type( 'act_local' ), 'settings 1 beats config 0' );
	devorba_assert( ! devorba_is_translatable_taxonomy( 'localitate' ), 'settings taxonomy beats config' );
	$undo();
}

function test_cache_rebuilds_on_mtime_change() {
	$path = devorba_config_tmp( '<wpml-config><custom-fields><custom-field action="copy">x</custom-field></custom-fields></wpml-config>' );
	$undo = devorba_config_use( array( $path ) );
	devorba_assert_eq( Reader::load()['custom_fields']['x'], 'copy', 'first load' );
	$stored = get_option( Reader::OPTION );
	devorba_assert( is_array( $stored ) && isset( $stored['key'], $stored['data'] ), 'cache option written' );
	devorba_assert_eq( Reader::load(), $stored['data'], 'second load served from cache' );

	file_put_contents( $path, '<wpml-config><custom-fields><custom-field action="translate">x</custom-field></custom-fields></wpml-config>' );
	touch( $path, time() + 100 );
	clearstatcache();
	devorba_assert_eq( Reader::load()['custom_fields']['x'], 'translate', 'mtime change rebuilds' );
	$undo();
	unlink( $path );
}

function test_cache_flushes_on_theme_and_plugin_hooks() {
	Reader::init();
	update_option( Reader::OPTION, array( 'key' => 'k', 'data' => array() ), false );
	do_action( 'switch_theme' );
	devorba_assert_eq( get_option( Reader::OPTION, 'gone' ), 'gone', 'switch_theme clears cache' );
	update_option( Reader::OPTION, array( 'key' => 'k', 'data' => array() ), false );
	do_action( 'activated_plugin', 'x/x.php' );
	devorba_assert_eq( get_option( Reader::OPTION, 'gone' ), 'gone', 'activated_plugin clears cache' );
}

function test_config_cache_option_autoloaded() {
	$undo = devorba_config_use( array( __DIR__ . '/../fixtures/theme-config.xml' ) );
	Reader::load();
	global $wpdb;
	$auto = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Reader::OPTION ) );
	devorba_assert( in_array( $auto, array( 'yes', 'on', 'auto-on' ), true ), 'cache option autoloaded: no extra query per request (got ' . $auto . ')' );
	$undo();
}

function test_config_files_restated_only_on_admin_requests() {
	$path = devorba_config_tmp( '<wpml-config><custom-fields><custom-field action="copy">x</custom-field></custom-fields></wpml-config>' );
	$undo = devorba_config_use( array( $path ) );
	devorba_assert_eq( Reader::load()['custom_fields']['x'], 'copy', 'first load builds the cache' );
	file_put_contents( $path, '<wpml-config><custom-fields><custom-field action="translate">x</custom-field></custom-fields></wpml-config>' );
	touch( $path, time() + 200 );
	clearstatcache();
	$stat = 0;
	$spy  = static function ( $files ) use ( &$stat ) {
		$stat++;
		return $files;
	};
	add_filter( 'devorba/config_files', $spy, 20 );
	add_filter( 'devorba/config_revalidate', '__return_false' );
	devorba_assert_eq( Reader::load()['custom_fields']['x'], 'copy', 'front request trusts the cache' );
	devorba_assert_eq( $stat, 0, 'front request does not look for config files' );
	remove_filter( 'devorba/config_revalidate', '__return_false' );
	devorba_assert_eq( Reader::load()['custom_fields']['x'], 'translate', 'admin request re-stats and rebuilds' );
	remove_filter( 'devorba/config_files', $spy, 20 );
	$undo();
	unlink( $path );
}

function test_config_cache_keyed_by_plugin_version() {
	$undo   = devorba_config_use( array( __DIR__ . '/../fixtures/theme-config.xml' ) );
	$fresh  = Reader::load();
	$stored = get_option( Reader::OPTION );
	$stored['data']    = Reader::empty_config();
	$stored['version'] = '0.0.0-old';
	update_option( Reader::OPTION, $stored, true );
	add_filter( 'devorba/config_revalidate', '__return_false' );
	devorba_assert_eq( Reader::load(), $fresh, 'a cache built by another plugin version is rebuilt' );
	remove_filter( 'devorba/config_revalidate', '__return_false' );
	$undo();
}

function test_config_merge_keeps_numeric_names() {
	$a    = devorba_config_tmp( '<wpml-config><custom-fields><custom-field action="copy">100</custom-field><custom-field action="copy">200</custom-field></custom-fields></wpml-config>' );
	$b    = devorba_config_tmp( '<wpml-config><custom-fields><custom-field action="translate">100</custom-field></custom-fields></wpml-config>' );
	$undo = devorba_config_use( array( $a, $b ) );
	$conf = Reader::load();
	devorba_assert_eq( $conf['custom_fields'], array( 100 => 'translate', 200 => 'copy' ), 'numeric field names keep their keys; the later file wins' );
	$undo();
	unlink( $a );
	unlink( $b );
}

function test_files_lists_theme_config_and_filter() {
	$dir = get_stylesheet_directory();
	devorba_assert( in_array( $dir . '/wpml-config.xml', Reader::files(), true ) === is_file( $dir . '/wpml-config.xml' ), 'child theme file listed iff present' );
	$tmp = devorba_config_tmp( '<wpml-config/>' );
	$cb  = static function ( $f ) use ( $tmp ) {
		$f[] = $tmp;
		$f[] = '/nonexistent/devorba-config.xml';
		return $f;
	};
	add_filter( 'devorba/config_files', $cb );
	$files = Reader::files();
	devorba_assert( in_array( $tmp, $files, true ), 'filter adds file' );
	devorba_assert( ! in_array( '/nonexistent/devorba-config.xml', $files, true ), 'missing files dropped' );
	remove_filter( 'devorba/config_files', $cb );
	unlink( $tmp );
}
