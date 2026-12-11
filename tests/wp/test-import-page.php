<?php
/**
 * DeVorbaWP -> Import from WPML: menu visibility, REST routes (capability, nonce, server-side
 * confirmations, batches, resume, cancel), the report download, and the carry-overs: the
 * bounded ACF probe of the analysis and the time-boxed verify batches.
 * HTTP never leaves the process: pre_http_request answers every loopback.
 */

use DeVorba\Admin\ImportPage;
use DeVorba\Import\Analysis;
use DeVorba\Import\Checks;
use DeVorba\Import\Engine;
use DeVorba\Import\Maintenance;
use DeVorba\Import\Source;
use DeVorba\Import\Verify;
use DeVorba\Installer;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';
require_once __DIR__ . '/lib-import.php';
require_once __DIR__ . '/test-admin.php';
require_once __DIR__ . '/test-import-finish.php';

/**
 * The valid confirmations of a start request.
 */
function devorba_ip_confirmed( array $extra = array() ): array {
	return array_merge(
		array(
			'backup'  => '1',
			'confirm' => ImportPage::CONFIRM_WORD,
		),
		$extra
	);
}

/**
 * Is the Import submenu registered for the current user? (Registers it again from scratch.)
 */
function devorba_ip_menu_visible(): bool {
	global $submenu;
	if ( isset( $submenu[ ImportPage::PARENT ] ) ) {
		foreach ( $submenu[ ImportPage::PARENT ] as $i => $item ) {
			if ( ImportPage::PAGE === $item[2] ) {
				unset( $submenu[ ImportPage::PARENT ][ $i ] );
			}
		}
	}
	ImportPage::menu();
	foreach ( (array) ( $submenu[ ImportPage::PARENT ] ?? array() ) as $item ) {
		if ( ImportPage::PAGE === $item[2] ) {
			devorba_assert_eq( $item[1], 'manage_options', 'the Import submenu requires manage_options' );
			return true;
		}
	}
	return false;
}

function test_page_visible_only_with_wpml_data() {
	devorba_admin_with_globals(
		static function () {
			devorba_admin_trap();
			devorba_admin_user( 'administrator' );
			devorba_assert( ! devorba_ip_menu_visible(), 'no WPML data, no import: no submenu' );

			Seed::site( array( 'ro', 'en' ) );
			devorba_assert( devorba_ip_menu_visible(), 'WPML settings found: the submenu appears' );

			delete_option( 'icl_sitepress_settings' );
			devorba_assert( ! devorba_ip_menu_visible(), 'without settings or links the submenu is gone again' );
			$post = (int) wp_insert_post( array( 'post_title' => 'Ip linked', 'post_status' => 'publish' ) );
			Seed::group( 'post_post', array( 'ro' => $post ) );
			devorba_assert( devorba_ip_menu_visible(), 'WPML translation links alone show the submenu' );
			$GLOBALS['wpdb']->query( 'DELETE FROM ' . Seed::table( 'translations' ) );

			update_option( Engine::STATE, array( 'step' => 'strings', 'updated' => time() ), false );
			devorba_assert( devorba_ip_menu_visible(), 'an import in progress keeps the submenu (to resume or cancel)' );
			delete_option( Engine::STATE );

			update_option( Checks::MIGRATED_OPTION, time() );
			devorba_assert( ! devorba_ip_menu_visible(), 'a migrated site: the item leaves the DeVorbaWP menu' );
			devorba_assert( null !== get_plugin_page_hook( ImportPage::PAGE, '' ), 'but the page stays registered (report, start over), reachable by URL' );

			devorba_admin_user( 'editor' );
			devorba_assert( ! devorba_ip_menu_visible(), 'an editor never sees the submenu' );
			$died = false;
			try {
				devorba_ip_render();
			} catch ( DevorbaTestDie $e ) {
				$died = true;
			}
			devorba_assert( $died, 'an editor cannot render the page' );
		}
	);
}

function test_page_renders_warning_and_explains_javascript() {
	devorba_admin_with_globals(
		static function () {
			devorba_admin_trap();
			devorba_admin_user( 'administrator' );
			Seed::site( array( 'ro', 'en' ) );
			$html = devorba_ip_render();
			foreach (
				array(
					'Make a full backup (database and files) before importing!',
					'The import changes how the site shows languages.',
					'a backup is the only safe way back',
					'(staging) first, not directly on the live site.',
					'The import does not delete or change the WPML data.',
					'What you edit in DeVorbaWP after the import does not go back to WPML.',
					'Deleting the WPML data is a separate step and cannot be undone.',
				) as $text
			) {
				devorba_assert( false !== strpos( $html, esc_html( $text ) ), 'the warning says: ' . $text );
			}
			devorba_assert( false !== strpos( $html, '<noscript' ) && false !== stripos( $html, 'JavaScript' ), 'the page explains that the import needs JavaScript' );
			devorba_assert( false !== strpos( $html, 'id="devorba-import-checks"' ), 'the checks are rendered on the server' );
			devorba_assert( false !== strpos( $html, '✓' ), 'passed checks are marked' );
			devorba_assert( false !== strpos( $html, 'id="devorba-import-backup"' ) && false !== strpos( $html, 'id="devorba-import-confirm"' ), 'both confirmations are on the page' );
			devorba_assert( (bool) preg_match( '/id="devorba-import-maintenance"[^>]*checked/', $html ), 'maintenance is on by default' );
			devorba_assert( (bool) preg_match( '/id="devorba-import-start"[^>]*disabled/', $html ), 'the start button is disabled until the analysis' );
			devorba_assert( false === strpos( $html, 'Advanced: start over' ), 'no start over before a migration' );

			update_option( Checks::MIGRATED_OPTION, time() );
			update_option( Engine::REPORT, array( 'ok' => true, 'text' => "Report <b>line</b>\n", 'finished' => time() ), false );
			$html = devorba_ip_render();
			devorba_assert( false !== strpos( $html, 'Advanced: start over' ), 'a migrated site offers the start over, under Advanced' );
			devorba_assert( false !== strpos( $html, 'Report &lt;b&gt;line&lt;/b&gt;' ) && false === strpos( $html, '<b>line</b>' ), 'the report text is escaped' );
			devorba_assert( false !== strpos( $html, 'action=' . ImportPage::REPORT_ACTION ), 'the report can be downloaded' );
		}
	);
}

/**
 * The screen uses the WordPress admin components: a card per step, notices for the warnings;
 * the analysis shows the flag of each language of the translation links.
 */
function test_page_uses_admin_components_and_flags() {
	devorba_admin_with_globals(
		static function () {
			devorba_admin_trap();
			devorba_admin_user( 'administrator' );
			Seed::site( array( 'ro', 'en' ) );
			$html = devorba_ip_render();
			devorba_assert_eq( substr_count( $html, '<section class="devorba-panel devorba-import-card">' ), 3, 'a card for each of steps 2 to 4' );
			devorba_assert( (bool) preg_match( '/class="notice notice-warning inline devorba-import-warning"/', $html ), 'the backup warning is a notice' );
			devorba_assert( false !== strpos( $html, 'class="devorba-panel devorba-import-card devorba-import-progress"' ), 'the progress is a card' );

			$data = ImportPage::script_data();
			devorba_assert_eq( $data['flags']['en'] ?? '', DEVORBA_URL . 'assets/flags/gb.svg', 'the script gets the flag of each language' );
			$post = (int) wp_insert_post( array( 'post_title' => 'Ip flag', 'post_status' => 'publish' ) );
			Seed::group( 'post_post', array( 'ro' => $post ) );
			$rows = \DeVorba\Cli\ImportCommand::analysis_rows( Analysis::run() );
			$link = null;
			foreach ( $rows as $row ) {
				if ( isset( $row['lang'] ) ) {
					$link = $row;
					break;
				}
			}
			devorba_assert( null !== $link && false !== strpos( $link['item'], ' / ' . $link['lang'] ), 'the rows of the links name their language for the flag' );
		}
	);
}

function test_rest_requires_cap_and_nonce() {
	devorba_admin_with_globals(
		static function () {
			devorba_admin_trap();
			Seed::site( array( 'ro', 'en' ) );
			$routes = array(
				array( 'GET', 'state' ),
				array( 'POST', 'analysis' ),
				array( 'POST', 'start' ),
				array( 'POST', 'batch' ),
				array( 'POST', 'cancel' ),
			);
			$server = rest_get_server()->get_routes();
			foreach ( $routes as $route ) {
				devorba_assert( isset( $server[ '/' . ImportPage::REST_NS . '/import/' . $route[1] ] ), 'route registered: ' . $route[1] );
			}

			wp_set_current_user( 0 );
			foreach ( $routes as $route ) {
				$r = devorba_ip_rest( $route[0], $route[1], devorba_ip_confirmed() );
				devorba_assert_eq( $r->get_status(), 401, 'logged out is refused: ' . $route[1] );
			}
			devorba_admin_user( 'editor' );
			foreach ( $routes as $route ) {
				$r = devorba_ip_rest( $route[0], $route[1], devorba_ip_confirmed() );
				devorba_assert_eq( $r->get_status(), 403, 'an editor is refused: ' . $route[1] );
			}
			devorba_assert_eq( ( new Engine() )->state()['step'], '', 'nothing was started by refused requests' );

			// Cookie authentication: without the wp_rest nonce the request runs as logged out.
			$admin = devorba_admin_user( 'administrator' );
			global $wp_rest_auth_cookie;
			$saved_cookie = $wp_rest_auth_cookie;
			$saved_server = $_SERVER;
			$wp_rest_auth_cookie = true;
			try {
				unset( $_SERVER['HTTP_X_WP_NONCE'] );
				$_REQUEST = array();
				devorba_assert_eq( rest_get_server()->check_authentication(), true, 'no nonce: cookie authentication drops the user' );
				devorba_assert_eq( devorba_ip_rest( 'GET', 'state' )->get_status(), 401, 'no nonce: refused' );

				wp_set_current_user( $admin );
				$_SERVER['HTTP_X_WP_NONCE'] = 'bad-nonce';
				$auth = rest_get_server()->check_authentication();
				devorba_assert( is_wp_error( $auth ) && 'rest_cookie_invalid_nonce' === $auth->get_error_code(), 'a bad nonce is an authentication error' );

				$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
				// @: a valid nonce makes core send a fresh one in a header, which the CLI cannot do.
				devorba_assert_eq( @rest_get_server()->check_authentication(), true, 'a valid nonce authenticates' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$r = devorba_ip_rest( 'GET', 'state' );
				devorba_assert_eq( $r->get_status(), 200, 'administrator with a valid nonce reads the state' );
				$data = $r->get_data();
				foreach ( array( 'step', 'in_progress', 'done', 'migrated', 'steps', 'log', 'message' ) as $key ) {
					devorba_assert( array_key_exists( $key, $data ), 'state payload has ' . $key );
				}
			} finally {
				$wp_rest_auth_cookie = $saved_cookie;
				$_SERVER             = $saved_server;
			}
		}
	);
}

function test_start_requires_confirmations_server_side() {
	devorba_admin_with_globals(
		static function () {
			devorba_impf_steps();
			devorba_impf_site();
			devorba_admin_user( 'administrator' );
			$idle = static function ( string $msg ): void {
				devorba_assert_eq( ( new Engine() )->state()['step'], '', $msg . ': nothing started' );
				devorba_assert( ! Maintenance::active(), $msg . ': no maintenance' );
			};

			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed() );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_analysis', 'the analysis is mandatory' );
			devorba_assert_eq( $r->get_status(), 400, 'missing analysis is a 400' );
			$idle( 'no analysis' );

			$r = devorba_ip_rest( 'POST', 'analysis' );
			devorba_assert_eq( $r->get_status(), 200, 'the analysis runs' );
			$a = $r->get_data();
			devorba_assert_eq( $a['blocking'], false, 'nothing blocks the seeded site' );
			devorba_assert( count( $a['checks'] ) >= 9 && isset( $a['checks'][0]['status'], $a['checks'][0]['message'] ), 'the checks come with status and message' );
			devorba_assert( count( $a['analysis'] ) > 0 && isset( $a['analysis'][0]['section'], $a['analysis'][0]['item'], $a['analysis'][0]['value'] ), 'the analysis rows come back' );
			$idle( 'analysis' );

			foreach (
				array(
					'no backup'      => array( array( 'confirm' => 'IMPORT' ), 'devorba_import_backup' ),
					'backup=0'       => array( array( 'backup' => '0', 'confirm' => 'IMPORT' ), 'devorba_import_backup' ),
					'no word'        => array( array( 'backup' => '1' ), 'devorba_import_confirm' ),
					'lowercase word' => array( array( 'backup' => '1', 'confirm' => 'import' ), 'devorba_import_confirm' ),
					'padded word'    => array( array( 'backup' => '1', 'confirm' => ' IMPORT' ), 'devorba_import_confirm' ),
					'other word'     => array( array( 'backup' => '1', 'confirm' => 'IMPORTA' ), 'devorba_import_confirm' ),
				) as $case => $pair
			) {
				$r = devorba_ip_rest( 'POST', 'start', $pair[0] );
				devorba_assert_eq( devorba_ip_code( $r ), $pair[1], 'refused: ' . $case );
				devorba_assert_eq( $r->get_status(), 400, 'a 400: ' . $case );
				$idle( $case );
			}

			// A blocking check is re-validated at start (it changed after the analysis).
			Seed::options( array( 'language_negotiation_type' => '3', 'active_languages' => array( 'ro', 'en' ) ) );
			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed() );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_blocked', 'a blocking check refuses the start' );
			devorba_assert_eq( $r->get_status(), 409, 'blocked is a 409' );
			$data = $r->get_data();
			devorba_assert( ! empty( $data['data']['checks'] ), 'the failed checks are returned' );
			$idle( 'blocked' );
			Seed::options( array( 'active_languages' => array( 'ro', 'en' ) ) );

			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed( array( 'reset' => '1' ) ) );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_reset', 'start over is refused on a site that is not migrated' );
			$idle( 'reset on a site not migrated' );

			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed() );
			devorba_assert_eq( $r->get_status(), 200, 'valid confirmations start the import' );
			$state = ( new Engine() )->state();
			devorba_assert_eq( $state['step'], 'settings', 'the first step is set' );
			devorba_assert_eq( $state['opts']['maintenance'], 1, 'maintenance is on by default' );
			devorba_assert( Maintenance::active(), 'visitors get the maintenance page' );
			devorba_assert_eq( $r->get_data()['in_progress'], true, 'the payload says the import is in progress' );

			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed() );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_running', 'a second start is refused while one runs' );
			devorba_assert_eq( $r->get_status(), 409, 'running is a 409' );
			( new Engine() )->cancel();
			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed() );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_analysis', 'each start needs its own analysis' );
		}
	);
}

function test_start_compare_list_limits_and_normalisation() {
	devorba_admin_with_globals(
		static function () {
			devorba_impf_steps();
			devorba_impf_site();
			devorba_admin_user( 'administrator' );
			devorba_ip_rest( 'POST', 'analysis' );

			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed( array( 'compare_urls' => str_repeat( "/a/\n", ImportPage::MAX_LINES + 1 ) ) ) );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_compare_too_large', 'more than 50,000 lines are refused' );
			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed( array( 'compare_urls' => '/' . str_repeat( 'ă', ImportPage::MAX_UPLOAD / 2 ) ) ) );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_compare_too_large', 'more than 2 MB (in bytes) is refused' );
			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed( array( 'compare_urls' => '/' . str_repeat( 'x', ImportPage::MAX_UPLOAD ) ) ) );
			devorba_assert_eq( devorba_ip_code( $r ), 'rest_invalid_param', 'the args schema caps the list at 2 MB' );
			$routes = rest_get_server()->get_routes();
			devorba_assert_eq( $routes[ '/' . ImportPage::REST_NS . '/import/start' ][0]['args']['compare_urls']['maxLength'] ?? null, ImportPage::MAX_UPLOAD, 'compare_urls maxLength matches the 2 MB limit' );
			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed( array( 'compare_urls' => "# only a comment\n\n   \nnot a url\n" ) ) );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_compare_empty', 'a list without a URL is refused' );
			devorba_assert_eq( ( new Engine() )->state()['step'], '', 'nothing started for a bad list' );

			$list = "# captured before\r\nhttp://example.test/impf-post-ro/\r\n\r\n/en/impf-post-en/\n/en/impf-post-en\nmailto:x@example.test\n";
			$r    = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed( array( 'compare_urls' => $list, 'maintenance' => '0' ) ) );
			devorba_assert_eq( $r->get_status(), 200, 'a valid list starts the import' );
			$compare = get_option( Verify::COMPARE );
			devorba_assert_eq( is_array( $compare ) ? count( $compare ) : 0, 2, 'comments, blanks, duplicates and non-URLs dropped, as in the CLI' );
			devorba_assert( ! Maintenance::active(), 'maintenance unchecked: the site stays open' );
			( new Engine() )->cancel();
		}
	);
}

function test_batch_advances_and_resume_state() {
	devorba_admin_with_globals(
		static function () {
			devorba_impf_steps();
			devorba_impf_site();
			devorba_admin_user( 'administrator' );
			$seen = array();
			$http = devorba_impf_http( $seen );
			try {
				$r = devorba_ip_rest( 'POST', 'batch' );
				devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_not_started', 'a batch before the start is refused' );
				devorba_assert_eq( $r->get_status(), 409, 'not started is a 409' );

				devorba_ip_rest( 'POST', 'analysis' );
				devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed() );

				$r = devorba_ip_rest( 'POST', 'batch' );
				devorba_assert_eq( $r->get_status(), 200, 'a batch runs' );
				$data = $r->get_data();
				devorba_assert_eq( $data['step'], 'translations', 'the settings step is done in one batch' );
				devorba_assert_eq( count( $data['steps'] ), count( Engine::STEPS ), 'one progress entry per step' );
				devorba_assert_eq( $data['steps'][0]['status'], 'done', 'settings marked done' );
				devorba_assert_eq( $data['steps'][1]['status'], 'current', 'translation links are current' );
				devorba_assert_eq( $data['steps'][4]['status'], 'pending', 'verification is pending' );
				devorba_assert( count( $data['log'] ) > 0 && count( $data['log'] ) <= ImportPage::LOG_SHOWN, 'the last log lines come back' );

				// Right after a batch, another tab or WP-CLI may still be running it: say so honestly.
				$data = devorba_ip_rest( 'GET', 'state' )->get_data();
				devorba_assert( $data['active_elsewhere'], 'recent activity is reported' );
				devorba_assert( false !== strpos( $data['message'], 'another tab or in WP-CLI' ) && false === strpos( $data['message'], 'interrupted' ), 'recent activity is not called an interruption: ' . $data['message'] );

				// The tab closed a while ago. On reload the page reads the state and offers to continue.
				$aged            = get_option( Engine::STATE );
				$aged['updated'] = time() - 600;
				update_option( Engine::STATE, $aged, false );
				$r    = devorba_ip_rest( 'GET', 'state' );
				$data = $r->get_data();
				devorba_assert( ! $data['active_elsewhere'], 'no recent activity' );
				devorba_assert( $data['in_progress'] && ! $data['done'], 'the reloaded state is in progress' );
				devorba_assert( false !== strpos( $data['message'], 'interrupted' ) && false !== strpos( $data['message'], 'Translation links' ), 'the reload says where the import stopped: ' . $data['message'] );
				$html = devorba_ip_render();
				devorba_assert( false !== strpos( $html, esc_html( $data['message'] ) ), 'the page shows the interruption without JavaScript' );
				devorba_assert( false !== strpos( $html, 'id="devorba-import-continue"' ) && false !== strpos( $html, 'id="devorba-import-cancel"' ), 'the page offers Continue and Cancel' );
				devorba_assert( (bool) preg_match( '/role="progressbar"[^>]*aria-valuenow="1"/', $html ), 'progress bars carry aria-valuenow' );

				$guard = 0;
				do {
					$r    = devorba_ip_rest( 'POST', 'batch' );
					$data = $r->get_data();
					devorba_assert_eq( $r->get_status(), 200, 'every batch succeeds' );
					if ( 'translations' === $data['step'] ) {
						$total = (int) ( ( new Engine() )->state()['totals']['translations'] ?? 0 );
						devorba_assert( $total > 0 && $data['steps'][1]['total'] === $total && $data['steps'][1]['done'] <= $total, 'translation links progress counts up to its total' );
					}
				} while ( empty( $data['done'] ) && ++$guard < 100 );
				devorba_assert( $data['done'] && ! $data['in_progress'], 'the import finished' );
				devorba_assert( $data['migrated'], 'the site is marked as migrated' );
				devorba_assert( ! empty( $data['report']['ok'] ), 'the verification passed' );
				devorba_assert( false !== strpos( (string) $data['report']['download'], 'action=' . ImportPage::REPORT_ACTION ), 'the report download link is in the payload' );
				devorba_assert( false === strpos( (string) $data['report']['download'], '&amp;' ), 'the payload link is raw (the script sets it as href)' );
				$args = devorba_admin_args( (string) $data['report']['download'] );
				devorba_assert( false !== wp_verify_nonce( $args['_wpnonce'] ?? '', ImportPage::REPORT_ACTION ), 'the payload link carries a valid nonce' );
				devorba_assert( (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ) > 0, 'translation links were imported' );

				$r = devorba_ip_rest( 'POST', 'batch' );
				devorba_assert_eq( $r->get_status(), 200, 'a batch after the end is harmless' );
				devorba_assert( $r->get_data()['done'], 'and keeps the done state' );
			} finally {
				remove_filter( 'pre_http_request', $http, 10 );
			}
		}
	);
}

function test_cancel_endpoint() {
	devorba_admin_with_globals(
		static function () {
			devorba_impf_steps();
			devorba_impf_site();
			devorba_admin_user( 'administrator' );
			$wpml = devorba_impf_wpml_checksum();
			$r    = devorba_ip_rest( 'POST', 'cancel' );
			devorba_assert_eq( $r->get_status(), 200, 'cancel without an import is a no-op' );

			devorba_ip_rest( 'POST', 'analysis' );
			devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed() );
			devorba_ip_rest( 'POST', 'batch' );
			devorba_ip_rest( 'POST', 'batch' );
			devorba_assert( Maintenance::active() || 'translations' !== ( new Engine() )->state()['step'], 'the import is under way' );

			devorba_admin_user( 'editor' );
			devorba_assert_eq( devorba_ip_rest( 'POST', 'cancel' )->get_status(), 403, 'an editor cannot cancel' );
			devorba_assert( '' !== ( new Engine() )->state()['step'], 'still in progress after the refused cancel' );

			devorba_admin_user( 'administrator' );
			$r = devorba_ip_rest( 'POST', 'cancel' );
			devorba_assert_eq( $r->get_status(), 200, 'the administrator cancels' );
			$data = $r->get_data();
			devorba_assert( ! $data['in_progress'] && '' === $data['step'], 'the state is idle again' );
			devorba_assert( ! Maintenance::active(), 'maintenance is off after the cancel' );
			devorba_assert_eq( (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ), 0, 'partial DeVorba data is removed' );
			devorba_assert_eq( devorba_impf_wpml_checksum(), $wpml, 'WPML data is untouched' );
			devorba_assert_eq( false, get_option( Checks::MIGRATED_OPTION, false ), 'not migrated' );
		}
	);
}

function test_start_over_on_migrated_site() {
	devorba_admin_with_globals(
		static function () {
			devorba_impf_steps();
			devorba_impf_site();
			devorba_admin_user( 'administrator' );
			update_option( Checks::MIGRATED_OPTION, time() - 86400 );
			update_option( Engine::STATE, array_replace( Engine::defaults(), array( 'step' => Engine::DONE, 'done' => true ) ), false );

			$a = devorba_ip_rest( 'POST', 'analysis' )->get_data();
			devorba_assert( $a['blocking'], 'without the start over, a migrated site blocks' );
			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed() );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_blocked', 'a plain start is refused on a migrated site' );
			devorba_assert( false !== get_option( Checks::MIGRATED_OPTION, false ), 'still migrated' );

			$a = devorba_ip_rest( 'POST', 'analysis', array( 'reset' => '1' ) )->get_data();
			devorba_assert( ! $a['blocking'], 'in start-over mode the migration does not block' );
			$r = devorba_ip_rest( 'POST', 'start', array( 'reset' => '1', 'backup' => '1', 'confirm' => 'import' ) );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_confirm', 'start over needs the same confirmations' );
			devorba_assert( false !== get_option( Checks::MIGRATED_OPTION, false ), 'nothing was reset by the refused request' );

			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed( array( 'reset' => '1', 'maintenance' => '0' ) ) );
			devorba_assert_eq( $r->get_status(), 200, 'start over resets and starts' );
			devorba_assert_eq( false, get_option( Checks::MIGRATED_OPTION, false ), 'the migration marker is gone' );
			devorba_assert_eq( ( new Engine() )->state()['step'], 'settings', 'a new import started' );
			( new Engine() )->cancel();
		}
	);
}

function test_report_download_escaped() {
	devorba_admin_with_globals(
		static function () {
			devorba_admin_trap();
			devorba_admin_user( 'administrator' );
			devorba_assert_eq( ImportPage::report_payload(), null, 'no report, no payload' );

			$_GET     = array( '_wpnonce' => wp_create_nonce( ImportPage::REPORT_ACTION ) );
			$_REQUEST = $_GET;
			$r        = devorba_admin_run( array( ImportPage::class, 'handle_report' ) );
			devorba_assert( null !== $r['redirect'], 'no report: back to the page' );
			devorba_assert_eq( devorba_admin_args( (string) $r['redirect'] )[ ImportPage::NOTICE_ARG ] ?? '', 'no_report', 'with a fixed notice code' );

			$report = array(
				'version'  => 1,
				'finished' => gmmktime( 10, 20, 30, 12, 9, 2026 ),
				'ok'       => false,
				'log'      => array( '10:00:00 </script><script>alert(1)</script> & "quotes"' ),
				'text'     => "Report <b>\n",
			);
			update_option( Engine::REPORT, $report, false );
			$home = static function () {
				return 'http://exa"mple<x>.test/../sub dir';
			};
			add_filter( 'pre_option_home', $home );
			try {
				$p = ImportPage::report_payload();
			} finally {
				remove_filter( 'pre_option_home', $home );
			}
			devorba_assert( null !== $p, 'a report gives a payload' );
			devorba_assert( (bool) preg_match( '/^[A-Za-z0-9._-]+\.json$/', $p['filename'] ), 'the file name is sanitized: ' . $p['filename'] );
			devorba_assert( false !== strpos( $p['filename'], '20261209' ), 'the file name carries the date' );
			devorba_assert( false === strpos( $p['body'], '<' ) && false === strpos( $p['body'], '>' ), 'no raw angle brackets in the JSON' );
			devorba_assert_eq( json_decode( $p['body'], true ), $report, 'the JSON decodes to the stored report' );
			devorba_assert( 0 === strpos( $p['content_type'], 'application/json' ), 'served as JSON' );

			$_GET     = array( '_wpnonce' => 'bad' );
			$_REQUEST = $_GET;
			devorba_assert( devorba_admin_run( array( ImportPage::class, 'handle_report' ) )['died'], 'a bad nonce is refused' );
			$_GET     = array();
			$_REQUEST = $_GET;
			devorba_assert( devorba_admin_run( array( ImportPage::class, 'handle_report' ) )['died'], 'a missing nonce is refused' );
			devorba_admin_user( 'editor' );
			$_GET     = array( '_wpnonce' => wp_create_nonce( ImportPage::REPORT_ACTION ) );
			$_REQUEST = $_GET;
			devorba_assert( devorba_admin_run( array( ImportPage::class, 'handle_report' ) )['died'], 'an editor is refused' );
		}
	);
}

function test_analysis_acf_probe_is_bounded() {
	global $wpdb;
	$keys = array();
	for ( $i = 0; $i < 250; $i++ ) {
		$keys[ 'ipk_' . $i ] = 2;
	}
	Seed::site( array( 'ro', 'en' ), array( 'translation-management' => array( 'custom_fields_translation' => $keys ) ) );
	$post = (int) wp_insert_post( array( 'post_title' => 'Ip acf', 'post_status' => 'publish' ) );
	add_post_meta( $post, '_ipk_3', 'field_ip3' );
	add_post_meta( $post, '_ipk_200', 'field_ip200' );
	add_post_meta( $post, '_ipk_7', 'not a field key' );
	$post2 = (int) wp_insert_post( array( 'post_title' => 'Ip acf 2', 'post_status' => 'publish' ) );
	add_post_meta( $post2, '_ipk_3', 'field_ip3' );

	$queries = array();
	$record  = static function ( $sql ) use ( &$queries, $wpdb ) {
		if ( false !== strpos( $sql, $wpdb->postmeta ) ) {
			$queries[] = $sql;
		}
		return $sql;
	};
	add_filter( 'query', $record );
	try {
		$a = Analysis::run();
	} finally {
		remove_filter( 'query', $record );
	}
	devorba_assert_eq( $a['field_modes']['acf_local'], 2, 'two ACF keys found (no field group in the database: local)' );
	devorba_assert_eq( array_sum( $a['field_modes']['non_acf'] ), 248, 'the other keys are not ACF fields' );
	devorba_assert_eq( count( $queries ), (int) ceil( 250 / Source::PROBE_CHUNK ), 'one probe query per chunk of keys' );
	foreach ( $queries as $sql ) {
		devorba_assert( false === stripos( $sql, 'GROUP BY' ) && false === stripos( $sql, 'MIN(' ), 'no aggregate over the whole postmeta table' );
		devorba_assert( (bool) preg_match_all( '/\(SELECT meta_key, meta_value FROM \S+ WHERE meta_key = \'_ipk_\d+\' AND [^(]+\(meta_value\) > 6 LIMIT 1\)/', $sql, $m ) && count( $m[0] ) <= Source::PROBE_CHUNK && count( $m[0] ) === substr_count( $sql, 'SELECT' ), 'one indexed LIMIT 1 probe per key' );
	}
}

function test_verify_batches_time_boxed_and_deferred() {
	devorba_impf_steps();
	devorba_impf_site();
	$timeouts = array();
	$budget   = static function () {
		return 1.5;
	};
	$slow = static function ( $pre, $args ) use ( &$timeouts ) {
		$timeouts[] = (float) $args['timeout'];
		if ( (float) $args['timeout'] < 0.9 ) {
			// A request the batch deadline cut short "times out".
			return new \WP_Error( 'http_request_failed', 'Operation timed out' );
		}
		usleep( 500000 );
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	add_filter( Verify::BUDGET_FILTER, $budget );
	add_filter( 'pre_http_request', $slow, 10, 2 );
	$engine  = new Engine();
	$batches = 0;
	$longest = 0.0;
	try {
		$engine->start( array( 'batch' => 1000 ) );
		for ( $i = 0; $i < 100; $i++ ) {
			$verify = 'verify' === $engine->state()['step'];
			$t      = microtime( true );
			$state  = $engine->run_batch();
			if ( $verify ) {
				$batches++;
				$longest = max( $longest, microtime( true ) - $t );
			}
			if ( ! empty( $state['done'] ) ) {
				break;
			}
		}
	} finally {
		remove_filter( Verify::BUDGET_FILTER, $budget );
		remove_filter( 'pre_http_request', $slow, 10 );
	}
	devorba_assert( ! empty( $state['done'] ), 'the import finished' );
	$v = $state['report']['verify'];
	devorba_assert_eq( $v['urls']['ro']['checked'] + $v['urls']['en']['checked'], 6, 'every sampled URL was checked once' );
	devorba_assert_eq( $v['urls']['ro']['failed'], array(), 'a request cut by the batch deadline is not reported as failed (ro)' );
	devorba_assert_eq( $v['urls']['en']['failed'], array(), 'a request cut by the batch deadline is not reported as failed (en)' );
	devorba_assert( $v['ok'], 'the verification passed' );
	devorba_assert( $batches >= 4, 'the URL checks were spread over several batches: ' . $batches );
	devorba_assert( $longest < 1.5 + 0.7, 'each verify batch stays within its budget: ' . round( $longest, 2 ) . ' s' );
	devorba_assert( max( $timeouts ) <= 1.5, 'no request may outlive the batch budget' );
	devorba_assert_eq( Verify::BUDGET <= 12 && Verify::EXTRA_BUDGET <= 12, true, 'the production budgets keep a verify batch well under 20 s' );
}

function test_analysis_mode_must_match_start() {
	devorba_admin_with_globals(
		static function () {
			devorba_impf_steps();
			devorba_impf_site();
			devorba_admin_user( 'administrator' );
			update_option( Checks::MIGRATED_OPTION, time() - 86400 );
			update_option( Engine::STATE, array_replace( Engine::defaults(), array( 'step' => Engine::DONE, 'done' => true ) ), false );

			devorba_ip_rest( 'POST', 'analysis' );
			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed( array( 'reset' => '1' ) ) );
			devorba_assert_eq( devorba_ip_code( $r ), 'devorba_import_analysis', 'an analysis in normal mode does not allow a start over' );
			devorba_assert( false !== get_option( Checks::MIGRATED_OPTION, false ), 'nothing was reset' );

			devorba_ip_rest( 'POST', 'analysis', array( 'reset' => '1' ) );
			$r = devorba_ip_rest( 'POST', 'start', devorba_ip_confirmed( array( 'reset' => '1', 'maintenance' => '0' ) ) );
			devorba_assert_eq( $r->get_status(), 200, 'an analysis in start-over mode allows the start over' );
			( new Engine() )->cancel();
		}
	);
}

function test_state_payload_counts_progress_once() {
	global $wpdb;
	devorba_impf_steps();
	devorba_impf_site();
	$engine = new Engine();
	$engine->start( array( 'batch' => 2, 'maintenance' => 0 ) );
	$engine->run_batch();
	$state = $engine->run_batch();
	devorba_assert( 'translations' === $state['step'] && $state['cursor'] > 0, 'mid translations step' );
	$counts = 0;
	$record = static function ( $sql ) use ( &$counts ) {
		if ( false !== stripos( $sql, 'COUNT(' ) && false !== strpos( $sql, 'translation_id <=' ) ) {
			$counts++;
		}
		return $sql;
	};
	add_filter( 'query', $record );
	try {
		$payload = ImportPage::state_payload();
	} finally {
		remove_filter( 'query', $record );
	}
	devorba_assert( '' !== $payload['message'], 'the payload has its message' );
	devorba_assert_eq( $counts, 1, 'the progress is counted once per payload' );
	$engine->cancel();
}

/**
 * The admin notice of the import, as rendered on an admin screen.
 */
function devorba_ip_notice(): string {
	ob_start();
	\DeVorba\Admin\ImportNotices::render();
	return (string) ob_get_clean();
}

function test_import_notice_on_every_admin_screen() {
	global $wpdb;
	devorba_admin_with_globals(
		static function () use ( $wpdb ) {
			devorba_admin_trap();
			devorba_admin_user( 'administrator' );
			devorba_assert_eq( has_action( 'admin_notices', array( \DeVorba\Admin\ImportNotices::class, 'render' ) ), 10, 'hooked on admin_notices' );

			// No import: nothing, and no query (the autoloaded flags say so).
			wp_load_alloptions();
			$queries = 0;
			$count   = static function ( $query ) use ( &$queries ) {
				$queries++;
				return $query;
			};
			add_filter( 'query', $count );
			$html = devorba_ip_notice();
			remove_filter( 'query', $count );
			devorba_assert_eq( array( $html, $queries ), array( '', 0 ), 'no import: no notice and no query' );

			// An import in progress, with maintenance on.
			devorba_impf_steps();
			Seed::site( array( 'ro', 'en' ) );
			$engine = new Engine();
			$engine->start( array( 'maintenance' => 1 ) );
			devorba_assert( in_array( devorba_impf_autoload( Engine::ACTIVE ), array( 'yes', 'on' ), true ), 'the import flag is autoloaded' );
			$engine->run_batch();
			$html = devorba_ip_notice();
			devorba_assert( false !== strpos( $html, 'notice-warning' ), 'a warning notice' );
			devorba_assert( false !== strpos( $html, 'Maintenance mode is on' ), 'it says maintenance is on' );
			devorba_assert( false !== strpos( $html, 'in progress or was interrupted at step ' . esc_html( 'Translation links' ) ), 'it names the step' );
			devorba_assert( false !== strpos( $html, esc_url( admin_url( 'admin.php?page=' . ImportPage::PAGE ) ) ), 'it links to the import page' );

			// Not on the import page itself, and never for an editor.
			$_GET['page'] = ImportPage::PAGE;
			devorba_assert_eq( devorba_ip_notice(), '', 'not on the import page (it shows the state itself)' );
			unset( $_GET['page'] );
			$admin = get_current_user_id();
			devorba_admin_user( 'editor' );
			devorba_assert_eq( devorba_ip_notice(), '', 'not for users without manage_options' );
			wp_set_current_user( $admin );

			// A failed step: maintenance is off, visitors see a half-imported site.
			Engine::register_step(
				'translations',
				static function () {
					throw new \RuntimeException( 'bad <b>row</b>' );
				}
			);
			try {
				$engine->run_batch();
			} catch ( \DeVorba\Import\ImportError $e ) {
				unset( $e );
			} finally {
				devorba_impf_steps();
			}
			$html = devorba_ip_notice();
			devorba_assert( false !== strpos( $html, 'notice-error' ), 'an error notice' );
			devorba_assert( false !== strpos( $html, 'failed at step ' . esc_html( 'Translation links' ) ), 'it says the import failed, at which step' );
			devorba_assert( false !== strpos( $html, 'Retry or Cancel' ), 'it says what to do' );
			devorba_assert( false !== strpos( $html, 'bad &lt;b&gt;row&lt;/b&gt;' ) && false === strpos( $html, '<b>row</b>' ), 'the error is escaped' );
			devorba_assert( false === strpos( $html, 'Maintenance mode is on' ), 'maintenance is off after a failure' );

			// Cancel: the flag goes, nothing is shown.
			$engine->cancel();
			devorba_assert_eq( get_option( Engine::ACTIVE ), false, 'cancel clears the import flag' );
			devorba_assert_eq( devorba_ip_notice(), '', 'no notice after a cancel' );

			// Maintenance alone (left on, an import elsewhere stopped without a state).
			Maintenance::on();
			$html = devorba_ip_notice();
			devorba_assert( false !== strpos( $html, 'Maintenance mode is on' ) && false === strpos( $html, 'step' ), 'maintenance alone is reported' );
			Maintenance::off();

			// A finished import clears the flag.
			$seen = array();
			$http = devorba_impf_http( $seen );
			try {
				$engine = new Engine();
				$engine->start( array() );
				devorba_assert( (bool) get_option( Engine::ACTIVE ), 'start sets the import flag' );
				devorba_impf_finish( $engine );
			} finally {
				remove_filter( 'pre_http_request', $http, 10 );
			}
			devorba_assert_eq( get_option( Engine::ACTIVE ), false, 'finish clears the import flag' );
			devorba_assert_eq( devorba_ip_notice(), '', 'no notice once the import is finished' );
			update_option( Engine::ACTIVE, 1, true );
			( new Engine() )->reset( true );
			devorba_assert_eq( get_option( Engine::ACTIVE ), false, 'reset clears the import flag' );
		}
	);
}

function test_import_notice_admin_bar_on_front_end() {
	require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
	devorba_admin_with_globals(
		static function () {
			devorba_admin_user( 'administrator' );
			devorba_assert_eq( has_action( 'admin_bar_menu', array( \DeVorba\Admin\ImportNotices::class, 'admin_bar' ) ), 100, 'hooked on admin_bar_menu' );
			$bar = new \WP_Admin_Bar();
			\DeVorba\Admin\ImportNotices::admin_bar( $bar );
			devorba_assert_eq( $bar->get_node( 'devorba-maintenance' ), null, 'no node without maintenance' );

			Maintenance::on();
			update_option( Engine::STATE, array( 'step' => 'acf', 'updated' => time() ), false );
			$bar = new \WP_Admin_Bar();
			\DeVorba\Admin\ImportNotices::admin_bar( $bar );
			$node = $bar->get_node( 'devorba-maintenance' );
			devorba_assert( null !== $node, 'a node while maintenance is on' );
			devorba_assert( false !== strpos( (string) $node->title, 'Maintenance mode' ), 'it says maintenance is on' );
			devorba_assert_eq( $node->href, admin_url( 'admin.php?page=' . ImportPage::PAGE ), 'it links to the import page' );

			devorba_admin_user( 'editor' );
			$bar = new \WP_Admin_Bar();
			\DeVorba\Admin\ImportNotices::admin_bar( $bar );
			devorba_assert_eq( $bar->get_node( 'devorba-maintenance' ), null, 'not for an editor' );
			Maintenance::off();
		}
	);
}
