<?php
/**
 * WP-CLI: wp devorba duplicate <post-id> --lang=<code> [--status=<status>].
 *
 * run() holds the logic and returns data (testable without WP-CLI output); __invoke() prints.
 *
 * @package DeVorba
 */

namespace DeVorba\Cli;

use DeVorba\Core\Duplicator;

defined( 'ABSPATH' ) || exit;

class DuplicateCommand {

	/**
	 * Statuses the new translation may get.
	 */
	const STATUSES = array( 'draft', 'pending', 'private', 'publish' );

	/**
	 * Register the command when running under WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'devorba duplicate', __CLASS__ );
		}
	}

	/**
	 * Duplicate a post, page or other translatable content into a language, as its translation.
	 *
	 * The copy keeps the content, custom fields, terms (translated, created when missing) and
	 * featured image of the original, and is linked to it as the translation in that language.
	 * A WooCommerce product is duplicated with its variations.
	 *
	 * ## OPTIONS
	 *
	 * <post-id>
	 * : The id of the original.
	 *
	 * --lang=<code>
	 * : An active language code.
	 *
	 * [--status=<status>]
	 * : Status of the translation: draft, pending, private or publish.
	 * ---
	 * default: draft
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba duplicate 42 --lang=en
	 *     wp devorba duplicate 42 --lang=ru --status=publish
	 *     wp devorba duplicate 97 --lang=en   # a variable product: the en product with its variations
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function __invoke( $args = array(), $assoc_args = array() ): void {
		$result = $this->run( (array) $args, (array) $assoc_args );
		if ( isset( $result['error'] ) ) {
			\WP_CLI::error( $result['error'] );
			return;
		}
		/* translators: 1: new post id, 2: language code. */
		\WP_CLI::success( sprintf( __( 'Created the translation %1$d (%2$s).', 'devorba' ), $result['id'], $result['lang'] ) );
	}

	/**
	 * Duplicate. Returns [ 'id' => new post id, 'lang' => code ] or [ 'error' => message ].
	 */
	public function run( array $args, array $assoc_args ): array {
		$raw = isset( $args[0] ) ? (string) $args[0] : '';
		if ( ! ctype_digit( $raw ) || (int) $raw <= 0 ) {
			return array( 'error' => __( 'The post id must be a positive number.', 'devorba' ) );
		}
		$lang = isset( $assoc_args['lang'] ) ? strtolower( trim( (string) $assoc_args['lang'] ) ) : '';
		if ( '' === $lang ) {
			return array( 'error' => __( 'Missing --lang.', 'devorba' ) );
		}
		$status = isset( $assoc_args['status'] ) ? (string) $assoc_args['status'] : 'draft';
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return array( 'error' => __( 'The status must be draft, pending, private or publish.', 'devorba' ) );
		}
		$id = Duplicator::duplicate( (int) $raw, $lang );
		if ( is_wp_error( $id ) ) {
			return array( 'error' => $id->get_error_message() );
		}
		if ( 'draft' !== $status && 'attachment' !== get_post_type( $id ) ) {
			$updated = wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => $status,
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				return array( 'error' => $updated->get_error_message() );
			}
		}
		return array(
			'id'   => (int) $id,
			'lang' => $lang,
		);
	}
}
