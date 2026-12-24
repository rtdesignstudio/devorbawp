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
	 * icl_string_translations.status of a translation whose original changed since ("needs
	 * update"). WPML still shows it, so the importer takes it as translated (0.9.2).
	 */
	const STATUS_NEEDS_UPDATE = 3;

	/**
	 * Context prefix of the strings of ACFML's field group packages (labels, choices...), the only
	 * package strings the importer reads.
	 */
	const ACF_FIELD_GROUP_PREFIX = 'acf-field-group-';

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
	 * Options already read by read_option(): name => [ value, stored ].
	 *
	 * @var array<string,array>
	 */
	private $options = array();

	/**
	 * Options read only after recount_lengths(): name => true.
	 *
	 * @var array<string,bool>
	 */
	private $recounted = array();

	/**
	 * A serialized option of WPML, unserialized; null when absent or unreadable.
	 *
	 * The value is read as stored, whatever the connection charset: over a connection that is not
	 * utf8mb4 (DB_CHARSET latin1, or empty with a latin1 server default) every letter outside that
	 * charset comes back as "?", the serialized string lengths no longer match and unserialize()
	 * fails. WPML settings often hold such letters (custom field names with diacritics), so the
	 * stored bytes are read again (HEX()) when the first read does not unserialize. A value whose
	 * string lengths were broken in the database itself (a dump or search-replace in the wrong
	 * charset) is read after recounting them.
	 *
	 * @return mixed
	 */
	private function read_option( string $name ) {
		global $wpdb;
		if ( isset( $this->options[ $name ] ) ) {
			return $this->options[ $name ][0];
		}
		$raw   = $this->raw_option( $name );
		$value = self::unserialize( $raw );
		if ( null === $value && null !== $raw ) {
			$hex   = $wpdb->get_var( $wpdb->prepare( "SELECT HEX(option_value) FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
			$bytes = is_string( $hex ) && '' !== $hex ? (string) hex2bin( $hex ) : $raw;
			$value = self::unserialize( $bytes );
			if ( null === $value ) {
				$value = self::unserialize( self::recount_lengths( $bytes ) );
				if ( null !== $value ) {
					$this->recounted[ $name ] = true;
				}
			}
		}
		$this->options[ $name ] = array( $value, null !== $raw );
		return $value;
	}

	/**
	 * A serialized string with the length of every string recounted (s:N:"...";).
	 */
	public static function recount_lengths( string $raw ): string {
		$out = preg_replace_callback(
			'/s:\d+:"(.*?)";(?=[sibdaON]:|N;|}|$)/s',
			static function ( array $m ): string {
				return 's:' . strlen( $m[1] ) . ':"' . $m[1] . '";';
			},
			$raw
		);
		return is_string( $out ) ? $out : $raw;
	}

	/**
	 * Whether icl_sitepress_settings could be read only after recounting its string lengths: a
	 * string holding `";s:` (or similar) may then have been cut short, so the import says so.
	 */
	public function settings_recounted(): bool {
		$this->read_option( 'icl_sitepress_settings' );
		return ! empty( $this->recounted['icl_sitepress_settings'] );
	}

	/**
	 * Whether icl_sitepress_settings is stored but could not be read (then settings() is empty).
	 */
	public function settings_unreadable(): bool {
		$value = $this->read_option( 'icl_sitepress_settings' );
		return $this->options['icl_sitepress_settings'][1] && ! is_array( $value );
	}

	/**
	 * icl_sitepress_settings, unserialized.
	 */
	public function settings(): array {
		$value = $this->read_option( 'icl_sitepress_settings' );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * WPML's "Adjust IDs for multilingual functionality" (auto_adjust_ids in icl_sitepress_settings):
	 * 1 or 0, or null when WPML has no value. Every scalar form WPML or a migration tool may have
	 * stored is read: integers, booleans, "1"/"0", "true"/"false", "on"/"off", "yes"/"no"; an empty
	 * string is off. Anything else (an array, an unknown word) counts as no value.
	 */
	public function auto_adjust_ids(): ?int {
		$settings = $this->settings();
		if ( ! array_key_exists( 'auto_adjust_ids', $settings ) ) {
			return null;
		}
		$value = $settings['auto_adjust_ids'];
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return empty( $value ) ? 0 : 1;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = strtolower( trim( $value ) );
		if ( in_array( $value, array( '1', 'true', 'on', 'yes' ), true ) ) {
			return 1;
		}
		if ( in_array( $value, array( '', '0', 'false', 'off', 'no' ), true ) ) {
			return 0;
		}
		return is_numeric( $value ) ? ( 0.0 === (float) $value ? 0 : 1 ) : null;
	}

	/**
	 * The admin texts registered in WPML String Translation (_icl_admin_option_names: option =>
	 * nested keys), as admin-text declarations (Reader::declarations()); empty when none.
	 *
	 * WPML marks a key registered by hand with 1 and one it took from a config file with false,
	 * also for plugins that are not installed any more. The config files of the active plugins and
	 * themes are read anyway, but WPML also has some of its own that the site does not have: a
	 * false key is declared only when it has a translation to show.
	 */
	public function admin_text_names(): array {
		$value = $this->read_option( '_icl_admin_option_names' );
		if ( ! is_array( $value ) ) {
			return array();
		}
		$translated = null;
		return \DeVorba\Config\Reader::declarations(
			$value,
			function ( string $option, array $path ) use ( &$translated ): bool {
				if ( null === $translated ) {
					$translated = $this->translated_admin_texts();
				}
				$name = \DeVorba\Strings\Options::leaf_name( $option, $path );
				if ( false === strpos( $name, '*' ) ) {
					return isset( $translated[ $option ][ $name ] );
				}
				// `*` in the option name or in a key: the names carry the option they belong to.
				$pattern = '/^' . str_replace( '\*', '.*', preg_quote( $name, '/' ) ) . '$/s';
				foreach ( $translated as $names ) {
					if ( array() !== preg_grep( $pattern, array_map( 'strval', array_keys( $names ) ) ) ) {
						return true;
					}
				}
				return false;
			}
		);
	}

	/**
	 * Names of the admin texts with a translation the importer reads: [ option => [ name => true ] ].
	 */
	private function translated_admin_texts(): array {
		global $wpdb;
		if ( ! $this->table_exists( 'strings' ) || ! $this->table_exists( 'string_translations' ) ) {
			return array();
		}
		$prefix = \DeVorba\Strings\Sources::ADMIN_TEXTS_PREFIX;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT s.context, s.name FROM ' . $this->table( 'strings' ) . ' s WHERE s.context LIKE %s AND ' . self::importable_sql() . ' AND ' . $this->translated_sql(), $wpdb->esc_like( $prefix ) . '%' ), ARRAY_A );
		$out    = array();
		foreach ( (array) $rows as $row ) {
			$out[ substr( (string) $row['context'], strlen( $prefix ) ) ][ (string) $row['name'] ] = true;
		}
		return $out;
	}

	/**
	 * Number of strings (leaves) of each option of admin-text declarations.
	 *
	 * @param array $declarations option => declaration.
	 * @return array<string,int>
	 */
	public static function admin_text_counts( array $declarations ): array {
		$count = static function ( $declaration ) use ( &$count ): int {
			if ( ! is_array( $declaration ) ) {
				return 1;
			}
			$n = 0;
			foreach ( $declaration as $child ) {
				$n += $count( $child );
			}
			return $n;
		};
		$out = array();
		foreach ( $declarations as $option => $declaration ) {
			$out[ (string) $option ] = $count( $declaration );
		}
		return $out;
	}

	/**
	 * The WPML Media settings (_wpml_media option), or an empty array.
	 */
	public function media_settings(): array {
		$value = $this->read_option( '_wpml_media' );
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

	/**
	 * Codes of the active WPML languages that have a directory in their URLs (language_negotiation_type
	 * 1): all but the default one, unless it has a directory too. Empty for the other URL formats.
	 *
	 * @return string[]
	 */
	public function directory_languages(): array {
		$settings = $this->settings();
		if ( ! isset( $settings['language_negotiation_type'] ) || 1 !== (int) $settings['language_negotiation_type'] ) {
			return array();
		}
		$default = $this->default_language();
		$out     = array();
		foreach ( $this->active_languages() as $code ) {
			if ( $code !== $default || ! empty( $settings['urls']['directory_for_default_language'] ) ) {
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
	 * Whether the site translated ACF options with ACFML (0.9.1), in this order: the ACFML plugin is
	 * installed (active or not); an option of ACFML itself exists (acfml_*); or an options value is
	 * stored for a non-default language as a copy of a default-language field: the reference row
	 * _options_{lang}_{name} holds the same field key as _options_{name}. A plain options field whose
	 * name starts with a language code (en_title: options_en_title) has its own key, so it does not
	 * count. WPML then shows an option field empty in a language without its own value.
	 *
	 * @param string[] $languages Active languages.
	 */
	public function uses_acfml( array $languages, string $default ): bool {
		global $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( (array) get_plugins() ) as $file ) {
			if ( 0 === strpos( (string) $file, 'acfml/' ) ) {
				return true;
			}
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $wpdb->esc_like( 'acfml_' ) . '%' ) ) ) {
			return true;
		}
		foreach ( $languages as $lang ) {
			$lang = (string) $lang;
			if ( '' === $lang || $lang === $default ) {
				continue;
			}
			$prefix = '_options_' . $lang . '_';
			$found  = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM {$wpdb->options} l JOIN {$wpdb->options} d ON d.option_name = CONCAT( '_options_', SUBSTRING( l.option_name, %d ) ) AND d.option_value = l.option_value"
					. ' WHERE l.option_name LIKE %s AND l.option_value LIKE %s LIMIT 1',
					strlen( $prefix ) + 1,
					$wpdb->esc_like( $prefix ) . '%',
					$wpdb->esc_like( 'field_' ) . '%'
				)
			);
			if ( $found ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the ACFML of this site (its files, active or not) shows the default language's value
	 * of a text option field set to Translate that has none in the current language: only versions
	 * with this module do.
	 */
	public function acfml_text_fallback(): bool {
		/**
		 * Filters whether ACFML completes text option fields from the default language.
		 *
		 * @param bool $has Whether the module is among the files of ACFML.
		 */
		return (bool) apply_filters( 'devorba/import/acfml_text_fallback', is_file( WP_PLUGIN_DIR . '/acfml/classes/Options/DefaultLanguageFallbackHooks.php' ) );
	}

	/**
	 * Translated posts, pages and other content marked "needs update" in WPML.
	 */
	public function stale_contents(): int {
		global $wpdb;
		if ( ! $this->table_exists( 'translations' ) || ! $this->table_exists( 'translation_status' ) ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			'SELECT COUNT(DISTINCT t.translation_id) FROM ' . $this->table( 'translation_status' ) . ' s INNER JOIN ' . $this->table( 'translations' ) . ' t ON t.translation_id = s.translation_id'
			. " INNER JOIN {$wpdb->posts} p ON p.ID = t.element_id WHERE s.needs_update = 1 AND t.element_type LIKE 'post\\_%'"
		);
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
	 * SQL condition: string $alias has at least one usable (complete or needing an update),
	 * non-empty translation into another language than its own.
	 */
	public function translated_sql( string $alias = 's' ): string {
		return 'EXISTS ( SELECT 1 FROM ' . $this->table( 'string_translations' ) . " st WHERE st.string_id = {$alias}.id AND " . self::usable_status_sql( 'st' ) . " AND st.value IS NOT NULL AND st.value <> '' AND " . self::other_language_sql( $alias, 'st' ) . ' )';
	}

	/**
	 * SQL condition: the translation $translation is into another language than the one of its
	 * string $alias. WPML never shows a translation into the string's own language, for texts,
	 * admin texts and URL slugs alike, but its tables may hold one, with any text.
	 */
	public static function other_language_sql( string $alias, string $translation ): string {
		return "{$translation}.language <> {$alias}.language";
	}

	/**
	 * SQL condition: the translation $alias has a status WPML shows on the site (complete, or
	 * needing an update).
	 */
	public static function usable_status_sql( string $alias = '' ): string {
		return ( '' === $alias ? '' : $alias . '.' ) . 'status IN (' . self::STATUS_COMPLETE . ', ' . self::STATUS_NEEDS_UPDATE . ')';
	}

	/**
	 * SQL condition: string $alias is one the importer reads: outside packages, or in an ACF field
	 * group package (ACFML).
	 */
	public static function importable_sql( string $alias = 's' ): string {
		return '( ' . self::no_package_sql( $alias ) . " OR {$alias}.context LIKE '" . self::ACF_FIELD_GROUP_PREFIX . "%' )";
	}

	/**
	 * SQL condition: string $alias is not part of a package (Gutenberg, page builders...).
	 */
	public static function no_package_sql( string $alias = 's' ): string {
		return "( {$alias}.string_package_id IS NULL OR {$alias}.string_package_id = 0 )";
	}

	/**
	 * Strings the importer reads: outside packages (ACF field group ones included), with a usable,
	 * non-empty translation; with
	 * $upto > 0, only those up to that id (the progress of the strings step).
	 */
	public function strings_count( int $upto = 0 ): int {
		global $wpdb;
		if ( ! $this->table_exists( 'strings' ) || ! $this->table_exists( 'string_translations' ) ) {
			return 0;
		}
		$range = $upto > 0 ? $wpdb->prepare( ' AND s.id <= %d', $upto ) : '';
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->table( 'strings' ) . ' s WHERE ' . self::importable_sql() . ' AND ' . $this->translated_sql() . $range );
	}

	/**
	 * Strings that belong to a package other than an ACF field group and have a usable, non-empty
	 * translation (not imported).
	 */
	public function package_strings_count(): int {
		global $wpdb;
		if ( ! $this->table_exists( 'strings' ) || ! $this->table_exists( 'string_translations' ) ) {
			return 0;
		}
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->table( 'strings' ) . ' s WHERE NOT ' . self::importable_sql() . ' AND ' . $this->translated_sql() );
	}

	/**
	 * Usable, non-empty translations into the string's own language, which are not imported
	 * (other_language_sql()), of the strings the importer reads.
	 */
	public function own_language_count(): int {
		global $wpdb;
		if ( ! $this->table_exists( 'strings' ) || ! $this->table_exists( 'string_translations' ) ) {
			return 0;
		}
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->table( 'strings' ) . ' s JOIN ' . $this->table( 'string_translations' ) . ' st ON st.string_id = s.id WHERE ' . self::importable_sql() . ' AND ' . self::usable_status_sql( 'st' ) . " AND st.value IS NOT NULL AND st.value <> '' AND NOT ( " . self::other_language_sql( 's', 'st' ) . ' )' );
	}

	/**
	 * Next strings after $after_id that the importer reads (importable_sql()) and have at least one
	 * usable, non-empty translation, each with 'translations' => [ lang => value ] (usable ones only)
	 * and 'needs_update' => [ lang => true ] (those whose status is "needs update").
	 */
	public function strings_batch( int $after_id, int $limit ): array {
		global $wpdb;
		if ( ! $this->table_exists( 'strings' ) || ! $this->table_exists( 'string_translations' ) ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.id, s.language, s.context, s.name, s.value, s.gettext_context FROM ' . $this->table( 'strings' ) . ' s'
				. ' WHERE s.id > %d AND ' . self::importable_sql() . ' AND ' . $this->translated_sql() . ' ORDER BY s.id LIMIT %d',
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
			'SELECT st.string_id, st.language, st.value, st.status FROM ' . $this->table( 'string_translations' ) . ' st JOIN ' . $this->table( 'strings' ) . ' s ON s.id = st.string_id'
			. ' WHERE st.string_id IN (' . implode( ',', $ids ) . ') AND ' . self::usable_status_sql( 'st' ) . " AND st.value IS NOT NULL AND st.value <> '' AND " . self::other_language_sql( 's', 'st' ) . ' ORDER BY st.id',
			ARRAY_A
		);
		$by_id = array();
		$stale = array();
		foreach ( $trans as $t ) {
			$by_id[ (int) $t['string_id'] ][ (string) $t['language'] ] = (string) $t['value'];
			if ( self::STATUS_NEEDS_UPDATE === (int) $t['status'] ) {
				$stale[ (int) $t['string_id'] ][ (string) $t['language'] ] = true;
			}
		}
		foreach ( $rows as &$row ) {
			$row['translations'] = isset( $by_id[ (int) $row['id'] ] ) ? $by_id[ (int) $row['id'] ] : array();
			$row['needs_update'] = isset( $stale[ (int) $row['id'] ] ) ? $stale[ (int) $row['id'] ] : array();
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
	 * wpml_language_switcher, unserialized without classes (its slots stay incomplete objects; see
	 * slot_properties()). Empty when missing or unreadable.
	 */
	public function switcher_option(): array {
		$value = self::unserialize( $this->raw_option( 'wpml_language_switcher' ) );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Properties of a switcher slot: an object of a WPML class keeps them in its private (or
	 * protected) "properties"; an older value may be the array itself. Empty when unreadable.
	 *
	 * @param mixed $slot
	 */
	private static function slot_properties( $slot ): array {
		if ( is_object( $slot ) ) {
			$slot = (array) $slot;
			foreach ( array( "\0WPML_LS_Slot\0properties", "\0*\0properties" ) as $key ) {
				if ( isset( $slot[ $key ] ) && is_array( $slot[ $key ] ) ) {
					return $slot[ $key ];
				}
			}
			return array();
		}
		if ( ! is_array( $slot ) ) {
			return array();
		}
		foreach ( array( "\0WPML_LS_Slot\0properties", "\0*\0properties" ) as $key ) {
			if ( isset( $slot[ $key ] ) ) {
				return is_array( $slot[ $key ] ) ? $slot[ $key ] : array();
			}
		}
		return $slot;
	}

	/**
	 * Whether a slot is shown (its "show" property is set and not 0).
	 */
	private static function slot_shown( array $props ): bool {
		return isset( $props['show'] ) && is_scalar( $props['show'] ) && 0 !== (int) $props['show'];
	}

	/**
	 * The shown menu slots of the language switcher, in their stored order: [ menu term_id => [
	 * 'position' => 'before'|'after', 'hierarchical' => 0|1, 'flags' => [ display_flags,
	 * display_names_in_native_lang, display_names_in_current_lang, display_link_for_current_lang
	 * => 0|1 ] ] ].
	 */
	public function switcher_menu_slots(): array {
		$option = $this->switcher_option();
		$menus  = isset( $option['menus'] ) && is_array( $option['menus'] ) ? $option['menus'] : array();
		$out    = array();
		foreach ( $menus as $menu => $slot ) {
			$props = self::slot_properties( $slot );
			if ( (int) $menu <= 0 || ! self::slot_shown( $props ) ) {
				continue;
			}
			$flags = array();
			foreach ( array( 'display_flags', 'display_names_in_native_lang', 'display_names_in_current_lang', 'display_link_for_current_lang' ) as $flag ) {
				$flags[ $flag ] = isset( $props[ $flag ] ) && is_scalar( $props[ $flag ] ) && (int) $props[ $flag ] ? 1 : 0;
			}
			$out[ (int) $menu ] = array(
				'position'     => isset( $props['position_in_menu'] ) && 'before' === $props['position_in_menu'] ? 'before' : 'after',
				'hierarchical' => isset( $props['is_hierarchical'] ) && is_scalar( $props['is_hierarchical'] ) && (int) $props['is_hierarchical'] ? 1 : 0,
				'flags'        => $flags,
			);
		}
		return $out;
	}

	/**
	 * The places where WPML shows a language switcher that the import cannot convert: [ 'kind' =>
	 * 'widget_area'|'footer'|'post_translations'|'widget'|'shortcode'|'block', 'where' => string ],
	 * from the shown widget area slots, the shown footer and post translation slots, the WPML
	 * language widgets placed in a widget area, the published posts that hold a WPML switcher
	 * shortcode (at most 20), and the published posts of any type (templates, template parts and
	 * navigation menus included) that hold a WPML switcher block (at most 20).
	 */
	public function switcher_other_places(): array {
		global $wpdb, $wp_registered_sidebars;
		$option   = $this->switcher_option();
		$out      = array();
		$sidebar  = static function ( string $id ) use ( &$wp_registered_sidebars ): string {
			return isset( $wp_registered_sidebars[ $id ]['name'] ) && is_scalar( $wp_registered_sidebars[ $id ]['name'] ) && '' !== (string) $wp_registered_sidebars[ $id ]['name'] ? (string) $wp_registered_sidebars[ $id ]['name'] : $id;
		};
		$sidebars = isset( $option['sidebars'] ) && is_array( $option['sidebars'] ) ? $option['sidebars'] : array();
		foreach ( $sidebars as $id => $slot ) {
			if ( self::slot_shown( self::slot_properties( $slot ) ) ) {
				$out[] = array(
					'kind'  => 'widget_area',
					'where' => $sidebar( (string) $id ),
				);
			}
		}
		$statics = isset( $option['statics'] ) && is_array( $option['statics'] ) ? $option['statics'] : array();
		foreach ( array( 'footer', 'post_translations' ) as $kind ) {
			if ( isset( $statics[ $kind ] ) && self::slot_shown( self::slot_properties( $statics[ $kind ] ) ) ) {
				$out[] = array(
					'kind'  => $kind,
					'where' => $kind,
				);
			}
		}
		$widgets = self::unserialize( $this->raw_option( 'sidebars_widgets' ) );
		foreach ( is_array( $widgets ) ? $widgets : array() as $id => $list ) {
			if ( 'wp_inactive_widgets' === $id || ! is_array( $list ) ) {
				continue;
			}
			foreach ( $list as $widget ) {
				if ( is_string( $widget ) && 0 === strpos( $widget, 'icl_lang_sel_widget-' ) ) {
					$out[] = array(
						'kind'  => 'widget',
						'where' => $sidebar( (string) $id ),
					);
				}
			}
		}
		// Shortcodes, and the switcher blocks (posts, block theme templates and template parts,
		// navigation menus): without WPML they show nothing.
		$patterns = array(
			'shortcode' => array( '[wpml_language_selector_widget', '[wpml_language_selector_footer', '[wpml_language_switcher' ),
			'block'     => array( '<!-- wp:wpml/language-switcher', '<!-- wp:wpml/navigation-language-switcher' ),
		);
		foreach ( $patterns as $kind => $codes ) {
			$like = array();
			$args = array();
			foreach ( $codes as $code ) {
				$like[] = 'post_content LIKE %s';
				$args[] = '%' . $wpdb->esc_like( $code ) . '%';
			}
			$posts = $wpdb->get_results(
				$wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_status = 'publish' AND ( " . implode( ' OR ', $like ) . ' ) ORDER BY ID LIMIT 20', $args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
				ARRAY_A
			);
			foreach ( (array) $posts as $post ) {
				$out[] = array(
					'kind'  => $kind,
					'where' => sprintf( '%s (#%d)', (string) $post['post_title'], (int) $post['ID'] ),
				);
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
