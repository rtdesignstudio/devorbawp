<?php
/**
 * `wp devorba capture-urls` without activating DeVorbaWP, for a site where WPML is still active
 * (DeVorbaWP refuses to activate next to WPML, so its commands are not there):
 *
 *   wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php <file> [<from>|from-db] [<max>] [status]
 *
 * <file>: where to write the URLs; <from>: the site to read (default: this site); <max>: stop
 * after this many URLs (default 10000). Reads the sitemap over HTTP and writes the same file as
 * capture-urls (the "# home:" line, then one URL per line). With from-db instead of <from>, the
 * list is built from this site's database with WPML's own permalinks (every language home, the
 * published posts, the terms (empty ones too), the post type archives, the author archives, and the
 * published posts and terms that WPML does not translate): for a site whose sitemap cannot be read.
 * With the word status (last), every URL is requested and its HTTP status written after it.
 * From a sitemap, the sitemap index of each language in a directory is read too. Exits 1
 * when no URL was found. Writes nothing to the site.
 *
 * @package DeVorba
 */

defined( 'ABSPATH' ) || exit;

// The plugin is not active: load its classes (with it active, its autoloader answers).
if ( ! class_exists( '\DeVorba\Cli\ImportCommand' ) ) {
	require_once dirname( __DIR__ ) . '/autoload.php';
}

$devorba_capture_args = isset( $args ) && is_array( $args ) ? array_values( $args ) : array();
$devorba_capture_status = count( $devorba_capture_args ) > 1 && in_array( end( $devorba_capture_args ), array( 'status', '--status' ), true );
if ( $devorba_capture_status ) {
	array_pop( $devorba_capture_args );
}
if ( ! isset( $devorba_capture_args[0] ) || '' === (string) $devorba_capture_args[0] ) {
	\WP_CLI::error( __( 'Give the file to write: wp eval-file <plugin folder>/includes/cli/capture-urls.php <file> [<site URL>|from-db] [<most URLs>] [status]', 'devorba' ) );
}
$devorba_capture_from  = isset( $devorba_capture_args[1] ) ? (string) $devorba_capture_args[1] : '';
$devorba_capture_flags = array(
	'file' => (string) $devorba_capture_args[0],
	'from' => in_array( $devorba_capture_from, array( 'from-db', '--from-db' ), true ) ? '' : $devorba_capture_from,
);
if ( '' !== $devorba_capture_from && '' === $devorba_capture_flags['from'] ) {
	$devorba_capture_flags['from-db'] = true;
}
if ( isset( $devorba_capture_args[2] ) ) {
	$devorba_capture_flags['max'] = (int) $devorba_capture_args[2];
}
$devorba_capture_flags['status'] = $devorba_capture_status;
// run_capture(), not capture(): the from-db form is only refused by the command (DeVorbaWP active).
\DeVorba\Cli\ImportCommand::print_capture( ( new \DeVorba\Cli\ImportCommand() )->run_capture( $devorba_capture_flags ) );
