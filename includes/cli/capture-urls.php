<?php
/**
 * `wp devorba capture-urls` without activating DeVorbaWP, for a site where WPML is still active
 * (DeVorbaWP refuses to activate next to WPML, so its commands are not there):
 *
 *   wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php <file> [<from>] [<max>]
 *
 * <file>: where to write the URLs; <from>: the site to read (default: this site); <max>: stop
 * after this many URLs (default 10000). Reads the sitemap over HTTP and writes the same file as
 * capture-urls (the "# home:" line, then one URL per line). Writes nothing to the site.
 *
 * @package DeVorba
 */

defined( 'ABSPATH' ) || exit;

// The plugin is not active: load its classes (with it active, its autoloader answers).
if ( ! class_exists( '\DeVorba\Cli\ImportCommand' ) ) {
	require_once dirname( __DIR__ ) . '/autoload.php';
}

$devorba_capture_args = isset( $args ) && is_array( $args ) ? array_values( $args ) : array();
if ( ! isset( $devorba_capture_args[0] ) || '' === (string) $devorba_capture_args[0] ) {
	\WP_CLI::error( __( 'Give the file to write: wp eval-file <plugin folder>/includes/cli/capture-urls.php <file> [<site URL>] [<most URLs>]', 'devorba' ) );
}
$devorba_capture_flags = array(
	'file' => (string) $devorba_capture_args[0],
	'from' => isset( $devorba_capture_args[1] ) ? (string) $devorba_capture_args[1] : '',
);
if ( isset( $devorba_capture_args[2] ) ) {
	$devorba_capture_flags['max'] = (int) $devorba_capture_args[2];
}
( new \DeVorba\Cli\ImportCommand() )->capture( array(), $devorba_capture_flags );
