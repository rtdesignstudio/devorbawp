<?php
/**
 * ACF fields configured with ACFML keep their translation preference (wpml_cf_preferences) in the
 * field settings. Fields without a DeVorba "Translation" setting use it as their mode.
 *
 * @package DeVorba
 */

namespace DeVorba\Compat\Wpml;

defined( 'ABSPATH' ) || exit;

class AcfPreferences {

	/**
	 * ACFML preference => DeVorba mode.
	 */
	const MAP = array(
		0 => 'ignore',
		1 => 'copy',
		2 => 'translate',
		3 => 'copy_once',
	);

	public static function init(): void {
		add_filter( 'devorba/acf/field_mode_fallback', array( __CLASS__, 'fallback' ), 10, 2 );
	}

	/**
	 * devorba/acf/field_mode_fallback: the mode mapped from the field's preference.
	 *
	 * @param string $mode
	 * @param array  $field
	 * @return string
	 */
	public static function fallback( $mode, $field ) {
		if ( ( is_string( $mode ) && '' !== $mode ) || ! is_array( $field ) || ! Module::enabled() ) {
			return $mode;
		}
		$pref = isset( $field['wpml_cf_preferences'] ) ? $field['wpml_cf_preferences'] : null;
		if ( ! is_numeric( $pref ) || ! isset( self::MAP[ (int) $pref ] ) ) {
			return $mode;
		}
		return self::MAP[ (int) $pref ];
	}
}
