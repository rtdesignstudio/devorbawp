<?php
/**
 * Maintenance mode during an import (V6).
 *
 * While the option devorba_import_maintenance holds a timestamp, front-end requests of users
 * without manage_options get a minimal 503 page with Retry-After: 300 (checked on
 * template_redirect, priority 0). No file is written (no .maintenance), so nothing can lock the
 * site out: the option is removed when the verify step starts (the data is in place), at the
 * end of the import, on cancel, when a step fails, and by itself after two hours without
 * import activity (the engine's state 'updated' time).
 *
 * The option is autoloaded while it exists, so the check costs no query on normal requests
 * (it is read from the autoloaded options, and is absent there when off).
 *
 * Nothing lets a visitor through but the capability: the verify step runs with maintenance
 * off, so its loopbacks see the real pages without any bypass.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

defined( 'ABSPATH' ) || exit;

class Maintenance {

	const OPTION      = 'devorba_import_maintenance';
	const MAX_IDLE    = 7200;
	const RETRY_AFTER = 300;

	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_block' ), 0 );
	}

	/**
	 * Turn maintenance on (or refresh its timestamp).
	 */
	public static function on(): void {
		update_option( self::OPTION, time(), true );
	}

	public static function off(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Timestamp maintenance was turned on, 0 when off. Read from the autoloaded options: no
	 * query when the option does not exist.
	 */
	public static function since(): int {
		$all = wp_load_alloptions();
		return isset( $all[ self::OPTION ] ) ? (int) $all[ self::OPTION ] : 0;
	}

	public static function active(): bool {
		return self::since() > 0;
	}

	/**
	 * True while maintenance is on and not stale; turns a stale maintenance off (two hours
	 * without import activity). Reads the import state only while maintenance is on.
	 */
	public static function current(): bool {
		$since = self::since();
		if ( $since <= 0 ) {
			return false;
		}
		$state = get_option( Engine::STATE, array() );
		$last  = max( $since, is_array( $state ) && isset( $state['updated'] ) ? (int) $state['updated'] : 0 );
		if ( time() - $last > self::MAX_IDLE ) {
			self::off();
			return false;
		}
		return true;
	}

	/**
	 * What the current request gets: null to go on, or [ status, headers, title, message ].
	 * Turns a stale maintenance off (two hours without import activity).
	 */
	public static function response(): ?array {
		if ( ! self::current() ) {
			return null;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return null;
		}
		return array(
			'status'  => 503,
			'headers' => array( 'Retry-After' => (string) self::RETRY_AFTER ),
			'title'   => __( 'Maintenance', 'devorba' ),
			'message' => __( 'The site is being updated and will be back in a few minutes. Please try again shortly.', 'devorba' ),
		);
	}

	/**
	 * template_redirect: send the 503 page when maintenance applies to this request.
	 */
	public static function maybe_block(): void {
		$response = self::response();
		if ( null === $response ) {
			return;
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			foreach ( $response['headers'] as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}
		wp_die(
			'<p>' . esc_html( $response['message'] ) . '</p>',
			esc_html( $response['title'] ),
			array( 'response' => $response['status'] )
		);
	}
}
