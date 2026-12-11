<?php
/**
 * Scanner results kept in the database: where each string appears and the last scan.
 */

use DeVorba\Strings\Scanner;
use DeVorba\Strings\Sources;
use DeVorba\Strings\Store;

/**
 * Write $files (relative path => PHP code) under a new temporary directory; returns its path.
 */
function devorba_scan_tmp_dir( array $files ): string {
	$dir = trailingslashit( get_temp_dir() ) . 'devorba-scan-' . wp_generate_password( 8, false );
	foreach ( $files as $relative => $code ) {
		wp_mkdir_p( dirname( $dir . '/' . $relative ) );
		file_put_contents( $dir . '/' . $relative, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	return $dir;
}

function devorba_scan_rm_dir( string $dir ): void {
	foreach ( (array) glob( $dir . '/{,.}*', GLOB_BRACE ) as $path ) {
		if ( in_array( basename( (string) $path ), array( '.', '..' ), true ) ) {
			continue;
		}
		is_dir( (string) $path ) ? devorba_scan_rm_dir( (string) $path ) : unlink( (string) $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}

function test_scan_stores_locations_and_last_scan() {
	global $wpdb;
	devorba_test_langs();
	$old  = Store::register( 'zz-scan', md5( 'Zz known' ), 'Zz known' );
	$code = "<?php\n" . str_repeat( "__( 'Zz located', 'zz-scan' );\n", 7 ) . "__( 'Zz known', 'zz-scan' ); __( 'Zz known', 'zz-scan' );\n";
	$dir  = devorba_scan_tmp_dir(
		array(
			'header.php'     => $code,
			'sub/footer.php' => "<?php\n__( 'Zz located', 'zz-scan' );\n",
		)
	);
	try {
		delete_option( 'devorba_strings_last_scan' );
		$found = Scanner::scan_dir( $dir );
		devorba_assert_eq( array( $found[0]['file'] ?? null, $found[0]['line'] ?? null ), array( 'header.php', 2 ), 'scan_dir rows carry file and line' );

		Scanner::register( $found, '', true );
		devorba_assert_eq( get_option( 'devorba_strings_last_scan', 'none' ), 'none', 'a dry run does not record a scan' );
		devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::locations_table() . " WHERE string_id = {$old}" ), 0, 'a dry run stores no locations' ); // phpcs:ignore WordPress.DB

		$before = time();
		Scanner::register( $found );
		$id = (int) ( Store::find( 'zz-scan', md5( 'Zz located' ) )['id'] ?? 0 );
		devorba_assert( $id > 0, 'the new string is registered' );
		$locations = Store::locations_of( array( $id, $old ) );
		devorba_assert_eq( $locations[ $id ] ?? null, array( 'header.php:2', 'header.php:3', 'header.php:4', 'header.php:5', 'header.php:6' ), 'at most 5 locations per string, in scan order, relative to the scanned root' );
		devorba_assert_eq( $locations[ $old ] ?? null, array( 'header.php:9' ), 'a known string gets its location too, once per file:line' );
		devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::locations_table() . " WHERE string_id = {$id}" ), 5, 'five rows stored' ); // phpcs:ignore WordPress.DB

		$last = get_option( 'devorba_strings_last_scan' );
		devorba_assert_eq( $last['new'] ?? null, array( $id ), 'the last scan lists the new string id only' );
		devorba_assert( isset( $last['time'] ) && $last['time'] >= $before && $last['time'] <= time(), 'the last scan time' );
		devorba_assert_eq( $last['source'] ?? null, 'other:zz-scan', 'the last scan source' );
		devorba_assert( in_array( $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'devorba_strings_last_scan'" ), array( 'no', 'off' ), true ), 'the last scan is not autoloaded' ); // phpcs:ignore WordPress.DB

		// A new scan of the source replaces the locations.
		file_put_contents( $dir . '/header.php', "<?php\n\n__( 'Zz located', 'zz-scan' );\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		Scanner::register( Scanner::scan_dir( $dir ) );
		$locations = Store::locations_of( array( $id, $old ) );
		devorba_assert_eq( $locations[ $id ] ?? null, array( 'header.php:3', 'sub/footer.php:2' ), 'locations replaced on the next scan' );
		devorba_assert( ! isset( $locations[ $old ] ), 'a string no longer found loses its locations' );
		devorba_assert_eq( get_option( 'devorba_strings_last_scan' )['new'] ?? null, array(), 'nothing new on the second scan' );

		// Only the filtered domain is touched.
		$other = Store::register( 'zz-scan-b', md5( 'B' ), 'B' );
		Store::replace_locations( array( 'zz-scan-b' ), array( $other => array( array( 'b.php', 7 ) ) ) );
		Scanner::register( Scanner::scan_dir( $dir ), 'zz-scan-b' );
		devorba_assert_eq( Store::locations_of( array( $other ) )[ $other ] ?? null, array( 'b.php:7' ), 'a domain filter leaves other domains alone' );
		devorba_assert_eq( Store::locations_of( array( $id ) )[ $id ] ?? null, array( 'header.php:3', 'sub/footer.php:2' ), 'and the scanned rows outside the filter' );

		Store::delete( $id );
		devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::locations_table() . " WHERE string_id = {$id}" ), 0, 'deleting a string deletes its locations' ); // phpcs:ignore WordPress.DB
	} finally {
		devorba_scan_rm_dir( $dir );
	}
}

/**
 * Upgrading from schema 3 creates the locations table and leaves the existing rows alone.
 *
 * DDL commits the open transaction, so the runner's rollback cannot undo this test: the table is
 * dropped first, before anything is written (nothing of this test is committed by the DROP), no
 * settings are changed, and everything written afterwards (the string, its translation, the
 * options) is removed or restored by hand, then checked. A new transaction is opened at the end
 * for the runner's rollback.
 */
function test_upgrade_from_db_3_adds_locations_table() {
	global $wpdb;
	$table = Store::locations_table();
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB
	$options   = array( 'devorba_settings', 'devorba_db_version', Store::VERSION_OPTION, 'devorba_version' );
	$snapshot  = static function () use ( $wpdb, $options ): array {
		$out = array();
		foreach ( $options as $name ) {
			$out[ $name ] = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB
		}
		return $out;
	};
	$saved     = $snapshot();
	$checksums = static function () use ( $wpdb ): array {
		$out = array();
		foreach ( array( Store::strings_table(), Store::translations_table(), \DeVorba\Installer::table() ) as $t ) {
			$out[ $t ] = $wpdb->get_row( "CHECKSUM TABLE {$t}", ARRAY_A )['Checksum'] ?? null; // phpcs:ignore WordPress.DB
		}
		return $out;
	};
	$id = 0;
	try {
		$id = Store::register( 'zz-upgrade', md5( 'Kept' ), 'Kept' );
		Store::set_translation( $id, 'en', 'Kept en' );
		$before = $checksums();
		update_option( 'devorba_db_version', 3 );
		\DeVorba\Plugin::maybe_install();
		devorba_assert_eq( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), $table, 'the locations table is created' );
		devorba_assert_eq( $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ), array( 'id', 'string_id', 'file', 'line' ), 'its columns' ); // phpcs:ignore WordPress.DB
		devorba_assert_eq( (int) get_option( 'devorba_db_version' ), DEVORBA_DB_VERSION, 'schema version upgraded' );
		devorba_assert_eq( $checksums(), $before, 'existing rows untouched' );
		devorba_assert_eq( Store::find( 'zz-upgrade', md5( 'Kept' ) )['value'] ?? null, 'Kept', 'the string is still there' );
	} finally {
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			\DeVorba\Installer::install();
		}
		Store::delete( $id );
		foreach ( $saved as $name => $value ) {
			if ( null === $value ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB
			} else {
				$wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB
			}
		}
		wp_cache_flush();
		Store::reset_state();
		devorba_assert_eq( $snapshot(), $saved, 'no option changed by the test is left behind' );
		devorba_assert_eq( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Store::strings_table() . ' WHERE domain = %s', 'zz-upgrade' ) ), 0, 'no string left behind' ); // phpcs:ignore WordPress.DB
		devorba_assert_eq( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Store::translations_table() . ' WHERE string_id = %d', $id ) ), 0, 'no translation left behind' ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'START TRANSACTION' );
		\DeVorba\Plugin::maybe_upgrade(); // Consumes the site-string registration the upgrade scheduled, inside the rolled-back transaction.
	}
}

/**
 * A theme overriding a plugin's templates calls __( '…', 'plugin-domain' ): a scan of the theme
 * must not replace the plugin strings' locations with theme paths.
 */
function test_scan_of_a_source_replaces_only_its_own_locations() {
	devorba_test_langs();
	$plugin_source = 'plugin:contact-form-7/wp-contact-form-7.php';
	$theme_source  = 'theme:' . get_stylesheet();
	$theme_domain  = Sources::domains_of( $theme_source )[0];
	$plugin_dir    = devorba_scan_tmp_dir( array( 'includes/form.php' => "<?php\n__( 'Zz send', 'contact-form-7' );\n" ) );
	$theme_dir     = devorba_scan_tmp_dir(
		array(
			'contact-form-7/override.php' => "<?php\n\n__( 'Zz send', 'contact-form-7' );\n__( 'Zz override only', 'contact-form-7' );\n__( 'Zz theme', '{$theme_domain}' );\n__( 'Zz core', 'default' );\n",
		)
	);
	try {
		Scanner::register( Scanner::scan_dir( $plugin_dir ), '', false, $plugin_source );
		$send = (int) Store::find( 'contact-form-7', md5( 'Zz send' ) )['id'];
		devorba_assert_eq( Store::locations_of( array( $send ) )[ $send ] ?? null, array( 'includes/form.php:2' ), 'the plugin scan stores the plugin location' );
		devorba_assert_eq( get_option( 'devorba_strings_last_scan' )['source'] ?? null, $plugin_source, 'the plugin scan records its source' );

		Scanner::register( Scanner::scan_dir( $theme_dir ), '', false, $theme_source );
		$only  = (int) Store::find( 'contact-form-7', md5( 'Zz override only' ) )['id'];
		$theme = (int) Store::find( $theme_domain, md5( 'Zz theme' ) )['id'];
		$core  = (int) Store::find( 'default', md5( 'Zz core' ) )['id'];
		$locations = Store::locations_of( array( $send, $only, $theme, $core ) );
		devorba_assert_eq( $locations[ $send ] ?? null, array( 'includes/form.php:2' ), 'the theme scan keeps the plugin string locations' );
		devorba_assert( ! isset( $locations[ $only ] ), 'and adds no theme paths to a plugin string' );
		devorba_assert( ! isset( $locations[ $core ] ), 'nor to a core string' );
		devorba_assert_eq( $locations[ $theme ] ?? null, array( 'contact-form-7/override.php:5' ), 'the theme string gets its location' );
		$last = get_option( 'devorba_strings_last_scan' );
		devorba_assert_eq( $last['source'] ?? null, $theme_source, 'the theme scan records its source, not the domains it found' );
		sort( $last['new'] );
		$expected = array( $only, $theme, $core );
		sort( $expected );
		devorba_assert_eq( $last['new'], $expected, 'strings of other domains are still registered and listed as new' );

		// Several sources at once (a child theme and its parent): comma-separated.
		Scanner::register( Scanner::scan_dir( $theme_dir ), '', true, $theme_source . ',' . $plugin_source );
		Scanner::register( Scanner::scan_dir( $theme_dir ), '', false, $theme_source . ',' . $plugin_source );
		devorba_assert_eq( Store::locations_of( array( $send ) )[ $send ] ?? null, array( 'contact-form-7/override.php:3' ), 'a scan of both sources replaces both' );
		devorba_assert_eq( get_option( 'devorba_strings_last_scan' )['source'] ?? null, $theme_source . ',' . $plugin_source, 'both recorded' );
	} finally {
		devorba_scan_rm_dir( $plugin_dir );
		devorba_scan_rm_dir( $theme_dir );
	}
}

function test_cli_scan_passes_its_target_as_source() {
	devorba_test_langs();
	$dir  = devorba_scan_tmp_dir( array( 'a.php' => "<?php\n__( 'Zz cli', 'zz-cli' );\n" ) );
	$stub = static function () use ( $dir ) {
		return $dir;
	};
	add_filter( 'stylesheet_directory', $stub );
	add_filter( 'template_directory', $stub );
	try {
		( new \DeVorba\Cli\StringsCommand() )->run( array( 'theme' => true ) );
		devorba_assert_eq( get_option( 'devorba_strings_last_scan' )['source'] ?? null, 'theme:' . get_stylesheet(), 'a theme scan records the theme source' );
		( new \DeVorba\Cli\StringsCommand() )->run( array( 'plugin' => 'contact-form-7' ) );
		devorba_assert_eq( get_option( 'devorba_strings_last_scan' )['source'] ?? null, 'plugin:contact-form-7/wp-contact-form-7.php', 'a plugin scan records the plugin source' );
	} finally {
		remove_filter( 'stylesheet_directory', $stub );
		remove_filter( 'template_directory', $stub );
		devorba_scan_rm_dir( $dir );
	}
}

function test_scoped_scan_clears_stale_locations_of_owned_domains() {
	devorba_test_langs();
	$source = 'plugin:contact-form-7/wp-contact-form-7.php';
	$dir    = devorba_scan_tmp_dir( array( 'old.php' => "<?php\n__( 'Zz stale', 'contact-form-7' );\n" ) );
	$empty  = devorba_scan_tmp_dir( array( 'none.php' => "<?php\n// nothing to translate\n" ) );
	try {
		Scanner::register( Scanner::scan_dir( $dir ), '', false, $source );
		$id = (int) Store::find( 'contact-form-7', md5( 'Zz stale' ) )['id'];
		devorba_assert_eq( Store::locations_of( array( $id ) )[ $id ] ?? null, array( 'old.php:2' ), 'located' );

		// The same source scanned again with a domain filter that matches nothing it owns: kept.
		Scanner::register( Scanner::scan_dir( $empty ), 'other-domain', false, $source );
		devorba_assert_eq( Store::locations_of( array( $id ) )[ $id ] ?? null, array( 'old.php:2' ), 'a domain filter outside the source keeps its locations' );

		// Scanned again and the string is gone from the code: its location goes too, although
		// this scan found nothing in that domain.
		Scanner::register( Scanner::scan_dir( $empty ), '', false, $source );
		devorba_assert_eq( Store::locations_of( array( $id ) ), array(), 'stale locations of an owned domain are cleared' );
		devorba_assert_eq( get_option( 'devorba_strings_last_scan' )['source'] ?? null, $source, 'the empty scan is recorded with its source' );

		Scanner::register( Scanner::scan_dir( $dir ), '', false, $source );
		Scanner::register( Scanner::scan_dir( $empty ), 'contact-form-7', false, $source );
		devorba_assert_eq( Store::locations_of( array( $id ) ), array(), 'with the domain filter on an owned domain too' );

		Scanner::register( Scanner::scan_dir( $dir ), '', false, $source );
		Scanner::register( Scanner::scan_dir( $empty ), '', true, $source );
		devorba_assert_eq( Store::locations_of( array( $id ) )[ $id ] ?? null, array( 'old.php:2' ), 'a dry run clears nothing' );
	} finally {
		devorba_scan_rm_dir( $dir );
		devorba_scan_rm_dir( $empty );
	}
}
