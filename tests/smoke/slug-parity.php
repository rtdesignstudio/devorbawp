<?php
/**
 * Slugs::truncate() against core's _truncate_post_slug(), byte for byte, on a WordPress that still
 * has it (6.5, bin/smoke.sh runs this on .dev/wp65):
 *   wp eval-file tests/smoke/slug-parity.php
 * Prints "slug parity: N cases" or the differing cases, and exits 1 on a difference.
 */

use DeVorba\Core\Slugs;

if ( ! function_exists( '_truncate_post_slug' ) ) {
	fwrite( STDERR, "slug parity: _truncate_post_slug() is missing on WordPress {$GLOBALS['wp_version']}\n" );
	exit( 1 );
}

$devorba_slugs = array(
	'despre-noi',
	str_repeat( 'a', 210 ),
	str_repeat( 'ab-', 70 ),
	str_repeat( 'a', 199 ) . '-b',
	// Percent-encoded multibyte slugs, as sanitize_title() stores them.
	sanitize_title( str_repeat( 'Știri și evenimente ', 12 ) ),
	sanitize_title( str_repeat( 'Новости и события ', 12 ) ),
	sanitize_title( str_repeat( 'ă', 80 ) ),
	sanitize_title( 'x' . str_repeat( 'ф', 70 ) ),
	sanitize_title( str_repeat( '日本語', 30 ) ),
	'%d1%84' . str_repeat( 'z', 200 ),
	str_repeat( '-', 210 ),
);
$devorba_lengths = array( 200, 197, 190, 100, 7, 1 );
$devorba_diffs   = array();
$devorba_cases   = 0;
foreach ( $devorba_slugs as $devorba_slug ) {
	foreach ( $devorba_lengths as $devorba_length ) {
		++$devorba_cases;
		$devorba_core = _truncate_post_slug( $devorba_slug, $devorba_length );
		$devorba_ours = Slugs::truncate( $devorba_slug, $devorba_length );
		if ( $devorba_core !== $devorba_ours ) {
			$devorba_diffs[] = sprintf( '%s @%d: core "%s", ours "%s"', $devorba_slug, $devorba_length, $devorba_core, $devorba_ours );
		}
	}
}
if ( $devorba_diffs ) {
	fwrite( STDERR, "slug parity: differs from _truncate_post_slug():\n" . implode( "\n", $devorba_diffs ) . "\n" );
	exit( 1 );
}
echo 'slug parity: ' . $devorba_cases . " cases\n";
