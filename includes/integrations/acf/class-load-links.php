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
 * - `relationship`, `post_object`, `page_link` and `taxonomy` fields (0.9.2): the IDs of another
 *   language become their translation in the current language, as WPML's auto_adjust_ids gives
 *   them (its query adjustment maps the post__in of acf_get_posts(), its get_term filter the
 *   terms): theme code that reads the raw IDs gets the same. IDs without a translation are kept
 *   (AdjustIds). Duplication still maps the stored IDs (Relations).
 *
 * Differences from ACFML, on purpose: ACFML converts `wysiwyg` only, not `textarea`; it converts
 * `url` and `link` values whatever auto_adjust_ids says, in the admin too. Here every conversion
 * needs `adjust_ids` on and runs on front-end page requests only (no admin, AJAX, REST, cron or
 * WP-CLI: a loaded value may be saved back), never while a form renders its fields (acf_form() on
 * the front end, for the same reason; adjusted values loaded earlier in the request leave ACF's
 * value store when a form starts, and the values the form loaded as stored leave it after).
 * External links, anchors, media and elements without a translation are kept; URLs already in
 * the target language are not resolved. Results are cached per request.
 *
 * ACF keeps loaded values in its own per-request store (acf_get_value(), keyed by post and
 * field, not by language): a value loaded before a Context::switch_to() keeps the links of the
 * language it was loaded in; call acf_flush_value_cache() after switching if that matters.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Acf;

use DeVorba\Core\AdjustIds;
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
		// After ACF's own per-type load_value (priority 10), e.g. taxonomy fields that load terms.
		add_filter( 'acf/load_value', array( __CLASS__, 'load_ids' ), 20, 3 );
		add_filter( 'acf/pre_render_fields', array( __CLASS__, 'begin_render' ), 1, 1 );
		add_action( 'acf/render_fields', array( __CLASS__, 'end_render' ), PHP_INT_MAX, 0 );
	}

	/**
	 * Nesting depth of acf_render_fields() calls (forms: acf_form() on the front end).
	 *
	 * @var int
	 */
	private static $rendering = 0;

	/**
	 * Whether a value of this request was loaded adjusted (IDs or links changed) into ACF's
	 * per-request value store.
	 *
	 * @var bool
	 */
	private static $adjusted = false;

	/**
	 * Whether a form loaded a value as stored that is adjusted outside forms.
	 *
	 * @var bool
	 */
	private static $held = false;

	/**
	 * acf/pre_render_fields: fields are rendered in a form from here. ACF returns a value it
	 * loaded earlier in the request from its value store (acf_get_value(), keyed by post and
	 * field) before acf/load_value runs, so a get_field() before acf_form() would pre-fill the
	 * form with the adjusted value, and submitting it would save that. Adjusted values leave the
	 * store here: the form loads them as stored.
	 *
	 * @param mixed $fields
	 * @return mixed
	 */
	public static function begin_render( $fields ) {
		if ( 0 === self::$rendering && self::$adjusted ) {
			self::reset_values();
			self::$adjusted = false;
		}
		self::$rendering++;
		return $fields;
	}

	/**
	 * acf/render_fields: the form's fields are rendered. Values the form loaded as stored leave
	 * ACF's store, so template code after the form gets them adjusted again.
	 */
	public static function end_render(): void {
		self::$rendering = max( 0, self::$rendering - 1 );
		if ( 0 === self::$rendering && self::$held ) {
			self::reset_values();
			self::$held = false;
		}
	}

	/**
	 * Empty ACF's per-request value store (values load again from the database on next use).
	 */
	private static function reset_values(): void {
		if ( function_exists( 'acf_get_store' ) ) {
			$store = acf_get_store( 'values' );
			if ( is_object( $store ) && method_exists( $store, 'reset' ) ) {
				$store->reset();
			}
		}
	}

	/**
	 * The value a load_value filter returns: noted as adjusted when it changed.
	 *
	 * @param mixed $value Value as loaded.
	 * @param mixed $out   Value returned.
	 * @return mixed
	 */
	private static function adjusted( $value, $out ) {
		if ( $out !== $value ) {
			self::$adjusted = true;
		}
		return $out;
	}

	/**
	 * Field types whose value holds post IDs.
	 */
	const POST_ID_TYPES = array( 'relationship', 'post_object', 'page_link' );

	/**
	 * acf/load_value (priority 20): the post and term IDs of relationship, post_object, page_link
	 * and taxonomy values, in the current language (AdjustIds). Order and value types are kept;
	 * URLs of page_link values (archives) are left to load_value().
	 *
	 * @param mixed $value
	 * @param mixed $post_id
	 * @param mixed $field
	 * @return mixed
	 */
	public static function load_ids( $value, $post_id, $field ) {
		if ( ! is_array( $field ) || empty( $field['type'] ) || ( ! is_string( $value ) && ! is_int( $value ) && ! is_array( $value ) ) ) {
			return $value;
		}
		$type = (string) $field['type'];
		$post = in_array( $type, self::POST_ID_TYPES, true );
		if ( ( ! $post && 'taxonomy' !== $type ) || ! Front::is_front_request() || ! AdjustIds::active() ) {
			return $value;
		}
		if ( self::in_form() ) {
			self::$held = true;
			return $value;
		}
		$lang = Context::current();
		$list = is_array( $value ) ? $value : array( $value );
		if ( $post ) {
			AdjustIds::read_ahead( $post_id );
		}
		$map  = $post ? AdjustIds::post_map( $list, $lang ) : AdjustIds::term_map( $list, $lang );
		if ( array() === $map ) {
			return $value;
		}
		foreach ( $list as $key => $id ) {
			if ( ( is_int( $id ) || ( is_string( $id ) && preg_match( '/^\d+$/', $id ) ) ) && isset( $map[ (int) $id ] ) ) {
				$list[ $key ] = is_string( $id ) ? (string) $map[ (int) $id ] : $map[ (int) $id ];
			}
		}
		return self::adjusted( $value, is_array( $value ) ? $list : $list[0] );
	}

	/**
	 * Whether the value is loaded to render a form (acf_form() on the front end): it is shown to be
	 * saved back, so it stays as stored.
	 */
	private static function in_form(): bool {
		return self::$rendering > 0;
	}

	/**
	 * Forget the cached URLs (tests, data changes in long processes).
	 */
	public static function flush(): void {
		self::$cache     = array();
		self::$rendering = 0;
		self::$adjusted  = false;
		self::$held      = false;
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
		if ( self::in_form() ) {
			self::$held = true;
			return $value;
		}
		if ( 'wysiwyg' === $type || 'textarea' === $type ) {
			return is_string( $value ) ? self::adjusted( $value, self::convert_text( $value, Context::current() ) ) : $value;
		}
		$lang = self::holder_language( $post_id );
		if ( 'url' === $type ) {
			return is_string( $value ) ? self::adjusted( $value, self::url( $value, $lang ) ) : $value;
		}
		$out = $value;
		if ( is_array( $value ) && isset( $value['url'] ) && is_string( $value['url'] ) ) {
			$out['url'] = self::url( $value['url'], $lang );
		}
		return self::adjusted( $value, $out );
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
