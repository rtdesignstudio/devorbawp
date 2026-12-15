<?php
/**
 * WP-CLI: wp devorba integration woocommerce <on|off|status>.
 *
 * The CLI twin of the switch in Settings → Integrations. run() holds the logic and returns data
 * (testable without WP-CLI output); __invoke() prints.
 *
 * @package DeVorba
 */

namespace DeVorba\Cli;

use DeVorba\Integrations\Woocommerce\Toggle;

defined( 'ABSPATH' ) || exit;

class IntegrationCommand {

	/**
	 * Register the command when running under WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'devorba integration woocommerce', __CLASS__ );
		}
	}

	/**
	 * Turn the WooCommerce shop translation on or off, or show its state.
	 *
	 * Turning it off deletes nothing: the translated products, categories and their links stay,
	 * and the shop shows the products of every language together until it is turned on again.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : What to do.
	 * ---
	 * options:
	 *   - on
	 *   - off
	 *   - status
	 * ---
	 *
	 * [--yes]
	 * : Turn it off even though translated shop items exist.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba integration woocommerce status
	 *     wp devorba integration woocommerce on
	 *     wp devorba integration woocommerce off --yes
	 *
	 * @param array $args       Positional arguments: the action.
	 * @param array $assoc_args Flags: yes.
	 */
	public function __invoke( $args = array(), $assoc_args = array() ): void {
		$action = isset( $args[0] ) ? (string) $args[0] : 'status';
		$result = $this->run( $action, ! empty( $assoc_args['yes'] ) );
		if ( 'error' === $result['status'] || 'confirm' === $result['status'] ) {
			\WP_CLI::error( $result['message'] );
			return;
		}
		if ( $result['enabled'] && ! class_exists( 'WooCommerce' ) ) {
			\WP_CLI::warning( __( 'WooCommerce is not active: the shop translation starts once it is.', 'devorba' ) );
		}
		\WP_CLI::success( $result['message'] );
	}

	/**
	 * Do $action ('on', 'off', 'status'). Returns [ 'status' => 'ok'|'confirm'|'error',
	 * 'enabled' => switch state afterwards, 'translated' => Toggle::translated_count(),
	 * 'message' => what to print ]. 'confirm': off asked without $yes while translated shop items
	 * exist (nothing changed).
	 */
	public function run( string $action, bool $yes ): array {
		$translated = Toggle::translated_count();
		if ( ! in_array( $action, array( 'on', 'off', 'status' ), true ) ) {
			return array(
				'status'     => 'error',
				'enabled'    => Toggle::enabled(),
				'translated' => $translated,
				/* translators: %s: the action given on the command line */
				'message'    => sprintf( __( 'Unknown action "%s". Use on, off or status.', 'devorba' ), $action ),
			);
		}
		if ( 'off' === $action && Toggle::enabled() && $translated > 0 && ! $yes ) {
			return array(
				'status'     => 'confirm',
				'enabled'    => true,
				'translated' => $translated,
				'message'    => sprintf(
					/* translators: %d: number of translated shop groups */
					_n(
						'%d translated shop group exists. Turned off, the shop shows the products of every language together (nothing is deleted). Run again with --yes to turn it off.',
						'%d translated shop groups exist. Turned off, the shop shows the products of every language together (nothing is deleted). Run again with --yes to turn it off.',
						$translated,
						'devorba'
					),
					$translated
				) . ' ' . __( 'While it is off, sales and edits are not synced between languages. Turning it back on aligns each product’s stock to the smallest of its translations and resyncs the products.', 'devorba' ),
			);
		}
		if ( 'status' !== $action ) {
			Toggle::set( 'on' === $action );
		}
		$enabled = Toggle::enabled();
		if ( $enabled ) {
			/* translators: %d: number of translated shop groups */
			$format = __( 'WooCommerce shop translation: on. Translated shop groups: %d.', 'devorba' );
		} else {
			/* translators: %d: number of translated shop groups */
			$format = __( 'WooCommerce shop translation: off. Translated shop groups: %d.', 'devorba' );
		}
		return array(
			'status'     => 'ok',
			'enabled'    => $enabled,
			'translated' => $translated,
			'message'    => sprintf( $format, $translated ),
		);
	}
}
