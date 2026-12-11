<?php
/**
 * Translations a plugin or theme ships for its own strings: a registered string that the
 * translation file of its domain for a language's locale translates counts as translated
 * (Sources::stats(), the Untranslated filter, the to-do of the last scan) and the Strings screen
 * shows that text as a hint. A translation saved in DeVorbaWP still wins on the site.
 *
 * Files looked at, the first one that exists (a .l10n.php before its .mo):
 * - wp-content/languages/plugins/{domain}-{locale} and wp-content/languages/themes/{domain}-{locale}
 *   (language packs);
 * - for a plugin source: {plugin folder}/languages/, /lang/ and the folder itself,
 *   {domain}-{locale};
 * - for a theme source: {theme folder}/languages/{locale} and {theme folder}/{locale}.
 *
 * Cost: per language, one query of the strings, then each domain's file is read once. The result,
 * string id => text, is kept in a transient per language under a signature of the strings table
 * (number and highest id of the strings), so translations saved here do not recompute it; it is
 * dropped when plugins, themes or translations change (Sources::flush_installed()).
 * Singular texts only: the plural form of a string (stored as its own string) is not matched.
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

defined( 'ABSPATH' ) || exit;

class OwnFiles {

	const TRANSIENT_PREFIX = 'devorba_strings_own_';

	/**
	 * Maps computed in this request: lang => [ id => text ].
	 *
	 * @var array
	 */
	private static $memo = array();

	/**
	 * Strings of $lang translated by their own file: id => text. Admin-only strings are left out.
	 */
	public static function map( string $lang ): array {
		if ( isset( self::$memo[ $lang ] ) ) {
			return self::$memo[ $lang ];
		}
		$language = devorba_get_language( $lang );
		if ( null === $language || $lang === devorba_default_language() ) {
			self::$memo[ $lang ] = array();
			return array();
		}
		$locale = (string) $language['locale'];
		$sig    = self::signature( $locale );
		$cached = get_transient( self::TRANSIENT_PREFIX . $lang );
		if ( is_array( $cached ) && isset( $cached['sig'], $cached['map'] ) && $sig === $cached['sig'] && is_array( $cached['map'] ) ) {
			self::$memo[ $lang ] = $cached['map'];
			return $cached['map'];
		}
		$map = self::compute( $locale );
		set_transient(
			self::TRANSIENT_PREFIX . $lang,
			array(
				'sig' => $sig,
				'map' => $map,
			),
			DAY_IN_SECONDS
		);
		self::$memo[ $lang ] = $map;
		return $map;
	}

	/**
	 * Forget the computed maps (files installed or removed, plugins or theme changed).
	 */
	public static function flush(): void {
		self::$memo = array();
		foreach ( array_keys( \DeVorba\Core\Languages::known() ) as $code ) {
			delete_transient( self::TRANSIENT_PREFIX . $code );
		}
	}

	/**
	 * Changes when strings are registered or deleted.
	 */
	private static function signature( string $locale ): string {
		global $wpdb;
		$strings = Store::strings_table();
		$row     = $wpdb->get_row( "SELECT COUNT(*) AS n, MAX(id) AS m FROM {$strings}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return md5( $locale . '|' . ( $row ? $row['n'] . '|' . $row['m'] : '' ) );
	}

	private static function compute( string $locale ): array {
		global $wpdb;
		$strings = Store::strings_table();
		$rows    = $wpdb->get_results( "SELECT s.id, s.domain, s.context, s.value FROM {$strings} s WHERE NOT " . Store::ADMIN_ONLY_SQL . ' ORDER BY s.domain', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$map     = array();
		$dict    = null;
		$domain  = null;
		foreach ( (array) $rows as $row ) {
			if ( $row['domain'] !== $domain ) {
				$domain = (string) $row['domain'];
				$dict   = self::dictionary( $domain, $locale );
			}
			if ( ! $dict ) {
				continue;
			}
			$key = ( '' !== (string) $row['context'] ? $row['context'] . "\4" : '' ) . $row['value'];
			if ( isset( $dict[ $key ] ) && '' !== $dict[ $key ] && $dict[ $key ] !== $row['value'] ) {
				$map[ (int) $row['id'] ] = $dict[ $key ];
			}
		}
		return $map;
	}

	/**
	 * The translations of $domain in $locale from its own file: "context\4text" or "text" => the
	 * (first) translation. Empty when there is no file.
	 */
	public static function dictionary( string $domain, string $locale ): array {
		$file = self::file( $domain, $locale );
		if ( '' === $file ) {
			return array();
		}
		$out = array();
		// WordPress 6.5+ reads both formats ("context\4text" => "form0\0form1…"); older ones .mo.
		if ( class_exists( '\WP_Translation_File' ) ) {
			$reader  = \WP_Translation_File::create( $file );
			$entries = $reader ? $reader->entries() : array();
			foreach ( is_array( $entries ) ? $entries : array() as $key => $value ) {
				// Plural entries: "singular\0plural" => "form0\0form1…".
				$out[ explode( "\0", (string) $key )[0] ] = explode( "\0", (string) $value )[0];
			}
			return $out;
		}
		if ( '.mo' !== substr( $file, -3 ) ) {
			return array();
		}
		$mo = new \MO();
		if ( ! $mo->import_from_file( $file ) ) {
			return array();
		}
		foreach ( $mo->entries as $entry ) {
			if ( isset( $entry->translations[0] ) ) {
				$out[ ( null !== $entry->context && '' !== $entry->context ? $entry->context . "\4" : '' ) . $entry->singular ] = (string) $entry->translations[0];
			}
		}
		return $out;
	}

	/**
	 * The translation file of $domain in $locale, or ''.
	 */
	private static function file( string $domain, string $locale ): string {
		$bases  = array(
			WP_LANG_DIR . '/plugins/' . $domain . '-' . $locale,
			WP_LANG_DIR . '/themes/' . $domain . '-' . $locale,
		);
		$source = Sources::source_of( $domain );
		if ( 0 === strpos( $source, 'plugin:' ) ) {
			$dir = dirname( WP_PLUGIN_DIR . '/' . substr( $source, 7 ) );
			if ( WP_PLUGIN_DIR !== $dir ) {
				foreach ( array( '/languages/', '/lang/', '/' ) as $sub ) {
					$bases[] = $dir . $sub . $domain . '-' . $locale;
				}
			}
		} elseif ( 0 === strpos( $source, 'theme:' ) ) {
			$dir     = get_theme_root( substr( $source, 6 ) ) . '/' . substr( $source, 6 );
			$bases[] = $dir . '/languages/' . $locale;
			$bases[] = $dir . '/' . $locale;
		}
		foreach ( $bases as $base ) {
			foreach ( array( '.l10n.php', '.mo' ) as $ext ) {
				if ( is_readable( $base . $ext ) ) {
					return $base . $ext;
				}
			}
		}
		return '';
	}
}
