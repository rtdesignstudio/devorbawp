<?php
/**
 * WP-CLI: wp devorba collation [--fix].
 *
 * Shows whether the DeVorbaWP translations table compares with the core tables (the collations
 * of wp_posts.post_type, wp_term_taxonomy.taxonomy and the translations table, and the result of
 * the join probe); --fix converts the translations table to the collation of wp_posts.post_type.
 *
 * run() holds the logic and returns data (testable without WP-CLI output); __invoke() prints.
 *
 * @package DeVorba
 */

namespace DeVorba\Cli;

use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class CollationCommand {

	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'devorba collation', __CLASS__ );
		}
	}

	/**
	 * Check the collation of the DeVorbaWP translations table against the WordPress tables.
	 *
	 * Translated content is found through joins between the translations table and wp_posts /
	 * wp_term_taxonomy. With two collations of one character set those joins fail ("Illegal mix
	 * of collations") and translated pages answer 404.
	 *
	 * ## OPTIONS
	 *
	 * [--fix]
	 * : Convert the translations table to the collation of wp_posts.post_type.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba collation
	 *     wp devorba collation --fix
	 *
	 * @param array $args       Positional arguments (none).
	 * @param array $assoc_args Flags.
	 */
	public function __invoke( $args = array(), $assoc_args = array() ): void {
		$result = $this->run( ! empty( $assoc_args['fix'] ) );
		foreach ( $result['lines'] as $line ) {
			\WP_CLI::line( $line );
		}
		if ( 0 !== $result['exit'] ) {
			\WP_CLI::error( $result['message'] );
			return;
		}
		\WP_CLI::success( $result['message'] );
	}

	/**
	 * Returns [ 'state' => Installer::collation_state() (+ converted, locked with --fix),
	 * 'lines' => details, 'message' => verdict, 'exit' => 0 when the joins compare ].
	 */
	public function run( bool $fix = false ): array {
		global $wpdb;
		$state = $fix ? Installer::align_collation() : Installer::check_collation();
		$lines = array(
			sprintf( '%s.post_type: %s', $wpdb->posts, '' === $state['core'] ? '?' : $state['core'] ),
			sprintf( '%s.taxonomy: %s', $wpdb->term_taxonomy, '' === $state['terms'] ? '?' : $state['terms'] ),
			sprintf( '%s.element_type: %s', Installer::table(), '' === $state['ours'] ? '?' : $state['ours'] ),
		);
		if ( ! empty( $state['converted'] ) ) {
			/* translators: 1: table name, 2: collation name. */
			$lines[] = sprintf( __( 'Converted %1$s to %2$s.', 'devorba' ), Installer::table(), $state['core'] );
		}
		if ( '' !== $state['failed'] ) {
			/* translators: %s: database error. */
			$lines[] = sprintf( __( 'The conversion failed: %s', 'devorba' ), $state['failed'] );
		}
		if ( ! empty( $state['locked'] ) ) {
			$lines[] = __( 'Another request is converting the table: run the command again in a moment.', 'devorba' );
		}
		if ( 'ok' === $state['kind'] ) {
			$message = __( 'The DeVorbaWP tables use the collation of the WordPress tables.', 'devorba' );
		} elseif ( $state['core_split'] ) {
			/* translators: 1: table name, 2: collation, 3: table name, 4: collation. */
			$message = sprintf( __( '%1$s (%2$s) and %3$s (%4$s) use different collations: ask your host to convert the WordPress tables to one collation.', 'devorba' ), $wpdb->posts, $state['core'], $wpdb->term_taxonomy, $state['terms'] );
		} elseif ( $state['fixable'] && ! $fix ) {
			$message = __( 'The translations table uses another collation than the WordPress tables: run the command with --fix.', 'devorba' );
		} else {
			/* translators: %s: database error. */
			$message = sprintf( __( 'The language joins fail: %s', 'devorba' ), $state['problem'] );
		}
		return array(
			'state'   => $state,
			'lines'   => $lines,
			'message' => $message,
			'exit'    => 'ok' === $state['kind'] ? 0 : 1,
		);
	}
}
