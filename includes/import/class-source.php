<?php
/**
 * Read-only access to the data WPML leaves in the database: the icl_* tables and the
 * icl_sitepress_* / wpml_language_switcher options. Nothing here writes.
 *
 * Options are read straight from the options table and unserialized without classes:
 * wpml_language_switcher holds serialized objects of WPML classes and must never be
 * instantiated (WPML is inactive, and the data comes from a site we do not control).
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

defined( 'ABSPATH' ) || exit;

class Source {

	/**
	 * icl_string_translations.status of a complete translation.
	 */
	const STATUS_COMPLETE = 10;

	/**
	 * Tables the importer reads.
	 */
	const TABLES = array( 'translations', 'languages', 'strings', 'string_translations' );

	/**
	 * Names probed per query by acf_field_keys() (one LIMIT 1 subquery each, joined with UNION ALL).
	 */
	const PROBE_CHUNK = 100;

	/**
	 * Memo of table existence: name => bool.
	 *
	 * @var array
	 */
	private $exists = array();

	/**
	 * Full name of an icl_* table.
	 */
	public function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'icl_' . $name;
	}

	public function table_exists( string $name ): bool {
		global $wpdb;
		if ( ! isset( $this->exists[ $name ] ) ) {
			$table                 = $this->table( $name );
			$this->exists[ $name ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		return $this->exists[ $name ];
	}

	/**
	 * The importer's tables that are missing.
	 *
	 * @return string[] full table names.
	 */
	public function missing_tables(): array {
		$missing = array();
		foreach ( self::TABLES as $name ) {
			if ( ! $this->table_exists( $name ) ) {
				$missing[] = $this->table( $name );
			}
		}
		return $missing;
	}

	/**
	 * Raw stored value of an option (null when absent), bypassing the option filters and caches.
	 */
	public function raw_option( string $name ): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return null === $value ? null : (string) $value;
	}

	/**
	 * Unserialize a stored value without allowing any class; non-serialized values are returned as is.
	 *
	 * @return mixed
	 */
	public static function unserialize( ?string $raw ) {
		if ( null === $raw ) {
			return null;
		}
		if ( ! is_serialized( $raw ) ) {
			return $raw;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- no classes allowed.
		$value = @unserialize( trim( $raw ), array( 'allowed_classes' => false ) );
		return false === $value && 'b:0;' !== trim( $raw ) ? null : $value;
	}

	/**
	 * True when the site holds WPML data: its settings, or rows in icl_translations.
	 */
	public function has_wpml_data(): bool {
		return array() !== $this->settings() || $this->translations_count() > 0;
	}

	/**
	 * WPML version (icl_sitepress_version), or null when unknown.
	 */
	public function version(): ?string {
		$value = self::unserialize( $this->raw_option( 'icl_sitepress_version' ) );
		$value = is_string( $value ) ? trim( $value ) : '';
		return preg_match( '/^\d+(\.\d+)*/', $value ) ? $value : null;
	}

	/**
	 * icl_sitepress_settings, unserialized.
	 */
	public function settings(): array {
		$value = self::unserialize( $this->raw_option( 'icl_sitepress_settings' ) );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * The WPML Media settings (_wpml_media option), or an empty array.
	 */
	public function media_settings(): array {
		$value = self::unserialize( $this->raw_option( '_wpml_media' ) );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Codes of the active WPML languages, in WPML order (languages_order, then the rest).
	 *
	 * @return string[]
	 */
	public function active_languages(): array {
		global $wpdb;
		$settings = $this->settings();
		if ( $this->table_exists( 'languages' ) ) {
			$active = $wpdb->get_col( 'SELECT code FROM ' . $this->table( 'languages' ) . ' WHERE active = 1 ORDER BY id' );
		} else {
			$active = isset( $settings['active_languages'] ) && is_array( $settings['active_languages'] ) ? $settings['active_languages'] : array();
		}
		$active = array_values( array_unique( array_map( 'strval', $active ) ) );
		$order  = isset( $settings['languages_order'] ) && is_array( $settings['languages_order'] ) ? array_map( 'strval', $settings['languages_order'] ) : array();
		$out    = array_values( array_intersect( $order, $active ) );
		foreach ( $active as $code ) {
			if ( ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	public function default_language(): string {
		$settings = $this->settings();
		return isset( $settings['default_language'] ) && is_scalar( $settings['default_language'] ) ? (string) $settings['default_language'] : '';
	}

	/**
	 * ACF field keys of custom field names (V2): [ name => field key ] for each name K that has
	 * a meta _K holding a field_... key. One indexed probe per name (meta_key lookup, first match
	 * only, as ACF writes the same field key for every post), so the cost does not grow with the
	 * size of postmeta: cheap enough for a web request.
	 *
	 * @param string[] $names
	 */
	public function acf_field_keys( array $names ): array {
		global $wpdb;
		$out  = array();
		$like = $wpdb->esc_like( 'field_' ) . '%';
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $names ) ) ), self::PROBE_CHUNK ) as $chunk ) {
			$parts = array();
			$args  = array();
			foreach ( $chunk as $name ) {
				$parts[] = "(SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s AND CHAR_LENGTH(meta_value) > 6 LIMIT 1)";
				$args[]  = '_' . $name;
				$args[]  = $like;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', $parts ), $args ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) {
				throw new \RuntimeException( $wpdb->last_error );
			}
			foreach ( (array) $rows as $row ) {
				$out[ substr( (string) $row['meta_key'], 1 ) ] = (string) $row['meta_value'];
			}
		}
		return $out;
	}

	/**
	 * SQL condition for the element types the importer handles (posts and terms).
	 */
	public static function types_sql( string $column = 'element_type' ): string {
		return "( {$column} LIKE 'post\\_%' OR {$column} LIKE 'tax\\_%' )";
	}

	/**
	 * Links the importer reads (posts and terms); with $upto > 0, only those up to that
	 * translation_id (the progress of the translations step).
	 */
	public function translations_count( int $upto = 0 ): int {
		global $wpdb;
		if ( ! $this->table_exists( 'translations' ) ) {
			return 0;
		}
		$range = $upto > 0 ? $wpdb->prepare( ' AND translation_id <= %d', $upto ) : '';
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->table( 'translations' ) . ' WHERE ' . self::types_sql() . $range );
	}

	/**
	 * Next rows of icl_translations (posts and terms) after $after_id, ordered by translation_id.
	 */
	public function translations_batch( int $after_id, int $limit ): array {
		global $wpdb;
		if ( ! $this->table_exists( 'translations' ) ) {
			return array();
		}
		// Integers only: the LIKE patterns of types_sql() stay out of prepare().
		return $wpdb->get_results(
			'SELECT translation_id, element_type, element_id, trid, language_code, source_language_code FROM ' . $this->table( 'translations' )
			. ' WHERE translation_id > ' . (int) $after_id . ' AND ' . self::types_sql() . ' ORDER BY translation_id LIMIT ' . max( 1, (int) $limit ),
			ARRAY_A
		);
	}

	/**
	 * Element types of the given trids (posts and terms only): [ trid => [ element_type => [ n, first ] ] ],
	 * where n is the number of rows and first the lowest translation_id of that type.
	 *
	 * @param int[] $trids
	 */
	public function trid_types( array $trids ): array {
		global $wpdb;
		$trids = array_values( array_unique( array_map( 'intval', $trids ) ) );
		if ( array() === $trids || ! $this->table_exists( 'translations' ) ) {
			return array();
		}
		$out = array();
		foreach ( array_chunk( $trids, 500 ) as $chunk ) {
			$rows = $wpdb->get_results(
				'SELECT trid, element_type, COUNT(*) AS n, MIN(translation_id) AS first FROM ' . $this->table( 'translations' )
				. ' WHERE trid IN (' . implode( ',', $chunk ) . ') AND ' . self::types_sql() . ' GROUP BY trid, element_type',
				ARRAY_A
			);
			if ( '' !== $wpdb->last_error ) {
				throw new \RuntimeException( $wpdb->last_error );
			}
			foreach ( (array) $rows as $row ) {
				$out[ (int) $row['trid'] ][ (string) $row['element_type'] ] = array( (int) $row['n'], (int) $row['first'] );
			}
		}
		return $out;
	}

	/**
	 * SQL condition: string $alias has at least one complete, non-empty translation.
	 */
	public function translated_sql( string $alias = 's' ): string {
		return 'EXISTS ( SELECT 1 FROM ' . $this->table( 'string_translations' ) . " st WHERE st.string_id = {$alias}.id AND st.status = " . self::STATUS_COMPLETE . " AND st.value IS NOT NULL AND st.value <> '' )";
	}

	/**
	 * SQL condition: string $alias is not part of a package (Gutenberg, page builders...).
	 */
	public static function no_package_sql( string $alias = 's' ): string {
		return "( {$alias}.string_package_id IS NULL OR {$alias}.string_package_id = 0 )";
	}

	/**
	 * Strings the importer reads: outside packages, with a complete, non-empty translation; with
	 * $upto > 0, only those up to that id (the progress of the strings step).
	 */
	public function strings_count( int $upto = 0 ): int {
		global $wpdb;
		if ( ! $this->table_exists( 'strings' ) || ! $this->table_exists( 'string_translations' ) ) {
			return 0;
		}
		$range = $upto > 0 ? $wpdb->prepare( ' AND s.id <= %d', $upto ) : '';
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->table( 'strings' ) . ' s WHERE ' . self::no_package_sql() . ' AND ' . $this->translated_sql() . $range );
	}

	/**
	 * Strings that belong to a package and have a complete, non-empty translation (not imported).
	 */
	public function package_strings_count(): int {
		global $wpdb;
		if ( ! $this->table_exists( 'strings' ) || ! $this->table_exists( 'string_translations' ) ) {
			return 0;
		}
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->table( 'strings' ) . ' s WHERE NOT ' . self::no_package_sql() . ' AND ' . $this->translated_sql() );
	}

	/**
	 * Next strings after $after_id that are outside packages and have at least one complete,
	 * non-empty translation, each with 'translations' => [ lang => value ] (complete ones only).
	 */
	public function strings_batch( int $after_id, int $limit ): array {
		global $wpdb;
		if ( ! $this->table_exists( 'strings' ) || ! $this->table_exists( 'string_translations' ) ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.id, s.language, s.context, s.name, s.value, s.gettext_context FROM ' . $this->table( 'strings' ) . ' s'
				. ' WHERE s.id > %d AND ' . self::no_package_sql() . ' AND ' . $this->translated_sql() . ' ORDER BY s.id LIMIT %d',
				$after_id,
				max( 1, $limit )
			),
			ARRAY_A
		);
		if ( ! $rows ) {
			return array();
		}
		$ids   = array_map( 'intval', array_column( $rows, 'id' ) );
		$trans = $wpdb->get_results(
			'SELECT string_id, language, value FROM ' . $this->table( 'string_translations' )
			. ' WHERE string_id IN (' . implode( ',', $ids ) . ') AND status = ' . self::STATUS_COMPLETE . " AND value IS NOT NULL AND value <> '' ORDER BY id",
			ARRAY_A
		);
		$by_id = array();
		foreach ( $trans as $t ) {
			$by_id[ (int) $t['string_id'] ][ (string) $t['language'] ] = (string) $t['value'];
		}
		foreach ( $rows as &$row ) {
			$row['translations'] = isset( $by_id[ (int) $row['id'] ] ) ? $by_id[ (int) $row['id'] ] : array();
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Serialized text of the shortcode_actions slot of the language switcher option, from its key to
	 * the end of its properties: the slot's protected_properties marker, or else the next object (the
	 * next slot) or the next slot_slug, whichever comes first. Null when there is no such slot.
	 */
	private function switcher_slot_chunk(): ?string {
		$raw = $this->raw_option( 'wpml_language_switcher' );
		$pos = null === $raw ? false : strpos( $raw, '"shortcode_actions"' );
		if ( false === $pos ) {
			return null;
		}
		$ends = array( strlen( $raw ) );
		$own  = strpos( $raw, ':{', $pos ); // Start of the slot's own object.
		$from = false === $own ? $pos + 1 : $own + 2;
		$end  = strpos( $raw, 'protected_properties', $from );
		if ( false !== $end ) {
			$ends[] = $end;
		}
		if ( preg_match( '/;O:\d+:"/', $raw, $m, PREG_OFFSET_CAPTURE, $from ) ) {
			$ends[] = $m[0][1];
		}
		$slug = strpos( $raw, '"slot_slug"', $from );
		if ( false !== $slug ) {
			$next = strpos( $raw, '"slot_slug"', $slug + 1 );
			if ( false !== $next ) {
				$ends[] = $next;
			}
		}
		return substr( $raw, $pos, min( $ends ) - $pos );
	}

	/**
	 * Template of the shortcode_actions slot of the language switcher (for example
	 * wpml-legacy-dropdown), read from the serialized text without unserializing it.
	 */
	public function switcher_template(): ?string {
		$chunk = $this->switcher_slot_chunk();
		if ( null === $chunk || ! preg_match( '/"template";s:(\d+):"/', $chunk, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$length   = (int) $m[1][0];
		$start    = $m[0][1] + strlen( $m[0][0] );
		$template = substr( $chunk, $start, $length );
		if ( strlen( $template ) !== $length || '"' !== substr( $chunk, $start + $length, 1 ) ) {
			return null;
		}
		return preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $template ) ? $template : null;
	}

	/**
	 * Display options of the shortcode_actions slot of the language switcher: [ flag => 0|1 ] for
	 * display_link_for_current_lang, display_names_in_native_lang, display_names_in_current_lang and
	 * display_flags. Read from the serialized text without unserializing it (the slot is an object of
	 * a WPML class); options that cannot be read are left out.
	 */
	public function switcher_slot_flags(): array {
		$chunk = $this->switcher_slot_chunk();
		if ( null === $chunk ) {
			return array();
		}
		$out = array();
		foreach ( array( 'display_link_for_current_lang', 'display_names_in_native_lang', 'display_names_in_current_lang', 'display_flags' ) as $flag ) {
			if ( preg_match( '/s:' . strlen( $flag ) . ':"' . $flag . '";(?:i:(-?\d+)|b:([01])|s:\d+:"(\d*)");/', $chunk, $m ) ) {
				$value        = isset( $m[3] ) ? $m[3] : ( isset( $m[2] ) && '' !== $m[2] ? $m[2] : $m[1] );
				$out[ $flag ] = (int) $value ? 1 : 0;
			}
		}
		return $out;
	}

	/**
	 * Names of the given languages in each of the given languages, from icl_languages_translations:
	 * [ display code => [ code => name ] ], the language's own name included (display = code). Empty
	 * when the table is missing.
	 *
	 * @param string[] $codes
	 */
	public function language_names_matrix( array $codes ): array {
		global $wpdb;
		$codes = array_values( array_filter( array_map( 'strval', $codes ), static function ( $code ) {
			return 1 === preg_match( '/^[A-Za-z0-9_-]{1,7}$/', $code );
		} ) );
		if ( array() === $codes || ! $this->table_exists( 'languages_translations' ) ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT language_code, display_language_code, name FROM ' . $this->table( 'languages_translations' ) . " WHERE language_code IN ({$in}) AND display_language_code IN ({$in}) ORDER BY id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is ours, placeholders built above.
				array_merge( $codes, $codes )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['display_language_code'] ][ (string) $row['language_code'] ] = (string) $row['name'];
		}
		return $out;
	}

	/**
	 * Widget instances that carry a WPML language: [ [ option, number, lang ], ... ].
	 * lang is a language code or 'all'.
	 */
	public function widget_languages(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s ORDER BY option_name",
				$wpdb->esc_like( 'widget_' ) . '%',
				'%' . $wpdb->esc_like( '"wpml_language"' ) . '%'
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$value = self::unserialize( (string) $row['option_value'] );
			if ( ! is_array( $value ) ) {
				continue;
			}
			foreach ( $value as $number => $instance ) {
				if ( is_int( $number ) && is_array( $instance ) && isset( $instance['wpml_language'] ) && is_scalar( $instance['wpml_language'] ) && '' !== (string) $instance['wpml_language'] ) {
					$out[] = array(
						'option' => (string) $row['option_name'],
						'number' => $number,
						'lang'   => (string) $instance['wpml_language'],
					);
				}
			}
		}
		return $out;
	}
}
