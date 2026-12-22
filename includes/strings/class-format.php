<?php
/**
 * printf formats of a source text and its translation: can the translation make the sprintf()
 * call written for the source throw?
 *
 * The caller passes the arguments the source needs. A translation that needs more ("%s %s" for
 * "%s") makes PHP 8 throw ArgumentCountError, one with an invalid specifier ValueError, and the
 * page answers 500. Such a translation is UNSAFE and is never served (Store::map()); one that drops
 * arguments is FEWER: PHP ignores the spare ones, so it is served and only reported.
 *
 * The rules are those of PHP 8 (checked against sprintf() itself in tests/unit/test-format.php, on
 * PHP 7.4, which returns false with a warning where 8 throws, and on 8.x):
 * - `%%` is a percent sign; `%[argnum$][flags][width][.precision][l]specifier` is a conversion;
 * - the flags include the space, so the "% d" of "20% de reducere" is a conversion;
 * - conversions without an argument number take the next argument, whatever the numbered ones
 *   between them take: a format needs max( highest number, conversions without one ) arguments;
 * - `*` (a width or precision read from an argument, PHP 8) takes an integer argument.
 *
 * Which sources are judged. Most texts with a percent sign are not formats, and their translation
 * must never be held back. Two steps:
 * 1. Is the source a format? It must be one sprintf() accepts ("Save 20% today" and "%name%" are
 *    not) and hold a proof: `%%`, a numbered conversion, or a conversion that cannot be plain text.
 *    A conversion that reads as URL encoding ("%20friends"), or with a space flag after a number
 *    ("20% discount", "20 % discount", also with a no-break space) or at the start of a word
 *    ("% score", "% off"), is no proof; "Posted by % s" is one.
 * 2. Once proven, every conversion of both texts counts, as sprintf() will read them.
 *
 * Pure: no WordPress function is called.
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

defined( 'ABSPATH' ) || exit;

class Format {

	const OK     = 'ok';
	const UNSAFE = 'unsafe';
	const FEWER  = 'fewer';

	/**
	 * Kinds of `*` arguments (see parse()).
	 */
	const FIRM  = 'firm';
	const LOOSE = 'loose';

	/**
	 * Changes with the rules: part of the cache key of the maps built with them.
	 */
	const RULES = 4;

	/**
	 * One `%...` as sprintf() reads it: argument number, flags ('x is a padding character), width,
	 * precision, the ignored l, then the specifier (empty at the end of the text).
	 */
	const PATTERN = '/%(?:(?<num>\d+)\$)?(?<flags>(?:[ 0+-]|\'.)*)(?<width>\*(?:(?<wnum>\d+)\$)?|\d+)?(?:\.(?<prec>\*(?:(?<pnum>\d+)\$)?|\d+)?)?l?(?<spec>.?)/s';

	const SPECIFIERS = 'bcdeEfFgGhHosuxX';

	/**
	 * PHP refuses argument numbers, widths and precisions from this value on.
	 */
	const MAX_NUMBER = 2147483647;

	/**
	 * A `%` followed by URL encoding: an ASCII character (%20, %2F) or the first byte of a UTF-8
	 * sequence (%C3%A9).
	 */
	const ENCODED = '/\G%(?:[2-7][0-9A-F](?!\d*\$)|[C-Ec-e][0-9A-Fa-f](?=%[89ABab][0-9A-Fa-f]))/';

	/**
	 * The text before a `%` that follows a number: a digit, then any spaces, the no-break ones
	 * (U+00A0, U+202F) included.
	 */
	const AFTER_NUMBER = '/\d(?:[ \t\r\n]|\xC2\xA0|\xE2\x80\xAF)*$/D';

	/**
	 * Compare a translation with its source: OK, UNSAFE or FEWER.
	 *
	 * @param string      $source      The text the code passes to sprintf().
	 * @param string      $translation
	 * @param string|null $other_form  The other form of a singular/plural pair: the caller passes the
	 *                                 same arguments to both, so the form that needs more counts.
	 */
	public static function compare( string $source, string $translation, ?string $other_form = null ): string {
		$has_percent = false !== strpos( $translation, '%' );
		if ( ! $has_percent && false === strpos( $source, '%' ) ) {
			return self::OK;
		}
		$own     = self::parse( $source );
		$sources = array( $own );
		if ( null !== $other_form ) {
			$sources[] = self::parse( $other_form );
		}
		$given = 0;
		$stars = array();
		$known = false;
		foreach ( $sources as $form ) {
			if ( ! self::is_format( $form ) ) {
				continue;
			}
			$known = true;
			$given = max( $given, $form['needs'] );
			foreach ( $form['stars'] as $index => $kind ) {
				$stars[ $index ] = isset( $stars[ $index ] ) && self::FIRM === $stars[ $index ] ? self::FIRM : $kind;
			}
		}
		if ( ! $known ) {
			return self::OK;
		}
		$text = self::parse( $translation );
		if ( ! $text['valid'] || $text['needs'] > $given ) {
			return self::UNSAFE;
		}
		foreach ( $text['stars'] as $index => $kind ) {
			if ( ! isset( $stars[ $index ] ) || ( self::FIRM === $kind && self::FIRM !== $stars[ $index ] ) ) {
				return self::UNSAFE;
			}
		}
		return self::is_format( $own ) && array_diff_key( $own['used'], $text['used'] ) ? self::FEWER : self::OK;
	}

	/**
	 * Whether a translation that is safe for its own source could be unsafe when the source is one
	 * form of a singular/plural pair: the source is no format ("One item"), so its own text
	 * does not judge the translation, which has a percent sign.
	 */
	public static function depends_on_pair( string $source, string $translation ): bool {
		if ( false === strpos( $translation, '%' ) ) {
			return false;
		}
		return ! self::is_format( self::parse( $source ) );
	}

	/**
	 * Whether a parsed text is a format some code passes to sprintf().
	 */
	private static function is_format( array $parsed ): bool {
		return $parsed['valid'] && $parsed['proven'];
	}

	/**
	 * Whether the first character of a text (its first bytes) is a letter of any alphabet.
	 */
	private static function starts_with_letter( string $bytes ): bool {
		return 1 === preg_match( '/^(?:[A-Za-z]|[\xC2-\xF4][\x80-\xBF]+)/', $bytes, $m )
			&& ( strlen( $m[0] ) < 2 || 1 === preg_match( '/^\p{L}/u', self::first_character( $m[0] ) ) );
	}

	/**
	 * The first UTF-8 character of bytes that start with one.
	 */
	private static function first_character( string $bytes ): string {
		$lead = ord( $bytes[0] );
		return substr( $bytes, 0, $lead < 0xE0 ? 2 : ( $lead < 0xF0 ? 3 : 4 ) );
	}

	/**
	 * Read a text as sprintf() does:
	 * - valid: no invalid specifier; proven: holds something that is no plain text (see above);
	 * - needs: arguments needed; used: the arguments used, index => true;
	 * - stars: the arguments read as a width or precision (`*`), index => FIRM, or LOOSE for the
	 *   precision of g, G, h and H, which may be -1.
	 */
	public static function parse( string $text ): array {
		$out    = array(
			'valid'  => true,
			'proven' => false,
			'needs'  => 0,
			'used'   => array(),
			'stars'  => array(),
		);
		$next   = 0;
		$offset = 0;
		while ( false !== ( $offset = strpos( $text, '%', $offset ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition, WordPress.CodeAnalysis.AssignmentInCondition
			if ( '%' === substr( $text, $offset + 1, 1 ) ) {
				$out['proven'] = true;
				$offset       += 2;
				continue;
			}
			preg_match( self::PATTERN, $text, $m, 0, $offset );
			$spec  = $m['spec'];
			$slip  = false !== strpos( $m['flags'], ' ' ) && ( self::starts_with_letter( substr( $text, $offset + strlen( $m[0] ), 4 ) ) || 1 === preg_match( self::AFTER_NUMBER, substr( $text, max( 0, $offset - 32 ), min( 32, $offset ) ) ) );
			$plain = '' === $m['num'] && ( $slip || 1 === preg_match( self::ENCODED, $text, $unused, 0, $offset ) );
			if ( '%' !== $spec && ! $plain ) {
				$out['proven'] = true;
			}
			$offset += strlen( $m[0] );

			// The arguments of this conversion, in the order PHP takes them: [ number, `*` kind ].
			$args = array();
			foreach ( array( 'width' => 'wnum', 'prec' => 'pnum' ) as $part => $number ) {
				$value = $m[ $part ];
				if ( '' !== $value && '*' === $value[0] ) {
					$args[] = array( $m[ $number ], 'prec' === $part && '' !== $spec && false !== strpos( 'gGhH', $spec ) ? self::LOOSE : self::FIRM );
				} elseif ( '' !== $value && (float) $value >= self::MAX_NUMBER ) {
					$out['valid'] = false;
				}
			}
			// "%5%" prints a percent sign, but takes an argument all the same.
			$args[] = array( $m['num'], '' );
			if ( '%' !== $spec && ( '' === $spec || false === strpos( self::SPECIFIERS, $spec ) ) ) {
				$out['valid'] = false;
			}
			foreach ( $args as list( $number, $star ) ) {
				if ( '' !== $number ) {
					if ( (float) $number < 1 || (float) $number >= self::MAX_NUMBER ) {
						$out['valid'] = false;
						continue;
					}
					$index = (int) $number - 1;
				} else {
					$index = $next++;
				}
				$out['used'][ $index ] = true;
				$out['needs']          = max( $out['needs'], $index + 1 );
				if ( '' !== $star && self::FIRM !== ( $out['stars'][ $index ] ?? '' ) ) {
					$out['stars'][ $index ] = $star;
				}
			}
		}
		return $out;
	}
}
