<?php
/**
 * "Check for updates" on the plugin's row (Plugins screen, and Network Admin → Plugins on
 * multisite), for users who can update plugins: clears the manifest cache and WordPress's own
 * update list, runs WordPress's plugin update check (which asks DeVorba\Updater), then goes back
 * to the Plugins screen with a notice: up to date, an update is available, or why the check could
 * not be made. Also prints the update safety notices (withdrawn version, expired manifest, no
 * sodium). Registered even while WPML keeps the rest of the plugin off.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Updater;

defined( 'ABSPATH' ) || exit;

class UpdateCheck {

	const ACTION = 'devorba_check_updates';
	/** Query argument of the result on the Plugins screen. */
	const ARG = 'devorba_update';

	public static function init(): void {
		$file = plugin_basename( DEVORBA_FILE );
		add_filter( 'plugin_action_links_' . $file, array( __CLASS__, 'action_links' ), 20 );
		add_filter( 'network_admin_plugin_action_links_' . $file, array( __CLASS__, 'action_links' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		foreach ( array( 'admin_notices', 'network_admin_notices' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'result_notice' ) );
			add_action( $hook, array( __CLASS__, 'state_notices' ) );
		}
	}

	/** The link's URL: admin-post.php with the action and its nonce. */
	public static function url(): string {
		return wp_nonce_url( add_query_arg( 'action', self::ACTION, admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	/**
	 * plugin_action_links_{file} (and the network one): "Check for updates" right after
	 * "Settings" (first when there is no Settings link), for users who can update plugins.
	 *
	 * @param array $links Action links.
	 */
	public static function action_links( $links ): array {
		$links = (array) $links;
		if ( ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}
		$link = array( 'devorba-check-updates' => '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Check for updates', 'devorba' ) . '</a>' );
		$at   = array_search( 'settings', array_keys( $links ), true );
		$at   = ( false === $at ) ? 0 : $at + 1;
		return array_slice( $links, 0, $at, true ) + $link + array_slice( $links, $at, null, true );
	}

	/**
	 * admin_post_devorba_check_updates: check, then back to the Plugins screen it was started from.
	 */
	public static function handle(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to update plugins.', 'devorba' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$result  = self::run();
		$referer = (string) wp_get_referer();
		$back    = ( is_multisite() && false !== strpos( $referer, '/wp-admin/network/' ) ) ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
		wp_safe_redirect( add_query_arg( self::ARG, rawurlencode( $result ), $back ) );
		exit;
	}

	/**
	 * The check itself: Updater::check_result() of a fresh manifest, after WordPress's own update
	 * check filed it (so the Plugins row shows the update at once). A copy without update keys
	 * asks nothing at all.
	 */
	public static function run(): string {
		delete_site_transient( Updater::cache_key() );
		if ( ! Updater::keys_configured() ) {
			return Updater::check_result( Updater::fetch_manifest() );
		}
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			require_once ABSPATH . 'wp-includes/update.php';
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		// The manifest was just fetched (and cached) by wp_update_plugins(): no extra request.
		return Updater::check_result( Updater::fetch_manifest() );
	}

	/**
	 * Pure: the notice for a result (the ARG value): array( class, message ), or null for a value
	 * that is not a result.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function message( string $value ): ?array {
		if ( 'latest' === $value ) {
			return array(
				'success',
				sprintf(
					/* translators: %s: installed plugin version */
					__( 'DeVorbaWP is up to date (version %s).', 'devorba' ),
					DEVORBA_VERSION
				),
			);
		}
		if ( 0 === strpos( $value, 'error-' ) ) {
			$reasons = array(
				'keys'    => __( 'this copy of the plugin has no update keys, so it does not look for updates (a development build).', 'devorba' ),
				'sodium'  => __( 'the PHP sodium extension, needed to verify updates, is missing on this server.', 'devorba' ),
				'network' => __( 'the update server could not be reached. Try again later.', 'devorba' ),
				'invalid' => __( 'the update information did not pass the signature check and was ignored. Try again later.', 'devorba' ),
				'expired' => __( 'the update information has expired. If this lasts for a few days, let us know.', 'devorba' ),
			);
			$reason  = substr( $value, 6 );
			return array(
				'warning',
				sprintf(
					/* translators: %s: the reason, e.g. "the update server could not be reached." */
					__( 'DeVorbaWP could not check for updates: %s', 'devorba' ),
					$reasons[ $reason ] ?? $reasons['invalid']
				),
			);
		}
		if ( preg_match( '/^[0-9][0-9A-Za-z.+-]*$/', $value ) ) {
			return array(
				'warning',
				sprintf(
					/* translators: %s: version number of the update */
					__( 'DeVorbaWP %s is available. Update it from the DeVorbaWP row below.', 'devorba' ),
					$value
				),
			);
		}
		return null;
	}

	/**
	 * admin_notices: the result of "Check for updates", on the screen it redirected to.
	 */
	public static function result_notice(): void {
		if ( empty( $_GET[ self::ARG ] ) || ! is_string( $_GET[ self::ARG ] ) || ! current_user_can( 'update_plugins' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			return;
		}
		$message = self::message( sanitize_text_field( wp_unslash( $_GET[ self::ARG ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( null === $message ) {
			return;
		}
		echo '<div class="notice notice-' . esc_attr( $message[0] ) . ' is-dismissible"><p>' . esc_html( $message[1] ) . '</p></div>';
	}

	/**
	 * admin_notices: withdrawn version, expired manifest, no sodium (Updater::notices() says which
	 * screen shows what).
	 */
	public static function state_notices(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$hook = isset( $GLOBALS['hook_suffix'] ) ? (string) $GLOBALS['hook_suffix'] : '';
		foreach ( Updater::notices( Updater::state(), $hook, self_admin_url( 'update-core.php' ) ) as $html ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Updater::notices().
		}
	}
}
