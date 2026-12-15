<?php
/**
 * Database schema installer.
 *
 * @package DeVorba
 */

namespace DeVorba;

defined( 'ABSPATH' ) || exit;

class Installer {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'devorba_translations';
	}

	/**
	 * Log of the WPML import: kind 'group' maps a WPML trid to its DeVorba group_id (so a group
	 * split over several batches stays one group); kind 'skip' records a row that was not
	 * imported (translation_id, element, lang) with the reason.
	 */
	public static function import_log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'devorba_import_log';
	}

	/**
	 * Decisions taken BEFORE install() (which stores the new schema version), from the schema
	 * version stored before ($from; 0 on a new install). The schema-7 decision writes the
	 * WooCommerce switch: written after the version bump, a concurrent request would see schema 7,
	 * skip maybe_install(), boot with the switch off, cache the config without WooCommerce and run
	 * maybe_upgrade() (rewrite rules without the shop routes) before this request turned it on.
	 * The translations table exists at schema 6, so the decision can read it here.
	 */
	public static function decide( int $from ): void {
		if ( $from > 0 && $from < 7 ) {
			// Schema 7 (0.8, WooCommerce switch, off by default): a site updated with translated
			// shop items keeps its shop translated. Decided once.
			Integrations\Woocommerce\Toggle::decide_for_existing_site();
		}
	}

	/**
	 * Data migrations after install() from the schema version stored before it ($from; 0 on a new
	 * install). Shared by activation and the upgrade on load, so an update done by deactivating
	 * and activating the plugin migrates too.
	 */
	public static function migrate( int $from ): void {
		if ( $from < 8 ) {
			// Schema 8 (0.8.2), first, before any migration joins the core tables: the translations
			// table was created before 0.8.2 in the connection collation, which may differ from the
			// core tables of an old site; its joins then fail. Converted in the admin or WP-CLI
			// (now, or on the next such request), never on the front end.
			self::schedule_alignment();
		}
		if ( $from > 0 && $from < 5 ) {
			// Schema 5 (admin-only strings): classify the registered strings from their stored
			// locations, without a rescan; ask for one when theme or plugin strings have none.
			Strings\Store::classify_from_locations();
			if ( Plugin::strings_need_rescan() ) {
				update_option( Plugin::RESCAN_NOTICE, 1, false );
			}
		}
		// Schema 6 (WooCommerce, 0.7): language rows of the types translatable through the
		// WooCommerce config, attribute labels, the one-time stock alignment of 0.6.x translations
		// and the group review figures. Queued, it runs once WooCommerce is loaded.
		Integrations\Woocommerce\Upgrade::migrate( $from );
	}

	/**
	 * The collation check (0.8.2). The only DeVorbaWP table joined with core tables is the
	 * translations table (element_type = CONCAT('post_', posts.post_type), CONCAT('tax_',
	 * term_taxonomy.taxonomy)); the string tables, their locations and the import log are never
	 * compared with core columns, so only the translations table is checked and converted.
	 *
	 * COLLATION_STATE (autoloaded, always present once written, so the admin notice reads it
	 * without a query): see collation_state(). COLLATION_LOCK: the mutex of align_collation().
	 */
	const COLLATION_STATE = 'devorba_collation';
	const COLLATION_LOCK  = 'devorba_collation_lock';
	const COLLATION_TTL   = 43200;
	const LOCK_TTL        = 600;

	/**
	 * Test seam, @internal: the request kind align_collation_now() sees ('front', 'admin'),
	 * honoured only while the test runner's DEVORBA_TESTING constant is true.
	 *
	 * @internal
	 * @var string|null
	 */
	public static $context_override = null;

	/**
	 * The stored collation check: problem (SQL error of the probe, '' when the joins compare),
	 * kind ('ok', 'collation' for "Illegal mix of collations", 'other'), fixable (the translations
	 * table is in another collation of the character set of wp_posts.post_type: a conversion
	 * fixes it), core_split (wp_posts.post_type and wp_term_taxonomy.taxonomy themselves differ:
	 * only the host can fix it), core / terms / ours (the three column collations), failed (SQL
	 * error of the last conversion, '' = none), pending (the schema 8 conversion is still to do),
	 * checked (timestamp, 0 = never).
	 */
	public static function collation_state(): array {
		$state = get_option( self::COLLATION_STATE, array() );
		return array_replace(
			array(
				'problem'    => '',
				'kind'       => 'ok',
				'fixable'    => false,
				'core_split' => false,
				'core'       => '',
				'terms'      => '',
				'ours'       => '',
				'failed'     => '',
				'pending'    => false,
				'checked'    => 0,
			),
			is_array( $state ) ? array_intersect_key( $state, array_flip( array( 'problem', 'kind', 'fixable', 'core_split', 'core', 'terms', 'ours', 'failed', 'pending', 'checked' ) ) ) : array()
		);
	}

	private static function store_collation( array $state ): void {
		update_option( self::COLLATION_STATE, $state, true );
	}

	/**
	 * Collation of a column, read with SHOW FULL COLUMNS (no information_schema scan); '' when
	 * unknown or not a text column.
	 */
	public static function column_collation( string $table, string $column ): string {
		global $wpdb;
		if ( ! preg_match( '/^[A-Za-z0-9_$]+$/', $table ) ) {
			return '';
		}
		$suppress = $wpdb->suppress_errors( true );
		$row      = $wpdb->get_row( $wpdb->prepare( "SHOW FULL COLUMNS FROM `{$table}` LIKE %s", $column ), ARRAY_A ); // phpcs:ignore WordPress.DB -- name checked above.
		$wpdb->suppress_errors( $suppress );
		$collation = is_array( $row ) && isset( $row['Collation'] ) ? strtolower( (string) $row['Collation'] ) : '';
		return preg_match( '/^[a-z0-9]+_[a-z0-9_]+$/', $collation ) ? $collation : '';
	}

	/**
	 * Character set of a collation name (its first part: utf8mb4_unicode_ci -> utf8mb4).
	 */
	private static function charset_of( string $collation ): string {
		$cs = (string) strstr( $collation, '_', true );
		return 'utf8' === $cs ? 'utf8mb3' : $cs;
	}

	/**
	 * Whether two collations belong to one character set (only then MySQL cannot compare them;
	 * between character sets it converts).
	 */
	private static function same_charset( string $a, string $b ): bool {
		return '' !== $a && '' !== $b && self::charset_of( $a ) === self::charset_of( $b );
	}

	/**
	 * Character set and collation of wp_posts.post_type, the core column the language joins
	 * compare with; null when unknown.
	 *
	 * @return array{0:string,1:string}|null [ charset, collation ].
	 */
	public static function core_collation(): ?array {
		global $wpdb;
		$collation = self::column_collation( $wpdb->posts, 'post_type' );
		return '' === $collation ? null : array( (string) strstr( $collation, '_', true ), $collation );
	}

	/**
	 * The table options of a new DeVorbaWP table: the collation of wp_posts.post_type when that
	 * column has the character set of the connection, else $wpdb->get_charset_collate().
	 */
	public static function charset_collate(): string {
		global $wpdb;
		$core = self::core_collation();
		if ( null !== $core && self::charset_of( $core[1] ) === self::charset_of( strtolower( (string) $wpdb->charset ) . '_' ) ) {
			return 'DEFAULT CHARACTER SET ' . $core[0] . ' COLLATE ' . $core[1];
		}
		return $wpdb->get_charset_collate();
	}

	/**
	 * Whether an SQL error is a collation mix (MySQL errors 1267, 1270, 1271 all read "Illegal
	 * mix of collations").
	 */
	public static function is_collation_error( string $error ): bool {
		return false !== stripos( $error, 'Illegal mix of collations' );
	}

	/**
	 * The SQL error of comparing the translations table with the core tables (the joins of the
	 * language filter, posts and terms); '' when they compare. Two queries that read no rows:
	 * MySQL checks the collations before it reads any.
	 */
	public static function collation_problem(): string {
		global $wpdb;
		$table    = self::table();
		$suppress = $wpdb->suppress_errors( true );
		$error    = '';
		foreach ( array(
			"SELECT 1 FROM {$wpdb->posts} p INNER JOIN {$table} t ON t.element_type = CONCAT('post_', p.post_type) AND t.element_id = p.ID WHERE 1 = 0",
			"SELECT 1 FROM {$wpdb->term_taxonomy} tt INNER JOIN {$table} t ON t.element_type = CONCAT('tax_', tt.taxonomy) AND t.element_id = tt.term_taxonomy_id WHERE 1 = 0",
		) as $sql ) {
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB
			if ( '' !== $wpdb->last_error ) {
				$error = (string) $wpdb->last_error;
				break;
			}
		}
		$wpdb->suppress_errors( $suppress );
		return $error;
	}

	/**
	 * Probe the joins and read the three column collations, decide (see collation_state()) and,
	 * with $store, store the result. Keeps failed and pending of the stored state unless $keep is
	 * false.
	 */
	public static function check_collation( bool $keep = true, bool $store = true ): array {
		global $wpdb;
		$old     = self::collation_state();
		$core    = self::column_collation( $wpdb->posts, 'post_type' );
		$terms   = self::column_collation( $wpdb->term_taxonomy, 'taxonomy' );
		$ours    = self::column_collation( self::table(), 'element_type' );
		$problem = self::collation_problem();
		$fixable = '' !== $ours && '' !== $core && $ours !== $core && self::same_charset( $ours, $core );
		$state   = array(
			'problem'    => $problem,
			'kind'       => '' === $problem ? 'ok' : ( self::is_collation_error( $problem ) ? 'collation' : 'other' ),
			'fixable'    => $fixable,
			'core_split' => '' !== $terms && '' !== $core && $terms !== $core && self::same_charset( $terms, $core ),
			'core'       => $core,
			'terms'      => $terms,
			'ours'       => $ours,
			'failed'     => $keep ? $old['failed'] : '',
			// Done once the translations table is in the collation of wp_posts.
			'pending'    => $keep && $old['pending'] && $fixable && '' === $old['failed'],
			'checked'    => time(),
		);
		if ( $store ) {
			self::store_collation( $state );
		}
		return $state;
	}

	/**
	 * Schema 8: mark the conversion as pending, and convert now in the admin and in WP-CLI. A
	 * front-end request never converts (an ALTER copies the table): the next admin or WP-CLI
	 * request does it (maybe_align_collation()).
	 */
	public static function schedule_alignment(): void {
		$state            = self::collation_state();
		$state['pending'] = true;
		$state['failed']  = '';
		self::store_collation( $state );
		if ( self::align_collation_now() ) {
			self::align_collation();
			return;
		}
		// A front-end request: WP-Cron converts it right away (in its own request), and
		// maybe_align_collation() converts it inline if the joins of this site really fail.
		if ( ! wp_next_scheduled( self::ALIGN_HOOK ) ) {
			wp_schedule_single_event( time(), self::ALIGN_HOOK );
		}
		spawn_cron();
	}

	/**
	 * WP-Cron event of the pending conversion (scheduled by a front-end upgrade).
	 */
	const ALIGN_HOOK = 'devorba_align_collation';

	/**
	 * Whether this request converts a pending table without probing first: the admin, WP-CLI
	 * (any command) and WP-Cron.
	 */
	private static function align_collation_now(): bool {
		if ( null !== self::$context_override && defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING ) {
			return in_array( self::$context_override, array( 'admin', 'cron' ), true );
		}
		return ( defined( 'WP_CLI' ) && WP_CLI ) || is_admin() || wp_doing_cron();
	}

	/**
	 * init: the pending schema 8 conversion, retried until the translations table is aligned
	 * (one read of the autoloaded state otherwise). The admin, WP-CLI and WP-Cron convert. A
	 * front-end request probes the joins (two queries that read no rows) and converts inline only
	 * when they really fail and a conversion fixes them, so a site whose cron does not run is not
	 * left broken; while the lock is taken it does nothing.
	 */
	public static function maybe_align_collation(): void {
		if ( empty( self::collation_state()['pending'] ) ) {
			return;
		}
		if ( self::align_collation_now() ) {
			self::align_collation();
			return;
		}
		$state = self::check_collation();
		if ( 'collation' === $state['kind'] && $state['fixable'] ) {
			self::align_collation();
		}
	}

	/**
	 * Convert the translations table to the collation of wp_posts.post_type when it is in another
	 * collation of the same character set (the case MySQL cannot compare), under a mutex; the
	 * column collation is read again right before the ALTER, so a conversion another request just
	 * did is not repeated. Then check (check_collation()) and store the result; after a
	 * conversion, the post, term and comment query caches are invalidated (a persistent object
	 * cache may hold the empty results of the failed queries).
	 *
	 * @return array The state (see collation_state()) plus converted (bool) and locked (bool).
	 */
	public static function align_collation(): array {
		global $wpdb;
		$token = self::lock_collation();
		if ( '' === $token ) {
			return array_merge(
				self::collation_state(),
				array(
					'converted' => false,
					'locked'    => true,
				)
			);
		}
		try {
			$table     = self::table();
			$core      = self::core_collation();
			$ours      = self::column_collation( $table, 'element_type' );
			$failed    = '';
			$converted = false;
			if ( null !== $core && '' !== $ours && $ours !== $core[1] && self::same_charset( $ours, $core[1] ) ) {
				$suppress = $wpdb->suppress_errors( true );
				// Same character set: no data changes, the table and its indexes are rebuilt.
				$done = $wpdb->query( "ALTER TABLE `{$table}` CONVERT TO CHARACTER SET {$core[0]} COLLATE {$core[1]}" ); // phpcs:ignore WordPress.DB -- names checked in column_collation().
				$wpdb->suppress_errors( $suppress );
				if ( false === $done ) {
					$failed = '' !== $wpdb->last_error ? (string) $wpdb->last_error : 'ALTER TABLE failed.';
				} else {
					$converted = true;
				}
			}
			$state           = self::check_collation( false );
			$state['failed'] = $failed;
			// A failed ALTER (no privilege, a timeout) is not retried on every request: the notice
			// shows it and its button tries again.
			$state['pending'] = $state['fixable'] && '' === $failed;
			self::store_collation( $state );
			if ( $converted ) {
				wp_cache_set_posts_last_changed();
				if ( function_exists( 'wp_cache_set_terms_last_changed' ) ) {
					wp_cache_set_terms_last_changed();
				}
				if ( function_exists( 'wp_cache_set_comments_last_changed' ) ) {
					wp_cache_set_comments_last_changed();
				}
			}
			if ( ( $converted || '' !== $failed || 'ok' !== $state['kind'] ) && ! ( defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a schema change or a problem the site owner must see in the log.
				error_log( 'DeVorbaWP: collation of ' . $table . ' (' . $ours . ') vs ' . $wpdb->posts . '.post_type (' . ( null === $core ? '?' : $core[1] ) . '): ' . ( $converted ? 'converted' : 'not converted' ) . ( '' !== $failed ? '; conversion failed: ' . $failed : '' ) . ( '' !== $state['problem'] ? '; joins fail: ' . $state['problem'] : '' ) );
			}
			return array_merge(
				$state,
				array(
					'converted' => $converted,
					'locked'    => false,
				)
			);
		} finally {
			self::unlock_collation( $token );
		}
	}

	/**
	 * Take the conversion mutex: an option row inserted only if absent (INSERT IGNORE on the
	 * unique option_name), with its expiry, so a request that died holding it does not block for
	 * longer than LOCK_TTL. Returns the token, '' when another request holds it.
	 */
	private static function lock_collation(): string {
		global $wpdb;
		$token = wp_generate_uuid4();
		$now   = time();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND CAST( SUBSTRING_INDEX( option_value, '|', -1 ) AS UNSIGNED ) < %d", self::COLLATION_LOCK, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::COLLATION_LOCK, $token . '|' . ( $now + self::LOCK_TTL ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::COLLATION_LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return 0 === strpos( $held, $token . '|' ) ? $token : '';
	}

	private static function unlock_collation( string $token ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", self::COLLATION_LOCK, $wpdb->esc_like( $token . '|' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table = self::table();
		// The collation of the core tables the DeVorbaWP tables are joined with (0.8.2).
		$charset = self::charset_collate();
		$sql     = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  group_id bigint(20) unsigned NOT NULL,
  element_type varchar(60) NOT NULL,
  element_id bigint(20) unsigned NOT NULL,
  lang varchar(10) NOT NULL,
  source_lang varchar(10) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY element (element_type,element_id),
  KEY group_lang (group_id,lang),
  KEY type_lang (element_type,lang)
) {$charset};";
		dbDelta( $sql );

		$strings      = $wpdb->prefix . 'devorba_strings';
		$translations = $wpdb->prefix . 'devorba_string_translations';
		// Schema 5: auto_admin (1 = the last scan found the string only in admin code,
		// Scanner::is_admin_file()) and scope (0 = automatic, 1 = admin only, 2 = front end, set by
		// hand). Store::ADMIN_ONLY_SQL combines them.
		dbDelta(
			"CREATE TABLE {$strings} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  domain varchar(190) NOT NULL,
  context varchar(190) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL,
  value longtext NOT NULL,
  lang varchar(10) NOT NULL,
  key_hash char(32) NOT NULL,
  auto_admin tinyint(1) unsigned NOT NULL DEFAULT 0,
  scope tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY key_hash (key_hash),
  KEY domain (domain)
) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$translations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  string_id bigint(20) unsigned NOT NULL,
  lang varchar(10) NOT NULL,
  value longtext NOT NULL,
  updated datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY string_lang (string_id,lang),
  KEY lang (lang)
) {$charset};"
		);

		// Schema 4: where each scanned string appears in the code (at most a few file:line per string).
		$locations = $wpdb->prefix . 'devorba_string_locations';
		dbDelta(
			"CREATE TABLE {$locations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  string_id bigint(20) unsigned NOT NULL,
  file varchar(255) NOT NULL,
  line int(10) unsigned NOT NULL,
  PRIMARY KEY  (id),
  KEY string_id (string_id)
) {$charset};"
		);

		$log = self::import_log_table();
		dbDelta(
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL,
  trid bigint(20) unsigned NOT NULL DEFAULT 0,
  translation_id bigint(20) unsigned NOT NULL DEFAULT 0,
  group_id bigint(20) unsigned NOT NULL DEFAULT 0,
  element_type varchar(60) NOT NULL DEFAULT '',
  element_id bigint(20) unsigned NOT NULL DEFAULT 0,
  lang varchar(10) NOT NULL DEFAULT '',
  reason varchar(40) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY entry (kind,trid,translation_id),
  KEY reason (kind,reason)
) {$charset};"
		);

		update_option( 'devorba_db_version', DEVORBA_DB_VERSION );
	}
}
