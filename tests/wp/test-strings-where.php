<?php
/**
 * A pilot migration: 41 strings of the theme's admin code were counted as untranslated. Strings found
 * only in admin code are "admin only": left out of the counts, filtered in the list, and can be
 * marked by hand either way.
 */
use DeVorba\Strings\Sources;
use DeVorba\Strings\Store;

function devorba_sw_plugin(): array {
	return devorba_sources_write_files(
		WP_PLUGIN_DIR,
		array(
			'zz-where/zz-where.php'      => "<?php\n/**\n * Plugin Name: Zz Where\n * Text Domain: zz-where\n */\n__( 'Zz front', 'zz-where' );\n__( 'Zz both', 'zz-where' );\n",
			'zz-where/Admin/Plugins.php' => "<?php\n__( 'Zz admin', 'zz-where' );\n__( 'Zz both', 'zz-where' );\n__( 'Zz admin two', 'zz-where' );\n",
		)
	);
}

function devorba_sw_cleanup( array $made ): void {
	foreach ( $made as $path ) {
		if ( is_dir( $path ) ) {
			@rmdir( $path ); // phpcs:ignore
		} elseif ( file_exists( $path ) ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}
	@rmdir( WP_PLUGIN_DIR . '/zz-where/Admin' ); // phpcs:ignore
	@rmdir( WP_PLUGIN_DIR . '/zz-where' ); // phpcs:ignore
	wp_cache_delete( 'plugins', 'plugins' );
	Sources::flush_installed();
}

function devorba_sw_id( string $text ): int {
	$row = Store::find( 'zz-where', md5( $text ) );
	return $row ? (int) $row['id'] : 0;
}

function test_strings_found_only_in_admin_code_are_admin_only() {
	devorba_test_langs();
	$made = devorba_sw_plugin();
	try {
		( new \DeVorba\Cli\StringsCommand() )->run( array( 'plugin' => 'zz-where' ) );
		devorba_admin_user( 'administrator' );
		$r     = devorba_ar_rest( 'GET', '/strings', array( 'source' => 'plugin:zz-where/zz-where.php', 'per_page' => 50 ) );
		$items = array_column( (array) $r->get_data()['items'], null, 'value' );
		devorba_assert_eq( $items['Zz admin']['adminOnly'] ?? null, true, 'only in an Admin/ folder: admin only' );
		devorba_assert_eq( $items['Zz front']['adminOnly'] ?? null, false, 'front code: not admin only' );
		devorba_assert_eq( $items['Zz both']['adminOnly'] ?? null, false, 'in both: not admin only' );
		devorba_assert_eq( $items['Zz admin']['where'] ?? null, 'auto', 'decided automatically' );

		$front = wp_list_pluck( (array) devorba_ar_rest( 'GET', '/strings', array( 'source' => 'plugin:zz-where/zz-where.php', 'where' => 'front' ) )->get_data()['items'], 'value' );
		sort( $front );
		devorba_assert_eq( $front, array( 'Zz both', 'Zz front' ), 'where=front' );
		$admin = wp_list_pluck( (array) devorba_ar_rest( 'GET', '/strings', array( 'source' => 'plugin:zz-where/zz-where.php', 'where' => 'admin' ) )->get_data()['items'], 'value' );
		sort( $admin );
		devorba_assert_eq( $admin, array( 'Zz admin', 'Zz admin two' ), 'where=admin' );

		$stats = Sources::stats( true );
		devorba_assert_eq( $stats['zz-where']['count'] ?? null, 2, 'the counts leave admin-only strings out' );
		devorba_assert_eq( Store::count_untranslated( array( devorba_sw_id( 'Zz admin' ), devorba_sw_id( 'Zz front' ) ), array( 'en' ) ), 1, 'as does the to-do of the last scan' );

		// By hand, both ways; "auto" goes back to the scan's decision.
		$r = devorba_ar_rest( 'POST', '/strings/where', array( 'ids' => array( devorba_sw_id( 'Zz front' ) ), 'where' => 'admin' ) );
		devorba_assert_eq( $r->get_status(), 200, 'marked admin only' );
		devorba_ar_rest( 'POST', '/strings/where', array( 'ids' => array( devorba_sw_id( 'Zz admin two' ) ), 'where' => 'front' ) );
		$items = array_column( (array) devorba_ar_rest( 'GET', '/strings', array( 'source' => 'plugin:zz-where/zz-where.php' ) )->get_data()['items'], null, 'value' );
		devorba_assert_eq( array( $items['Zz front']['adminOnly'], $items['Zz front']['where'] ), array( true, 'admin' ), 'front string marked admin only' );
		devorba_assert_eq( array( $items['Zz admin two']['adminOnly'], $items['Zz admin two']['where'] ), array( false, 'front' ), 'admin string marked front end' );
		devorba_assert_eq( Sources::stats( true )['zz-where']['count'] ?? null, 2, 'counts follow the marks' );

		// A new scan keeps the marks.
		( new \DeVorba\Cli\StringsCommand() )->run( array( 'plugin' => 'zz-where' ) );
		$items = array_column( (array) devorba_ar_rest( 'GET', '/strings', array( 'source' => 'plugin:zz-where/zz-where.php' ) )->get_data()['items'], null, 'value' );
		devorba_assert_eq( $items['Zz front']['adminOnly'], true, 'a rescan keeps a mark' );
		devorba_ar_rest( 'POST', '/strings/where', array( 'ids' => array( devorba_sw_id( 'Zz front' ) ), 'where' => 'auto' ) );
		$items = array_column( (array) devorba_ar_rest( 'GET', '/strings', array( 'source' => 'plugin:zz-where/zz-where.php' ) )->get_data()['items'], null, 'value' );
		devorba_assert_eq( $items['Zz front']['adminOnly'], false, 'auto: back to the scan' );

		devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'POST', '/strings/where', array( 'ids' => array( 1 ), 'where' => 'x' ) ) ), 'rest_invalid_param', 'only admin, front or auto' );
		devorba_admin_user( 'editor' );
		devorba_assert_eq( devorba_ar_rest( 'POST', '/strings/where', array( 'ids' => array( devorba_sw_id( 'Zz front' ) ), 'where' => 'admin' ) )->get_status(), 403, 'an editor is refused' );
	} finally {
		devorba_sw_cleanup( $made );
	}
}

function test_admin_path_heuristic() {
	foreach ( array( 'admin/settings.php', 'inc/Admin/Plugins.php', 'includes/admin/class-x.php', 'src/ADMIN/a.php' ) as $file ) {
		devorba_assert( \DeVorba\Strings\Scanner::is_admin_file( $file ), 'admin: ' . $file );
	}
	foreach ( array( 'header.php', 'template-parts/admin-bar.php', 'inc/administrator.php', 'admin.php', 'inc/Nav/Admin.php' ) as $file ) {
		devorba_assert( ! \DeVorba\Strings\Scanner::is_admin_file( $file ), 'not admin: ' . $file );
	}
}

/**
 * Re-test: after the update from 0.5.0 the registered strings stayed "front end" until a rescan.
 * The schema 5 upgrade classifies them from their stored locations; strings of a theme or plugin
 * without locations ask for a rescan, once.
 */
function test_upgrade_classifies_strings_from_stored_locations() {
	devorba_test_langs();
	$theme_domain = (string) wp_get_theme()->get( 'TextDomain' );
	$theme_domain = '' !== $theme_domain ? $theme_domain : get_stylesheet();
	$admin  = Store::register( $theme_domain, md5( 'Zzu admin' ), 'Zzu admin' );
	$front  = Store::register( $theme_domain, md5( 'Zzu front' ), 'Zzu front' );
	$mixed  = Store::register( $theme_domain, md5( 'Zzu mixed' ), 'Zzu mixed' );
	Store::replace_locations(
		array(),
		array(
			$admin => array( array( 'inc/Admin/Plugins.php', 3 ), array( 'admin/x.php', 4 ) ),
			$front => array( array( 'header.php', 5 ) ),
			$mixed => array( array( 'inc/Admin/Plugins.php', 6 ), array( 'footer.php', 7 ) ),
		)
	);
	Store::set_auto_admin( array( $admin, $front, $mixed ), false );
	delete_option( \DeVorba\Plugin::RESCAN_NOTICE );
	update_option( 'devorba_db_version', 4 );
	\DeVorba\Plugin::maybe_install();
	$r     = Store::query( array( 'ids' => array( $admin, $front, $mixed ), 'per_page' => 10 ) )['rows'];
	$flags = array_column( $r, 'admin_only', 'id' );
	devorba_assert_eq( (int) $flags[ $admin ], 1, 'stored locations all in admin code: admin only' );
	devorba_assert_eq( (int) $flags[ $front ], 0, 'front-end location: front end' );
	devorba_assert_eq( (int) $flags[ $mixed ], 0, 'both: front end' );
	devorba_assert_eq( get_option( \DeVorba\Plugin::RESCAN_NOTICE, 'none' ), 'none', 'every theme string has locations: no notice' );

	// A theme string without locations (scanned before 0.4): ask for a rescan.
	Store::register( $theme_domain, md5( 'Zzu old' ), 'Zzu old' );
	update_option( 'devorba_db_version', 4 );
	\DeVorba\Plugin::maybe_install();
	devorba_assert_eq( (int) get_option( \DeVorba\Plugin::RESCAN_NOTICE ), 1, 'strings without locations: rescan notice pending' );

	devorba_admin_user( 'administrator' );
	$_GET['page'] = 'devorba-strings';
	ob_start();
	\DeVorba\Admin\UpgradeNotices::rescan();
	$html = (string) ob_get_clean();
	devorba_assert( false !== strpos( $html, 'Rescan the theme and plugins to classify admin-only strings' ), 'the notice on the Strings screen' );
	// A scan clears it.
	( new \DeVorba\Cli\StringsCommand() )->run( array( 'theme' => true, 'dry-run' => false ) );
	devorba_assert_eq( get_option( \DeVorba\Plugin::RESCAN_NOTICE, 'none' ), 'none', 'a scan hides it' );
}

/**
 * Review: updating by deactivating and activating the plugin migrates too (activate() installs
 * the schema before maybe_install() could see the old version).
 */
function test_activation_classifies_strings_from_stored_locations() {
	devorba_test_langs();
	$id = Store::register( 'zz-act', md5( 'Zzact admin' ), 'Zzact admin' );
	Store::replace_locations( array(), array( $id => array( array( 'inc/Admin/a.php', 1 ) ) ) );
	Store::set_auto_admin( array( $id ), false );
	update_option( 'devorba_db_version', 4 );
	\DeVorba\Plugin::activate();
	$row = Store::query( array( 'ids' => array( $id ), 'per_page' => 1 ) )['rows'][0];
	devorba_assert_eq( (int) $row['admin_only'], 1, 'activation from schema 4 classifies the strings' );
	devorba_assert_eq( (int) get_option( 'devorba_db_version' ), DEVORBA_DB_VERSION, 'schema stored' );
}
