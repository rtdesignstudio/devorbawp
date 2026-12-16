<?php
/**
 * Content that is not translated into the language of the request (0.9.1, WPML parity), with the
 * setting `untranslated` set to 'redirect' (the WPML import sets it; the default is '404'):
 * - a 404 under the prefix of a non-default language whose path is a published item of the
 *   default language gets a 301 to that item's published translation in the requested language
 *   (under its own slug), else to the item itself;
 * - the language home /L/ of a static front page that has no published translation in L gets a
 *   301 to the default-language home.
 *
 * Only the template_redirect callback is registered, and only in redirect mode; it returns at once
 * unless the request is a 404 or the front page under a non-default language prefix, so normal
 * requests make no query. Hidden languages are left to HiddenLanguages, which sends visitors to
 * the default language itself. REST, feeds, admin, AJAX and CLI requests are never redirected.
 *
 * In both modes hreflang and the language switcher leave out a language that has no translation of
 * the static front page (Front::front_page_urls()).
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Untranslated {

	public static function init(): void {
		if ( 'redirect' === Settings::get()['untranslated'] ) {
			add_action( 'template_redirect', array( __CLASS__, 'redirect' ), 1 );
		}
	}

	/**
	 * Where the current request is to be redirected, or null.
	 */
	public static function target(): ?string {
		$lang = Router::requested_language();
		if ( null === $lang || 'redirect' !== Settings::get()['untranslated'] || $lang === devorba_default_language() ) {
			return null;
		}
		$is_404 = is_404();
		if ( ! $is_404 && ! is_front_page() ) {
			return null;
		}
		if ( ! Front::is_front_request() || is_feed() || is_robots() || is_trackback() || HiddenLanguages::is_hidden( $lang ) ) {
			return null;
		}
		$current = self::current_url();
		if ( $is_404 ) {
			$target = Links::untranslated_target( $current, $lang );
		} elseif ( self::front_page_untranslated( $lang ) ) {
			$query  = wp_parse_url( $current, PHP_URL_QUERY );
			$target = devorba_home_url( devorba_default_language() ) . ( is_string( $query ) && '' !== $query ? '?' . $query : '' );
		} else {
			return null;
		}
		if ( null === $target || '' === $target || self::same_url( $target, $current ) ) {
			return null;
		}
		return $target;
	}

	/**
	 * template_redirect (priority 1, after HiddenLanguages): send the 301.
	 */
	public static function redirect(): void {
		$target = self::target();
		if ( null !== $target ) {
			wp_safe_redirect( $target, 301, 'DeVorbaWP' );
			exit;
		}
	}

	/**
	 * Whether the queried static front page is not translated (or not published) in $lang: the
	 * page_on_front filter then keeps the default-language page.
	 */
	private static function front_page_untranslated( string $lang ): bool {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return false;
		}
		$page = get_queried_object();
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type ) {
			return false;
		}
		$page_lang = Links::element_language( $page );
		return null !== $page_lang && $page_lang !== $lang;
	}

	/**
	 * Absolute URL of the current request (the home's scheme and host, then REQUEST_URI).
	 */
	private static function current_url(): string {
		$home   = (string) get_option( 'home' );
		$origin = preg_match( '#^([a-z][a-z0-9+.\-]*://[^/?\#]+)#i', $home, $m ) ? $m[1] : untrailingslashit( $home );
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared and resolved only, never printed.
		return $origin . '/' . ltrim( $uri, '/' );
	}

	/**
	 * Same path and query, whatever the scheme, host and trailing slash: never redirect to itself.
	 */
	private static function same_url( string $a, string $b ): bool {
		$key = static function ( string $url ): string {
			$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
			$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
			return untrailingslashit( rawurldecode( $path ) ) . '?' . $query;
		};
		return $key( $a ) === $key( $b );
	}
}
