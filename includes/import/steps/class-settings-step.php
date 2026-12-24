<?php
/**
 * Import step "settings": WPML options become DeVorba settings, the language of classic
 * widgets is copied to the widget instances, and the admin texts of WPML String Translation
 * become admin-text declarations. Runs in one batch and only reads WPML data.
 *
 * @package DeVorba
 */

namespace DeVorba\Import\Steps;

use DeVorba\Config\Reader;
use DeVorba\Core\Languages;
use DeVorba\Core\Settings;
use DeVorba\Import\Engine;
use DeVorba\Import\SeoPlugins;
use DeVorba\Import\Source;
use DeVorba\Import\SwitcherMenus;

defined( 'ABSPATH' ) || exit;

class SettingsStep {

	/**
	 * WPML field translation modes (custom_fields_translation values).
	 */
	const FIELD_MODES = array( 'ignore', 'copy', 'translate', 'copy_once' );

	/**
	 * WPML sync option => DeVorba sync flag.
	 */
	const SYNC = array(
		'sync_page_parent'     => 'parent',
		'sync_page_template'   => 'template',
		'sync_page_ordering'   => 'menu_order',
		'sync_post_date'       => 'date',
		'sync_post_format'     => 'format',
		'sync_sticky_flag'     => 'sticky',
		'sync_comment_status'  => 'comment_status',
		'sync_post_taxonomies' => 'taxonomies',
		'sync_delete'          => 'delete',
	);

	/**
	 * Where the admin texts of WPML String Translation are kept as declarations (0.9.2).
	 */
	const ADMIN_TEXTS_OPTION = Reader::IMPORTED_OPTION;

	public static function register(): void {
		Engine::register_step( 'settings', array( __CLASS__, 'run' ) );
	}

	/**
	 * The admin texts registered in WPML String Translation (_icl_admin_option_names) become
	 * admin-text declarations of DeVorbaWP (Reader::IMPORTED_OPTION, merged into the config), so
	 * their imported translations are served (Strings\Options), also when no wpml-config.xml
	 * declares them (a theme's options registered by hand). A new import replaces them; without
	 * any, the option is removed.
	 *
	 * @return array<string,int> Strings per option (report).
	 */
	private static function admin_texts( Source $source ): array {
		$declarations = $source->admin_text_names();
		if ( array() === $declarations ) {
			delete_option( self::ADMIN_TEXTS_OPTION );
			return array();
		}
		if ( get_option( self::ADMIN_TEXTS_OPTION, null ) !== $declarations ) {
			delete_option( self::ADMIN_TEXTS_OPTION );
			add_option( self::ADMIN_TEXTS_OPTION, $declarations, '', false );
		}
		return Source::admin_text_counts( $declarations );
	}

	/**
	 * Switcher templates of WPML => compat_switcher_template (anything else becomes the list).
	 */
	const TEMPLATES = array(
		'wpml-legacy-dropdown'        => 'dropdown',
		'wpml-legacy-dropdown-click'  => 'dropdown_click',
		'wpml-legacy-horizontal-list' => 'list',
		'wpml-legacy-vertical-list'   => 'list_vertical',
	);

	/**
	 * Display options of the selector slot: link to the current language, names, flags. Options
	 * the slot does not carry take the defaults (the markup of the earlier versions).
	 *
	 * @param array $in    Settings being built.
	 * @param array $flags Source::switcher_slot_flags().
	 */
	private static function switcher_options( array $in, array $flags ): array {
		$defaults                      = Settings::defaults();
		$in['compat_switcher_current'] = $flags['display_link_for_current_lang'] ?? $defaults['compat_switcher_current'];
		$in['compat_switcher_flags']   = $flags['display_flags'] ?? $defaults['compat_switcher_flags'];
		if ( isset( $flags['display_names_in_native_lang'] ) || isset( $flags['display_names_in_current_lang'] ) ) {
			$native  = ! empty( $flags['display_names_in_native_lang'] );
			$current = ! empty( $flags['display_names_in_current_lang'] );
			$in['compat_switcher_names'] = $native ? ( $current ? 'both' : 'native' ) : ( $current ? 'current' : 'none' );
		} else {
			$in['compat_switcher_names'] = $defaults['compat_switcher_names'];
		}
		return $in;
	}

	/**
	 * Language names from WPML's icl_languages_translations (active languages only): the own names
	 * go to language_names, the others to language_display_names. Merged into the current values:
	 * WPML's names win for the languages it names, the rest is kept; nothing changes when WPML
	 * has none. Settings::sanitize() drops own names equal to the built-in native name.
	 *
	 * @param array $in     Settings being built.
	 * @param array $matrix Source::language_names_matrix(): [ display => [ code => name ] ].
	 */
	private static function language_names( array $in, array $matrix ): array {
		foreach ( $matrix as $display => $names ) {
			$display = strtolower( (string) $display );
			foreach ( $names as $code => $name ) {
				$code = strtolower( (string) $code );
				if ( $code === $display ) {
					$in['language_names'][ $code ] = $name;
				} else {
					$in['language_display_names'][ $display ][ $code ] = $name;
				}
			}
		}
		return $in;
	}

	/**
	 * The settings the import sets to behave as WPML did (0.9.1), shared by the step and the dry
	 * run (Analysis): untranslated content is redirected to the default language; with ACFML, the
	 * ACF options fallback is turned off (WPML leaves a field without a value of its own empty) and
	 * options pages read every language's own values whatever the field's Copy mode (ACFML stores
	 * and reads them per language, acf_options_per_language);
	 * and the site language (WPLANG), when empty, becomes the default language's locale (WPML
	 * forced that locale on the login screen and in the admin). site_locale is '' when WPLANG is
	 * set already or the locale is en_US (what an empty WPLANG means).
	 *
	 * @param string[] $languages Active languages after the import.
	 * @return array adjust_ids (WPML's auto_adjust_ids: 1, 0, or null when WPML has none, then the
	 *               current value is kept), untranslated, acf_options_fallback_off (0/1),
	 *               acf_options_fallback_text (0/1: ACFML completes text fields, 0.9.4),
	 *               acf_options_per_language (0/1), site_locale, site_locale_installed.
	 */
	public static function planned( Source $source, array $languages, string $default ): array {
		$language = Languages::get( $default );
		$locale   = null === $language ? '' : (string) $language['locale'];
		if ( '' !== (string) get_option( 'WPLANG', '' ) || 'en_US' === $locale ) {
			$locale = '';
		}
		$acfml = $source->uses_acfml( $languages, $default ) ? 1 : 0;
		return array(
			'adjust_ids'               => $source->auto_adjust_ids(),
			'untranslated'             => 'redirect',
			'acf_options_fallback_off' => $acfml,
			'acf_options_fallback_text' => $acfml && $source->acfml_text_fallback() ? 1 : 0,
			'acf_options_per_language' => $acfml,
			'site_locale'              => $locale,
			'site_locale_installed'    => '' !== $locale && in_array( $locale, get_available_languages(), true ),
		);
	}

	/**
	 * Set WPLANG to $locale. WordPress keeps only installed languages in WPLANG; a locale whose
	 * language pack is not installed is stored anyway (WordPress shows English until it is).
	 */
	private static function set_site_locale( string $locale ): void {
		$keep = static function ( $value, $option = '', $original = null ) use ( $locale ) {
			return $original === $locale ? $locale : $value;
		};
		add_filter( 'sanitize_option_WPLANG', $keep, 10, 3 );
		try {
			update_option( 'WPLANG', $locale );
		} finally {
			remove_filter( 'sanitize_option_WPLANG', $keep, 10 );
		}
	}

	/**
	 * Import everything in one batch.
	 *
	 * @param array $state Engine state.
	 */
	public static function run( array $state, int $batch = 0 ): array {
		$source  = new Source();
		$wpml    = $source->settings();
		$current = Settings::get();
		$in      = $current;
		$report  = array(
			'unknown_post_types' => array(),
			'unknown_taxonomies' => array(),
		);

		$languages = $source->active_languages();
		if ( $languages ) {
			$in['languages'] = $languages;
		}
		$default = $source->default_language();
		if ( '' !== $default ) {
			$in['default_language'] = $default;
		}
		if ( isset( $wpml['hidden_languages'] ) && is_array( $wpml['hidden_languages'] ) ) {
			// Active languages only; Settings::sanitize() also drops the default one.
			$in['hidden_languages'] = array_values( array_intersect( array_map( 'strval', array_filter( $wpml['hidden_languages'], 'is_scalar' ) ), $in['languages'] ) );
		}
		if ( isset( $wpml['urls']['directory_for_default_language'] ) ) {
			$in['url']['prefix_default'] = empty( $wpml['urls']['directory_for_default_language'] ) ? 0 : 1;
		}

		$in['post_types'] = self::translatable( $wpml, 'custom_posts_sync_option', 'post_type_exists', $report['unknown_post_types'], $current['post_types'] );
		$in['taxonomies'] = self::translatable( $wpml, 'taxonomies_sync_option', 'taxonomy_exists', $report['unknown_taxonomies'], $current['taxonomies'] );

		foreach ( self::SYNC as $option => $flag ) {
			if ( isset( $wpml[ $option ] ) && is_scalar( $wpml[ $option ] ) ) {
				$in['sync'][ $flag ] = empty( $wpml[ $option ] ) ? 0 : 1;
			}
		}

		$fields = self::fields( $wpml );
		if ( null !== $fields ) {
			$in['fields'] = $fields;
		}

		$slugs = self::slugs( $source, $languages, $default, $report );
		if ( null !== $slugs ) {
			$in['slugs'] = $slugs;
		}

		if ( isset( $wpml['seo']['head_langs'] ) ) {
			$in['hreflang'] = empty( $wpml['seo']['head_langs'] ) ? 0 : 1;
			if ( 0 === $in['hreflang'] && SeoPlugins::hreflang_in_sitemap() ) {
				$in['hreflang']                  = 1;
				$report['hreflang_from_sitemap'] = 1;
			}
		}
		$adjust = $source->auto_adjust_ids();
		if ( null !== $adjust ) {
			$in['adjust_ids'] = $adjust;
		}
		// WPML Media: whether new content gets per-language media copies.
		$media = $source->media_settings();
		if ( isset( $media['new_content_settings']['duplicate_media'] ) && is_scalar( $media['new_content_settings']['duplicate_media'] ) ) {
			$in['media_duplicate'] = empty( $media['new_content_settings']['duplicate_media'] ) ? 0 : 1;
		}
		$in['compat_wpml']         = 1;
		$in['compat_skip_missing'] = empty( $wpml['icl_lso_link_empty'] ) ? 1 : 0;
		$template                  = $source->switcher_template();
		if ( null !== $template ) {
			$in['compat_switcher_template'] = self::TEMPLATES[ $template ] ?? 'list';
		}
		$in = self::switcher_options( $in, $source->switcher_slot_flags() );
		$in = SwitcherMenus::settings_from_slots( $in, $source->switcher_menu_slots() );

		$in = self::language_names( $in, $source->language_names_matrix( $languages ? $languages : $current['languages'] ) );

		$planned            = self::planned( $source, $in['languages'], (string) $in['default_language'] );
		$in['untranslated'] = $planned['untranslated'];
		if ( $planned['acf_options_fallback_off'] ) {
			$in['acf_options_fallback']      = 0;
			$in['acf_options_fallback_text'] = $planned['acf_options_fallback_text'];
		}
		if ( $planned['acf_options_per_language'] ) {
			$in['acf_options_per_language'] = 1;
		}

		$saved = Settings::update( $in );
		if ( '' !== $planned['site_locale'] && $planned['site_locale'] === (string) ( Languages::get( $saved['default_language'] )['locale'] ?? '' ) ) {
			self::set_site_locale( $planned['site_locale'] );
			$report['site_locale'] = array(
				'locale'    => $planned['site_locale'],
				'installed' => $planned['site_locale_installed'],
			);
		}
		$report['untranslated'] = $saved['untranslated'];
		if ( null !== $adjust ) {
			$report['adjust_ids'] = $saved['adjust_ids'];
		}
		if ( $planned['acf_options_fallback_off'] ) {
			$report['acf_options_fallback_off']  = 1;
			$report['acf_options_fallback_text'] = $planned['acf_options_fallback_text'];
		}
		$stale = $source->stale_contents();
		if ( $stale > 0 ) {
			$report['stale_contents'] = $stale;
		}
		if ( $planned['acf_options_per_language'] ) {
			$report['acf_options_per_language'] = 1;
		}
		$widgets = self::widgets( $source );
		$texts   = self::admin_texts( $source );
		if ( array() !== $texts ) {
			$report['admin_texts'] = $texts;
		}

		$report['hidden_languages']   = $saved['hidden_languages'];
		$report['unknown_post_types'] = array_values( array_unique( $report['unknown_post_types'] ) );
		$report['unknown_taxonomies'] = array_values( array_unique( $report['unknown_taxonomies'] ) );
		sort( $report['unknown_post_types'] );
		sort( $report['unknown_taxonomies'] );
		$state['report']             = isset( $state['report'] ) && is_array( $state['report'] ) ? $state['report'] : array();
		$state['report']['settings'] = $report;

		$slug_count = 0;
		foreach ( $saved['slugs'] as $map ) {
			foreach ( $map as $langs ) {
				$slug_count += count( $langs );
			}
		}
		$state = Engine::log(
			$state,
			sprintf(
				/* translators: 1: languages, 2: post types, 3: taxonomies, 4: custom fields, 5: slugs, 6: widgets, 7: unknown types. */
				__( 'Settings imported: %1$d languages, %2$d post types, %3$d taxonomies, %4$d custom fields, %5$d slugs, %6$d widget instances; %7$d unknown types skipped.', 'devorba' ),
				count( $saved['languages'] ),
				count( $saved['post_types'] ),
				count( $saved['taxonomies'] ),
				count( $saved['fields'] ),
				$slug_count,
				$widgets,
				count( $report['unknown_post_types'] ) + count( $report['unknown_taxonomies'] )
			)
		);
		if ( $source->settings_recounted() ) {
			$state = Engine::log( $state, __( 'WPML settings (icl_sitepress_settings) were read only after repairing their string lengths (the database copy was changed in another character set). Check the imported settings (Settings) against WPML\'s.', 'devorba' ) );
		}
		if ( $source->settings_unreadable() ) {
			$state = Engine::log( $state, __( 'WPML settings (icl_sitepress_settings) could not be read: the languages come from WPML\'s tables, but its other settings (adjust IDs, synchronization, field modes, slugs) were not imported. Check the database copy (its character set) and run the import again.', 'devorba' ) );
		}
		$state['step_complete'] = true;
		return $state;
	}

	/**
	 * Flags of the translatable post types or taxonomies: the current ones with WPML's overlaid (0 stays 0, 1 and 2 become 1; post and page never 0). Names that
	 * are not registered are collected in $unknown and left out.
	 *
	 * @param callable $exists  post_type_exists or taxonomy_exists.
	 * @param array    $unknown Collected unknown names.
	 * @param array    $keep    Current flags (base of the result).
	 */
	private static function translatable( array $wpml, string $option, callable $exists, array &$unknown, array $keep ): array {
		if ( ! isset( $wpml[ $option ] ) || ! is_array( $wpml[ $option ] ) ) {
			return $keep;
		}
		// WPML lists only custom types (post, page, categories... are implicit): overlay its values on the current ones.
		$out = $keep;
		foreach ( $wpml[ $option ] as $name => $mode ) {
			$name = (string) $name;
			if ( ! $exists( $name ) ) {
				$unknown[] = $name;
				continue;
			}
			// WPML always translates posts and pages.
			$out[ $name ] = ( empty( $mode ) && ! in_array( $name, array( 'post', 'page' ), true ) ) ? 0 : 1;
		}
		return $out;
	}

	/**
	 * Global field modes for the keys that are not ACF fields (V2); null when WPML has none.
	 */
	private static function fields( array $wpml ): ?array {
		if ( ! isset( $wpml['translation-management']['custom_fields_translation'] ) || ! is_array( $wpml['translation-management']['custom_fields_translation'] ) ) {
			return null;
		}
		$modes = $wpml['translation-management']['custom_fields_translation'];
		$acf   = ( new Source() )->acf_field_keys( array_map( 'strval', array_keys( $modes ) ) );
		$out   = array();
		foreach ( $modes as $key => $mode ) {
			$key = (string) $key;
			if ( isset( $acf[ $key ] ) || ! is_scalar( $mode ) || ! isset( self::FIELD_MODES[ (int) $mode ] ) ) {
				continue;
			}
			$out[ $key ] = self::FIELD_MODES[ (int) $mode ];
		}
		return $out;
	}

	/**
	 * Translated URL slugs from the strings of context WordPress: [ post_type|taxonomy => [ type => [ lang => slug ] ] ].
	 * Only complete, non-empty translations in non-default imported languages, for registered
	 * types that have a rewrite, and different from the original slug. Null when there are none.
	 *
	 * @param string[] $languages Imported languages.
	 * @param array    $report    Report data (unknown types are added).
	 */
	private static function slugs( Source $source, array $languages, string $default, array &$report ): ?array {
		global $wpdb;
		if ( ! $source->table_exists( 'strings' ) || ! $source->table_exists( 'string_translations' ) ) {
			return null;
		}
		$rows = $wpdb->get_results(
			'SELECT s.id, s.name, s.value FROM ' . $source->table( 'strings' ) . " s WHERE s.context = 'WordPress' AND ( s.name LIKE 'URL slug: %' OR s.name LIKE 'URL % tax slug' ) AND " . $source->translated_sql() . ' ORDER BY s.id',
			ARRAY_A
		);
		if ( ! $rows ) {
			return null;
		}
		$ids   = array_map( 'intval', array_column( $rows, 'id' ) );
		$trans = $wpdb->get_results(
			'SELECT st.string_id, st.language, st.value FROM ' . $source->table( 'string_translations' ) . ' st JOIN ' . $source->table( 'strings' ) . ' s ON s.id = st.string_id WHERE st.string_id IN (' . implode( ',', $ids ) . ') AND ' . Source::usable_status_sql( 'st' ) . " AND st.value IS NOT NULL AND st.value <> '' AND " . Source::other_language_sql( 's', 'st' ) . ' ORDER BY st.id',
			ARRAY_A
		);
		$by_id = array();
		foreach ( $trans as $t ) {
			$by_id[ (int) $t['string_id'] ][ (string) $t['language'] ] = (string) $t['value'];
		}
		$out = array(
			'post_type' => array(),
			'taxonomy'  => array(),
		);
		foreach ( $rows as $row ) {
			$name = (string) $row['name'];
			if ( 0 === strpos( $name, 'URL slug: ' ) ) {
				$group = 'post_type';
				$type  = substr( $name, strlen( 'URL slug: ' ) );
				$obj   = post_type_exists( $type ) ? get_post_type_object( $type ) : null;
			} elseif ( preg_match( '/^URL (.+) tax slug$/', $name, $m ) ) {
				$group = 'taxonomy';
				$type  = $m[1];
				$obj   = taxonomy_exists( $type ) ? get_taxonomy( $type ) : null;
			} else {
				continue;
			}
			if ( null === $obj ) {
				$report[ 'post_type' === $group ? 'unknown_post_types' : 'unknown_taxonomies' ][] = $type;
				continue;
			}
			if ( empty( $obj->rewrite ) ) {
				continue;
			}
			$original = is_array( $obj->rewrite ) && ! empty( $obj->rewrite['slug'] ) ? (string) $obj->rewrite['slug'] : $type;
			foreach ( isset( $by_id[ (int) $row['id'] ] ) ? $by_id[ (int) $row['id'] ] : array() as $lang => $slug ) {
				if ( $lang === $default || ! in_array( $lang, $languages, true ) || null === Languages::get( $lang ) || $slug === $original || $slug === (string) $row['value'] ) {
					continue;
				}
				$out[ $group ][ $type ][ $lang ] = $slug;
			}
		}
		return $out;
	}

	/**
	 * Copy the WPML language of widget instances to devorba_lang ('all' becomes ''). Legacy
	 * widget_*_icl copies and the options of WPML's own widgets (widget_icl_*) are left alone;
	 * the WPML key stays in the instance.
	 *
	 * @return int Instances updated.
	 */
	private static function widgets( Source $source ): int {
		$by_option = array();
		foreach ( $source->widget_languages() as $item ) {
			if ( preg_match( '/_icl$|^widget_icl_/', $item['option'] ) ) {
				continue;
			}
			$lang = 'all' === $item['lang'] ? '' : $item['lang'];
			if ( '' !== $lang && null === Languages::get( $lang ) ) {
				continue;
			}
			$by_option[ $item['option'] ][ $item['number'] ] = $lang;
		}
		$count = 0;
		foreach ( $by_option as $option => $langs ) {
			$value = get_option( $option );
			if ( ! is_array( $value ) ) {
				continue;
			}
			$changed = false;
			foreach ( $langs as $number => $lang ) {
				if ( ! isset( $value[ $number ] ) || ! is_array( $value[ $number ] ) ) {
					continue;
				}
				$count++;
				if ( ! isset( $value[ $number ]['devorba_lang'] ) || $value[ $number ]['devorba_lang'] !== $lang ) {
					$value[ $number ]['devorba_lang'] = $lang;
					$changed                          = true;
				}
			}
			if ( $changed ) {
				update_option( $option, $value );
			}
		}
		return $count;
	}
}
