<?php
/**
 * Format: a translation as a printf format against its source. The rules are checked against
 * sprintf() of the PHP that runs the tests (run them with PHP 7.4 and 8.x):
 *   php7.4 tests/run.php; php8.4 tests/run.php
 */
require_once __DIR__ . '/../../includes/autoload.php';

use DeVorba\Strings\Format;

/**
 * Whether sprintf( $format ) with $count arguments fails: throws (PHP 8), or returns false with a
 * warning (PHP 7.4).
 */
function devorba_fmt_fails( string $format, int $count ): bool {
	try {
		return false === @sprintf( $format, ...array_slice( array( 3, 4, 5, 6, 7, 8, 9, 10, 11, 12 ), 0, $count ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	} catch ( \Throwable $e ) {
		return true;
	}
}

// [ source, translation, expected ].
$cases = array(
	// The pilot's crash.
	array( '%s complete. Results are being recorded.', '%s: %s finalizat. Se înregistrează rezultatele.', Format::UNSAFE ),
	array( '%s complete.', '%s finalizat.', Format::OK ),
	// More arguments, however they are written.
	array( '%s of', '%2$s', Format::UNSAFE ),
	array( '%1$s of %2$s', '%3$s', Format::UNSAFE ),
	array( '%d items', '%d de %d', Format::UNSAFE ),
	array( '%1$s and %2$s', '%s %s %s', Format::UNSAFE ),
	array( '100%% done', '%s done', Format::UNSAFE ),
	// Reordered, repeated, mixed: the same arguments.
	array( '%1$s of %2$s', '%2$s din %1$s', Format::OK ),
	array( '%s of %s', '%2$s din %1$s', Format::OK ),
	array( '%s of %s', '%1$s %s', Format::FEWER ),
	array( '%s', '%1$s (%1$s)', Format::OK ),
	array( '%s', '%1$s %s', Format::OK ),
	array( '%2$s', '%1$s', Format::FEWER ),
	array( '%2$s', '%1$s %2$s', Format::OK ),
	// A changed type never throws.
	array( '%d items', '%s elemente', Format::OK ),
	array( '%s', '%05.2f', Format::OK ),
	// Fewer arguments.
	array( '%s complete', 'finalizat', Format::FEWER ),
	array( '%1$s of %2$s', '%1$s', Format::FEWER ),
	// Invalid specifiers.
	array( '%s complete', '%s finalizat 100%', Format::UNSAFE ),
	array( '%s complete', '% s finalizat', Format::OK ),
	array( '%s complete', '%S finalizat', Format::UNSAFE ),
	array( '%s complete', '%0$s', Format::UNSAFE ),
	array( '%s complete', '%y', Format::UNSAFE ),
	array( '%d%% off', '%d% reducere', Format::UNSAFE ),
	array( '%d%% off', '%d%% reducere', Format::OK ),
	// "% d" is a conversion: this one does take a second argument.
	array( '%s: 20%% off', '%s: 20% de reducere', Format::UNSAFE ),
	array( '%s', '%*d', Format::UNSAFE ),
	array( '%s %s', '%*d', Format::UNSAFE ),
	// Not formats: never flagged.
	array( 'Save 20% today', 'Economisești 20% azi', Format::OK ),
	array( 'Save 20% today', '20% de reducere %s', Format::OK ),
	array( '20% discount', 'Reducere 20%', Format::OK ),
	array( '20% discount', '20% скидка', Format::OK ),
	array( '100% free', '100% gratuit', Format::OK ),
	array( '100%', '%s', Format::OK ),
	array( 'One item', '%s element', Format::OK ),
	array( '%name% wrote', 'Scris de %name%', Format::OK ),
	array( '%customer%, hello', 'Salut, %customer%', Format::OK ),
	array( '%B %d, %Y', '%d %B %Y', Format::OK ),
	array( 'https://example.com/?t=Hello%20friends', 'https://example.com/?t=Salut%20dragi%20prieteni', Format::OK ),
	array( 'https://example.com/%D0%BE', 'https://example.com/%D0%BF%D1%80%s', Format::OK ),
	array( '', '%s', Format::OK ),
	// A clear conversion proves the source: then every conversion of both texts counts.
	array( '%1$s: 20% discount', '%1$s: 20% reducere', Format::UNSAFE ),
	array( '%1$s: 20% discount', '%1$s: 20% de reducere', Format::OK ),
	array( '%1$s: 20% discount', '%1$s %2$s %3$s', Format::UNSAFE ),
	// A space flag is a typing slip that works, unless the % follows a digit.
	array( 'Posted by % s', 'Publicat de %s, %s', Format::UNSAFE ),
	array( 'Posted by % s', 'Publicat de %s', Format::OK ),
	array( 'Page % d of % d', 'Pagina %d din %d, 100%', Format::UNSAFE ),
	array( 'Page % d of % d', 'Pagina %d din %d', Format::OK ),
	array( '% s', '100%', Format::UNSAFE ),
	array( 'Get 20% off', 'Reducere 20%', Format::OK ),
	array( '%1$ s', '%2$s', Format::UNSAFE ),
	// Nor when a space stands between the number and the percent sign, a no-break one included.
	array( '20 % discount', 'Reducere 20 %', Format::OK ),
	array( "20\u{A0}% discount", "Reducere 20\u{A0}%", Format::OK ),
	array( "20\u{202F}% discount", "Reducere 20\u{202F}%", Format::OK ),
	array( "Get 20 \u{A0} % off", 'Reducere 20 %', Format::OK ),
	array( "Total\u{A0}% d", '%d %d', Format::UNSAFE ),
	array( 'Step 2: % s', '%s 100%', Format::UNSAFE ),
	// Nor when the specifier is the first letter of a word.
	array( '% score', '% оценка', Format::OK ),
	array( '% off', '% скидки', Format::OK ),
	array( 'X% discount', 'X% reducere', Format::OK ),
	array( '% of total', '% от суммы', Format::OK ),
	array( '<b>20</b>% discount', '<b>20</b>% reducere', Format::OK ),
	array( "20\u{2009}% discount", "20\u{2009}% reducere", Format::OK ),
	array( '% dé', '100 %', Format::OK ),
	array( '% sя', '100 %', Format::OK ),
	array( '% s', '%s %s', Format::UNSAFE ),
	array( '% s.', '%s %s', Format::UNSAFE ),
	array( '% s—x', '%s %s', Format::UNSAFE ),
	array( '% d2', '%s %s', Format::UNSAFE ),
	array( "% s\xFF", '%s %s', Format::UNSAFE ),
	array( '%1$ score', '%2$s', Format::UNSAFE ),
	array( '%sword', '%s %s', Format::UNSAFE ),
	array( '% score: %s', '% оценка: %s', Format::UNSAFE ),
	// Proven by something else: no exemption.
	array( '%s: 20 % discount', '%s: reducere 20 %', Format::UNSAFE ),
	array( "%1\$s: 20\u{A0}% discount", "%1\$s: 20\u{A0}% reducere", Format::UNSAFE ),
	array( '100%% of 20 % discount', '100%% din reducerea de 20 %', Format::UNSAFE ),
	array( '%20s', '%s %s', Format::OK ), // Reads as URL encoding: no proof.
	array( '%20s %s', '%s %s %s', Format::UNSAFE ),
	// A * width or precision needs an integer where the source has one.
	array( '%s %.*f', '%.*f %s', Format::UNSAFE ),
	array( '%s %.*f', '%1$s %3$.2f', Format::FEWER ),
	array( '%.*f', '%.*f', Format::OK ),
	array( '%.*g', '%.*f', Format::UNSAFE ), // A precision of -1 is for g, G, h and H only.
);
foreach ( $cases as $case ) {
	devorba_assert_eq( Format::compare( $case[0], $case[1] ), $case[2], 'format: "' . $case[0] . '" => "' . $case[1] . '"' );
}

// Singular and plural: the caller passes the same arguments to both.
foreach (
	array(
		array( 'One item', '%s element', '%s items', Format::OK ),
		array( 'One item', 'Un element', '%s items', Format::OK ),
		array( '%s items', '%s elemente', 'One item', Format::OK ),
		array( '1 of %s', '%1$s din %2$s', '%1$s of %2$s', Format::OK ),
		array( 'One item', '%s %s', '%s items', Format::UNSAFE ),
		array( 'One item', '100% reducere', '%s items', Format::UNSAFE ),
		array( '%s items', '%s %s', 'One item', Format::UNSAFE ),
		array( 'One item', '%s %s', 'Many items', Format::OK ),
	) as $case
) {
	devorba_assert_eq( Format::compare( $case[0], $case[1], $case[2] ), $case[3], 'format pair: "' . $case[0] . '" / "' . $case[2] . '" => "' . $case[1] . '"' );
}
devorba_assert( Format::depends_on_pair( 'One item', '%s' ) && ! Format::depends_on_pair( 'One item', 'Un element' ) && ! Format::depends_on_pair( '%s item', '%s' ), 'format: which translations need the pair' );

// Every verdict above against sprintf(): with the arguments the source needs, a safe translation of
// a clear format never fails, and on PHP 8 an unsafe one always throws.
$wrong = array();
foreach ( $cases as $case ) {
	$source = Format::parse( $case[0] );
	if ( ! $source['valid'] || ! $source['proven'] ) {
		continue;
	}
	$fails = devorba_fmt_fails( $case[1], $source['needs'] );
	if ( Format::UNSAFE !== $case[2] ? $fails : ( PHP_VERSION_ID >= 80000 && ! $fails ) ) {
		$wrong[] = $case[1];
	}
}
// These throw for a text argument (or -1), which the numbers used here are not.
devorba_assert_eq( array_values( array_diff( $wrong, array( '%*d', '%.*f %s', '%.*f' ) ) ), array(), 'format: verdicts match sprintf() on PHP ' . PHP_VERSION );

// The parser against sprintf() on made-up formats (fixed seed), for 0 to 9 arguments.
mt_srand( 93 );
$parts = array( '%', '%', '%', '%%', '1$', '2$', '3$', '0$', 's', 'd', 'l', 'h', ' ', '0', '-', '+', "'", 'x', '.', '*', '5', 'y', 'a', '20', 'F', 'é', "\n" );
$bad   = array();
for ( $i = 0; $i < 20000; $i++ ) {
	$format = '';
	for ( $j = mt_rand( 1, 9 ); $j > 0; $j-- ) {
		$format .= $parts[ mt_rand( 0, count( $parts ) - 1 ) ];
	}
	$parsed = Format::parse( $format );
	foreach ( array( 0, 1, 2, 3, 9 ) as $count ) {
		$safe  = $parsed['valid'] && $parsed['needs'] <= $count;
		$fails = devorba_fmt_fails( $format, $count );
		// PHP 7.4 has no "*" and ignores unknown specifiers: there, safe must not fail.
		if ( PHP_VERSION_ID >= 80000 ? $safe === $fails : ( $safe && $fails && ! $parsed['stars'] ) ) {
			$bad[ $format ] = $count;
		}
	}
}
devorba_assert_eq( $bad, array(), 'format: the parser agrees with sprintf() on 20000 made-up formats, PHP ' . PHP_VERSION );

// Pairs: for every proven source that formats with its own arguments, a translation judged safe
// formats too. The arguments are the least favourable ones that suit the source: a text (or -1 for
// a precision that allows it) wherever the source does not ask for an integer.
$atoms = array( '%s', '%d', '% s', '% d', '%1$s', '%2$s', '%2$ d', '%3$s', '%%', '%20s', '%20% ', '%5%', '20% discount', '20 % discount', '% score', '% sя', "20\u{A0}% d", "20\u{202F}% s", '100%', '%y', '%0$s', '%.2f', '%*d', '%.*f', '%.*g', '%1$*2$d', '%2$.*1$g', "%'.10d", '%ld', '%-5s', ' of ', 'a ', '%h', '%C3%A9' );
$texts = array();
foreach ( $atoms as $a ) {
	$texts[] = $a;
	foreach ( $atoms as $b ) {
		$texts[] = $a . $b;
		$texts[] = $a . ' x ' . $b;
	}
}
$texts   = array_values( array_unique( $texts ) );
$by_args = array();
$proven  = 0;
foreach ( $texts as $text ) {
	$parsed = Format::parse( $text );
	if ( ! $parsed['proven'] || ! $parsed['valid'] || ( PHP_VERSION_ID < 80000 && $parsed['stars'] ) ) {
		continue;
	}
	$args = array();
	for ( $i = 0; $i < $parsed['needs']; $i++ ) {
		$args[] = ! isset( $parsed['stars'][ $i ] ) ? 'text' : ( 'loose' === $parsed['stars'][ $i ] ? -1 : 3 );
	}
	$key = json_encode( $args );
	if ( ! isset( $by_args[ $key ] ) ) {
		$by_args[ $key ] = array( 'args' => $args, 'sources' => array(), 'throws' => array() );
		foreach ( $texts as $i => $translation ) {
			try {
				$by_args[ $key ]['throws'][ $i ] = false === @sprintf( $translation, ...$args ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			} catch ( \Throwable $e ) {
				$by_args[ $key ]['throws'][ $i ] = true;
			}
		}
	}
	try {
		if ( false === @sprintf( $text, ...$args ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			continue;
		}
	} catch ( \Throwable $e ) {
		continue;
	}
	$by_args[ $key ]['sources'][] = $text;
	++$proven;
}
$pairs = 0;
$bad   = array();
foreach ( $by_args as $group ) {
	foreach ( $group['sources'] as $n => $source ) {
		foreach ( $texts as $i => $translation ) {
			// A third of the pairs for each source, all of them over the table.
			if ( 0 !== ( $i + $n ) % 3 ) {
				continue;
			}
			++$pairs;
			if ( $group['throws'][ $i ] && Format::UNSAFE !== Format::compare( $source, $translation ) && ( PHP_VERSION_ID >= 80000 || ! Format::parse( $translation )['stars'] ) ) {
				$bad[] = $source . ' => ' . $translation;
			}
		}
	}
}
devorba_assert( $proven > 500 && $pairs > 100000, "format: the table of pairs is large ({$proven} sources, {$pairs} pairs)" );
devorba_assert_eq( array_slice( $bad, 0, 10 ), array(), 'format: a translation judged safe never throws with the arguments of its source, PHP ' . PHP_VERSION );
