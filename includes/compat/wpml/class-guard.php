<?php
/**
 * Detects an active WPML, which cannot run alongside DeVorbaWP.
 *
 * @package DeVorba
 */

namespace DeVorba\Compat\Wpml;

defined( 'ABSPATH' ) || exit;

class Guard {

	const PLUGIN_FILE = 'sitepress-multilingual-cms/sitepress.php';

	public static function wpml_active(): bool {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return true;
		}
		if ( in_array( self::PLUGIN_FILE, (array) get_option( 'active_plugins', array() ), true ) ) {
			return true;
		}
		if ( is_multisite() ) {
			return isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ self::PLUGIN_FILE ] );
		}
		return false;
	}
}
