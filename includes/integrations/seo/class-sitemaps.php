<?php
/**
 * The sitemaps of SEO plugins (Yoast SEO, Rank Math) list every language, as the WordPress sitemap does.
 *
 * Both plugins read posts with their own SQL, so posts of every language are in the sitemap at the
 * root already. Three things were missing there: the terms of the other languages (get_terms() is
 * filtered by the language of the request), their post type archives and, without a static front page,
 * their home pages. The sitemap under a language prefix (/en/sitemap_index.xml) lists that language only.
 * Content of a hidden language is left out, for everyone.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Seo;

use DeVorba\Core\Context;
use DeVorba\Core\Front;
use DeVorba\Core\HiddenLanguages;
use DeVorba\Core\Links;
use DeVorba\Core\Query;

defined( 'ABSPATH' ) || exit;

class Sitemaps {

	public static function init(): void {
		add_filter( 'get_terms_args', array( __CLASS__, 'filter_terms_args' ), 5 );
	}

	/**
	 * Whether this request is a sitemap of the default language (the one at the root).
	 */
	public static function is_root_sitemap(): bool {
		global $wp_query;
		return $wp_query instanceof \WP_Query && '' !== (string) $wp_query->get( 'sitemap' ) && Context::current() === devorba_default_language();
	}

	/**
	 * get_terms_args: the terms of every language (hidden ones are dropped by filter_entry()).
	 *
	 * @param array $args
	 * @return array
	 */
	public static function filter_terms_args( $args ) {
		if ( is_array( $args ) && empty( $args[ Query::ARG ] ) && self::is_root_sitemap() ) {
			$args[ Query::ARG ] = Context::ALL;
		}
		return $args;
	}

	/**
	 * An entry of a sitemap: false for content in a hidden language.
	 *
	 * @param mixed  $entry
	 * @param string $kind   post, term or user.
	 * @param mixed  $object Object with ID (post) or term_id.
	 * @return mixed
	 */
	public static function filter_entry( $entry, $kind = '', $object = null ) {
		if ( empty( $entry ) || ! is_object( $object ) || array() === HiddenLanguages::codes() ) {
			return $entry;
		}
		$element = null;
		if ( 'post' === $kind && isset( $object->ID ) ) {
			$element = get_post( (int) $object->ID );
		} elseif ( 'term' === $kind && isset( $object->term_id ) ) {
			$element = get_term( (int) $object->term_id );
		}
		$lang = is_object( $element ) && ! is_wp_error( $element ) ? Links::element_language( $element ) : null;
		return null !== $lang && HiddenLanguages::is_hidden( $lang ) ? false : $entry;
	}

	/**
	 * Addresses missing from the sitemap of a post type at the root: its archive in every other
	 * visible language that has published content in it; for pages, the home of every other language
	 * when the front page lists the latest posts.
	 *
	 * @param string $post_type
	 * @param bool   $has_archive Whether the plugin lists the archive of the default language.
	 * @return string[]
	 */
	public static function missing_urls( string $post_type, bool $has_archive ): array {
		if ( ! self::is_root_sitemap() || ! devorba_is_translatable_post_type( $post_type ) ) {
			return array();
		}
		$home = 'page' === $post_type && 'page' !== get_option( 'show_on_front' );
		$link = $has_archive && 'page' !== $post_type ? get_post_type_archive_link( $post_type ) : false;
		if ( ! $home && ! is_string( $link ) ) {
			return array();
		}
		$languages = $home ? array_keys( devorba_active_languages() ) : Front::languages_with( $post_type );
		$out       = array();
		foreach ( array_diff( $languages, array( devorba_default_language() ), HiddenLanguages::codes() ) as $lang ) {
			$out[] = $home ? devorba_home_url( $lang ) : devorba_translate_url( (string) $link, $lang );
		}
		return $out;
	}
}
