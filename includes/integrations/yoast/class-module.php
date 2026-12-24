<?php
/**
 * Yoast SEO integration entry point (only loaded when the plugin is active).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Yoast;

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
		self::register_config();
		Addresses::init();
		Sitemaps::init();
		add_filter( 'wpseo_sitemap_entry', array( Sitemaps::class, 'filter_entry' ), 10, 3 );
		add_filter( 'wpseo_sitemap_post_type_first_links', array( __CLASS__, 'filter_first_links' ), 10, 2 );
	}

	/**
	 * Register the config file, before the strings code first reads the config
	 * (Loader::register_configs()). Safe to call again.
	 */
	public static function register_config(): void {
		if ( false === has_filter( 'devorba/config_files', array( __CLASS__, 'config_file' ) ) ) {
			add_filter( 'devorba/config_files', array( __CLASS__, 'config_file' ) );
		}
	}

	/**
	 * devorba/config_files: the texts Yoast's own file does not declare.
	 *
	 * @param array $files
	 * @return array
	 */
	public static function config_file( $files ) {
		$files   = is_array( $files ) ? $files : array();
		$files[] = DEVORBA_PATH . 'includes/config/yoast/devorba-config.xml';
		return $files;
	}

	/**
	 * wpseo_sitemap_post_type_first_links: the archives and homes of the other languages.
	 *
	 * @param mixed  $links     Entries: loc, mod...
	 * @param string $post_type
	 * @return mixed
	 */
	public static function filter_first_links( $links, $post_type = '' ) {
		if ( ! is_array( $links ) || array() === $links ) {
			return $links; // Yoast lists no archive for this type.
		}
		$first = end( $links );
		foreach ( Sitemaps::missing_urls( (string) $post_type, true ) as $url ) {
			$links[] = array_merge( is_array( $first ) ? array_diff_key( $first, array( 'images' => 1 ) ) : array(), array( 'loc' => $url ) );
		}
		return $links;
	}
}
