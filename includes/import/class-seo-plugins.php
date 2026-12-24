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
	 * Plugins DeVorbaWP has an integration for (0.9.7): their sitemaps list every visible language.
	 */
	const COVERED = array( 'Yoast SEO', 'Yoast SEO Premium', 'Rank Math' );

	/**
	 * Names of the active SEO plugins whose sitemaps and texts have to be checked by hand.
	 *
	 * @return string[]
	 */
	public static function to_check(): array {
		return array_values( array_diff( self::active(), self::COVERED ) );
	}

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
	 * Whether the site's hreflang links were in the sitemap of its SEO plugin: the add-on WPML SEO
	 * puts them in the sitemap of Yoast SEO and Rank Math, and once turned WPML's own tags in the
	 * page off (its upgrade command leaves a mark). Read from the options: the add-on is already
	 * inactive during an import.
	 */
	public static function hreflang_in_sitemap(): bool {
		$mark  = 'command_disable_head_langs_complete';
		$group = get_option( 'WPML(wpml-seo)' );
		$one   = get_option( 'WPML(wpml-seo/' . $mark . ')' );
		if ( empty( is_array( $group ) ? ( $group[ $mark ] ?? null ) : null ) && empty( is_array( $one ) ? ( $one['v'] ?? null ) : null ) ) {
			return false;
		}
		$names = self::active();
		if ( array() !== array_intersect( array( 'Yoast SEO', 'Yoast SEO Premium' ), $names ) ) {
			$yoast = get_option( 'wpseo' );
			// On unless turned off, as in Yoast SEO.
			if ( ! is_array( $yoast ) || ! isset( $yoast['enable_xml_sitemap'] ) || ! empty( $yoast['enable_xml_sitemap'] ) ) {
				return true;
			}
		}
		return in_array( 'Rank Math', $names, true ) && in_array( 'sitemap', (array) get_option( 'rank_math_modules', array() ), true );
	}

	/**
	 * Preflight check (never blocking).
	 */
	public static function check(): array {
		$names = self::to_check();
		$ok    = array() === $names;
		return array(
			'id'       => 'seo_plugins',
			'ok'       => $ok,
			'blocking' => false,
			'message'  => $ok ? ( array() === self::active() ? __( 'No SEO plugin with a WPML integration is active.', 'devorba' ) : __( 'The active SEO plugin is supported: its sitemap lists every language that is not hidden.', 'devorba' ) ) : self::message( $names ),
			'details'  => $names,
		);
	}
}
