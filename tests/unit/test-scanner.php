<?php
require_once __DIR__ . '/../../includes/autoload.php';

use DeVorba\Strings\Scanner;

$dir   = DEVORBA_TEST_ROOT . '/tests/fixtures/scan';
$found = Scanner::scan_dir( $dir );

/**
 * Entries of one fixture file as [domain, context, text, line] rows.
 */
$rows = static function ( array $found, string $file ): array {
	$out = array();
	foreach ( $found as $f ) {
		if ( $file === $f['file'] ) {
			$out[] = array( $f['domain'], $f['context'], $f['text'], $f['line'] );
		}
	}
	return $out;
};

devorba_assert_eq(
	$rows( $found, 'functions.php' ),
	array(
		array( 'fx', '', 'Plain', 3 ),
		array( 'fx', '', 'Echoed', 4 ),
		array( 'fx', '', 'Escaped html', 5 ),
		array( 'fx', '', 'Escaped html echoed', 6 ),
		array( 'fx', '', 'Escaped attr', 7 ),
		array( 'fx', '', 'Escaped attr echoed', 8 ),
		array( 'fx', 'ctx a', 'Contextual', 9 ),
		array( 'fx', 'ctx b', 'Contextual echoed', 10 ),
		array( 'fx', 'ctx c', 'Contextual html', 11 ),
		array( 'fx', 'ctx d', 'Contextual attr', 12 ),
		array( 'fx', '', '%d item', 13 ),
		array( 'fx', '', '%d items', 13 ),
		array( 'fx', '', '%d noop', 14 ),
		array( 'fx', '', '%d noops', 14 ),
		array( 'fx', 'ctx e', '%d thing', 15 ),
		array( 'fx', 'ctx e', '%d things', 15 ),
		array( 'fx', 'ctx f', '%d nx noop', 16 ),
		array( 'fx', 'ctx f', '%d nx noops', 16 ),
	),
	'every gettext function: positions, contexts, singular and plural'
);

devorba_assert_eq(
	$rows( $found, 'literals.php' ),
	array(
		array( 'fx', '', 'Spaced', 3 ),
		array( 'fx', '', 'Concatenated', 8 ),
		array( 'fx', '', "Single 'quoted' \\n and \\ back", 9 ),
		array( 'fx', '', "Double \"quoted\"\n\ttab A A \xc3\xa9 \$ok", 10 ),
		array( 'fx', '', "Nowdoc \$stays {\$raw}\\n", 11 ),
		array( 'fx', '', "Heredoc line one\n  indented\tTab", 15 ),
		array( 'fx', '', 'Fully qualified', 20 ),
		array( 'other', '', 'Other domain', 21 ),
		array( 'fx', '', "Case\xc3\xa9", 22 ),
	),
	'whitespace, comments, concatenation, escapes, nowdoc, heredoc, leading backslash'
);

devorba_assert_eq( $rows( $found, 'skipped.php' ), array(), 'methods, static calls, definitions, non-literals, comments and strings are skipped' );
devorba_assert_eq(
	$rows( $found, 'sub/nested.php' ),
	array(
		array( 'fx', '', 'Nested file', 2 ),
		array( 'fx', '', 'Line check', 3 ),
		array( 'fx', '', 'Same line', 3 ),
	),
	'subdirectories are scanned, paths are relative'
);

$files = array_unique( array_column( $found, 'file' ) );
sort( $files );
devorba_assert_eq( $files, array( 'build/block/render.php', 'functions.php', 'literals.php', 'sub/nested.php' ), 'vendor, node_modules, a dist/ copy of the plugin and non-PHP files are skipped; a block build/ is scanned' );

// .git cannot be committed inside a fixture: build it on the fly, with a big file too.
$tmp = sys_get_temp_dir() . '/devorba-scan-' . getmypid();
mkdir( $tmp . '/.git', 0777, true );
mkdir( $tmp . '/src', 0777, true );
// A theme copy in build/ (style.css header one level down) is skipped too.
mkdir( $tmp . '/build/mytheme', 0777, true );
file_put_contents( $tmp . '/build/mytheme/style.css', "/*\nTheme Name: Copy\n*/" );
file_put_contents( $tmp . '/build/mytheme/functions.php', "<?php __( 'In theme copy', 'fx' );" );
file_put_contents( $tmp . '/.git/hook.php', "<?php __( 'In git', 'fx' );" );
file_put_contents( $tmp . '/src/ok.php', "<?php __( 'Ok', 'fx' );" );
file_put_contents( $tmp . '/src/big.php', "<?php __( 'Big', 'fx' );\n/*" . str_repeat( 'x', 1100000 ) . '*/' );
$tmp_found = Scanner::scan_dir( $tmp );
devorba_assert_eq( array_column( $tmp_found, 'text' ), array( 'Ok' ), '.git, a build/ copy of a theme and files over 1 MB are skipped' );
unlink( $tmp . '/.git/hook.php' );
unlink( $tmp . '/src/ok.php' );
unlink( $tmp . '/src/big.php' );
unlink( $tmp . '/build/mytheme/style.css' );
unlink( $tmp . '/build/mytheme/functions.php' );
rmdir( $tmp . '/build/mytheme' );
rmdir( $tmp . '/build' );
rmdir( $tmp . '/.git' );
rmdir( $tmp . '/src' );
rmdir( $tmp );

devorba_assert_eq( Scanner::scan_dir( $dir . '/does-not-exist' ), array(), 'missing directory yields nothing' );
