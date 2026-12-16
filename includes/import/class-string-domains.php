<?php
/**
 * Text domains of the WPML strings: which ones match no plugin or theme installed on this site
 * (often a plugin or theme removed since, such as an old security plugin). The import skips
 * their strings, unless it runs with --all-string-domains.
 *
 * Present: 'default'; the Text Domain and the folder (or single-file) slug of every installed
 * plugin, active or not, of every must-use plugin and of the plugins one folder down in
 * mu-plugins (loaded by a loader file); the Text Domain and stylesheet of every installed theme;
 * the domains DeVorbaWP itself registers strings in (site title and tagline, widget titles,
 * WooCommerce attributes); the autoregistered domains of the settings; all of it through the
 * filter devorba/import/present_string_domains. Compared case-insensitively.
 *
 * Never missing: a context that is not slug-like (anything but lowercase a-z, 0-9, _ and -,
 * such as 'Theme Options', 'Footer' or the old WPML "plugin X" / "theme X"): it is a custom
 * context of the WPML string API, which code on the site may still read; and the contexts WPML
 * uses for site texts (KEEP_PREFIXES). Read-only.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

use DeVorba\Core\Settings;
use DeVorba\Integrations\Woocommerce\Attributes;
use DeVorba\Strings\Options;
use DeVorba\Strings\Widgets;

defined( 'ABSPATH' ) || exit;

class StringDomains {

	/**
	 * Contexts that never belong to a single plugin or theme: admin texts, widgets, WordPress
	 * (slugs), ACF and block contexts, WPML's own.
	 */
	const KEEP_PREFIXES = array( 'admin_texts_', 'Widgets', 'WordPress', 'acf-', 'gutenberg-', 'wpml' );

	/**
	 * A context can be missing only when it is slug-like, as text domains are.
	 */
	const SLUG_PATTERN = '/^[a-z0-9_-]+$/';

	/**
	 * Set of the domains present on this site: [ lowercased domain => true ].
	 *
	 * @return array<string,bool>
	 */
	public static function present(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$present = array(
			'default'            => true,
			Options::SITE_DOMAIN => true,
			Widgets::DOMAIN      => true,
			Attributes::DOMAIN   => true,
		);
		$add     = static function ( $domain ) use ( &$present ): void {
			$domain = is_scalar( $domain ) ? trim( (string) $domain ) : '';
			if ( '' !== $domain && '.' !== $domain ) {
				$present[ $domain ] = true;
			}
		};
		foreach ( array( get_plugins(), get_mu_plugins() ) as $plugins ) {
			foreach ( (array) $plugins as $file => $data ) {
				$add( isset( $data['TextDomain'] ) ? $data['TextDomain'] : '' );
				$folder = dirname( (string) $file );
				$add( '.' === $folder ? basename( (string) $file, '.php' ) : $folder );
			}
		}
		foreach ( self::mu_plugin_folders() as $folder => $domains ) {
			$add( $folder );
			foreach ( $domains as $domain ) {
				$add( $domain );
			}
		}
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$add( $theme->get( 'TextDomain' ) );
			$add( $stylesheet );
		}
		foreach ( (array) Settings::get()['strings_autoregister_domains'] as $domain ) {
			$add( $domain );
		}
		/**
		 * Filters the set of the text domains present on this site ([ domain => true ]): the WPML
		 * strings of the other domains are not imported (unless --all-string-domains is given).
		 *
		 * @param array $present Domains present.
		 */
		$filtered = apply_filters( 'devorba/import/present_string_domains', $present );
		return array_change_key_case( is_array( $filtered ) ? $filtered : $present, CASE_LOWER );
	}

	/**
	 * Plugins one folder down in mu-plugins (WordPress loads only the files at its root, which
	 * often require them): [ folder => Text Domains of its PHP files ].
	 *
	 * @return array<string,string[]>
	 */
	private static function mu_plugin_folders(): array {
		$out = array();
		if ( ! defined( 'WPMU_PLUGIN_DIR' ) || ! is_dir( WPMU_PLUGIN_DIR ) ) {
			return $out;
		}
		foreach ( glob( WPMU_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) ?: array() as $dir ) {
			$domains = array();
			foreach ( glob( $dir . '/*.php' ) ?: array() as $file ) {
				$data = get_file_data( (string) $file, array( 'TextDomain' => 'Text Domain' ) );
				if ( '' !== $data['TextDomain'] ) {
					$domains[] = $data['TextDomain'];
				}
			}
			$out[ basename( (string) $dir ) ] = $domains;
		}
		return $out;
	}

	/**
	 * Whether the plugin or theme of $domain is missing from this site.
	 *
	 * @param string $domain  WPML context.
	 * @param array  $present As present() (lowercased keys).
	 */
	public static function is_missing( string $domain, array $present ): bool {
		if ( ! preg_match( self::SLUG_PATTERN, $domain ) || isset( $present[ strtolower( $domain ) ] ) ) {
			return false;
		}
		foreach ( self::KEEP_PREFIXES as $prefix ) {
			if ( 0 === strpos( $domain, $prefix ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * [ domain => n ] with the most strings first; equal counts by domain name (the same order
	 * whatever order the counts were added in).
	 *
	 * @param array<string,int> $counts Strings per domain.
	 * @return array<string,int>
	 */
	public static function sort_counts( array $counts ): array {
		uksort(
			$counts,
			static function ( $a, $b ) use ( $counts ): int {
				$d = (int) $counts[ $b ] <=> (int) $counts[ $a ];
				return 0 !== $d ? $d : strcmp( (string) $a, (string) $b );
			}
		);
		return $counts;
	}

	/**
	 * The missing domains among $domains (order kept).
	 *
	 * @param string[] $domains Domains.
	 * @return string[]
	 */
	public static function missing( array $domains ): array {
		$present = self::present();
		$out     = array();
		foreach ( $domains as $domain ) {
			if ( self::is_missing( (string) $domain, $present ) ) {
				$out[] = (string) $domain;
			}
		}
		return $out;
	}
}
