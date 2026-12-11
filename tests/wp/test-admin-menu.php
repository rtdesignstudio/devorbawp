<?php
/**
 * The DeVorbaWP admin menu by capability (App::menu(), ImportPage::menu()): administrators get
 * Overview, Strings, Settings and, while it makes sense, Import from WPML; users with only the
 * strings capability get Strings alone; the Import screen leaves the menu after the migration
 * but stays reachable by URL.
 */

use DeVorba\Admin\App;
use DeVorba\Admin\ImportPage;
use DeVorba\Import\Checks;
use DeVorba\Import\Engine;

require_once __DIR__ . '/test-admin.php';

/**
 * Run $fn with empty admin menu globals, restored afterwards.
 */
function devorba_menu_isolated( callable $fn ): void {
	$names = array( 'menu', 'submenu', '_registered_pages', 'admin_page_hooks', '_parent_pages', '_wp_real_parent_file', '_wp_menu_nopriv', '_wp_submenu_nopriv', 'pagenow', 'plugin_page', 'parent_file', 'typenow', 'title' );
	$saved = array();
	foreach ( $names as $name ) {
		$saved[ $name ] = array_key_exists( $name, $GLOBALS ) ? $GLOBALS[ $name ] : null;
	}
	try {
		devorba_admin_with_globals( $fn );
	} finally {
		foreach ( $saved as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
	}
}

/**
 * Build the menu from scratch for a new user with $role; returns the DeVorbaWP top-level items
 * ( slug => capability ) and their submenu items ( parent slug => [ slug => capability ] ).
 */
function devorba_menu_build( string $role ): array {
	$GLOBALS['menu']                 = array();
	$GLOBALS['submenu']              = array();
	$GLOBALS['_registered_pages']    = array();
	$GLOBALS['admin_page_hooks']     = array();
	$GLOBALS['_parent_pages']        = array();
	$GLOBALS['_wp_real_parent_file'] = array();
	$GLOBALS['_wp_menu_nopriv']      = array();
	$GLOBALS['_wp_submenu_nopriv']   = array();
	devorba_admin_user( $role );
	App::menu();
	ImportPage::menu();
	$top = array();
	foreach ( $GLOBALS['menu'] as $item ) {
		if ( 0 === strpos( (string) $item[2], 'devorba' ) ) {
			$top[ $item[2] ] = $item[1];
		}
	}
	$sub = array();
	foreach ( $GLOBALS['submenu'] as $parent => $items ) {
		foreach ( $items as $item ) {
			$sub[ $parent ][ $item[2] ] = $item[1];
		}
	}
	return array(
		'top' => $top,
		'sub' => $sub,
	);
}

/**
 * Would WordPress let the current user open admin.php?page=$page (after devorba_menu_build())?
 */
function devorba_menu_can_open( string $page ): bool {
	$GLOBALS['pagenow']     = 'admin.php';
	$GLOBALS['plugin_page'] = $page;
	$GLOBALS['typenow']     = '';
	unset( $GLOBALS['parent_file'] );
	return user_can_access_admin_page();
}

/**
 * Output of the callback WordPress runs for admin.php?page=$page (found as wp-admin/admin.php does).
 */
function devorba_menu_render( string $page ): string {
	$hook = get_plugin_page_hook( $page, 'admin.php' );
	if ( null === $hook ) {
		$hook = get_plugin_page_hook( $page, $page );
	}
	devorba_assert( null !== $hook, "a page is registered for {$page}" );
	ob_start();
	try {
		do_action( (string) $hook );
	} finally {
		$out = (string) ob_get_clean();
		wp_dequeue_script( 'devorba-admin' );
		wp_deregister_script( 'devorba-admin' );
		wp_dequeue_style( 'devorba-admin-app' );
		wp_deregister_style( 'devorba-admin-app' );
	}
	return $out;
}

function test_menu_for_admin_has_overview_strings_settings() {
	devorba_menu_isolated(
		static function () {
			$m = devorba_menu_build( 'administrator' );
			devorba_assert_eq( $m['top'], array( 'devorba' => 'manage_options' ), 'one DeVorbaWP top-level item, the Overview, for manage_options' );
			devorba_assert_eq(
				$m['sub']['devorba'] ?? array(),
				array(
					'devorba'          => 'manage_options',
					'devorba-strings'  => 'devorba_translate_strings',
					'devorba-settings' => 'manage_options',
				),
				'Overview, Strings, Settings in this order (no WPML data: no Import)'
			);
			foreach ( array( 'devorba', 'devorba-strings', 'devorba-settings' ) as $page ) {
				devorba_assert( devorba_menu_can_open( $page ), "an administrator opens {$page}" );
			}
			devorba_assert( false !== strpos( devorba_menu_render( 'devorba' ), 'data-screen="overview"' ), 'the top-level page mounts the Overview' );
			devorba_assert( false !== strpos( devorba_menu_render( 'devorba-strings' ), 'data-screen="strings"' ), 'Strings mounts the strings screen' );
			devorba_assert( false !== strpos( devorba_menu_render( 'devorba-settings' ), 'data-screen="settings"' ), 'Settings mounts the settings screen' );
		}
	);
}

function test_menu_for_editor_has_only_strings() {
	devorba_menu_isolated(
		static function () {
			$m = devorba_menu_build( 'editor' );
			devorba_assert_eq( $m['top'], array( 'devorba-strings' => 'devorba_translate_strings' ), 'the editor\'s DeVorbaWP menu opens on Strings' );
			devorba_assert_eq( $m['sub']['devorba-strings'] ?? array(), array( 'devorba-strings' => 'devorba_translate_strings' ), 'Strings is the editor\'s only item' );
			devorba_assert( ! isset( $m['sub']['devorba'] ), 'no Overview submenu for the editor' );
			devorba_assert( devorba_menu_can_open( 'devorba-strings' ), 'the editor opens Strings' );
			foreach ( array( 'devorba', 'devorba-settings', 'devorba-import' ) as $page ) {
				devorba_assert( ! devorba_menu_can_open( $page ), "the editor cannot open {$page}" );
			}
			devorba_assert( false !== strpos( devorba_menu_render( 'devorba-strings' ), 'data-screen="strings"' ), 'the editor\'s Strings page mounts the strings screen' );

			update_option( Checks::MIGRATED_OPTION, time() );
			devorba_menu_build( 'editor' );
			devorba_assert( ! devorba_menu_can_open( 'devorba-import' ), 'the editor cannot open the import of a migrated site' );

			$m = devorba_menu_build( 'author' );
			devorba_assert_eq( $m['top'], array(), 'an author (no edit_others_posts) gets no DeVorbaWP menu' );

			add_filter(
				'devorba/strings_capability',
				static function () {
					return 'edit_posts';
				}
			);
			$m = devorba_menu_build( 'author' );
			devorba_assert_eq( $m['top'], array( 'devorba-strings' => 'devorba_translate_strings' ), 'the strings capability filter gives an author the Strings menu' );
		}
	);
}

function test_import_item_hidden_after_migration_but_page_reachable() {
	devorba_menu_isolated(
		static function () {
			update_option( Engine::STATE, array( 'step' => 'strings', 'updated' => time() ), false );
			$m = devorba_menu_build( 'administrator' );
			devorba_assert_eq( array_keys( $m['sub']['devorba'] ?? array() ), array( 'devorba', 'devorba-strings', 'devorba-settings', 'devorba-import' ), 'an import in progress: Import from WPML is the last item' );
			devorba_assert_eq( $m['sub']['devorba']['devorba-import'], 'manage_options', 'the Import item requires manage_options' );
			delete_option( Engine::STATE );

			update_option( Checks::MIGRATED_OPTION, time() );
			$m = devorba_menu_build( 'administrator' );
			devorba_assert_eq( array_keys( $m['sub']['devorba'] ?? array() ), array( 'devorba', 'devorba-strings', 'devorba-settings' ), 'a migrated site: Import from WPML leaves the menu' );
			devorba_assert( devorba_menu_can_open( 'devorba-import' ), 'the import page (report) stays reachable by URL' );
			// What wp-admin/admin.php, admin-header.php and menu-header.php do next.
			$GLOBALS['title'] = null;
			do_action( 'load-' . get_plugin_page_hook( 'devorba-import', 'admin.php' ) );
			devorba_assert_eq( get_admin_page_title(), 'Import from WPML', 'the hidden page has its title' );
			$GLOBALS['parent_file'] = apply_filters( 'parent_file', $GLOBALS['parent_file'] ?? '' );
			get_admin_page_parent();
			devorba_assert_eq( $GLOBALS['parent_file'], 'devorba', 'on the hidden import page the DeVorbaWP menu stays open' );
			devorba_assert_eq( apply_filters( 'submenu_file', null, 'devorba' ), 'devorba', 'and the Overview, which links to it, is highlighted' );
			unset( $GLOBALS['title'] );
			$GLOBALS['plugin_page'] = 'devorba-settings';
			devorba_assert_eq( apply_filters( 'parent_file', 'admin.php' ), 'admin.php', 'other pages keep their parent' );
		}
	);
}

function test_app_screens_refuse_users_without_the_capability() {
	devorba_menu_isolated(
		static function () {
			devorba_admin_trap();
			devorba_admin_user( 'editor' );
			foreach ( array( 'render_overview', 'render_settings' ) as $method ) {
				ob_start();
				$r = devorba_admin_run( array( App::class, $method ) );
				$out = (string) ob_get_clean();
				devorba_assert( $r['died'], "App::{$method} dies for a user without manage_options" );
				devorba_assert( false === strpos( $out, 'data-screen' ), "App::{$method} mounts nothing for that user" );
			}
			devorba_admin_user( 'author' );
			ob_start();
			$r = devorba_admin_run( array( App::class, 'render_strings' ) );
			ob_end_clean();
			devorba_assert( $r['died'], 'App::render_strings dies for a user without the strings capability' );
		}
	);
}

function test_hidden_import_page_enqueues_its_assets_on_its_own_hook() {
	devorba_menu_isolated(
		static function () {
			update_option( Checks::MIGRATED_OPTION, time() );
			devorba_menu_build( 'administrator' );
			$hook = get_plugin_page_hook( 'devorba-import', 'admin.php' );
			devorba_assert( null !== $hook, 'the hidden import page has a hook' );
			// The callback WordPress runs on admin_enqueue_scripts (run here alone: the other
			// callbacks of the hook expect a whole admin screen).
			devorba_assert( false !== has_action( 'admin_enqueue_scripts', array( ImportPage::class, 'enqueue' ) ), 'the hidden page hooks its assets on admin_enqueue_scripts' );
			ImportPage::enqueue( 'toplevel_page_devorba' );
			devorba_assert( ! wp_script_is( 'devorba-import', 'enqueued' ), 'the import script is not enqueued on another page' );
			ImportPage::enqueue( (string) $hook );
			devorba_assert( wp_script_is( 'devorba-import', 'enqueued' ), 'the admin_enqueue_scripts hook of the hidden page matches: its script is enqueued' );
			devorba_assert( wp_style_is( 'devorba-import', 'enqueued' ), 'and its stylesheet' );
			// Versioned by each file itself: a change to the screen's assets alone is not served stale.
			devorba_assert_eq( wp_scripts()->registered['devorba-import']->ver, (string) filemtime( DEVORBA_PATH . 'assets/import.js' ), 'the import script is versioned by its file' );
			devorba_assert_eq( wp_styles()->registered['devorba-import']->ver, (string) filemtime( DEVORBA_PATH . 'assets/import.css' ), 'the import stylesheet is versioned by its file' );
			wp_dequeue_script( 'devorba-import' );
			wp_dequeue_style( 'devorba-import' );
		}
	);
}
