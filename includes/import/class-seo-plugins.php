<?php
/**
 * SEO plugins with a WPML integration, whose per-language data and sitemaps may have relied on
 * WPML: without it they may list only part of the other languages' addresses. A non-blocking preflight check and a line of the report.
 * Read only: nothing is written.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

defined( 'ABSPATH' ) || exit;

class SeoPlugins {

	/**
	 * Plugin file => name.
	 */
	const PLUGINS = array(
		'all-in-one-seo-pack/all_in_one_seo_pack.php'     => 'All in One SEO',
		'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' => 'All in One SEO Pro',
		'wordpress-seo/wp-seo.php'                        => 'Yoast SEO',
		'wordpress-seo-premium/wp-seo-premium.php'        => 'Yoast SEO Premium',
		'seo-by-rank-math/rank-math.php'                  => 'Rank Math',
		'wp-seopress/seopress.php'                        => 'SEOPress',
	);

	/**
	 * Names of the active SEO plugins (active_plugins, and the network-active ones on multisite).
	 *
	 * @return string[]
	 */
	public static function active(): array {
		$files = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		if ( is_multisite() ) {
			$files = array_merge( $files, array_map( 'strval', array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
		}
		$names = array();
		foreach ( self::PLUGINS as $file => $name ) {
			if ( in_array( $file, $files, true ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * The warning for the given plugin names.
	 *
	 * @param string[] $names
	 */
	public static function message( array $names ): string {
		return sprintf(
			/* translators: %s: SEO plugin name, or comma-separated SEO plugin names. */
			_n(
				"%s may have relied on WPML for the site's languages. Without WPML its sitemap may list only part of the other languages' addresses, and it may still list the addresses of hidden languages (only the WordPress sitemap leaves them out). After the import, check its sitemap. To list every public language, turn its sitemap off and use the WordPress sitemap (/wp-sitemap.xml), which DeVorbaWP fills with every language that is not hidden.",
				"%s may have relied on WPML for the site's languages. Without WPML their sitemaps may list only part of the other languages' addresses, and they may still list the addresses of hidden languages (only the WordPress sitemap leaves them out). After the import, check their sitemaps. To list every public language, turn their sitemaps off and use the WordPress sitemap (/wp-sitemap.xml), which DeVorbaWP fills with every language that is not hidden.",
				count( $names ),
				'devorba'
			),
			implode( ', ', $names )
		);
	}

	/**
	 * Preflight check (never blocking).
	 */
	public static function check(): array {
		$names = self::active();
		$ok    = array() === $names;
		return array(
			'id'       => 'seo_plugins',
			'ok'       => $ok,
			'blocking' => false,
			'message'  => $ok ? __( 'No SEO plugin with a WPML integration is active.', 'devorba' ) : self::message( $names ),
			'details'  => $names,
		);
	}
}
