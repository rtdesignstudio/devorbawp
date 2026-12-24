<?php
/**
 * Rank Math SEO integration (only loaded when the plugin is active): its sitemaps list every
 * language, and its settings (titles, descriptions, breadcrumb labels) are shown in the language of
 * the page.
 *
 * Rank Math keeps its settings in memory from its first use, before the language of the request is
 * known, so their translations (Strings, declared by its wpml-config.xml) were never read. Its own
 * Polylang integration makes it read them again, with the same call.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\RankMath;

use DeVorba\Core\Settings;
use DeVorba\Integrations\Seo\Sitemaps;

defined( 'ABSPATH' ) || exit;

class Module {

	/**
	 * Number of times init() ran (tests use it to check the loader).
	 *
	 * @var int
	 */
	public static $inits = 0;

	public static function init(): void {
		++self::$inits;
		Sitemaps::init();
		add_filter( 'rank_math/sitemap/entry', array( Sitemaps::class, 'filter_entry' ), 10, 3 );
		add_filter( 'rank_math/sitemap/exclude_post_type', array( __CLASS__, 'watch_post_type' ), PHP_INT_MAX, 2 );
		add_action( 'wp_loaded', array( __CLASS__, 'read_settings_again' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'empty_old_sitemaps' ) );
		add_action( 'devorba/slugs_converted', array( __CLASS__, 'empty_sitemaps' ), 10, 0 );
	}

	/**
	 * Rank Math has no filter for the whole list of a sitemap: this one names each post type it lists,
	 * and its content filter (first page only) takes more entries.
	 *
	 * @param mixed  $exclude
	 * @param string $post_type
	 * @return mixed
	 */
	public static function watch_post_type( $exclude, $post_type = '' ) {
		if ( ! $exclude && is_string( $post_type ) && '' !== $post_type ) {
			add_filter( "rank_math/sitemap/{$post_type}_content", array( __CLASS__, 'add_missing' ) );
		}
		return $exclude;
	}

	/**
	 * rank_math/sitemap/{post type}_content.
	 *
	 * @param mixed $xml
	 * @return mixed
	 */
	public static function add_missing( $xml ) {
		if ( ! is_string( $xml ) || ! preg_match( '#^rank_math/sitemap/(.+)_content$#', (string) current_filter(), $m ) ) {
			return $xml;
		}
		foreach ( Sitemaps::missing_urls( $m[1], true ) as $url ) {
			$xml .= "\t<url>\n\t\t<loc>" . esc_xml( esc_url( $url ) ) . "</loc>\n\t</url>\n";
		}
		return $xml;
	}

	/**
	 * What the stored sitemaps were made with: the version and the language settings.
	 */
	const STAMP = 'devorba_rank_math_sitemaps';

	/**
	 * wp_loaded: Rank Math keeps its sitemaps in files. Made before an update of DeVorbaWP, or before
	 * a change of the languages or of the translated addresses, they are out of date.
	 */
	public static function empty_old_sitemaps(): void {
		$settings = Settings::get();
		$stamp    = DEVORBA_VERSION . ' ' . md5( (string) wp_json_encode( array( $settings['languages'], $settings['default_language'], $settings['hidden_languages'], $settings['url'], $settings['slugs'], $settings['post_types'], $settings['taxonomies'] ) ) );
		if ( get_option( self::STAMP ) !== $stamp ) {
			update_option( self::STAMP, $stamp );
			self::empty_sitemaps();
		}
	}

	public static function empty_sitemaps(): void {
		$cache = '\RankMath\Sitemap\Cache';
		if ( class_exists( $cache ) && is_callable( array( $cache, 'invalidate_storage' ) ) ) {
			$cache::invalidate_storage();
		}
	}

	/**
	 * wp_loaded: the language is known, the settings are read again, translated.
	 */
	public static function read_settings_again(): void {
		$plugin   = function_exists( 'rank_math' ) ? rank_math() : null;
		$settings = is_object( $plugin ) && isset( $plugin->settings ) ? $plugin->settings : null;
		if ( ! is_admin() && is_object( $settings ) && is_callable( array( $settings, 'reset' ) ) ) {
			$settings->reset();
		}
	}
}
