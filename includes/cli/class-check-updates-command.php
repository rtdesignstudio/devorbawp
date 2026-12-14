<?php
/**
 * WP-CLI: wp devorba check-updates.
 *
 * The CLI twin of "Check for updates" on the Plugins screen: WordPress keeps the manifest of
 * DeVorbaWP for up to 6 hours (Updater::CACHE_TTL_OK), so `wp plugin update devorbawp` alone may
 * not see a version released meanwhile. This command forgets that cache, fetches the signed
 * manifest again and files the result in WordPress's update data, so a
 * `wp plugin list` / `wp plugin update devorbawp` right after sees it.
 *
 * run() holds the logic and returns data (testable without WP-CLI output); __invoke() prints.
 *
 * @package DeVorba
 */

namespace DeVorba\Cli;

use DeVorba\Admin\UpdateCheck;
use DeVorba\Updater;

defined( 'ABSPATH' ) || exit;

class CheckUpdatesCommand {

	/**
	 * Register the command when running under WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'devorba check-updates', __CLASS__ );
		}
	}

	/**
	 * Check for a DeVorbaWP update now, without the 6-hour cache.
	 *
	 * Clears the cached update manifest of DeVorbaWP, fetches the signed manifest again and files
	 * the result in WordPress's update data (the other plugins' entries are kept), then says
	 * whether DeVorbaWP is up to date, which version is available, or why it could not check.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba check-updates && wp plugin update devorbawp
	 *
	 * @param array $args       Positional arguments (none).
	 * @param array $assoc_args Flags (none).
	 */
	public function __invoke( $args = array(), $assoc_args = array() ): void {
		$result = $this->run();
		if ( 'error' === $result['status'] ) {
			\WP_CLI::error( $result['message'] );
			return;
		}
		\WP_CLI::success( $result['message'] );
	}

	/**
	 * The check. Returns [ 'status' => 'latest'|'available'|'error', 'result' => the
	 * Updater::check_result() value, 'message' => what to print ].
	 *
	 * WordPress's update_plugins data is not deleted and wp_update_plugins() is not run: that
	 * also asks api.wordpress.org, and when it fails it stops before the DeVorbaWP filter and
	 * the other plugins' pending updates are lost. The DeVorbaWP entry is filed into the
	 * existing data instead, as wp_update_plugins() files it.
	 */
	public function run(): array {
		if ( ! Updater::keys_configured() ) {
			// No update keys: nothing is asked and nothing is deleted.
			return self::outcome( Updater::check_result( Updater::fetch_manifest() ) );
		}
		delete_site_transient( Updater::cache_key() );
		$fresh = Updater::fetch_manifest( true );
		self::file_update();
		return self::outcome( Updater::check_result( $fresh ) );
	}

	/**
	 * File the DeVorbaWP entry of the manifest just fetched (cached: no second request) in
	 * update_plugins, under response (newer) or no_update, like wp_update_plugins(). An invalid
	 * or unavailable manifest files nothing and takes an earlier DeVorbaWP offer out of response.
	 */
	private static function file_update(): void {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$file   = Updater::file();
		$data   = get_plugin_data( DEVORBA_FILE, false, false );
		// The installed version as the updater sees it (the plugin header on a real site).
		$data['Version'] = Updater::installed_version();
		$update = Updater::update_check( false, $data, $file, array() );
		if ( ! is_array( $update ) || ! isset( $update['version'] ) ) {
			// Invalid, unreachable or expired manifest: an older offer must not stay installable.
			$current = get_site_transient( 'update_plugins' );
			if ( is_object( $current ) && isset( $current->response ) && is_array( $current->response ) && isset( $current->response[ $file ] ) ) {
				unset( $current->response[ $file ] );
				set_site_transient( 'update_plugins', $current );
			}
			return;
		}
		$update              = (object) $update;
		$update->id          = isset( $data['UpdateURI'] ) ? (string) $data['UpdateURI'] : $update->id;
		$update->plugin      = $file;
		$update->new_version = $update->version;

		$current = get_site_transient( 'update_plugins' );
		if ( ! is_object( $current ) ) {
			$current = new \stdClass();
		}
		foreach ( array( 'response', 'no_update', 'checked', 'translations' ) as $key ) {
			if ( ! isset( $current->$key ) || ! is_array( $current->$key ) ) {
				$current->$key = array();
			}
		}
		if ( ! isset( $current->last_checked ) ) {
			$current->last_checked = 0; // Not a full check: WordPress still runs its own when due.
		}
		unset( $current->response[ $file ], $current->no_update[ $file ] );
		if ( version_compare( $update->new_version, (string) $data['Version'], '>' ) ) {
			$current->response[ $file ] = $update;
		} else {
			$current->no_update[ $file ] = $update;
		}
		$current->checked[ $file ] = (string) $data['Version'];
		set_site_transient( 'update_plugins', $current );
	}

	/**
	 * The result of a check as status, result and message.
	 */
	private static function outcome( string $result ): array {
		if ( 'latest' === $result || 0 === strpos( $result, 'error-' ) ) {
			$notice = UpdateCheck::message( $result );
			return array(
				'status'  => 'latest' === $result ? 'latest' : 'error',
				'result'  => $result,
				'message' => $notice[1],
			);
		}
		return array(
			'status'  => 'available',
			'result'  => $result,
			/* translators: %s: version number of the update */
			'message' => sprintf( __( 'DeVorbaWP %s is available. Install it with: wp plugin update devorbawp', 'devorba' ), $result ),
		);
	}
}
