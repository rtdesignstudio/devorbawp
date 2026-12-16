<?php
/**
 * Notes of the import report (Verify::text()): what the import left out on purpose, or kept,
 * that the site owner should know about. One method per source of notes; a source without data
 * gives no line.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

defined( 'ABSPATH' ) || exit;

class ReportNotes {

	/**
	 * The note lines of a report.
	 *
	 * @param array $steps The step reports (report['steps']).
	 * @return string[]
	 */
	public static function lines( array $steps ): array {
		return array_merge(
			self::missing_domains( $steps ),
			self::hidden_languages( $steps ),
			self::switchers( $steps ),
			self::seo_plugins()
		);
	}

	/**
	 * Strings skipped because their text domain matches no installed plugin or theme (strings
	 * step): a line with the total and what to do, then one line per domain with its count.
	 *
	 * @return string[]
	 */
	private static function missing_domains( array $steps ): array {
		$domains = isset( $steps['strings']['missing_domains'] ) && is_array( $steps['strings']['missing_domains'] ) ? $steps['strings']['missing_domains'] : array();
		if ( array() === $domains ) {
			return array();
		}
		$lines = array( '' );
		foreach ( $domains as $domain => $n ) {
			$lines[] = sprintf( '  %s: %d', $domain, (int) $n );
		}
		$lines[0] = sprintf(
			/* translators: %d: number of strings. */
			__( 'Strings skipped, their text domain matches no installed plugin or theme: %d. Check the list: if a domain is still used on this site, run the whole import again with: wp devorba import-wpml --reset --all-string-domains (it replaces the DeVorbaWP translation links and strings with the WPML data again).', 'devorba' ),
			(int) array_sum( array_map( 'intval', $domains ) )
		);
		return $lines;
	}

	/**
	 * Hidden languages (settings step).
	 *
	 * @return string[]
	 */
	private static function hidden_languages( array $steps ): array {
		$codes = isset( $steps['settings']['hidden_languages'] ) && is_array( $steps['settings']['hidden_languages'] ) ? array_filter( array_map( 'strval', array_filter( $steps['settings']['hidden_languages'], 'is_scalar' ) ), 'strlen' ) : array();
		if ( array() === $codes ) {
			return array();
		}
		/* translators: %s: comma-separated language codes. */
		return array( sprintf( __( 'Hidden languages (visitors are redirected, editors see them): %s', 'devorba' ), implode( ', ', $codes ) ) );
	}

	/**
	 * The WPML language switchers (translations step, SwitcherMenus::convert()): the menus that
	 * got a switcher item and the WPML items kept, then the places to redo by hand, one per line.
	 *
	 * @return string[]
	 */
	private static function switchers( array $steps ): array {
		$switcher = isset( $steps['switcher'] ) && is_array( $steps['switcher'] ) ? $steps['switcher'] : array();
		$menus    = isset( $switcher['menus'] ) && is_array( $switcher['menus'] ) ? array_map( 'strval', array_filter( $switcher['menus'], 'is_scalar' ) ) : array();
		$redo     = isset( $switcher['redo'] ) && is_array( $switcher['redo'] ) ? $switcher['redo'] : array();
		$done     = isset( $switcher['converted'] ) ? (int) $switcher['converted'] : 0;
		$kept     = isset( $switcher['kept'] ) ? (int) $switcher['kept'] : 0;
		if ( 0 === $done && 0 === $kept && array() === $redo ) {
			return array();
		}
		$lines = array();
		if ( $done > 0 || $kept > 0 ) {
			$lines[] = sprintf(
				/* translators: 1: number of menus, 2: comma-separated menu names, 3: number of menu items. */
				__( 'Language switchers converted in menus: %1$d (menus: %2$s); WPML switcher items shown as DeVorbaWP switchers: %3$d.', 'devorba' ),
				$done,
				array() === $menus ? '-' : implode( ', ', $menus ),
				$kept
			);
		}
		if ( array() !== $redo ) {
			$lines[] = __( 'To redo by hand (WPML switchers that cannot be converted):', 'devorba' );
			foreach ( $redo as $place ) {
				if ( is_array( $place ) && isset( $place['kind'], $place['where'] ) && is_scalar( $place['kind'] ) && is_scalar( $place['where'] ) ) {
					$lines[] = sprintf( '  - %s: %s', (string) $place['kind'], (string) $place['where'] );
				}
			}
		}
		$lines[] = __( 'Theme code that calls the WPML switcher keeps working through the WPML compatibility layer.', 'devorba' );
		return $lines;
	}

	/**
	 * An active SEO plugin with a WPML integration. Computed live: the report is
	 * built when the import finishes.
	 *
	 * @return string[]
	 */
	private static function seo_plugins(): array {
		$names = SeoPlugins::active();
		return array() === $names ? array() : array( SeoPlugins::message( $names ) );
	}
}
