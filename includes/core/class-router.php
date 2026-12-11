<?php
/**
 * URL routing: language detection from paths, language-prefixed rewrite rules
 * and the request-level language check.
 *
 * The static functions above init() are pure (no WordPress calls) and unit-tested.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Router {

	/**
	 * Query var carrying the language prefix matched by a rewrite rule.
	 */
	const QUERY_VAR = 'devorba_lang';

	/**
	 * Language of a request path (pure function).
	 *
	 * $path must already be relative to the home path. The first segment is compared
	 * exactly (case-sensitive) with the active codes; anything else is the default language.
	 * A default-language prefix resolves to the default language whatever $prefix_default is.
	 *
	 * @param string   $path           Path relative to the home path, e.g. /en/about/.
	 * @param string[] $codes          Active language codes.
	 * @param string   $default        Default language code.
	 * @param bool     $prefix_default Whether the default language is also prefixed in URLs.
	 */
	public static function detect_from_path( string $path, array $codes, string $default, bool $prefix_default ): string {
		$path = (string) preg_replace( '/[?#].*$/s', '', $path );
		$path = ltrim( $path, '/' );
		if ( '' === $path ) {
			return $default;
		}
		$segments = explode( '/', $path, 2 );
		return in_array( $segments[0], $codes, true ) ? $segments[0] : $default;
	}

	/**
	 * Whether a path (relative to the home path) targets the REST API, optionally
	 * behind an active language prefix (pure function).
	 *
	 * @param string   $path        Path relative to the home path.
	 * @param string   $rest_prefix REST URL prefix, e.g. wp-json.
	 * @param string[] $codes       Active language codes.
	 */
	public static function is_rest_path( string $path, string $rest_prefix, array $codes ): bool {
		$rest_prefix = trim( $rest_prefix, '/' );
		if ( '' === $rest_prefix ) {
			return false;
		}
		$path     = ltrim( (string) preg_replace( '/[?#].*$/s', '', $path ), '/' );
		$segments = explode( '/', $path, 2 );
		if ( isset( $segments[1] ) && in_array( $segments[0], $codes, true ) ) {
			$path = $segments[1];
		}
		return $path === $rest_prefix || 0 === strpos( $path, $rest_prefix . '/' );
	}

	/**
	 * Language-prefixed copies of the rewrite rules (pure function).
	 *
	 * For every rule R => Q, in order, one rule per language L is generated: '(L)/' . R',
	 * where R' is R with its leading slug replaced by $slug_map[L][slug]. Languages
	 * without a translated slug for R share one rule '(L1|L2)/' . R. In Q every
	 * $matches[k] becomes $matches[k+1] and devorba_lang=$matches[1] is appended.
	 * The language home rule comes first; the original rules come after all prefixed ones.
	 *
	 * @param array    $rules    Rewrite rules: regex => query.
	 * @param string[] $langs    Prefixed languages (non-default, plus default when prefix_default).
	 * @param array    $slug_map [ lang => [ original_slug => translated_slug ] ].
	 */
	public static function prefix_rules( array $rules, array $langs, array $slug_map ): array {
		$langs = array_values( array_unique( array_map( 'strval', $langs ) ) );
		if ( ! $langs ) {
			return $rules;
		}
		$out = array( '^(' . implode( '|', $langs ) . ')/?$' => 'index.php?' . self::QUERY_VAR . '=$matches[1]' );
		foreach ( $rules as $regex => $query ) {
			$regex  = (string) $regex;
			$anchor = '';
			if ( '^' === substr( $regex, 0, 1 ) ) {
				$anchor = '^';
				$regex  = substr( $regex, 1 );
			}
			$shifted = self::shift_query( (string) $query );
			$plain   = array();
			foreach ( $langs as $lang ) {
				$translated = isset( $slug_map[ $lang ] ) ? self::swap_slug( $regex, (array) $slug_map[ $lang ] ) : null;
				if ( null === $translated ) {
					$plain[] = $lang;
					continue;
				}
				$out[ $anchor . '(' . $lang . ')/' . $translated ] = $shifted;
			}
			if ( $plain ) {
				$out[ $anchor . '(' . implode( '|', $plain ) . ')/' . $regex ] = $shifted;
			}
		}
		foreach ( $rules as $regex => $query ) {
			if ( ! array_key_exists( $regex, $out ) ) {
				$out[ $regex ] = $query;
			}
		}
		return $out;
	}

	/**
	 * Path without its language prefix and with translated slugs mapped back to the
	 * originals (pure function). Returns [ prefix language or null, path ].
	 *
	 * @param string   $path     Path relative to the home path.
	 * @param string[] $codes    Active language codes.
	 * @param array    $slug_map [ lang => [ original_slug => translated_slug ] ].
	 */
	public static function neutral_path( string $path, array $codes, array $slug_map ): array {
		$trailing = '' !== $path && '/' === substr( $path, -1 );
		$segments = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
		$source   = null;
		if ( $segments && in_array( $segments[0], $codes, true ) ) {
			$source = (string) array_shift( $segments );
		}
		$rest = implode( '/', $segments );
		if ( null !== $source && ! empty( $slug_map[ $source ] ) ) {
			$swapped = self::swap_slug( $rest, array_flip( (array) $slug_map[ $source ] ) );
			$rest    = null === $swapped ? $rest : $swapped;
		}
		if ( '' === $rest ) {
			return array( $source, '' === $path ? '' : '/' );
		}
		return array( $source, '/' . $rest . ( $trailing ? '/' : '' ) );
	}

	/**
	 * Rewrite a path for $lang: drop any language prefix, map slugs to $lang's
	 * translations and add $lang's prefix when $lang is prefixed (pure function).
	 *
	 * @param string   $path     Path relative to the home path ('' for the bare home).
	 * @param string   $lang     Target language.
	 * @param string[] $codes    Active language codes.
	 * @param string[] $prefixed Prefixed languages.
	 * @param array    $slug_map [ lang => [ original_slug => translated_slug ] ].
	 */
	public static function localize_path( string $path, string $lang, array $codes, array $prefixed, array $slug_map ): string {
		$trailing = '' !== $path && '/' === substr( $path, -1 );
		list( , $neutral ) = self::neutral_path( $path, $codes, $slug_map );
		$rest = trim( $neutral, '/' );
		if ( '' !== $rest && ! empty( $slug_map[ $lang ] ) ) {
			$swapped = self::swap_slug( $rest, (array) $slug_map[ $lang ] );
			$rest    = null === $swapped ? $rest : $swapped;
		}
		$out = trim( ( in_array( $lang, $prefixed, true ) ? $lang : '' ) . '/' . $rest, '/' );
		if ( '' === $out ) {
			return '' === $path ? '' : '/';
		}
		return '/' . $out . ( $trailing ? '/' : '' );
	}

	/**
	 * Replace the leading slug of $subject (a path or a rewrite regex) using $map.
	 * The slug must be one or more whole leading segments. Returns null when no key matches.
	 */
	private static function swap_slug( string $subject, array $map ): ?string {
		$keys = array_map( 'strval', array_keys( $map ) );
		usort(
			$keys,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( $keys as $key ) {
			$key = trim( $key, '/' );
			if ( '' === $key || 0 !== strpos( $subject, $key ) ) {
				continue;
			}
			$next = substr( $subject, strlen( $key ), 1 );
			if ( '' === $next || '/' === $next || '$' === $next ) {
				return trim( (string) $map[ $key ], '/' ) . substr( $subject, strlen( $key ) );
			}
		}
		return null;
	}

	/**
	 * Shift every $matches[k] to $matches[k+1] and append the language query var.
	 */
	private static function shift_query( string $query ): string {
		$query = (string) preg_replace_callback(
			'/\$matches\[(\d+)\]/',
			static function ( $m ) {
				return '$matches[' . ( (int) $m[1] + 1 ) . ']';
			},
			$query
		);
		return $query . ( false === strpos( $query, '?' ) ? '?' : '&' ) . self::QUERY_VAR . '=$matches[1]';
	}

	/*
	 * ------------------------------------------------------------------
	 * WordPress integration.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Language requested through a matched prefix rule, for the running request.
	 *
	 * @var string|null
	 */
	private static $requested = null;

	/**
	 * True between do_parse_request and the request filter (home_url filtering suspended).
	 *
	 * @var bool
	 */
	private static $parsing = false;

	/**
	 * True when the current request was turned into a 404 for a language mismatch.
	 *
	 * @var bool
	 */
	private static $language_404 = false;

	public static function init(): void {
		add_filter( 'rewrite_rules_array', array( __CLASS__, 'filter_rewrite_rules' ), 999 );
		add_filter( 'query_vars', array( __CLASS__, 'filter_query_vars' ) );
		add_filter( 'do_parse_request', array( __CLASS__, 'begin_parse' ), PHP_INT_MAX );
		add_filter( 'request', array( __CLASS__, 'filter_request' ), -1000 );
		add_filter( 'pre_handle_404', array( __CLASS__, 'filter_pre_handle_404' ), 10, 2 );
		add_filter( 'pre_redirect_guess_404_permalink', array( __CLASS__, 'filter_guess_404_permalink' ) );
	}

	/**
	 * Language matched by the prefix of the current request, or null.
	 */
	public static function requested_language(): ?string {
		return self::$requested;
	}

	/**
	 * Regenerate the rewrite rules (deferred by WordPress until wp_loaded when needed).
	 */
	public static function flush(): void {
		if ( isset( $GLOBALS['wp_rewrite'] ) && $GLOBALS['wp_rewrite'] instanceof \WP_Rewrite ) {
			flush_rewrite_rules( false );
		} else {
			delete_option( 'rewrite_rules' );
		}
	}

	/**
	 * @param array $rules
	 * @return array
	 */
	public static function filter_rewrite_rules( $rules ) {
		if ( ! is_array( $rules ) || ! Links::directory_mode() ) {
			return $rules;
		}
		$settings = Settings::get();
		return self::prefix_rules( $rules, Links::prefixed_languages( $settings ), Links::slug_map() );
	}

	/**
	 * @param array $vars
	 * @return array
	 */
	public static function filter_query_vars( $vars ) {
		$vars   = (array) $vars;
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * WP::parse_request() strips home_url()'s path from the request; keep that path raw
	 * (unprefixed) so the language prefix stays in the path matched against the rules.
	 *
	 * @param bool $parse
	 * @return bool
	 */
	public static function begin_parse( $parse ) {
		if ( $parse && ! self::$parsing ) {
			self::$parsing = true;
			Links::suspend();
		}
		return $parse;
	}

	/**
	 * Consume the language query var. It is removed from the query so that a bare
	 * language home is still the front page for WP_Query.
	 *
	 * @param array $vars
	 * @return array
	 */
	public static function filter_request( $vars ) {
		if ( self::$parsing ) {
			self::$parsing = false;
			Links::resume();
		}
		self::$requested    = null;
		self::$language_404 = false;
		if ( ! is_array( $vars ) || ! isset( $vars[ self::QUERY_VAR ] ) ) {
			return $vars;
		}
		$lang = $vars[ self::QUERY_VAR ];
		unset( $vars[ self::QUERY_VAR ] );
		if ( is_string( $lang ) && in_array( $lang, Settings::get()['languages'], true ) ) {
			self::$requested = $lang;
		}
		return $vars;
	}

	/**
	 * A single element requested under a prefix of another language is a 404.
	 * Non-translatable elements and the front page are not checked.
	 *
	 * @param bool|mixed $preempt
	 * @param \WP_Query  $query
	 * @return bool|mixed
	 */
	public static function filter_pre_handle_404( $preempt, $query ) {
		if ( false !== $preempt || null === self::$requested || ! $query instanceof \WP_Query || ! $query->is_main_query() ) {
			return $preempt;
		}
		if ( $query->is_front_page() || ! ( $query->is_singular() || $query->is_posts_page || $query->is_category() || $query->is_tag() || $query->is_tax() ) ) {
			return $preempt;
		}
		$lang = Links::element_language( $query->get_queried_object() );
		if ( null === $lang || $lang === self::$requested ) {
			return $preempt;
		}
		// Drop the rejected element so it never becomes the global $post or the queried object.
		$query->posts             = array();
		$query->post              = null;
		$query->post_count        = 0;
		$query->found_posts       = 0;
		$query->max_num_pages     = 0;
		$query->current_post      = -1;
		$query->queried_object    = null;
		$query->queried_object_id = null;
		$query->set_404();
		self::$language_404 = true;
		status_header( 404 );
		nocache_headers();
		return true;
	}

	/**
	 * redirect_canonical() would guess a same-slug post in any language for a 404
	 * (redirect_guess_404_permalink); a language 404, and any 404 under a language
	 * prefix (a slug missing in that language), must stay a 404.
	 *
	 * @param mixed $pre
	 * @return mixed
	 */
	public static function filter_guess_404_permalink( $pre ) {
		return ( self::$language_404 || null !== self::$requested ) ? false : $pre;
	}
}
