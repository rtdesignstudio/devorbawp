<?php
/**
 * Translations written by users without `unfiltered_html` (ruling P7).
 *
 * Themes and plugins often print a translated string unescaped, sometimes inside an HTML
 * attribute. wp_kses_post() alone keeps `" onfocus="…`, which breaks out of such an attribute
 * (stored XSS that reaches administrators). So, for those users:
 * - the translation may not contain `"`, `<` or `>` (or an entity of them, such as `&quot;` or
 *   `&#x3c;`) unless the original contains that character (in any of those forms); apostrophes
 *   stay allowed. Such a translation is refused, also when kses would add the character (it
 *   quotes unquoted attribute values);
 * - HTML tags are kept only when the original has a tag of the same name, with the attribute
 *   rules of wp_kses_post() for those tags; every other tag is stripped.
 * - a translation without `<` (once the check above passed) is kept as typed: there is no tag to
 *   strip, and kses would only rewrite entities (a bare `&` would be stored as `&amp;`).
 * Users with `unfiltered_html` are not filtered at all.
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

defined( 'ABSPATH' ) || exit;

class SafeText {

	/**
	 * Characters a translation may contain only when its original does, with every form a browser
	 * decodes to them: the character, its named entity and its decimal or hexadecimal reference
	 * (any case, leading zeros, with or without the semicolon).
	 */
	const GUARDED = array(
		'"' => '/"|&quot;?|&#0*34(?![0-9]);?|&#x0*22(?![0-9a-f]);?/i',
		'<' => '/<|&lt;?|&#0*60(?![0-9]);?|&#x0*3c(?![0-9a-f]);?/i',
		'>' => '/>|&gt;?|&#0*62(?![0-9]);?|&#x0*3e(?![0-9a-f]);?/i',
	);

	/**
	 * Whether the current user's translations must be filtered.
	 */
	public static function applies(): bool {
		return ! current_user_can( 'unfiltered_html' );
	}

	/**
	 * Whether $text holds a guarded character (in any form) that $original does not.
	 */
	private static function adds_guarded( string $original, string $text ): bool {
		foreach ( self::GUARDED as $pattern ) {
			if ( 1 === preg_match( $pattern, $text ) && 1 !== preg_match( $pattern, $original ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The translation as it may be stored, or null when it must be refused. The guarded
	 * characters are checked on the input and again on the kses output (kses quotes unquoted
	 * attribute values).
	 */
	public static function filter( string $original, string $translation ): ?string {
		if ( self::adds_guarded( $original, $translation ) ) {
			return null;
		}
		// No tag to filter: kept as typed (kses would also rewrite a bare "&" as "&amp;").
		if ( false === strpos( $translation, '<' ) ) {
			return $translation;
		}
		$tags = array();
		if ( preg_match_all( '/<\s*([a-zA-Z][a-zA-Z0-9-]*)/', $original, $m ) ) {
			$tags = array_fill_keys( array_map( 'strtolower', $m[1] ), true );
		}
		$out = wp_kses( $translation, array_intersect_key( wp_kses_allowed_html( 'post' ), $tags ) );
		return self::adds_guarded( $original, $out ) ? null : $out;
	}

	/**
	 * Message of the refusal (REST error).
	 */
	public static function message(): string {
		return __( 'The translation was not saved: it contains a quote ("), < or > that the original text does not have. Your account cannot add HTML to translations.', 'devorba' );
	}
}
