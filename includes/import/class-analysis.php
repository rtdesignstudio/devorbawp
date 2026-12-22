<?php
/**
 * Dry-run analysis of a WPML site: what the import will bring over, what it will skip and what
 * it will not import at all. Read-only.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

defined( 'ABSPATH' ) || exit;

class Analysis {

	/**
	 * WPML custom_fields_translation values => DeVorba field modes.
	 */
	const FIELD_MODES = array(
		0 => 'ignore',
		1 => 'copy',
		2 => 'translate',
		3 => 'copy_once',
	);

	/**
	 * Keys queried per IN () list.
	 */
	const CHUNK = 500;

	/**
	 * Counts of the site's WPML data:
	 * - links: [ element_type => [ lang => n ] ] (posts and terms);
	 * - orphans, orphans_by_type: links whose post or term no longer exists;
	 * - normalize_groups: groups whose original changes under V4;
	 * - strings: [ domain => n ] importable strings;
	 * - missing_domains: [ domain => n ] of those, the strings whose text domain matches no
	 *   installed plugin or theme (skipped unless --all-string-domains), most strings first;
	 * - formats: the translations that will not be shown, as sprintf() would throw (FormatReport);
	 * - slugs: [ post_type => n, taxonomy => n ] translated slugs;
	 * - field_modes: [ non_acf => [ mode => n ], acf_db => n, acf_local => n ] (the names of WPML's
	 *   custom field settings; ACF names among them take their mode from the field settings);
	 * - acf: what the acf step will do with the ACF field settings (AcfStep::preview(): active,
	 *   updated, kept, local), the counts of its report;
	 * - widgets: widget instances with a language;
	 * - admin_texts: [ option => strings ] admin texts registered in WPML String Translation
	 *   (_icl_admin_option_names) that no config file declares, declared for translation by the
	 *   import;
	 * - switcher_template: the shortcode switcher template, or null;
	 * - hidden_languages: the codes WPML hides from visitors (they stay hidden after the import);
	 * - settings: the settings the import sets to behave as WPML (SettingsStep::planned());
	 * - not_imported: [ packages, jobs, untranslated_strings, other_links ] (other_links: rows of
	 *   icl_translations that are neither posts nor terms, e.g. comments and string packages).
	 *
	 * @param bool $all_domains --all-string-domains: the strings of missing domains are imported.
	 */
	public static function run( bool $all_domains = false ): array {
		// A new analysis (or dry run) reads the active code again: it may have changed since.
		StringDomains::reset();
		$source = new Source();
		$out    = array(
			'links'             => array(),
			'orphans'           => 0,
			'orphans_by_type'   => array(),
			'normalize_groups'  => 0,
			'strings'           => array(),
			'missing_domains'   => array(),
			'formats'           => FormatReport::from_wpml( $source, $all_domains ),
			'slugs'             => array(
				'post_type' => 0,
				'taxonomy'  => 0,
			),
			'field_modes'       => self::field_modes( $source ),
			'acf'               => \DeVorba\Import\Steps\AcfStep::preview(),
			'widgets'           => count( $source->widget_languages() ),
			'admin_texts'       => Source::admin_text_counts( \DeVorba\Config\Reader::undeclared( $source->admin_text_names(), \DeVorba\Config\Reader::files_admin_texts() ) ),
			'switcher_template' => $source->switcher_template(),
			'hidden_languages'  => self::hidden_languages( $source ),
			'settings'          => \DeVorba\Import\Steps\SettingsStep::planned( $source, $source->active_languages(), $source->default_language() ),
			'not_imported'      => array(
				'packages'             => 0,
				'jobs'                 => self::jobs( $source ),
				'untranslated_strings' => 0,
				'other_links'          => 0,
			),
		);
		if ( $source->table_exists( 'translations' ) ) {
			$out['links']            = self::links( $source );
			$out['orphans_by_type']  = self::orphans( $source );
			$out['orphans']          = array_sum( $out['orphans_by_type'] );
			$out['normalize_groups'] = self::normalize_groups( $source );

			$out['not_imported']['other_links'] = self::other_links( $source );
		}
		if ( $source->table_exists( 'strings' ) && $source->table_exists( 'string_translations' ) ) {
			$out['strings']                              = self::strings( $source );
			$out['missing_domains']                      = StringDomains::sort_counts( array_intersect_key( $out['strings'], array_flip( StringDomains::missing( array_map( 'strval', array_keys( $out['strings'] ) ) ) ) ) );
			$out['slugs']                                = self::slugs( $source );
			$out['not_imported']['packages']             = self::packages( $source );
			$out['not_imported']['untranslated_strings'] = self::untranslated( $source );
		}
		return $out;
	}

	private static function links( Source $source ): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT element_type, language_code, COUNT(*) AS n FROM ' . $source->table( 'translations' ) . ' WHERE ' . Source::types_sql() . ' GROUP BY element_type, language_code ORDER BY element_type, language_code', ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['element_type'] ][ (string) $row['language_code'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Links whose element is NULL or no longer exists: [ element_type => n ].
	 */
	private static function orphans( Source $source ): array {
		global $wpdb;
		$t    = $source->table( 'translations' );
		$rows = $wpdb->get_results(
			"SELECT t.element_type, COUNT(*) AS n FROM {$t} t LEFT JOIN {$wpdb->posts} p ON p.ID = t.element_id WHERE t.element_type LIKE 'post\\_%' AND p.ID IS NULL GROUP BY t.element_type
			UNION ALL
			SELECT t.element_type, COUNT(*) AS n FROM {$t} t LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = t.element_id WHERE t.element_type LIKE 'tax\\_%' AND tt.term_taxonomy_id IS NULL GROUP BY t.element_type",
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['element_type'] ] = (int) $row['n'];
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Groups that V4 changes: not exactly one member with a NULL source, a default-language
	 * member that has a source, or a member whose source is not the original's language.
	 */
	private static function normalize_groups( Source $source ): int {
		global $wpdb;
		$t       = $source->table( 'translations' );
		$default = $wpdb->prepare( '%s', $source->default_language() );
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM (
				SELECT trid,
					SUM( source_language_code IS NULL ) AS originals,
					SUM( language_code = {$default} AND source_language_code IS NOT NULL ) AS default_with_source,
					MAX( IF( source_language_code IS NULL, language_code, NULL ) ) AS original_lang
				FROM {$t} WHERE " . Source::types_sql() . " GROUP BY trid
			) g
			WHERE g.originals <> 1 OR g.default_with_source > 0 OR EXISTS (
				SELECT 1 FROM {$t} m WHERE m.trid = g.trid AND " . Source::types_sql( 'm.element_type' ) . " AND m.source_language_code IS NOT NULL AND m.source_language_code <> g.original_lang
			)"
		);
	}

	/**
	 * Importable strings per domain (WPML context).
	 */
	private static function strings( Source $source ): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT s.context, COUNT(*) AS n FROM ' . $source->table( 'strings' ) . ' s WHERE ' . Source::importable_sql() . ' AND ' . $source->translated_sql() . ' GROUP BY s.context ORDER BY s.context', ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['context'] ] = (int) $row['n'];
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Translated post type slugs ("URL slug: {type}") and taxonomy slugs ("URL {tax} tax slug").
	 */
	private static function slugs( Source $source ): array {
		global $wpdb;
		$s     = $source->table( 'strings' );
		$where = "s.context = 'WordPress' AND " . $source->translated_sql();
		return array(
			'post_type' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$s} s WHERE {$where} AND s.name LIKE 'URL slug: %'" ),
			'taxonomy'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$s} s WHERE {$where} AND s.name LIKE 'URL % tax slug'" ),
		);
	}

	/**
	 * Codes of WPML's hidden languages (settings hidden_languages), as stored.
	 */
	private static function hidden_languages( Source $source ): array {
		$settings = $source->settings();
		$out      = array();
		foreach ( isset( $settings['hidden_languages'] ) && is_array( $settings['hidden_languages'] ) ? $settings['hidden_languages'] : array() as $code ) {
			if ( is_scalar( $code ) && '' !== (string) $code ) {
				$out[] = (string) $code;
			}
		}
		return $out;
	}

	/**
	 * Rows of icl_translations that are neither posts nor terms (comments, string packages...).
	 */
	private static function other_links( Source $source ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $source->table( 'translations' ) . ' WHERE NOT ' . Source::types_sql() );
	}

	private static function packages( Source $source ): int {
		global $wpdb;
		// ACF field group packages are imported (StringsStep).
		return (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT s.string_package_id) FROM ' . $source->table( 'strings' ) . ' s WHERE NOT ' . Source::importable_sql() );
	}

	private static function untranslated( Source $source ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $source->table( 'strings' ) . ' s WHERE ' . Source::importable_sql() . ' AND NOT ' . $source->translated_sql() );
	}

	private static function jobs( Source $source ): int {
		global $wpdb;
		return $source->table_exists( 'translate_job' ) ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $source->table( 'translate_job' ) ) : 0;
	}

	/**
	 * Field modes from translation-management.custom_fields_translation (V2/V3): keys that are
	 * not ACF fields by mode; ACF fields whose definition is in the database or local
	 * (acf-json / PHP). A key K is an ACF field when a meta _K holds a field_... key
	 * (Source::acf_field_keys(), a bounded probe).
	 */
	private static function field_modes( Source $source ): array {
		global $wpdb;
		$settings = $source->settings();
		$fields   = isset( $settings['translation-management']['custom_fields_translation'] ) && is_array( $settings['translation-management']['custom_fields_translation'] )
			? $settings['translation-management']['custom_fields_translation']
			: array();
		$out = array(
			'non_acf'   => array(),
			'acf_db'    => 0,
			'acf_local' => 0,
		);
		if ( array() === $fields ) {
			return $out;
		}
		$field_keys = $source->acf_field_keys( array_map( 'strval', array_keys( $fields ) ) );
		$in_db = array();
		foreach ( array_chunk( array_values( array_unique( $field_keys ) ), self::CHUNK ) as $chunk ) {
			$found = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_name FROM {$wpdb->posts} WHERE post_type = 'acf-field' AND post_name IN (" . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')',
					$chunk
				)
			);
			$in_db = array_merge( $in_db, array_fill_keys( $found, true ) );
		}
		foreach ( $fields as $key => $mode ) {
			$key = (string) $key;
			if ( isset( $field_keys[ $key ] ) ) {
				$out[ isset( $in_db[ $field_keys[ $key ] ] ) ? 'acf_db' : 'acf_local' ]++;
				continue;
			}
			$mode = is_scalar( $mode ) && isset( self::FIELD_MODES[ (int) $mode ] ) ? self::FIELD_MODES[ (int) $mode ] : 'ignore';
			$out['non_acf'][ $mode ] = isset( $out['non_acf'][ $mode ] ) ? $out['non_acf'][ $mode ] + 1 : 1;
		}
		ksort( $out['non_acf'] );
		return $out;
	}
}
