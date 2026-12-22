<?php
/**
 * String store: registered strings and their per-language translations.
 *
 * A string is identified by (domain, context, name). For gettext strings the name is
 * md5( text ), the same format WPML String Translation uses, so it can be imported as is.
 * Reads go through map(), one JOIN query per language, cached in the `devorba` object-cache
 * group under a key that includes the strings version: every write bumps the version, so a
 * persistent object cache never serves a stale map. A translation that would make sprintf() throw
 * is stored but never in the map (maps(), FormatGuard).
 *
 * The per-source numbers of the Strings screen (Sources::stats()) are cached in the transient
 * STATS_TRANSIENT; every write clears it (forget_stats()). Where each scanned string appears in
 * the code is kept in the locations table (replace_locations(), locations_of()).
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

use DeVorba\Core\Settings;

defined( 'ABSPATH' ) || exit;

class Store {

	const CACHE_GROUP    = 'devorba';
	const VERSION_OPTION = 'devorba_strings_version';

	/**
	 * Transient holding the per-domain counts (Sources::stats()).
	 */
	const STATS_TRANSIENT = 'devorba_strings_stats';

	/**
	 * SQL condition (table alias s) of an "admin only" string: marked so by hand (scope 1), or
	 * found only in admin code by the last scan (auto_admin) and not marked "front end" (scope 2).
	 * Admin-only strings are left out of the counts of untranslated strings.
	 */
	const ADMIN_ONLY_SQL = '(s.scope = 1 OR (s.scope = 0 AND s.auto_admin = 1))';

	/**
	 * Values of the scope column: decided by the scan, admin only, front end.
	 */
	const SCOPES = array(
		'auto'  => 0,
		'admin' => 1,
		'front' => 2,
	);

	/**
	 * Most code locations kept per string.
	 */
	const MAX_LOCATIONS = 5;

	/**
	 * Longest domain, context and name (characters), the size of their columns. Longer keys are
	 * rejected, never truncated (a truncated key would no longer match its own key_hash).
	 */
	const MAX_KEY_LENGTH = 190;

	/**
	 * Front-end registration memo: domain => [ key_hash => string id ].
	 *
	 * @var array
	 */
	private static $front_ids = array();

	public static function strings_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'devorba_strings';
	}

	public static function translations_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'devorba_string_translations';
	}

	public static function locations_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'devorba_string_locations';
	}

	/**
	 * Name of a gettext string: md5 of the text (WPML-compatible).
	 */
	public static function gettext_name( string $text ): string {
		return md5( $text );
	}

	public static function key_hash( string $domain, string $context, string $name ): string {
		return md5( $domain . "\x04" . $context . "\x04" . $name );
	}

	/**
	 * True when the current version token was already read by map() in this request.
	 */
	private static $map_read = true;

	/**
	 * True when a write was coalesced into an earlier bump and no bump followed it.
	 */
	private static $dirty = false;

	/**
	 * True when this request deleted the stats transient and has not cached it again since.
	 */
	private static $stats_cleared = false;

	/**
	 * True when a write skipped clearing the stats (already cleared) and shutdown must clear again.
	 */
	private static $stats_pending = false;

	/**
	 * Forget the per-request state (coalescing flags). For tests and long-running processes.
	 */
	public static function reset_state(): void {
		self::$map_read      = true;
		self::$dirty         = false;
		self::$front_ids     = array();
		self::$stats_cleared = false;
		self::$stats_pending = false;
	}

	/**
	 * Drop the cached per-source numbers after a write. The first write of a request deletes the
	 * transient; later writes (while nothing cached it again in this request) only ask for one
	 * more delete at shutdown, in case another request cached the numbers in between. So a bulk
	 * loop of writes costs two deletes, not one per write.
	 */
	public static function forget_stats(): void {
		if ( ! self::$stats_cleared ) {
			delete_transient( self::STATS_TRANSIENT );
			self::$stats_cleared = true;
			return;
		}
		if ( ! self::$stats_pending ) {
			self::$stats_pending = true;
			add_action( 'shutdown', array( __CLASS__, 'flush_stats' ), 0 );
		}
	}

	/**
	 * Final delete for the writes coalesced by forget_stats() (runs on shutdown).
	 */
	public static function flush_stats(): void {
		if ( self::$stats_pending ) {
			self::$stats_pending = false;
			delete_transient( self::STATS_TRANSIENT );
		}
	}

	/**
	 * Called by Sources after it caches the numbers: the next write must delete them again.
	 */
	public static function stats_cached(): void {
		self::$stats_cleared = false;
	}

	/**
	 * Whether domain, context and name fit their columns.
	 */
	public static function key_fits( string $domain, string $context, string $name ): bool {
		foreach ( array( $domain, $context, $name ) as $part ) {
			if ( mb_strlen( $part, 'UTF-8' ) > self::MAX_KEY_LENGTH ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Final bump for writes coalesced during this request (runs on shutdown).
	 */
	public static function flush_pending(): void {
		if ( self::$dirty ) {
			self::$map_read = true;
			self::bump();
		}
	}

	/**
	 * Opaque version token (changes on every write; compare with !==, never numerically).
	 */
	public static function version(): string {
		return (string) get_option( self::VERSION_OPTION, '0' );
	}

	/**
	 * Move to a new unique version token, so a map cached under the old one is never served.
	 * A unique token (not an increment) keeps concurrent writers from colliding on a number.
	 * Within one request, writes made since the last bump and before any map() read share the
	 * token already issued: nothing can have been cached under it by this request.
	 */
	private static function bump(): void {
		self::forget_stats();
		if ( ! self::$map_read ) {
			// Coalesced: remember it, so shutdown issues one final bump (another request may have
			// cached a map under the current token between the first write and this one).
			if ( ! self::$dirty ) {
				self::$dirty = true;
				add_action( 'shutdown', array( __CLASS__, 'flush_pending' ), 0 );
			}
			return;
		}
		self::$dirty = false;
		update_option( self::VERSION_OPTION, str_replace( '.', '', (string) microtime( true ) ) . '-' . wp_generate_password( 8, false ), true );
		self::$map_read = false;
	}

	/**
	 * Move to a new strings version now, for bulk writers that bypass the Store (the importer):
	 * forced, never coalesced into an earlier bump, and the front-end memo is dropped.
	 */
	public static function invalidate(): void {
		self::$map_read  = true;
		self::$front_ids = array();
		self::bump();
	}

	/**
	 * Insert a string, or update its value when it changed. Returns the string id
	 * (0 when the key is empty or too long, or the write failed). Empty $lang is the default
	 * language.
	 *
	 * On front-end requests (where translations apply, decision U8) registration is insert-only
	 * and memoised: a known key returns its id from a per-domain set (one query per domain, none
	 * when cached) and its stored value is never changed, so a theme that registers its strings
	 * on every request costs nothing and cannot overwrite an original with a translated value.
	 * Values are updated only from admin, WP-CLI and cron.
	 */
	public static function register( string $domain, string $name, string $value, string $context = '', string $lang = '' ): int {
		global $wpdb;

		if ( '' === $domain || '' === $name || ! self::key_fits( $domain, $context, $name ) ) {
			return 0;
		}
		if ( '' === $lang ) {
			$lang = Settings::get()['default_language'];
		}
		$table = self::strings_table();
		$hash  = self::key_hash( $domain, $context, $name );
		if ( Gettext::applies() ) {
			$ids = self::domain_ids( $domain );
			if ( isset( $ids[ $hash ] ) ) {
				return $ids[ $hash ];
			}
			$id = self::insert( $domain, $context, $name, $value, $lang, $hash );
			if ( $id > 0 ) {
				self::$front_ids[ $domain ][ $hash ] = $id;
			}
			return $id;
		}
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, value FROM {$table} WHERE key_hash = %s", $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $row ) {
			if ( (string) $row['value'] !== $value ) {
				$wpdb->update( $table, array( 'value' => $value ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::bump();
			}
			return (int) $row['id'];
		}
		return self::insert( $domain, $context, $name, $value, $lang, $hash );
	}

	/**
	 * Insert one string unless its key exists; returns its id (the existing row's id when the key
	 * exists; that row's value wins), 0 when the write failed.
	 */
	private static function insert( string $domain, string $context, string $name, string $value, string $lang, string $hash ): int {
		global $wpdb;

		$table = self::strings_table();
		// Atomic upsert: a concurrent request may insert the same key between a lookup and here;
		// LAST_INSERT_ID(id) makes insert_id the existing row's id in that case (its value wins).
		$ok = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (domain, context, name, value, lang, key_hash) VALUES (%s, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$domain,
				$context,
				$name,
				$value,
				$lang,
				$hash
			)
		);
		if ( false === $ok ) {
			return 0;
		}
		$id       = (int) $wpdb->insert_id; // Read before bump(): updating the option overwrites insert_id.
		$inserted = 1 === (int) $wpdb->rows_affected;
		if ( $inserted ) {
			self::bump();
		}
		return $id;
	}

	/**
	 * key_hash => id of the strings of a domain, for front-end registration: memoised for the
	 * request, cached under the strings version (one query, none when cached).
	 */
	private static function domain_ids( string $domain ): array {
		global $wpdb;

		if ( isset( self::$front_ids[ $domain ] ) ) {
			return self::$front_ids[ $domain ];
		}
		// Caching under the current token counts as a read: a later write must issue a new token.
		self::$map_read = true;
		$key = 'strings_ids_' . md5( $domain ) . '_' . self::version();
		$ids = wp_cache_get( $key, self::CACHE_GROUP, false, $found );
		if ( ! $found || ! is_array( $ids ) ) {
			$table = self::strings_table();
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT key_hash, id FROM {$table} WHERE domain = %s", $domain ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ids   = array();
			foreach ( (array) $rows as $row ) {
				$ids[ $row['key_hash'] ] = (int) $row['id'];
			}
			wp_cache_set( $key, $ids, self::CACHE_GROUP, DAY_IN_SECONDS );
		}
		self::$front_ids[ $domain ] = $ids;
		return $ids;
	}

	/**
	 * key_hash => true of all registered strings of the given domains. One query, then cached
	 * under the strings version (any write changes the version, so the set is never stale).
	 */
	public static function known_hashes( array $domains ): array {
		global $wpdb;

		$domains = array_values( array_unique( array_map( 'strval', $domains ) ) );
		if ( array() === $domains ) {
			return array();
		}
		sort( $domains );
		// Caching under the current token counts as a read: a later write must issue a new token.
		self::$map_read = true;
		$key   = 'strings_known_' . md5( implode( "\x04", $domains ) ) . '_' . self::version();
		$known = wp_cache_get( $key, self::CACHE_GROUP, false, $found );
		if ( $found && is_array( $known ) ) {
			return $known;
		}
		$table = self::strings_table();
		$in    = implode( ', ', array_fill( 0, count( $domains ), '%s' ) );
		$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT key_hash FROM {$table} WHERE domain IN ({$in})", $domains ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$known = array_fill_keys( (array) $rows, true );
		wp_cache_set( $key, $known, self::CACHE_GROUP, DAY_IN_SECONDS );
		return $known;
	}

	/**
	 * Insert many strings at once (existing keys are left untouched). Each row is
	 * [ domain, context, name, value ] with an optional 'lang' (default language when empty).
	 * Keys longer than MAX_KEY_LENGTH are skipped. One multi-row INSERT per chunk of 100. Returns the number of new strings; the strings
	 * version is bumped only when something was inserted.
	 */
	public static function register_many( array $rows ): int {
		global $wpdb;

		$default  = Settings::get()['default_language'];
		$table    = self::strings_table();
		$values   = array();
		$seen     = array();
		foreach ( $rows as $row ) {
			$domain  = isset( $row['domain'] ) ? (string) $row['domain'] : '';
			$context = isset( $row['context'] ) ? (string) $row['context'] : '';
			$name    = isset( $row['name'] ) ? (string) $row['name'] : '';
			if ( '' === $domain || '' === $name || ! self::key_fits( $domain, $context, $name ) ) {
				continue;
			}
			$hash = self::key_hash( $domain, $context, $name );
			if ( isset( $seen[ $hash ] ) ) {
				continue;
			}
			$seen[ $hash ] = true;
			$lang          = isset( $row['lang'] ) && '' !== (string) $row['lang'] ? (string) $row['lang'] : $default;
			$values[]      = array( $domain, $context, $name, isset( $row['value'] ) ? (string) $row['value'] : '', $lang, $hash );
		}
		$inserted = 0;
		foreach ( array_chunk( $values, 100 ) as $chunk ) {
			$args = array();
			foreach ( $chunk as $v ) {
				$args = array_merge( $args, $v );
			}
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '(%s, %s, %s, %s, %s, %s)' ) );
			$ok           = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT INTO {$table} (domain, context, name, value, lang, key_hash) VALUES {$placeholders} ON DUPLICATE KEY UPDATE id = id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
					$args
				)
			);
			if ( false !== $ok ) {
				$inserted += (int) $wpdb->rows_affected;
			}
		}
		if ( $inserted > 0 ) {
			self::bump();
		}
		return $inserted;
	}

	/**
	 * Ids of the strings with the given key hashes: [ key_hash => id ]. One query per 500 hashes;
	 * unknown hashes are left out.
	 *
	 * @param string[] $hashes
	 */
	public static function ids_by_hash( array $hashes ): array {
		global $wpdb;

		$table = self::strings_table();
		$out   = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $hashes ) ) ), 500 ) as $chunk ) {
			$in   = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT key_hash, id FROM {$table} WHERE key_hash IN ({$in})", $chunk ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			foreach ( (array) $rows as $row ) {
				$out[ $row['key_hash'] ] = (int) $row['id'];
			}
		}
		return $out;
	}

	/**
	 * The string row (id, domain, context, name, value, lang) or null.
	 */
	public static function find( string $domain, string $name, string $context = '' ): ?array {
		global $wpdb;
		$table = self::strings_table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT id, domain, context, name, value, lang FROM {$table} WHERE key_hash = %s", self::key_hash( $domain, $context, $name ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return $row ? $row : null;
	}

	/**
	 * Set the translation of a string; an empty value deletes it. False for an unknown string
	 * or an empty language. The language code is not checked against the active languages, so
	 * translations of a language can be stored (and imported) before it is activated.
	 */
	public static function set_translation( int $string_id, string $lang, string $value ): bool {
		global $wpdb;

		$lang = strtolower( $lang );
		if ( $string_id <= 0 || '' === $lang ) {
			return false;
		}
		$strings = self::strings_table();
		$table   = self::translations_table();
		$exists  = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$strings} WHERE id = %d", $string_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $exists ) {
			return false;
		}
		if ( '' === $value ) {
			$wpdb->delete( $table, array( 'string_id' => $string_id, 'lang' => $lang ), array( '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::bump();
			return true;
		}
		$ok = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (string_id, lang, value, updated) VALUES (%d, %s, %s, %s) ON DUPLICATE KEY UPDATE value = VALUES(value), updated = VALUES(updated)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$string_id,
				$lang,
				$value,
				current_time( 'mysql', true )
			)
		);
		if ( false === $ok ) {
			return false;
		}
		self::bump();
		return true;
	}

	/**
	 * Delete a string, all its translations and its code locations (see delete_many()).
	 */
	public static function delete( int $id ): void {
		self::delete_many( array( $id ) );
	}

	/**
	 * Delete strings with their translations and locations, and drop their ids from the last
	 * scan's new strings (Scanner::LAST_SCAN_OPTION, rewritten once).
	 *
	 * @param int[] $ids
	 */
	public static function delete_many( array $ids ): void {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( int $id ): bool {
			return $id > 0;
		} ) ) );
		if ( array() === $ids ) {
			return;
		}
		foreach ( $ids as $id ) {
			$wpdb->delete( self::translations_table(), array( 'string_id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( self::locations_table(), array( 'string_id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( self::strings_table(), array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$scan = get_option( Scanner::LAST_SCAN_OPTION, false );
		if ( is_array( $scan ) && ! empty( $scan['new'] ) ) {
			$left = array_values( array_diff( array_map( 'intval', (array) $scan['new'] ), $ids ) );
			if ( count( $left ) !== count( (array) $scan['new'] ) ) {
				$scan['new'] = $left;
				update_option( Scanner::LAST_SCAN_OPTION, $scan, false );
			}
		}
		self::$front_ids = array();
		self::bump();
	}

	/**
	 * How many of the strings $ids exist and lack a translation in at least one of $langs. One query.
	 *
	 * @param int[]    $ids
	 * @param string[] $langs
	 */
	public static function count_untranslated( array $ids, array $langs ): int {
		global $wpdb;
		$ids   = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$langs = array_values( array_unique( array_map( 'strval', $langs ) ) );
		if ( array() === $ids || array() === $langs ) {
			return 0;
		}
		$strings = self::strings_table();
		$trans   = self::translations_table();
		$in_ids  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$in_lang = implode( ',', array_fill( 0, count( $langs ), '%s' ) );
		$shown   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT s.id FROM {$strings} s WHERE s.id IN ({$in_ids}) AND NOT " . self::ADMIN_ONLY_SQL, $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		if ( ! $shown ) {
			return 0;
		}
		$done = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT string_id, lang FROM {$trans} WHERE string_id IN ({$in_ids}) AND lang IN ({$in_lang})", array_merge( $ids, $langs ) ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$done[ (int) $row['string_id'] ][ (string) $row['lang'] ] = true;
		}
		$count = 0;
		foreach ( $shown as $id ) {
			foreach ( $langs as $lang ) {
				// Translated here, or by the plugin's or theme's own file (OwnFiles).
				if ( ! isset( $done[ $id ][ $lang ] ) && ! isset( OwnFiles::map( $lang )[ $id ] ) ) {
					++$count;
					break;
				}
			}
		}
		return $count;
	}

	/**
	 * The translations of a language that may be shown: [domain][context][name] => value. Those
	 * that would make sprintf() throw are left out (see maps()).
	 */
	public static function map( string $lang ): array {
		return self::maps( $lang )['map'];
	}

	/**
	 * The maps of a language, one JOIN query, then served from the object cache until the strings
	 * version changes:
	 * - map: [domain][context][name] => value, without the unsafe translations (FormatGuard);
	 * - plural: the same shape, only the translations a singular/plural pair may judge otherwise than
	 *   their own source does: the unsafe ones (the other form may take more arguments) and those with
	 *   a conversion whose source has none ("One item"). Gettext::lookup_plural() compares them
	 *   with both forms.
	 *
	 * The check runs here, once per build, so a lookup costs nothing more. The cache key names the
	 * rules: maps cached before the check existed, or with other rules, are never read.
	 */
	public static function maps( string $lang ): array {
		global $wpdb;

		$lang = strtolower( $lang );
		self::$map_read = true;
		$key            = 'strings_maps_' . Format::RULES . '_' . $lang . '_' . self::version();
		$maps           = wp_cache_get( $key, self::CACHE_GROUP, false, $found );
		if ( $found && is_array( $maps ) && isset( $maps['map'], $maps['plural'] ) ) {
			return $maps;
		}
		$strings = self::strings_table();
		$table   = self::translations_table();
		// The source is read only where the translation has a percent sign: no other can be unsafe.
		$rows    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT s.domain, s.context, s.name, t.value, IF( LOCATE( %s, t.value ) > 0, s.value, NULL ) AS source FROM {$table} t INNER JOIN {$strings} s ON s.id = t.string_id WHERE t.lang = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'%',
				$lang
			),
			ARRAY_A
		);
		$map    = array();
		$plural = array();
		foreach ( (array) $rows as $row ) {
			if ( null !== $row['source'] && ! FormatGuard::is_content( $row['domain'] ) ) {
				$unsafe = Format::UNSAFE === Format::compare( $row['source'], $row['value'] );
				if ( $unsafe || Format::depends_on_pair( $row['source'], $row['value'] ) ) {
					$plural[ $row['domain'] ][ $row['context'] ][ $row['name'] ] = $row['value'];
				}
				if ( $unsafe ) {
					continue;
				}
			}
			$map[ $row['domain'] ][ $row['context'] ][ $row['name'] ] = $row['value'];
		}
		$maps = array(
			'map'    => $map,
			'plural' => $plural,
		);
		wp_cache_set( $key, $maps, self::CACHE_GROUP, DAY_IN_SECONDS );
		return $maps;
	}

	/**
	 * Distinct domains of the registered strings, sorted.
	 *
	 * @return string[]
	 */
	public static function domains(): array {
		global $wpdb;
		$table = self::strings_table();
		return array_map( 'strval', (array) $wpdb->get_col( "SELECT DISTINCT domain FROM {$table} ORDER BY domain" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * One page of strings for the admin list, plus the total of matching strings (two queries).
	 *
	 * Args: domain (exact; '' = all), domains (list of exact domains, e.g. Sources::domains_of();
	 * when given, an empty list matches nothing), ids (list of string ids, e.g. the last scan's new
	 * strings; when given, an empty list matches nothing), status ('all' | 'untranslated' | 'translated', both relative
	 * to 'lang'), lang, search (substring of the original or of any translation), after (a string
	 * id: only the strings after it in the list order, domain then id; an unknown id matches
	 * nothing), per_page, page.
	 *
	 * @return array [ 'rows' => list of string rows, 'total' => int ]
	 */
	public static function query( array $args ): array {
		global $wpdb;

		$strings = self::strings_table();
		$per     = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 50;
		$page    = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		list( $where_sql, $params ) = self::conditions( $args );
		if ( ! empty( $args['after'] ) ) {
			$domain = self::domain_of( (int) $args['after'] );
			if ( null === $domain ) {
				$where_sql .= ' AND 1=0';
			} else {
				$where_sql .= ' AND (s.domain > %s OR (s.domain = %s AND s.id > %d))';
				$params     = array_merge( $params, array( $domain, $domain, (int) $args['after'] ) );
			}
		}

		$count_sql = "SELECT COUNT(*) FROM {$strings} s WHERE {$where_sql}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		$row_params = array_merge( $params, array( $per, ( $page - 1 ) * $per ) );
		$rows       = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT s.id, s.domain, s.context, s.name, s.value, s.lang, s.scope, " . self::ADMIN_ONLY_SQL . " AS admin_only FROM {$strings} s WHERE {$where_sql} ORDER BY s.domain, s.id LIMIT %d OFFSET %d", $row_params ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * How many strings matching $args (the filters of query(), without after/page) come before
	 * string $id in the list order (domain, then id); null when $id does not exist. One query.
	 */
	public static function position( array $args, int $id ): ?int {
		global $wpdb;
		$domain = self::domain_of( $id );
		if ( null === $domain ) {
			return null;
		}
		$strings = self::strings_table();
		list( $where_sql, $params ) = self::conditions( $args );
		$params = array_merge( $params, array( $domain, $domain, $id ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$strings} s WHERE {$where_sql} AND (s.domain < %s OR (s.domain = %s AND s.id < %d))", $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Domain of a string, or null when there is no such string.
	 */
	private static function domain_of( int $id ): ?string {
		global $wpdb;
		$strings = self::strings_table();
		$domain  = $wpdb->get_var( $wpdb->prepare( "SELECT domain FROM {$strings} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return null === $domain ? null : (string) $domain;
	}

	/**
	 * The WHERE clause of the filters of query() (domain, domains, ids, status/lang, search), with
	 * its prepared values: [ sql, params ].
	 */
	private static function conditions( array $args ): array {
		global $wpdb;

		$trans  = self::translations_table();
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $args['domain'] ) ) {
			$where[]  = 's.domain = %s';
			$params[] = (string) $args['domain'];
		}
		if ( isset( $args['domains'] ) && is_array( $args['domains'] ) ) {
			$domains = array_values( array_unique( array_map( 'strval', $args['domains'] ) ) );
			if ( array() === $domains ) {
				$where[] = '1=0';
			} else {
				$where[] = 's.domain IN (' . implode( ', ', array_fill( 0, count( $domains ), '%s' ) ) . ')';
				$params  = array_merge( $params, $domains );
			}
		}
		if ( isset( $args['ids'] ) && is_array( $args['ids'] ) ) {
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $args['ids'] ), static function ( $id ) {
				return $id > 0;
			} ) ) );
			if ( array() === $ids ) {
				$where[] = '1=0';
			} else {
				$where[] = 's.id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
				$params  = array_merge( $params, $ids );
			}
		}
		$status = isset( $args['status'] ) ? (string) $args['status'] : 'all';
		$lang   = isset( $args['lang'] ) ? strtolower( (string) $args['lang'] ) : '';
		if ( '' !== $lang && ( 'untranslated' === $status || 'translated' === $status ) ) {
			// A string its plugin's or theme's own file translates counts as translated (OwnFiles).
			$own      = array_map( 'intval', array_keys( OwnFiles::map( $lang ) ) );
			$own_sql  = $own ? ' OR s.id IN (' . implode( ',', $own ) . ')' : '';
			$where[]  = ( 'untranslated' === $status ? 'NOT ' : '' ) . "(EXISTS (SELECT 1 FROM {$trans} t WHERE t.string_id = s.id AND t.lang = %s){$own_sql})";
			$params[] = $lang;
		}
		$where_arg = isset( $args['where'] ) ? (string) $args['where'] : 'all';
		if ( 'front' === $where_arg || 'admin' === $where_arg ) {
			$where[] = ( 'front' === $where_arg ? 'NOT ' : '' ) . self::ADMIN_ONLY_SQL;
		}
		if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = "(s.value LIKE %s OR EXISTS (SELECT 1 FROM {$trans} t2 WHERE t2.string_id = s.id AND t2.value LIKE %s))";
			$params[] = $like;
			$params[] = $like;
		}
		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * Classify every string that has stored locations: admin only when all of them are in admin
	 * code (Scanner::is_admin_file(), the same rule in SQL). Used by the schema 5 upgrade; at most
	 * MAX_LOCATIONS locations are stored per string, a rescan looks at every occurrence.
	 */
	public static function classify_from_locations(): void {
		global $wpdb;
		$strings = self::strings_table();
		$table   = self::locations_table();
		$admin   = "l.file REGEXP '(^|/)[Aa][Dd][Mm][Ii][Nn]/'";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$strings} s SET s.auto_admin = IF( EXISTS ( SELECT 1 FROM {$table} l WHERE l.string_id = s.id AND NOT ( {$admin} ) ), 0, 1 )
			WHERE EXISTS ( SELECT 1 FROM {$table} l2 WHERE l2.string_id = s.id )"
		);
		// phpcs:enable
		self::forget_stats();
	}

	/**
	 * Domains that have strings without any stored location.
	 *
	 * @return string[]
	 */
	public static function domains_without_locations(): array {
		global $wpdb;
		$strings = self::strings_table();
		$table   = self::locations_table();
		return array_map( 'strval', (array) $wpdb->get_col( "SELECT DISTINCT s.domain FROM {$strings} s WHERE NOT EXISTS ( SELECT 1 FROM {$table} l WHERE l.string_id = s.id )" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Record what a scan decided for strings: found only in admin code ($admin) or not.
	 *
	 * @param int[] $ids
	 */
	public static function set_auto_admin( array $ids, bool $admin ): void {
		self::update_column( 'auto_admin', $ids, $admin ? 1 : 0 );
	}

	/**
	 * Mark strings by hand: 'admin' (admin only), 'front' (front end) or 'auto' (as the scan
	 * decided). Returns how many strings exist among $ids.
	 *
	 * @param int[] $ids
	 */
	public static function set_scope( array $ids, string $scope ): int {
		if ( ! isset( self::SCOPES[ $scope ] ) ) {
			return 0;
		}
		return self::update_column( 'scope', $ids, self::SCOPES[ $scope ] );
	}

	/**
	 * Set a flag column of strings; clears the cached numbers. Returns the strings matched.
	 *
	 * @param int[] $ids
	 */
	private static function update_column( string $column, array $ids, int $value ): int {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $id ) {
			return $id > 0;
		} ) ) );
		if ( array() === $ids || ! in_array( $column, array( 'auto_admin', 'scope' ), true ) ) {
			return 0;
		}
		$strings = self::strings_table();
		$matched = 0;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in       = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$matched += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$strings} WHERE id IN ({$in})", $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$wpdb->query( $wpdb->prepare( "UPDATE {$strings} SET {$column} = %d WHERE id IN ({$in})", array_merge( array( $value ), $chunk ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		}
		self::forget_stats();
		// The maps of the own translation files leave admin-only strings out.
		OwnFiles::flush();
		return $matched;
	}

	/**
	 * Replace the code locations of the strings of $domains (a scanned source): the old locations
	 * of every string in those domains are removed, then $locations is stored, at most
	 * MAX_LOCATIONS per string. One DELETE, then one multi-row INSERT per chunk of 200.
	 *
	 * @param string[] $domains   Domains that were scanned.
	 * @param array    $locations string_id => list of [ file, line ] (file relative to the scanned root).
	 */
	public static function replace_locations( array $domains, array $locations ): void {
		global $wpdb;

		$domains = array_values( array_unique( array_map( 'strval', $domains ) ) );
		$table   = self::locations_table();
		if ( array() !== $domains ) {
			$strings = self::strings_table();
			$in      = implode( ', ', array_fill( 0, count( $domains ), '%s' ) );
			$wpdb->query( $wpdb->prepare( "DELETE l FROM {$table} l INNER JOIN {$strings} s ON s.id = l.string_id WHERE s.domain IN ({$in})", $domains ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		}
		$values = array();
		foreach ( $locations as $string_id => $places ) {
			$string_id = (int) $string_id;
			if ( $string_id <= 0 ) {
				continue;
			}
			foreach ( array_slice( array_values( (array) $places ), 0, self::MAX_LOCATIONS ) as $place ) {
				$values[] = array( $string_id, mb_substr( (string) $place[0], 0, 255, 'UTF-8' ), max( 0, (int) $place[1] ) );
			}
		}
		foreach ( array_chunk( $values, 200 ) as $chunk ) {
			$args = array();
			foreach ( $chunk as $v ) {
				$args = array_merge( $args, $v );
			}
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '(%d, %s, %d)' ) );
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (string_id, file, line) VALUES {$placeholders}", $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		}
	}

	/**
	 * Code locations of the given strings in one query: [ string_id => [ 'file:line', ... ] ], in
	 * the order they were found. Strings without locations are left out.
	 *
	 * @param int[] $ids
	 */
	public static function locations_of( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $id ) {
			return $id > 0;
		} ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$table = self::locations_table();
		$in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT string_id, file, line FROM {$table} WHERE string_id IN ({$in}) ORDER BY id", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['string_id'] ][] = $row['file'] . ':' . (int) $row['line'];
		}
		return $out;
	}

	/**
	 * Translations of the given strings in one query: [ string_id => [ lang => value ] ].
	 *
	 * @param int[] $ids
	 */
	public static function translations_of( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $id ) {
			return $id > 0;
		} ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$table = self::translations_table();
		$in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT string_id, lang, value FROM {$table} WHERE string_id IN ({$in})", $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['string_id'] ][ $row['lang'] ] = $row['value'];
		}
		return $out;
	}
}
