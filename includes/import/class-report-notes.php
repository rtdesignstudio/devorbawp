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
			self::formats( $steps ),
			self::hidden_languages( $steps ),
			self::imported_behaviour( $steps ),
			self::admin_texts( $steps ),
			self::switchers( $steps ),
			self::hreflang( $steps ),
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
	 * Translations that are not shown because sprintf() would throw (strings step, 0.9.3): a line
	 * with the total and what to do, then one line per translation (bounded); and the same for
	 * those that drop arguments, which are shown.
	 *
	 * @return string[]
	 */
	private static function formats( array $steps ): array {
		$formats = FormatReport::clean( isset( $steps['strings']['formats'] ) ? $steps['strings']['formats'] : null );
		$lines   = array();
		if ( $formats['total'] > 0 ) {
			$lines[] = sprintf(
				/* translators: 1: number of translations, 2: a WP-CLI command. */
				__( 'Translations imported but not shown: %1$d. They ask for more values (placeholders) than the original gives, or have an invalid one, and would stop the page with an error; the original text is shown instead. Correct them in Strings (filter "Not shown"); list them all with: %2$s', 'devorba' ),
				$formats['total'],
				'wp devorba strings unsafe'
			);
			$lines = array_merge( $lines, self::format_rows( $formats['list'], $formats['total'] ) );
		}
		if ( $formats['fewer'] > 0 ) {
			$lines[] = sprintf(
				/* translators: 1: number of translations, 2: a WP-CLI command. */
				__( 'Translations that leave out a value (placeholder) of the original: %1$d. They are shown; check that nothing is missing: %2$s', 'devorba' ),
				$formats['fewer'],
				'wp devorba strings unsafe --fewer'
			);
			// Reports of imports made before 0.9.4 have only the number.
			if ( array() !== $formats['fewer_list'] ) {
				$lines = array_merge( $lines, self::format_rows( $formats['fewer_list'], $formats['fewer'] ) );
			}
		}
		return $lines;
	}

	/**
	 * One line per listed translation of FormatReport, then how many are not listed.
	 *
	 * @return string[]
	 */
	private static function format_rows( array $rows, int $total ): array {
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = sprintf( '  %s [%s]: %s', $row['domain'], $row['lang'], str_replace( array( "\r", "\n" ), ' ', $row['source'] ) );
		}
		if ( $total > count( $rows ) ) {
			/* translators: %d: number of translations. */
			$lines[] = '  ' . sprintf( __( '… and %d more', 'devorba' ), $total - count( $rows ) );
		}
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
	 * The settings the import set to behave as WPML (settings step, 0.9.1): adjust IDs (0.9.2), untranslated content
	 * redirected, the ACF options fallback turned off and options read per language for ACFML, the
	 * site language.
	 *
	 * @return string[]
	 */
	private static function imported_behaviour( array $steps ): array {
		$settings = isset( $steps['settings'] ) && is_array( $steps['settings'] ) ? $steps['settings'] : array();
		$lines    = array();
		if ( isset( $settings['adjust_ids'] ) && is_scalar( $settings['adjust_ids'] ) ) {
			$lines[] = self::adjust_ids_text( ! empty( $settings['adjust_ids'] ) );
		}
		if ( isset( $settings['untranslated'] ) && 'redirect' === $settings['untranslated'] ) {
			$lines[] = self::untranslated_text();
		}
		if ( ! empty( $settings['acf_options_fallback_off'] ) ) {
			$lines[] = self::acf_options_text( ! empty( $settings['acf_options_fallback_text'] ) );
		}
		if ( ! empty( $settings['acf_options_per_language'] ) ) {
			$lines[] = self::acf_options_per_language_text();
		}
		if ( isset( $settings['site_locale']['locale'] ) && is_scalar( $settings['site_locale']['locale'] ) && '' !== (string) $settings['site_locale']['locale'] ) {
			$lines[] = self::site_locale_text( (string) $settings['site_locale']['locale'], ! empty( $settings['site_locale']['installed'] ) );
		}
		if ( ! empty( $settings['stale_contents'] ) && is_scalar( $settings['stale_contents'] ) ) {
			/* translators: %d: number of translated posts and pages. */
			$lines[] = sprintf( __( 'Translated posts and pages marked "needs update" in WPML: %d. They are shown as they are, as with WPML; the mark itself is not kept, so note them in WPML first if you plan to update them.', 'devorba' ), (int) $settings['stale_contents'] );
		}
		return $lines;
	}

	/**
	 * Admin texts of WPML String Translation declared for translation (settings step, 0.9.2): a
	 * line with what was done and how to undo it, then one line per option with its strings.
	 *
	 * @return string[]
	 */
	private static function admin_texts( array $steps ): array {
		$texts = isset( $steps['settings']['admin_texts'] ) && is_array( $steps['settings']['admin_texts'] ) ? $steps['settings']['admin_texts'] : array();
		if ( array() === $texts ) {
			return array();
		}
		$lines = array(
			sprintf(
				/* translators: 1: number of options, 2: option name. */
				_n(
					'Admin texts registered in WPML String Translation are translated, as with WPML: %1$d option (its translations are the imported strings, Strings, WordPress, Site settings). They are kept in the option %2$s; to stop translating them, delete it (wp option delete %2$s).',
					'Admin texts registered in WPML String Translation are translated, as with WPML: %1$d options (their translations are the imported strings, Strings, WordPress, Site settings). They are kept in the option %2$s; to stop translating them, delete it (wp option delete %2$s).',
					count( $texts ),
					'devorba'
				),
				count( $texts ),
				\DeVorba\Config\Reader::IMPORTED_OPTION
			),
		);
		foreach ( $texts as $option => $n ) {
			$lines[] = sprintf( '  %s: %d', (string) $option, (int) $n );
		}
		return $lines;
	}

	/**
	 * WPML's "Adjust IDs for multilingual functionality", carried over on or off (report).
	 */
	public static function adjust_ids_text( bool $on ): string {
		return $on
			? __( 'Adjust IDs: on, as with WPML ("Adjust IDs for multilingual functionality"). On the site, links, query arguments, terms and ACF relationship, post object, page link and taxonomy values that name an element of another language give its translation in the current language (Settings, Advanced).', 'devorba' )
			: __( 'Adjust IDs: off, as with WPML ("Adjust IDs for multilingual functionality" was off). IDs and links in theme code keep the element they name (Settings, Advanced).', 'devorba' );
	}

	/**
	 * Untranslated content is redirected (report and dry run).
	 */
	public static function untranslated_text(): string {
		return __( 'Content that is not translated: an address in another language whose content is not translated into it is redirected (301) to the default language, as with WPML (Settings, Advanced, "Content that is not translated").', 'devorba' );
	}

	/**
	 * The ACF options fallback is off (report and dry run).
	 */
	public static function acf_options_text( bool $text_fields = false ): string {
		if ( $text_fields ) {
			return __( 'ACF options: a text field set to Translate that was never saved in a language shows the default language\'s value; the other fields without their own value stay empty, as with WPML (ACFML). Turn on "ACF options fallback" (Settings, Advanced, "Fill empty option fields from the default language") to fill every field.', 'devorba' );
		}
		return __( 'ACF options: languages without their own values stay empty, as with WPML (ACFML). Turn on "ACF options fallback" (Settings, Advanced, "Fill empty option fields from the default language") to show the default language\'s values.', 'devorba' );
	}

	/**
	 * ACF options pages read every language's own values (report).
	 */
	public static function acf_options_per_language_text(): string {
		return __( 'ACF options pages: every language has its own values, as with ACFML, also for fields set to Copy (ACFML only copies them when an options page is saved). Settings, Advanced, "ACF options pages: every language has its own values (as ACFML)".', 'devorba' );
	}

	/**
	 * The site language was (or will be) set (report and dry run).
	 */
	public static function site_locale_text( string $locale, bool $installed ): string {
		/* translators: %s: locale, e.g. ro_RO. */
		$text = sprintf( __( 'Site language set to %s (the locale of the default language, used on the login screen and in the admin, as with WPML).', 'devorba' ), $locale );
		if ( ! $installed ) {
			/* translators: %s: locale, e.g. ro_RO. */
			$text .= ' ' . sprintf( __( 'Its WordPress language pack is not installed: WordPress shows English until it is, and the next save of Settings, General empties the site language again. Install it (Dashboard, Updates, or: wp language core install %s).', 'devorba' ), $locale );
		}
		return $text;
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
	 * The hreflang links that were in the sitemap of the SEO plugin, now in the pages (settings step).
	 *
	 * @return string[]
	 */
	private static function hreflang( array $steps ): array {
		if ( empty( $steps['settings']['hreflang_from_sitemap'] ) ) {
			return array();
		}
		return array( __( 'hreflang links: under WPML they were in the sitemap of the SEO plugin, which has none without WPML. DeVorbaWP adds them to the pages instead (Settings, Advanced, hreflang); search engines read both the same way.', 'devorba' ) );
	}

	/**
	 * An active SEO plugin with a WPML integration. Computed live: the report is
	 * built when the import finishes.
	 *
	 * @return string[]
	 */
	private static function seo_plugins(): array {
		$names = SeoPlugins::to_check();
		return array() === $names ? array() : array( SeoPlugins::message( $names ) );
	}
}
