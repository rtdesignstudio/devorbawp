<?php
/**
 * WP-CLI: wp devorba latin-slugs [--dry-run] [--yes] (Core\SlugConverter).
 *
 * @package DeVorba
 */

namespace DeVorba\Cli;

use DeVorba\Core\SlugConverter;

defined( 'ABSPATH' ) || exit;

class LatinSlugsCommand {

	/**
	 * Register the command when running under WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'devorba latin-slugs', __CLASS__ );
		}
	}

	/**
	 * Convert the Cyrillic addresses of the site to Latin letters, with 301 redirects from the old ones.
	 *
	 * New content gets a Latin address by itself (Settings, Advanced). This command is for the
	 * addresses that exist: posts, pages, categories and the translated addresses of post types.
	 * Search engines need some time to follow the redirects: run it once, not again and again. Make a
	 * backup first; there is no command to go back.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List what would change, and change nothing.
	 *
	 * [--yes]
	 * : Do not ask for a confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba latin-slugs --dry-run
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function __invoke( $args, $assoc ) {
		$plan = SlugConverter::plan();
		foreach ( $plan['skipped'] as $taxonomy => $n ) {
			/* translators: 1: taxonomy name, 2: number of terms. */
			\WP_CLI::warning( sprintf( __( 'Left as they are: %2$d terms of the product attribute %1$s (product variations store them).', 'devorba' ), $taxonomy, $n ) );
		}
		if ( array() === $plan['items'] ) {
			\WP_CLI::success( __( 'No Cyrillic addresses to convert.', 'devorba' ) );
			return;
		}
		$rows = array_map(
			static function ( array $item ): array {
				$item['from'] = rawurldecode( $item['from'] );
				return $item;
			},
			$plan['items']
		);
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'kind', 'id', 'lang', 'from', 'to' ) );
		if ( ! empty( $assoc['dry-run'] ) ) {
			/* translators: %d: number of addresses. */
			\WP_CLI::log( sprintf( __( 'Dry run: %d addresses would change; nothing was written.', 'devorba' ), count( $rows ) ) );
			return;
		}
		\WP_CLI::confirm( __( 'Change these addresses? The old ones will redirect to the new ones. Make a backup first.', 'devorba' ), $assoc );
		$done = SlugConverter::run();
		/* translators: 1: posts, 2: terms, 3: post types and taxonomies, 4: redirects. */
		\WP_CLI::success( sprintf( __( 'Converted: %1$d posts, %2$d terms, %3$d type addresses. Old addresses that redirect: %4$d. Empty the page cache, if the site has one.', 'devorba' ), $done['posts'], $done['terms'], $done['types'], $done['redirects'] ) );
	}
}
