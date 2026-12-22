<?php
/**
 * DeVorbaWP -> Import from WPML: the admin screen of the import (spec, section 11).
 *
 * The page renders, on the server, the backup warning, the preflight checks and the state of an
 * import in progress (so nothing important needs JavaScript to be read). The analysis, the start
 * and the batches run through REST (namespace devorba/v1, cookie authentication with the
 * wp_rest nonce, manage_options) and are driven by assets/import.js, the same order as the
 * WP-CLI command: checks, analysis, confirmations, start, batches until done.
 *
 * The start request is validated on the server whatever the browser sent: the analysis was run
 * by this user within the hour, the backup box is checked, the confirmation word is exactly
 * IMPORT, no blocking check fails (they are run again), and the optional list of URLs captured
 * before the migration is at most 2 MB and 50,000 lines. Errors are WP_Error objects with the
 * fixed codes below. The report of a finished import is downloaded as JSON through
 * admin-post.php (nonce and manage_options).
 *
 * The page exists only when there is something to do or to read: WPML data on the site, an
 * import in progress, or a migrated site (report, start over). On a migrated site it leaves the
 * DeVorbaWP menu and is reached from the Overview's import card.
 *
 * On a migrated site the screen also offers to delete the WPML data (Import\Cleanup), the one
 * step that cannot be undone: a preview by this user within the hour (POST cleanup-preview),
 * then POST cleanup with the backup box and the word ȘTERGE (or ŞTERGE, STERGE), both checked
 * on the server, where the list is computed again; every precondition is checked by Cleanup.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Cli\ImportCommand;
use DeVorba\Core\Languages;
use DeVorba\Core\Switcher;
use DeVorba\Import\Analysis;
use DeVorba\Import\Checks;
use DeVorba\Import\Cleanup;
use DeVorba\Import\Engine;
use DeVorba\Import\ImportError;
use DeVorba\Import\Maintenance;
use DeVorba\Import\Progress;
use DeVorba\Import\Source;
use DeVorba\Import\Verify;

defined( 'ABSPATH' ) || exit;

class ImportPage {

	const PARENT        = 'devorba';
	const PAGE          = 'devorba-import';
	const REST_NS       = 'devorba/v1';
	const REPORT_ACTION = 'devorba_import_report';
	const NOTICE_ARG    = 'devorba_msg';
	const CONFIRM_WORD  = 'IMPORT';
	const MAX_UPLOAD    = 2097152; // 2 MB.
	const MAX_LINES     = 50000;
	const LOG_SHOWN     = 10;
	const TIME_LIMIT    = 120;

	/**
	 * Per-user transient (suffix: user id) set by the analysis; the start needs it.
	 */
	const ANALYSIS_KEY = 'devorba_import_analysis_';
	const ANALYSIS_TTL = 3600;

	/**
	 * Per-user transient (suffix: user id) set by the cleanup preview; the deletion needs it.
	 */
	const CLEANUP_KEY = 'devorba_cleanup_preview_';

	/**
	 * An import whose state changed less than this many seconds ago may still be running in
	 * another tab or in WP-CLI.
	 */
	const ACTIVE_WINDOW = 120;

	/**
	 * Engine error reasons => HTTP status; each becomes the code devorba_import_{reason}.
	 */
	const ENGINE_ERRORS = array(
		'locked'        => 409,
		'running'       => 409,
		'migrated'      => 409,
		'not_started'   => 409,
		'finished'      => 409,
		'confirm'       => 400,
		'step_failed'   => 500,
		'finish_failed' => 500,
	);

	/**
	 * Hook suffix of the screen ('' until the submenu is registered).
	 *
	 * @var string
	 */
	private static $hook = '';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_post_' . self::REPORT_ACTION, array( __CLASS__, 'handle_report' ) );
	}

	/**
	 * True when the screen has something to show: WPML data, an import started, or a migrated site.
	 */
	public static function visible(): bool {
		if ( false !== get_option( Checks::MIGRATED_OPTION, false ) || '' !== ( new Engine() )->state()['step'] ) {
			return true;
		}
		return ( new Source() )->has_wpml_data();
	}

	/**
	 * The Import from WPML item, last in the DeVorbaWP menu; on a migrated site the page is
	 * registered without a menu item (reachable from the Overview's import card, by URL).
	 */
	public static function menu(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::visible() ) {
			return;
		}
		$hidden = false !== get_option( Checks::MIGRATED_OPTION, false );
		$hook   = add_submenu_page(
			$hidden ? '' : self::PARENT,
			__( 'Import from WPML', 'devorba' ),
			__( 'Import from WPML', 'devorba' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
		if ( $hook ) {
			self::$hook = (string) $hook;
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		}
		if ( $hidden ) {
			if ( $hook ) {
				add_action( 'load-' . $hook, array( __CLASS__, 'load_hidden' ) );
			}
			add_filter( 'parent_file', array( __CLASS__, 'parent_file' ) );
			add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
		}
	}

	/**
	 * load-{hook} of the hidden page (after WordPress checked the access): give the page its
	 * title and take it out of $submenu[''], where get_admin_page_parent() (run again by
	 * menu-header.php after the parent_file filter) would find it and close the DeVorbaWP menu.
	 */
	public static function load_hidden(): void {
		global $title, $submenu;
		$title = __( 'Import from WPML', 'devorba' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		foreach ( (array) ( $submenu[''] ?? array() ) as $i => $item ) {
			if ( self::PAGE === $item[2] ) {
				unset( $submenu[''][ $i ] );
			}
		}
	}

	private static function on_page(): bool {
		global $plugin_page;
		return isset( $plugin_page ) && self::PAGE === $plugin_page;
	}

	/**
	 * parent_file: on the hidden page, keep the DeVorbaWP menu open.
	 *
	 * @param string $parent_file
	 * @return string
	 */
	public static function parent_file( $parent_file ) {
		return self::on_page() ? self::PARENT : $parent_file;
	}

	/**
	 * submenu_file: on the hidden page, highlight the Overview, which links to it.
	 *
	 * @param string|null $submenu_file
	 * @return string|null
	 */
	public static function submenu_file( $submenu_file ) {
		return self::on_page() ? App::PAGE : $submenu_file;
	}

	/**
	 * Styles and script of the screen, on this screen only.
	 *
	 * @param string $hook_suffix The current admin screen.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		// Versioned by each file itself: a change to the screen's assets alone is not served stale.
		wp_enqueue_style( 'devorba-import', DEVORBA_URL . 'assets/import.css', array(), self::asset_version( 'assets/import.css' ) );
		wp_enqueue_script( 'devorba-import', DEVORBA_URL . 'assets/import.js', array( 'wp-api-fetch' ), self::asset_version( 'assets/import.js' ), true );
		wp_localize_script( 'devorba-import', 'devorbaImport', self::script_data() );
	}

	/**
	 * Version of a file of the plugin: its modification time, or the plugin version when unreadable.
	 */
	private static function asset_version( string $file ): string {
		$time = @filemtime( DEVORBA_PATH . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return false === $time ? DEVORBA_VERSION : (string) $time;
	}

	/**
	 * Flag of each known language that has one (code => URL), for the languages of the analysis.
	 *
	 * @return array<string, string>
	 */
	private static function flags(): array {
		$flags = array();
		foreach ( array_keys( Languages::known() ) as $code ) {
			$url = Switcher::flag_url( (string) $code );
			if ( '' !== $url ) {
				$flags[ (string) $code ] = $url;
			}
		}
		return $flags;
	}

	/**
	 * Configuration and texts of assets/import.js.
	 */
	public static function script_data(): array {
		return array(
			'path'     => self::REST_NS . '/import/',
			'word'     => self::CONFIRM_WORD,
			'maxBytes' => self::MAX_UPLOAD,
			'maxLines' => self::MAX_LINES,
			'delay'    => 300,
			'pageUrl'  => esc_url_raw( add_query_arg( array( 'page' => self::PAGE, self::NOTICE_ARG => 'cancelled' ), admin_url( 'admin.php' ) ) ),
			'state'    => self::state_payload(),
			'flags'    => self::flags(),
			'i18n'     => array(
				'analyzing'     => __( 'Running the checks and the analysis…', 'devorba' ),
				'analyzed'      => __( 'Analysis done. Read it, then confirm below.', 'devorba' ),
				'blocked'       => __( 'A blocking check failed: fix it, then run the analysis again.', 'devorba' ),
				'needAnalysis'  => __( 'Run the analysis first.', 'devorba' ),
				'needBackup'    => __( 'Check the backup box.', 'devorba' ),
				/* translators: %s: the confirmation word (IMPORT or ȘTERGE). */
				'needWord'      => sprintf( __( 'Type %s to confirm.', 'devorba' ), self::CONFIRM_WORD ),
				'ready'         => __( 'Ready to start.', 'devorba' ),
				'starting'      => __( 'Starting the import…', 'devorba' ),
				'running'       => __( 'Importing. Keep this tab open; if it closes, you can continue later.', 'devorba' ),
				'locked'        => __( 'Another batch is still running. Trying again…', 'devorba' ),
				'failed'        => __( 'The import stopped with an error. Your progress is saved: Retry continues where it stopped.', 'devorba' ),
				'noAnswer'      => __( 'The server did not answer properly (it may have timed out). Your progress is saved: Retry continues where it stopped.', 'devorba' ),
				'cancelConfirm' => __( 'Cancel the import? The DeVorbaWP data imported so far (translation links, strings) is removed and the DeVorbaWP settings from before the import are restored; if this import replaced an earlier one, the data of that one is put back. Two keys read only by DeVorbaWP stay: the language added to widgets and the translation mode added to ACF fields. The WPML data is not touched.', 'devorba' ),
				'cancelling'    => __( 'Cancelling…', 'devorba' ),
				'cancelled'     => __( 'The import was cancelled.', 'devorba' ),
				'finished'      => __( 'The import is finished.', 'devorba' ),
				'finishedOk'    => __( 'The import is finished and the verification passed.', 'devorba' ),
				'finishedBad'   => __( 'The import is finished, but the verification found problems. Read the report before you go on.', 'devorba' ),
				'download'      => __( 'Download the report (JSON)', 'devorba' ),
				'fileTooLarge'  => __( 'The URL list is too large: at most 2 MB and 50,000 lines.', 'devorba' ),
				'fileUnread'    => __( 'The URL list could not be read.', 'devorba' ),
				'leave'         => __( 'The import is running. If you leave, it stops after the current batch; you can continue it later.', 'devorba' ),
				/* translators: 1: items done, 2: items in total. */
				'count'         => __( '%1$s of %2$s', 'devorba' ),
				'working'       => __( 'working…', 'devorba' ),
				'passed'        => __( 'Passed', 'devorba' ),
				'blocks'        => __( 'Blocks the import', 'devorba' ),
				'warning'       => __( 'Warning', 'devorba' ),
				'section'       => __( 'Section', 'devorba' ),
				'item'          => __( 'Item', 'devorba' ),
				'value'         => __( 'Value', 'devorba' ),
				'clLoading'     => __( 'Reading the WPML data…', 'devorba' ),
				'clListed'      => __( 'This is everything that will be deleted. Read it, then confirm below.', 'devorba' ),
				'clEmpty'       => __( 'There is no WPML data left to delete.', 'devorba' ),
				'clBlocked'     => __( 'The WPML data cannot be deleted now:', 'devorba' ),
				'clNeedPreview' => __( 'Show the list first.', 'devorba' ),
				'clNeedBackup'  => __( 'Check the backup box.', 'devorba' ),
				/* translators: %s: the confirmation word (IMPORT or ȘTERGE). */
				'clNeedWord'    => sprintf( __( 'Type %s to confirm.', 'devorba' ), Cleanup::WORD ),
				'clReady'       => __( 'Ready. This cannot be undone.', 'devorba' ),
				'clAsk'         => __( 'Delete the WPML data now? This cannot be undone.', 'devorba' ),
				'clDeleting'    => __( 'Deleting the WPML data…', 'devorba' ),
				'clDone'        => __( 'The WPML data was deleted.', 'devorba' ),
				'clFailed'      => __( 'The deletion stopped with an error. Nothing that is not WPML data was touched; show the list again to see what is left.', 'devorba' ),
			),
			'cleanupWord'  => Cleanup::WORD,
			'cleanupWords' => Cleanup::WORDS,
		);
	}

	/* ---------------------------------------------------------------- REST */

	public static function register_routes(): void {
		$permission = array( __CLASS__, 'can_manage' );
		register_rest_route(
			self::REST_NS,
			'/import/state',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_state' ),
				'permission_callback' => $permission,
				'args'                => array(),
			)
		);
		register_rest_route(
			self::REST_NS,
			'/import/analysis',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_analysis' ),
				'permission_callback' => $permission,
				'args'                => array(
					'reset' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::REST_NS,
			'/import/start',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_start' ),
				'permission_callback' => $permission,
				'args'                => array(
					'backup'       => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'confirm'      => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 64,
					),
					'maintenance'  => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'reset'        => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'compare_urls' => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => self::MAX_UPLOAD,
					),
				),
			)
		);
		register_rest_route(
			self::REST_NS,
			'/import/cleanup-preview',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_cleanup_preview' ),
				'permission_callback' => $permission,
				'args'                => array(),
			)
		);
		register_rest_route(
			self::REST_NS,
			'/import/cleanup',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_cleanup' ),
				'permission_callback' => $permission,
				'args'                => array(
					'backup'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'confirm' => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 64,
					),
				),
			)
		);
		foreach ( array( 'batch', 'cancel' ) as $route ) {
			register_rest_route(
				self::REST_NS,
				'/import/' . $route,
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_' . $route ),
					'permission_callback' => $permission,
					'args'                => array(),
				)
			);
		}
	}

	/**
	 * permission_callback of every route (cookie requests without a valid wp_rest nonce reach it
	 * as logged out).
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	public static function rest_state(): \WP_REST_Response {
		return rest_ensure_response( self::state_payload() );
	}

	/**
	 * The checks and the dry-run analysis; remembers for an hour that this user ran it.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_analysis( \WP_REST_Request $request ) {
		self::raise_time_limit();
		try {
			$checks = Checks::run( array( 'reset' => (bool) $request->get_param( 'reset' ) ) );
			$rows   = ImportCommand::analysis_rows( Analysis::run() );
		} catch ( \Throwable $e ) {
			return self::engine_error( $e );
		}
		// The start must be in the same mode (start over or not) as the analysis the user read.
		set_transient(
			self::ANALYSIS_KEY . get_current_user_id(),
			array(
				'time'  => time(),
				'reset' => (bool) $request->get_param( 'reset' ),
			),
			self::ANALYSIS_TTL
		);
		return rest_ensure_response(
			array(
				'checks'   => self::check_rows( $checks ),
				'blocking' => Checks::has_blocking( $checks ),
				'analysis' => $rows,
				'state'    => self::state_payload(),
			)
		);
	}

	/**
	 * Start an import (or, with reset, start over on a migrated site) after validating everything
	 * on the server. Nothing is written unless every validation passed.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_start( \WP_REST_Request $request ) {
		self::raise_time_limit();
		$engine   = new Engine();
		$reset    = (bool) $request->get_param( 'reset' );
		$migrated = false !== get_option( Checks::MIGRATED_OPTION, false );
		$state    = $engine->state();
		if ( '' !== $state['step'] && empty( $state['done'] ) ) {
			return self::error( 'devorba_import_running', __( 'An import is already in progress. Continue it or cancel it.', 'devorba' ), 409 );
		}
		if ( $reset && ! $migrated ) {
			return self::error( 'devorba_import_reset', __( 'There is nothing to start over: this site has not been migrated.', 'devorba' ), 400 );
		}
		if ( true !== $request->get_param( 'backup' ) ) {
			return self::error( 'devorba_import_backup', __( 'Confirm that you made a full backup of the database and the files.', 'devorba' ), 400 );
		}
		if ( self::CONFIRM_WORD !== $request->get_param( 'confirm' ) ) {
			/* translators: %s: the confirmation word (IMPORT or ȘTERGE). */
			return self::error( 'devorba_import_confirm', sprintf( __( 'Type %s, in capital letters, to confirm.', 'devorba' ), self::CONFIRM_WORD ), 400 );
		}
		$key      = self::ANALYSIS_KEY . get_current_user_id();
		$analysis = get_transient( $key );
		if ( ! is_array( $analysis ) || ! isset( $analysis['reset'] ) || (bool) $analysis['reset'] !== $reset ) {
			return self::error( 'devorba_import_analysis', __( 'Run the analysis first, and read it.', 'devorba' ), 400 );
		}
		try {
			// The import starts: the DeVorbaWP tables are aligned with the core collation now.
			$checks = Checks::run(
				array(
					'reset' => $reset,
					'fix'   => true,
				)
			);
			if ( Checks::has_blocking( $checks ) ) {
				return self::error(
					'devorba_import_blocked',
					__( 'A blocking check failed: fix it before importing.', 'devorba' ),
					409,
					array( 'checks' => self::check_rows( $checks ) )
				);
			}
			$compare = self::compare_list( (string) $request->get_param( 'compare_urls' ) );
			if ( $compare instanceof \WP_Error ) {
				return $compare;
			}
			$opts = array(
				'batch'        => Engine::DEFAULT_BATCH,
				'maintenance'  => $request->get_param( 'maintenance' ) ? 1 : 0,
				'compare_urls' => $compare,
			);
			if ( $reset ) {
				// Reset and start under one lock: a failed start keeps the migrated site as it was.
				$engine->restart( true, $opts );
			} else {
				$engine->start( $opts );
			}
		} catch ( \Throwable $e ) {
			return self::engine_error( $e );
		}
		delete_transient( $key );
		return rest_ensure_response( self::state_payload() );
	}

	/**
	 * One engine batch.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_batch() {
		self::raise_time_limit();
		try {
			( new Engine() )->run_batch();
		} catch ( \Throwable $e ) {
			return self::engine_error( $e );
		}
		return rest_ensure_response( self::state_payload() );
	}

	/**
	 * Cancel the import in progress (a no-op when none).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_cancel() {
		self::raise_time_limit();
		try {
			( new Engine() )->cancel();
		} catch ( \Throwable $e ) {
			return self::engine_error( $e );
		}
		return rest_ensure_response( self::state_payload() );
	}

	/**
	 * What deleting the WPML data would remove (nothing is written to it); remembers for an hour
	 * that this user saw the list. rows (section, item, value), empty, blockers (reason,
	 * message), days (since the migration, null when not migrated).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_cleanup_preview() {
		self::raise_time_limit();
		$cleanup = new Cleanup();
		try {
			$preview = $cleanup->preview();
		} catch ( \Throwable $e ) {
			return self::cleanup_error( $e );
		}
		set_transient( self::CLEANUP_KEY . get_current_user_id(), time(), self::ANALYSIS_TTL );
		return rest_ensure_response(
			array(
				'rows'     => Cleanup::rows( $preview ),
				'what'     => Cleanup::description(),
				'empty'    => $preview['empty'],
				'blockers' => $cleanup->blockers(),
				'days'     => Cleanup::days_since_migration(),
			)
		);
	}

	/**
	 * Delete the WPML data after validating the confirmations here; Cleanup::run() checks every
	 * precondition again under the import lock and computes the list itself.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_cleanup( \WP_REST_Request $request ) {
		self::raise_time_limit();
		if ( true !== $request->get_param( 'backup' ) ) {
			return self::error( 'devorba_cleanup_backup', __( 'Confirm that you made a full backup of the database and the files.', 'devorba' ), 400 );
		}
		$word = (string) $request->get_param( 'confirm' );
		if ( ! Cleanup::word_ok( $word ) ) {
			/* translators: %s: the confirmation word (IMPORT or ȘTERGE). */
			return self::error( 'devorba_cleanup_confirm', sprintf( __( 'Type %s, in capital letters, to confirm.', 'devorba' ), Cleanup::WORD ), 400 );
		}
		$key = self::CLEANUP_KEY . get_current_user_id();
		if ( false === get_transient( $key ) ) {
			return self::error( 'devorba_cleanup_preview', __( 'Show what will be deleted first, and read it.', 'devorba' ), 400 );
		}
		try {
			$summary = ( new Cleanup() )->run( $word, true );
		} catch ( \Throwable $e ) {
			return self::cleanup_error( $e );
		}
		delete_transient( $key );
		return rest_ensure_response(
			array(
				'summary' => $summary,
				'state'   => self::state_payload(),
			)
		);
	}

	/**
	 * WP_Error of a cleanup failure: devorba_cleanup_{reason} for the reasons of
	 * Cleanup::HTTP_STATUS (with that status), devorba_cleanup_failed (500) otherwise.
	 */
	private static function cleanup_error( \Throwable $e ): \WP_Error {
		$reason = $e instanceof ImportError ? $e->reason() : '';
		$known  = isset( Cleanup::HTTP_STATUS[ $reason ] );
		return self::error( $known ? 'devorba_cleanup_' . $reason : 'devorba_cleanup_failed', $e->getMessage(), $known ? Cleanup::HTTP_STATUS[ $reason ] : 500 );
	}

	/**
	 * The list of URLs captured before the migration, read like the CLI reads its file: one URL
	 * per line, empty lines and # comments dropped, lines that are not URLs dropped. '' gives an
	 * empty list.
	 *
	 * @return string[]|\WP_Error
	 */
	public static function compare_list( string $content ) {
		if ( '' === trim( $content ) ) {
			return array();
		}
		$lines = strlen( $content ) > self::MAX_UPLOAD ? false : preg_split( '/\r\n|\r|\n/', rtrim( $content, "\r\n" ) );
		if ( ! is_array( $lines ) || count( $lines ) > self::MAX_LINES ) {
			return self::error( 'devorba_import_compare_too_large', __( 'The URL list is too large: at most 2 MB and 50,000 lines.', 'devorba' ), 413 );
		}
		$urls = Verify::url_lines( $lines );
		if ( array() === $urls ) {
			return self::error( 'devorba_import_compare_empty', __( 'The URL list holds no URL: give a text file with one URL per line.', 'devorba' ), 400 );
		}
		// With the home header of capture-urls, if any.
		return array_merge( Verify::home_header( $lines ), $urls );
	}

	private static function error( string $code, string $message, int $status, array $data = array() ): \WP_Error {
		return new \WP_Error( $code, $message, array_merge( array( 'status' => $status ), $data ) );
	}

	/**
	 * WP_Error of an engine failure: devorba_import_{reason} for the known reasons,
	 * devorba_import_failed otherwise. The state is returned with it.
	 */
	private static function engine_error( \Throwable $e ): \WP_Error {
		$reason = $e instanceof ImportError ? $e->reason() : '';
		$status = isset( self::ENGINE_ERRORS[ $reason ] ) ? self::ENGINE_ERRORS[ $reason ] : 500;
		$code   = isset( self::ENGINE_ERRORS[ $reason ] ) ? 'devorba_import_' . $reason : 'devorba_import_failed';
		return self::error( $code, $e->getMessage(), $status, array( 'state' => self::state_payload() ) );
	}

	/**
	 * Allow a request up to TIME_LIMIT seconds where the host permits it (a batch is designed to
	 * take far less: this is only a safety margin).
	 */
	private static function raise_time_limit(): void {
		if ( function_exists( 'set_time_limit' ) && false === stripos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			@set_time_limit( self::TIME_LIMIT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions
		}
	}

	/* --------------------------------------------------------------- state */

	/**
	 * What the screen needs to show the import: step, in_progress, done, migrated, steps
	 * (Progress::steps), log (last lines), error, message (where the import stands), maintenance,
	 * report (ok, text, download) once migrated.
	 */
	public static function state_payload(): array {
		$state       = ( new Engine() )->state();
		$in_progress = '' !== $state['step'] && empty( $state['done'] );
		$migrated    = false !== get_option( Checks::MIGRATED_OPTION, false );
		$steps       = Progress::steps( $state );
		$elsewhere   = $in_progress && '' === (string) $state['error'] && time() - (int) $state['updated'] < self::ACTIVE_WINDOW;
		$payload     = array(
			'step'             => (string) $state['step'],
			'step_label'       => Progress::label( (string) $state['step'] ),
			'in_progress'      => $in_progress,
			'done'             => ! empty( $state['done'] ),
			'migrated'         => $migrated,
			'migrated_at'      => $migrated ? (int) get_option( Checks::MIGRATED_OPTION ) : 0,
			'steps'            => $steps,
			'log'              => array_values( array_slice( (array) $state['log'], -self::LOG_SHOWN ) ),
			'error'            => (string) $state['error'],
			'maintenance'      => Maintenance::active(),
			'message'          => self::message( $state, $steps, $in_progress, $elsewhere ),
			'active_elsewhere' => $elsewhere,
			'report'           => null,
		);
		if ( $migrated ) {
			$report            = get_option( Engine::REPORT, array() );
			$payload['report'] = is_array( $report ) && $report ? array(
				'ok'       => ! empty( $report['ok'] ),
				'text'     => isset( $report['text'] ) ? (string) $report['text'] : '',
				'download' => self::report_url(),
			) : null;
		}
		return $payload;
	}

	/**
	 * Where an import in progress stands ('' when none): "interrupted at step X, Y of Z", or,
	 * when its state changed in the last ACTIVE_WINDOW seconds, that it may still be running
	 * elsewhere (this request cannot know whether that tab or process is still alive).
	 *
	 * @param array $steps Progress::steps( $state ).
	 */
	private static function message( array $state, array $steps, bool $in_progress, bool $elsewhere ): string {
		if ( ! $in_progress ) {
			return '';
		}
		$label = Progress::label( (string) $state['step'] );
		if ( $elsewhere ) {
			return sprintf(
				/* translators: 1: step name, 2: seconds since the last activity. */
				__( 'The import was active %2$s seconds ago, at step %1$s, maybe in another tab or in WP-CLI. If it is still running there, let it finish. If not, press Continue: two runs never overlap.', 'devorba' ),
				$label,
				number_format_i18n( max( 0, time() - (int) $state['updated'] ) )
			);
		}
		$current = null;
		foreach ( $steps as $entry ) {
			if ( 'current' === $entry['status'] ) {
				$current = $entry;
			}
		}
		if ( null !== $current && $current['total'] > 0 ) {
			return sprintf(
				/* translators: 1: step name, 2: items done, 3: items in the step. */
				__( 'The import was interrupted at step %1$s, %2$s of %3$s.', 'devorba' ),
				$label,
				number_format_i18n( $current['done'] ),
				number_format_i18n( $current['total'] )
			);
		}
		/* translators: %s: step name. */
		return sprintf( __( 'The import was interrupted at step %s.', 'devorba' ), $label );
	}

	/**
	 * Checks for display: id, ok, blocking, status (ok, fail, warning), message, details (lines).
	 */
	public static function check_rows( array $checks ): array {
		$rows = array();
		foreach ( $checks as $check ) {
			$details = array();
			if ( 'theme' === $check['id'] ) {
				foreach ( (array) $check['details'] as $hit ) {
					if ( is_array( $hit ) && isset( $hit['file'], $hit['line'] ) ) {
						$details[] = sprintf( '%s:%d  %s', $hit['file'], (int) $hit['line'], isset( $hit['code'] ) ? (string) $hit['code'] : '' );
					}
				}
			}
			$rows[] = array(
				'id'       => (string) $check['id'],
				'ok'       => ! empty( $check['ok'] ),
				'blocking' => ! empty( $check['blocking'] ),
				'status'   => ! empty( $check['ok'] ) ? 'ok' : ( empty( $check['blocking'] ) ? 'warning' : 'fail' ),
				'message'  => (string) $check['message'],
				'details'  => $details,
			);
		}
		return $rows;
	}

	/* -------------------------------------------------------------- report */

	/**
	 * Download URL of the report (raw: escape it for HTML).
	 */
	public static function report_url(): string {
		return add_query_arg(
			array(
				'action'   => self::REPORT_ACTION,
				'_wpnonce' => wp_create_nonce( self::REPORT_ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The report download: filename (restricted to [A-Za-z0-9._-]), content_type, body (JSON
	 * with <, >, & and quotes escaped); null when there is no report.
	 */
	public static function report_payload(): ?array {
		$report = get_option( Engine::REPORT, false );
		if ( ! is_array( $report ) || array() === $report ) {
			return null;
		}
		$host     = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
		$finished = isset( $report['finished'] ) ? (int) $report['finished'] : time();
		$name     = 'devorba-import-report-' . ( '' !== $host ? $host . '-' : '' ) . gmdate( 'Ymd-His', $finished );
		$name     = trim( (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', $name ), '-.' );
		$body     = wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		return array(
			'filename'     => ( '' !== $name ? $name : 'devorba-import-report' ) . '.json',
			'content_type' => 'application/json; charset=utf-8',
			'body'         => false === $body ? '{}' : $body,
		);
	}

	/**
	 * admin-post.php?action=devorba_import_report: send the report as a JSON attachment.
	 */
	public static function handle_report(): void {
		if ( ! current_user_can( 'manage_options' ) || ! Admin::nonce_ok( self::REPORT_ACTION ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'devorba' ), '', array( 'response' => 403 ) );
		}
		$payload = self::report_payload();
		if ( null === $payload ) {
			Admin::redirect( add_query_arg( array( 'page' => self::PAGE, self::NOTICE_ARG => 'no_report' ), admin_url( 'admin.php' ) ) );
			return;
		}
		nocache_headers();
		header( 'Content-Type: ' . $payload['content_type'] );
		header( 'Content-Disposition: attachment; filename="' . $payload['filename'] . '"' ); // File name is restricted to [A-Za-z0-9._-] by report_payload().
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $payload['body'] ) );
		echo $payload['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- a JSON download, not HTML.
		exit;
	}

	/* -------------------------------------------------------------- render */

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'devorba' ), '', array( 'response' => 403 ) );
		}
		$payload = self::state_payload();
		echo '<div class="wrap devorba-import" id="devorba-import">';
		echo '<div class="devorba-page-header"><h1>' . esc_html__( 'Import from WPML', 'devorba' ) . '</h1></div>';
		self::render_notice();
		echo '<noscript><div class="notice notice-warning inline"><p>' . esc_html__( 'JavaScript is required to run the analysis and the import itself. You can read the warning and the checks below, but turn JavaScript on (or use the WP-CLI command wp devorba import-wpml) to import.', 'devorba' ) . '</p></div></noscript>';

		if ( $payload['migrated'] && ! $payload['in_progress'] ) {
			self::render_migrated( $payload );
			self::render_cleanup( $payload );
			if ( self::can_start_over() ) {
				echo '<details class="devorba-import-advanced"><summary>' . esc_html__( 'Advanced: start over', 'devorba' ) . '</summary>';
				echo '<p>' . esc_html__( 'Starting over imports the WPML data again and replaces the DeVorbaWP languages, settings, translation links and strings of this site. Everything you edited in DeVorbaWP since the migration is lost. If you cancel the new import before it finishes, the earlier migration is put back.', 'devorba' ) . '</p>';
				echo '<div class="devorba-panel devorba-import-card devorba-import-intro">';
				echo '<h2>' . esc_html__( '1. Before you start', 'devorba' ) . '</h2>';
				self::render_warning();
				echo '</div>';
				self::render_steps( true );
				echo '</details>';
			}
			self::render_progress( $payload );
		} elseif ( $payload['in_progress'] ) {
			self::render_warning();
			self::render_progress( $payload );
		} else {
			echo '<div class="devorba-panel devorba-import-card devorba-import-intro">';
			echo '<h2>' . esc_html__( '1. Before you start', 'devorba' ) . '</h2>';
			self::render_warning();
			echo '</div>';
			self::render_steps( false );
			self::render_progress( $payload );
		}
		echo '</div>';
	}

	private static function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a fixed notice code only.
		$code = isset( $_GET[ self::NOTICE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_ARG ] ) ) : '';
		if ( 'no_report' === $code ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'There is no import report to download.', 'devorba' ) . '</p></div>';
		} elseif ( 'cancelled' === $code ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The import was cancelled. The DeVorbaWP data it had imported was removed and the earlier DeVorbaWP settings were restored (the language added to widgets and the translation mode added to ACF fields stay; only DeVorbaWP reads them); the WPML data was not touched.', 'devorba' ) . '</p></div>';
		}
	}

	/**
	 * Step 1: the backup warning (spec, section 11), with the three facts and the way back.
	 */
	private static function render_warning(): void {
		echo '<div class="notice notice-warning inline devorba-import-warning" role="note">';
		echo '<p class="devorba-import-warning-lead"><strong>' . esc_html__( '⚠️ Make a full backup (database and files) before importing!', 'devorba' ) . '</strong> ';
		echo esc_html__( 'The import changes how the site shows languages. If something goes wrong, a backup is the only safe way back. We recommend running the import on a copy of the site (staging) first, not directly on the live site.', 'devorba' ) . '</p>';
		echo '<ul>';
		echo '<li>' . esc_html__( 'The import does not delete or change the WPML data.', 'devorba' ) . '</li>';
		echo '<li>' . esc_html__( 'What you edit in DeVorbaWP after the import does not go back to WPML.', 'devorba' ) . '</li>';
		echo '<li>' . esc_html__( 'Deleting the WPML data is a separate step and cannot be undone.', 'devorba' ) . '</li>';
		echo '</ul>';
		echo '<p>' . esc_html__( 'To go back to WPML: deactivate DeVorbaWP and activate WPML again. What you edited in DeVorbaWP after the import is lost.', 'devorba' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Steps 2 to 4: checks (rendered here), analysis (by script), confirmations and start.
	 */
	private static function render_steps( bool $reset ): void {
		$checks = self::check_rows( Checks::run( array( 'reset' => $reset ) ) );
		echo '<div class="devorba-import-steps" data-reset="' . ( $reset ? '1' : '0' ) . '">';

		echo '<section class="devorba-panel devorba-import-card">';
		echo '<h2>' . esc_html__( '2. Checks before the import', 'devorba' ) . '</h2>';
		echo '<p>' . esc_html__( 'The import starts only when no check is marked ✗. Warnings (!) do not block it, but read them.', 'devorba' ) . '</p>';
		echo '<ul class="devorba-import-checks" id="devorba-import-checks">';
		foreach ( $checks as $check ) {
			self::render_check( $check );
		}
		echo '</ul>';
		echo '</section>';

		echo '<section class="devorba-panel devorba-import-card">';
		echo '<h2>' . esc_html__( '3. Analysis (dry run)', 'devorba' ) . '</h2>';
		echo '<p>' . esc_html__( 'Shows what will be imported, by type and language, and what will not be imported and why. Nothing is written. The analysis is required before the import.', 'devorba' ) . '</p>';
		echo '<p><button type="button" class="button" id="devorba-import-analyze">' . esc_html__( 'Run the analysis', 'devorba' ) . '</button></p>';
		echo '<p id="devorba-import-analysis-note" class="devorba-import-note" role="status" aria-live="polite"></p>';
		echo '<div id="devorba-import-analysis" class="devorba-import-analysis"></div>';
		echo '</section>';

		echo '<section class="devorba-panel devorba-import-card">';
		echo '<h2>' . esc_html__( '4. Start the import', 'devorba' ) . '</h2>';
		echo '<p><label><input type="checkbox" id="devorba-import-backup" /> ' . esc_html__( 'I made a backup of the database and of the files.', 'devorba' ) . '</label></p>';
		echo '<p><label for="devorba-import-confirm">' . esc_html(
			/* translators: %s: the confirmation word (IMPORT). */
			sprintf( __( 'Type %s to confirm:', 'devorba' ), self::CONFIRM_WORD )
		) . '</label> <input type="text" id="devorba-import-confirm" class="regular-text" autocomplete="off" autocapitalize="characters" spellcheck="false" /></p>';
		echo '<p><label><input type="checkbox" id="devorba-import-maintenance" checked="checked" /> ' . esc_html__( 'Show visitors a maintenance page (503) while the data is imported. Administrators still see the site. It is removed by itself at the end, on cancel or on an error.', 'devorba' ) . '</label></p>';
		echo '<p><label for="devorba-import-compare">' . esc_html__( 'Optional: URLs captured before the migration (a text file, one URL per line, at most 2 MB and 50,000 lines, for example from wp devorba capture-urls). The verification checks that each one still answers.', 'devorba' ) . '</label><br /><input type="file" id="devorba-import-compare" accept=".txt,text/plain" /></p>';
		echo '<p><button type="button" class="button button-primary" id="devorba-import-start" disabled="disabled" aria-describedby="devorba-import-start-hint">' . esc_html( $reset ? __( 'Start over', 'devorba' ) : __( 'Start the import', 'devorba' ) ) . '</button> ';
		echo '<span id="devorba-import-start-hint" class="description" aria-live="polite">' . esc_html__( 'Run the analysis first.', 'devorba' ) . '</span></p>';
		echo '</section>';
		echo '</div>';
	}

	private static function render_check( array $check ): void {
		$marks = array(
			'ok'      => array( '✓', __( 'Passed', 'devorba' ) ),
			'fail'    => array( '✗', __( 'Blocks the import', 'devorba' ) ),
			'warning' => array( '!', __( 'Warning', 'devorba' ) ),
		);
		$mark  = $marks[ $check['status'] ];
		echo '<li class="devorba-import-check is-' . esc_attr( $check['status'] ) . '">';
		echo '<span class="devorba-import-mark" aria-hidden="true">' . esc_html( $mark[0] ) . '</span> ';
		echo '<span class="screen-reader-text">' . esc_html( $mark[1] ) . ': </span>';
		echo esc_html( $check['message'] );
		if ( $check['details'] ) {
			echo '<ul class="devorba-import-details">';
			foreach ( $check['details'] as $line ) {
				echo '<li><code>' . esc_html( $line ) . '</code></li>';
			}
			echo '</ul>';
		}
		echo '</li>';
	}

	/**
	 * The progress panel: status, one bar per step, the last log lines, errors and the buttons.
	 * Visible on load only while an import is in progress (it was interrupted).
	 */
	private static function render_progress( array $payload ): void {
		$hidden = $payload['in_progress'] ? '' : ' hidden="hidden"';
		echo '<div class="devorba-panel devorba-import-card devorba-import-progress" id="devorba-import-progress"' . $hidden . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attribute.
		echo '<h2 id="devorba-import-progress-title" tabindex="-1">' . esc_html__( 'Progress', 'devorba' ) . '</h2>';
		echo '<p id="devorba-import-status" class="devorba-import-status" role="status" aria-live="polite">' . esc_html( $payload['message'] ) . '</p>';
		echo '<div id="devorba-import-error" class="notice notice-error inline" role="alert"' . ( '' === $payload['error'] ? ' hidden="hidden"' : '' ) . '><p>' . esc_html( $payload['error'] ) . '</p></div>';
		echo '<ol class="devorba-import-bars" id="devorba-import-bars">';
		foreach ( $payload['steps'] as $step ) {
			$percent = $step['total'] > 0 ? (int) floor( 100 * $step['done'] / $step['total'] ) : 0;
			echo '<li class="devorba-import-bar is-' . esc_attr( $step['status'] ) . '" data-step="' . esc_attr( $step['id'] ) . '">';
			echo '<span class="devorba-import-bar-label">' . esc_html( $step['label'] ) . '</span>';
			echo '<div class="devorba-import-meter" role="progressbar" aria-label="' . esc_attr( $step['label'] ) . '" aria-valuemin="0" aria-valuemax="' . esc_attr( (string) max( 1, $step['total'] ) ) . '"';
			if ( $step['total'] > 0 ) {
				echo ' aria-valuenow="' . esc_attr( (string) $step['done'] ) . '"';
			}
			echo '><span style="width:' . esc_attr( (string) $percent ) . '%"></span></div>';
			echo '<span class="devorba-import-bar-count">';
			if ( $step['total'] > 0 ) {
				echo esc_html(
					/* translators: 1: items done, 2: items in total. */
					sprintf( __( '%1$s of %2$s', 'devorba' ), number_format_i18n( $step['done'] ), number_format_i18n( $step['total'] ) )
				);
			}
			echo '</span>';
			echo '<span class="devorba-import-bar-detail">' . esc_html( $step['detail'] ) . '</span>';
			echo '</li>';
		}
		echo '</ol>';
		echo '<p class="devorba-import-buttons">';
		echo '<button type="button" class="button button-primary" id="devorba-import-continue"' . ( $payload['in_progress'] ? '' : ' hidden="hidden"' ) . '>' . esc_html__( 'Continue', 'devorba' ) . '</button> ';
		echo '<button type="button" class="button" id="devorba-import-retry" hidden="hidden">' . esc_html__( 'Retry', 'devorba' ) . '</button> ';
		echo '<button type="button" class="button" id="devorba-import-cancel"' . ( $payload['in_progress'] ? '' : ' hidden="hidden"' ) . '>' . esc_html__( 'Cancel the import', 'devorba' ) . '</button>';
		echo '</p>';
		echo '<h3>' . esc_html__( 'Last operations', 'devorba' ) . '</h3>';
		echo '<ol class="devorba-import-log" id="devorba-import-log">';
		foreach ( $payload['log'] as $line ) {
			echo '<li>' . esc_html( (string) $line ) . '</li>';
		}
		echo '</ol>';
		echo '<div id="devorba-import-done" class="devorba-import-done" hidden="hidden"></div>';
		echo '</div>';
	}

	/**
	 * A migrated site: when, the report (text and download), and what comes next.
	 */
	private static function render_migrated( array $payload ): void {
		echo '<div class="devorba-panel devorba-import-card devorba-import-migrated">';
		echo '<h2>' . esc_html__( 'This site is migrated', 'devorba' ) . '</h2>';
		if ( $payload['migrated_at'] > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: date and time of the migration. */
					__( 'The WPML data was imported on %s.', 'devorba' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $payload['migrated_at'] )
				)
			) . '</p>';
		}
		if ( null !== $payload['report'] ) {
			echo '<p>' . esc_html( $payload['report']['ok'] ? __( 'The verification passed.', 'devorba' ) : __( 'The verification found problems: read the report.', 'devorba' ) ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( $payload['report']['download'] ) . '">' . esc_html__( 'Download the report (JSON)', 'devorba' ) . '</a></p>';
			echo '<details><summary>' . esc_html__( 'Report', 'devorba' ) . '</summary><pre class="devorba-import-report">' . esc_html( $payload['report']['text'] ) . '</pre></details>';
		}
		echo '</div>';
	}

	/**
	 * Starting over needs the WPML data: hidden once it was deleted and none is left.
	 */
	private static function can_start_over(): bool {
		return null === Cleanup::last() || ( new Source() )->has_wpml_data();
	}

	/**
	 * Deleting the WPML data (migrated sites only): days since the migration, the warning, the
	 * list (by script), the backup box, the word and the button; or, once deleted, when.
	 */
	private static function render_cleanup( array $payload ): void {
		$cleanup = new Cleanup();
		$last    = Cleanup::last();
		$left    = $cleanup->has_data();
		if ( null !== $last && isset( $last['time'] ) ) {
			$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] );
			echo '<p class="devorba-import-cleanup-done">' . esc_html(
				! empty( $last['complete'] )
					/* translators: %s: date and time of the deletion. */
					? sprintf( __( 'The WPML data was deleted on %s.', 'devorba' ), $when )
					/* translators: %s: date and time of the deletion. */
					: sprintf( __( 'The deletion of the WPML data on %s stopped before the end. Delete again to remove what is left.', 'devorba' ), $when )
			) . '</p>';
		}
		if ( ! $left ) {
			return;
		}
		$days = Cleanup::days_since_migration();
		$days = null === $days ? 0 : $days;
		echo '<div class="devorba-panel devorba-import-card devorba-import-cleanup" id="devorba-import-cleanup">';
		echo '<h2>' . esc_html__( 'Delete the WPML data', 'devorba' ) . '</h2>';
		echo '<p>' . esc_html__( 'The WPML data is still in the database. DeVorbaWP does not need it any more, but it is your way back to WPML: deleting it is a separate step that cannot be undone.', 'devorba' ) . '</p>';
		echo '<div class="notice notice-error inline devorba-import-warning" role="note">';
		echo '<p class="devorba-import-warning-lead"><strong>' . esc_html__( '⚠️ This cannot be undone.', 'devorba' ) . '</strong> ';
		echo esc_html__( 'The WPML tables, options, transients, and post, term and user meta (listed below) are removed from the database for good. Without a full backup (database and files) there is no way back to WPML.', 'devorba' ) . '</p>';
		echo '<p' . ( $days < Cleanup::RECOMMENDED_DAYS ? ' class="devorba-import-cleanup-early"' : '' ) . '>' . esc_html(
			sprintf(
				/* translators: 1: days since the migration, 2: recommended days. */
				_n( 'The site was migrated %1$s day ago. We recommend waiting at least %2$s days, until you are sure everything works, before deleting the WPML data.', 'The site was migrated %1$s days ago. We recommend waiting at least %2$s days, until you are sure everything works, before deleting the WPML data.', $days, 'devorba' ),
				number_format_i18n( $days ),
				number_format_i18n( Cleanup::RECOMMENDED_DAYS )
			)
		) . '</p>';
		echo '<p>' . esc_html__( 'Deactivate every WPML plugin and add-on first. Exactly this is removed:', 'devorba' ) . '</p>';
		echo '<ul class="devorba-import-cleanup-what">';
		foreach ( Cleanup::description() as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';
		echo '</div>';

		echo '<h3>' . esc_html__( '1. What will be deleted', 'devorba' ) . '</h3>';
		echo '<p><button type="button" class="button" id="devorba-import-cleanup-preview">' . esc_html__( 'Show what will be deleted', 'devorba' ) . '</button></p>';
		echo '<p id="devorba-import-cleanup-note" class="devorba-import-note" role="status" aria-live="polite"></p>';
		echo '<div id="devorba-import-cleanup-list" class="devorba-import-analysis"></div>';

		echo '<h3>' . esc_html__( '2. Confirm and delete', 'devorba' ) . '</h3>';
		echo '<p><label><input type="checkbox" id="devorba-import-cleanup-backup" /> ' . esc_html__( 'I made a full backup of the database and of the files, and I understand that this cannot be undone.', 'devorba' ) . '</label></p>';
		echo '<p><label for="devorba-import-cleanup-confirm">' . esc_html(
			/* translators: 1: the confirmation word (ȘTERGE), 2: the same word without diacritics. */
			sprintf( __( 'Type %1$s (or %2$s) to confirm:', 'devorba' ), Cleanup::WORD, 'STERGE' )
		) . '</label> <input type="text" id="devorba-import-cleanup-confirm" class="regular-text" autocomplete="off" autocapitalize="characters" spellcheck="false" /></p>';
		echo '<p><button type="button" class="button button-primary devorba-import-danger" id="devorba-import-cleanup-run" disabled="disabled" aria-describedby="devorba-import-cleanup-hint">' . esc_html__( 'Delete the WPML data', 'devorba' ) . '</button> ';
		echo '<span id="devorba-import-cleanup-hint" class="description" aria-live="polite">' . esc_html__( 'Show the list first.', 'devorba' ) . '</span></p>';
		echo '</div>';
	}
}
