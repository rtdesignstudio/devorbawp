<?php
/**
 * ACF/SCF field values on the front end, when links are adjusted to the current language
 * (setting `adjust_ids`, WPML's auto_adjust_ids): internal links point at the translation, as
 * ACFML gives them.
 *
 * - `url` and `link` fields (ACFML Field\LinkUrlLoadHooks): the URL goes to the translation in
 *   the language of the post that holds the field (the current language for options, terms
 *   and the rest).
 * - `wysiwyg` and `textarea` fields (ACFML Field\FrontendHooks, through WPML's "translate link
 *   targets"): the href of every <a> on this site goes to the translation in the current
 *   language.
 * - `page_link` fields are formatted with get_permalink(), which Links adjusts; `post_object` and
 *   `relationship` IDs are not mapped on load (nor by ACFML): duplication maps them (Relations).
 *
 * Differences from ACFML, on purpose: ACFML converts `wysiwyg` only, not `textarea`; it converts
 * `url` and `link` values whatever auto_adjust_ids says, in the admin too. Here every conversion
 * needs `adjust_ids` on and runs on front-end page requests only (no admin, AJAX, REST, cron or
 * WP-CLI: a loaded value may be saved back). External links, anchors, media and elements
 * without a translation are kept; URLs already in the target language are not resolved.
 * Results are cached per request.
 *
 * ACF keeps loaded values in its own per-request store (acf_get_value(), keyed by post and
 * field, not by language): a value loaded before a Context::switch_to() keeps the links of the
 * language it was loaded in; call acf_flush_value_cache() after switching if that matters.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Acf;

use DeVorba\Core\Context;
use DeVorba\Core\Front;
use DeVorba\Core\Links;

defined( 'ABSPATH' ) || exit;

class LoadLinks {

	/**
	 * Translated URLs of this request: "lang|url" => URL, or '' when unchanged.
	 *
	 * @var array<string,string>
	 */
	private static $cache = array();

	public static function init(): void {
		add_filter( 'acf/load_value', array( __CLASS__, 'load_value' ), 10, 3 );
	}

	/**
	 * Forget the cached URLs (tests, data changes in long processes).
	 */
	public static function flush(): void {
		self::$cache = array();
	}

	/**
	 * acf/load_value.
	 *
	 * @param mixed $value
	 * @param mixed $post_id ACF post id (number, "options", "term_12"...).
	 * @param mixed $field
	 * @return mixed
	 */
	public static function load_value( $value, $post_id, $field ) {
		if ( ! is_array( $field ) || empty( $field['type'] ) || ( ! is_string( $value ) && ! is_array( $value ) ) ) {
			return $value;
		}
		$type = (string) $field['type'];
		if ( ! in_array( $type, array( 'url', 'link', 'wysiwyg', 'textarea' ), true ) || ! Front::is_front_request() || ! Links::adjusts() ) {
			return $value;
		}
		if ( 'wysiwyg' === $type || 'textarea' === $type ) {
			return is_string( $value ) ? self::convert_text( $value, Context::current() ) : $value;
		}
		$lang = self::holder_language( $post_id );
		if ( 'url' === $type ) {
			return is_string( $value ) ? self::url( $value, $lang ) : $value;
		}
		if ( is_array( $value ) && isset( $value['url'] ) && is_string( $value['url'] ) ) {
			$value['url'] = self::url( $value['url'], $lang );
		}
		return $value;
	}

	/**
	 * Language of the post that holds a field; the current language for anything else.
	 *
	 * @param mixed $post_id
	 */
	private static function holder_language( $post_id ): string {
		if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$post = get_post( (int) $post_id );
			$lang = $post instanceof \WP_Post ? Links::element_language( $post ) : null;
			if ( null !== $lang ) {
				return $lang;
			}
		}
		return Context::current();
	}

	/**
	 * Text with the href of its links on this site translated into $lang.
	 */
	public static function convert_text( string $text, string $lang ): string {
		if ( false === stripos( $text, 'href' ) ) {
			return $text;
		}
		$out = preg_replace_callback(
			'/(<a\b[^>]*?\shref\s*=\s*)(["\'])(.*?)\2/is',
			static function ( array $m ) use ( $lang ): string {
				$raw = html_entity_decode( $m[3], ENT_QUOTES, 'UTF-8' );
				$url = self::url( $raw, $lang );
				return $url === $raw ? $m[0] : $m[1] . $m[2] . esc_attr( $url ) . $m[2];
			},
			$text
		);
		return is_string( $out ) ? $out : $text;
	}

	/**
	 * Whether a URL of this site (absolute or root-relative) already carries $lang.
	 */
	private static function in_language( string $url, string $lang ): bool {
		if ( '/' === $url[0] && ( strlen( $url ) < 2 || '/' !== $url[1] ) ) {
			$home = (string) get_option( 'home' );
			$p    = wp_parse_url( $home );
			if ( empty( $p['host'] ) ) {
				return false;
			}
			$url = ( isset( $p['scheme'] ) ? $p['scheme'] : 'http' ) . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . $url;
		}
		return Links::url_language( $url ) === $lang;
	}

	/**
	 * A URL translated into $lang, or the URL itself when it does not change.
	 */
	private static function url( string $url, string $lang ): string {
		$clean = trim( $url );
		if ( '' === $clean || '#' === $clean[0] ) {
			return $url;
		}
		$key = $lang . '|' . $clean;
		if ( ! isset( self::$cache[ $key ] ) && false === strpos( $clean, '?' ) && self::in_language( $clean, $lang ) ) {
			// Already addressed in $lang (its prefix, or no prefix in the default language). Not
			// for a query string: ?p= and ?page_id= name the element, whatever the prefix says.
			self::$cache[ $key ] = '';
		}
		if ( ! isset( self::$cache[ $key ] ) ) {
			$translated          = Relations::translate_link_url( $clean, $lang );
			self::$cache[ $key ] = null === $translated ? '' : $translated;
		}
		return '' === self::$cache[ $key ] ? $url : self::$cache[ $key ];
	}
}
