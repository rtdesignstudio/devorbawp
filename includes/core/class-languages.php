<?php
/**
 * Built-in list of known languages.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Languages {

	/**
	 * @var array|null
	 */
	private static $known = null;

	/**
	 * All known languages: code => [ code, name, native, locale, rtl, country ] (country: flag file name).
	 */
	public static function known(): array {
		if ( null === self::$known ) {
			self::$known = array();
			foreach ( require dirname( __FILE__ ) . '/data/languages.php' as $row ) {
				self::$known[ $row[0] ] = array(
					'code'    => $row[0],
					'name'    => $row[1],
					'native'  => $row[2],
					'locale'  => $row[3],
					'rtl'     => (bool) $row[4],
					'country' => (string) $row[5],
				);
			}
		}
		return self::$known;
	}

	/**
	 * The name of a language in the current (admin) language: its English name translated by the
	 * plugin's catalog (data/language-names.php), the English name when there is no translation,
	 * the code for an unknown language. Not cached: the locale may change during a request.
	 */
	public static function translated_name( string $code ): string {
		$language = self::get( $code );
		if ( null === $language ) {
			return $code;
		}
		$names = require dirname( __FILE__ ) . '/data/language-names.php';
		return isset( $names[ $code ] ) && '' !== $names[ $code ] ? (string) $names[ $code ] : $language['name'];
	}

	/**
	 * One language by code, or null when unknown.
	 */
	public static function get( string $code ): ?array {
		$known = self::known();
		return isset( $known[ $code ] ) ? $known[ $code ] : null;
	}
}
