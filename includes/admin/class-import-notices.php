<?php
/**
 * Warnings about an import that is not over, outside the import screen.
 *
 * Administrators pass the maintenance 503, so they may not notice that visitors still get it,
 * or that a failed step left visitors with a half-imported site (maintenance is off after a
 * failure). For users with manage_options:
 * - every admin screen but the import screen (which shows the state itself) gets a notice while
 *   maintenance is on, or while an import is started and not finished: in progress or
 *   interrupted at step X, or failed at step X (Retry or Cancel), with a link to the import
 *   screen;
 * - the admin bar on the front end gets a node while maintenance is on.
 *
 * Both read only autoloaded options (the maintenance timestamp and the import flag
 * Engine::ACTIVE) until one of them exists, so a site without an import pays no query.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Import\Engine;
use DeVorba\Import\Maintenance;
use DeVorba\Import\Progress;

defined( 'ABSPATH' ) || exit;

class ImportNotices {

	const NODE = 'devorba-maintenance';

	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
	}

	/**
	 * The notice for the current user and screen: type (warning or error), lines (plain text),
	 * url (the import screen, raw); null when there is nothing to say.
	 */
	public static function notice(): ?array {
		$all         = wp_load_alloptions();
		$maintenance = isset( $all[ Maintenance::OPTION ] );
		$active      = isset( $all[ Engine::ACTIVE ] );
		if ( ! $maintenance && ! $active ) {
			return null;
		}
		if ( ! current_user_can( 'manage_options' ) || self::on_import_page() ) {
			return null;
		}
		$type  = 'warning';
		$lines = array();
		if ( $maintenance && Maintenance::current() ) {
			$lines[] = __( 'Maintenance mode is on: visitors get a "site is being updated" page (HTTP 503), while you, as an administrator, see the site normally. It turns off when the import reaches the verification, finishes or is cancelled, or after two hours without import activity.', 'devorba' );
		}
		if ( $active ) {
			$state = ( new Engine() )->state();
			if ( '' === $state['step'] || ! empty( $state['done'] ) ) {
				// A flag left behind: nothing is in progress.
				delete_option( Engine::ACTIVE );
			} else {
				$label = Progress::label( (string) $state['step'] );
				if ( '' !== (string) $state['error'] ) {
					$type    = 'error';
					$lines[] = sprintf(
						/* translators: 1: step name, 2: error message. */
						__( 'The import from WPML failed at step %1$s: %2$s. Visitors may see a half-imported site. Open the import screen and choose Retry or Cancel the import.', 'devorba' ),
						$label,
						(string) $state['error']
					);
				} else {
					$lines[] = sprintf(
						/* translators: %s: step name. */
						__( 'An import from WPML is in progress or was interrupted at step %s. If no browser tab or WP-CLI command is running it, open the import screen to continue it or cancel it.', 'devorba' ),
						$label
					);
				}
			}
		}
		if ( array() === $lines ) {
			return null;
		}
		return array(
			'type'  => $type,
			'lines' => $lines,
			'url'   => self::page_url(),
		);
	}

	/**
	 * admin_notices: the notice, escaped.
	 */
	public static function render(): void {
		$notice = self::notice();
		if ( null === $notice ) {
			return;
		}
		echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' devorba-import-notice">';
		foreach ( $notice['lines'] as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		echo '<p><a href="' . esc_url( $notice['url'] ) . '">' . esc_html__( 'Go to the import from WPML', 'devorba' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * admin_bar_menu: on the front end, a node while maintenance is on.
	 *
	 * @param \WP_Admin_Bar $bar The admin bar.
	 */
	public static function admin_bar( $bar ): void {
		if ( is_admin() || ! $bar instanceof \WP_Admin_Bar ) {
			return;
		}
		$all = wp_load_alloptions();
		if ( ! isset( $all[ Maintenance::OPTION ] ) || ! current_user_can( 'manage_options' ) || ! Maintenance::current() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => self::NODE,
				'title' => esc_html__( 'Maintenance mode is on (visitors get a 503 page)', 'devorba' ),
				'href'  => self::page_url(),
				'meta'  => array(
					'title' => esc_attr__( 'A DeVorbaWP import is running or was interrupted. Open the import screen.', 'devorba' ),
				),
			)
		);
	}

	private static function page_url(): string {
		return admin_url( 'admin.php?page=' . ImportPage::PAGE );
	}

	private static function on_import_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compared with a fixed screen name only.
		return isset( $_GET['page'] ) && ImportPage::PAGE === sanitize_key( wp_unslash( $_GET['page'] ) );
	}
}
