<?php
/**
 * Deleting the WPML data after a migration (spec, section 11): the only operation of DeVorbaWP
 * that writes to WPML data, and it cannot be undone.
 *
 * What is deleted (description() says it to the user), nothing else; names are matched with
 * LIKE (wildcards escaped) and then checked again, strictly, in PHP:
 * - tables: names starting exactly with {$wpdb->prefix}icl_ (this site only: on a multisite,
 *   another site's {prefix}{id}_icl_* tables never match);
 * - options of this site's options table whose name starts with icl_, _icl_, _wpml_, wpml_,
 *   wpml-, wpml. or wpml( (case-insensitive, as MySQL compares option names: WPML(TM),
 *   WPML_Group_Keys...), and the transients and site transients (with their timeouts) whose
 *   name, after _transient_ / _site_transient_ / their timeout_, starts with wpml_, wpml-,
 *   wpml. or wpml(;
 * - the term hierarchies WPML stored per language: {taxonomy}_children_{language},
 *   {taxonomy}_children_all and {taxonomy}_children_ (exact names, of the registered taxonomies and
 *   the languages of the site; WordPress's own {taxonomy}_children stays);
 * - post meta _wpml_*, _icl_* and wpml_media_processed; term meta _wpml_* and _icl_*;
 * - user meta icl_*, wpml_*, _wpml_*, wpml-* and {$wpdb->prefix}wpml_* (per-site user options),
 *   on a single site only: on a multisite user meta is shared by every site, so it is skipped.
 * Left alone: every DeVorba table, option and meta, all content, the widget_*_icl options
 * (ruling W3, widget_icl_lang_sel_widget included), names that merely contain wpml
 * (rank_math_wpml_*, polylang_wpml_strings, rml_wpml_lang...), and the ACF field settings,
 * where the WPML compatibility module still reads the ACFML preference (S7).
 *
 * run() refuses on a multisite, and unless the site is migrated, no import is in progress, no WPML plugin or
 * add-on is active, the confirmation word was typed and a backup was confirmed; it holds the
 * import lock for the whole deletion (renewing it as it goes) and computes the list again under
 * it (never from the client). Every item deleted is recorded at once in devorba_wpml_cleanup,
 * merged across runs, so a run that stops halfway leaves a complete record; each run also
 * writes one entry in the import log. preview() is the same list, with counts, and writes
 * nothing.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class Cleanup {

	/**
	 * The confirmation word (Ș is U+0218, comma below).
	 */
	const WORD = "\u{0218}TERGE";

	/**
	 * Accepted spellings, compared exactly after NFC normalisation: comma-below Ș, cedilla Ş
	 * (U+015E, some Romanian keyboards) and no diacritic.
	 */
	const WORDS = array( "\u{0218}TERGE", "\u{015E}TERGE", 'STERGE' );

	/**
	 * Record of what was deleted, merged across runs (not autoloaded): started, time, runs,
	 * complete, user, tables (name => rows), options (names), meta (post/term/user => key => rows).
	 */
	const OPTION = 'devorba_wpml_cleanup';

	/**
	 * Recommended wait after the migration, in days (shown, not enforced).
	 */
	const RECOMMENDED_DAYS = 30;

	const TABLE_PREFIX = 'icl_';

	/**
	 * The name families of WPML: wpml_, wpml-, wpml. (locks) and wpml( (WPML(TM), WPML(ST)...).
	 */
	const WPML_FAMILIES = array( 'wpml_', 'wpml-', 'wpml.', 'wpml(' );

	/**
	 * Options: these prefixes, plus WPML_FAMILIES, plus each transient prefix followed by one of
	 * WPML_FAMILIES.
	 */
	const OPTION_PREFIXES    = array( 'icl_', '_icl_', '_wpml_' );
	const TRANSIENT_PREFIXES = array( '_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_' );

	/**
	 * Meta families: prefixes and exact keys per meta type. User meta also gets
	 * {$wpdb->prefix}wpml_ (user options of this site), see meta_rules().
	 */
	const META_RULES = array(
		'post' => array(
			'prefixes' => array( '_wpml_', '_icl_' ),
			'exact'    => array( 'wpml_media_processed' ),
		),
		'term' => array(
			'prefixes' => array( '_wpml_', '_icl_' ),
			'exact'    => array(),
		),
		'user' => array(
			'prefixes' => array( 'icl_', 'wpml_', '_wpml_', 'wpml-' ),
			'exact'    => array(),
		),
	);

	/**
	 * Meta rows deleted per query (filter devorba/import/cleanup_chunk).
	 */
	const CHUNK = 1000;

	/**
	 * Seconds between two renewals of the import lock during a run (filter
	 * devorba/import/cleanup_renew_interval).
	 */
	const RENEW_INTERVAL = 60;

	/**
	 * Refusal reasons of run() => HTTP status of the REST route (failed and others: 500).
	 */
	const HTTP_STATUS = array(
		'confirm'      => 400,
		'backup'       => 400,
		'multisite'    => 409,
		'not_migrated' => 409,
		'running'      => 409,
		'wpml_active'  => 409,
		'empty'        => 409,
		'locked'       => 409,
	);

	/**
	 * WPML plugins and add-ons, by plugin directory: these prefixes, and these exact names.
	 */
	const PLUGIN_PREFIXES = array( 'sitepress-', 'wpml-' );
	const PLUGIN_SLUGS    = array(
		'acfml',
		'woocommerce-multilingual',
		'ld-multilingual',
		'wp-seo-multilingual',
		'gravityforms-multilingual',
		'contact-form-7-multilingual',
		'buddypress-multilingual',
	);

	/**
	 * The record being written by run().
	 *
	 * @var array
	 */
	private $record = array();

	/**
	 * The engine holding the lock during run(), and when the lock was last renewed.
	 *
	 * @var Engine|null
	 */
	private $engine = null;

	/**
	 * @var int
	 */
	private $renewed = 0;

	/**
	 * True when $word, in Unicode NFC (when the intl extension is there), is exactly one of the
	 * accepted spellings: case-sensitive, nothing trimmed.
	 */
	public static function word_ok( string $word ): bool {
		if ( class_exists( '\Normalizer' ) ) {
			$normal = \Normalizer::normalize( $word, \Normalizer::FORM_C );
			$word   = is_string( $normal ) ? $normal : '';
		}
		return in_array( $word, self::WORDS, true );
	}

	/**
	 * Active WPML plugins and add-ons (plugin files), on this site or network-wide.
	 *
	 * @return string[]
	 */
	public static function active_wpml_plugins(): array {
		$plugins = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_map( 'strval', array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
		}
		$out = array();
		foreach ( $plugins as $file ) {
			$slug = strtolower( false !== strpos( $file, '/' ) ? (string) strstr( $file, '/', true ) : basename( $file, '.php' ) );
			$hit  = in_array( $slug, self::PLUGIN_SLUGS, true );
			foreach ( self::PLUGIN_PREFIXES as $prefix ) {
				$hit = $hit || 0 === strpos( $slug, $prefix );
			}
			if ( $hit ) {
				$out[] = $file;
			}
		}
		if ( array() === $out && defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$out[] = 'sitepress-multilingual-cms/sitepress.php';
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Days since the migration, or null when the site is not migrated.
	 */
	public static function days_since_migration(): ?int {
		$at = get_option( Checks::MIGRATED_OPTION, false );
		if ( false === $at ) {
			return null;
		}
		return max( 0, (int) floor( ( time() - (int) $at ) / DAY_IN_SECONDS ) );
	}

	/**
	 * The record of what was deleted (see OPTION), or null when nothing ever was.
	 */
	public static function last(): ?array {
		$last = get_option( self::OPTION, false );
		return is_array( $last ) ? $last : null;
	}

	/**
	 * User meta is shared by every site of a multisite: it is not deleted there.
	 */
	public static function skips_user_meta(): bool {
		return is_multisite();
	}

	/**
	 * What forbids the deletion now: [ [ reason, message ], ... ] (empty when nothing does).
	 * Reasons: multisite, not_migrated, running, wpml_active.
	 *
	 * @param array|null $state Engine state (read when null).
	 */
	public function blockers( ?array $state = null ): array {
		$state = null === $state ? ( new Engine() )->state() : $state;
		$out   = array();
		if ( Checks::is_multisite() ) {
			$out[] = array(
				'reason'  => 'multisite',
				'message' => __( 'This is a multisite install. DeVorbaWP supports single sites only: the WPML data cannot be deleted here.', 'devorba' ),
			);
		}
		if ( false === get_option( Checks::MIGRATED_OPTION, false ) ) {
			$out[] = array(
				'reason'  => 'not_migrated',
				'message' => __( 'This site has not been migrated yet. The WPML data can be deleted only after a finished import.', 'devorba' ),
			);
		}
		if ( '' !== (string) $state['step'] && empty( $state['done'] ) ) {
			$out[] = array(
				'reason'  => 'running',
				'message' => __( 'An import is in progress. Finish it or cancel it first.', 'devorba' ),
			);
		}
		$plugins = self::active_wpml_plugins();
		if ( array() !== $plugins ) {
			$out[] = array(
				'reason'  => 'wpml_active',
				/* translators: %s: plugin files. */
				'message' => sprintf( __( 'WPML plugins are still active: %s. Deactivate them first.', 'devorba' ), implode( ', ', $plugins ) ),
			);
		}
		return $out;
	}

	/**
	 * The WPML data that run() would delete, without writing anything: tables (name => rows),
	 * options (names), meta (post/term/user => key => rows; user is empty when skipped),
	 * user_meta_skipped, empty.
	 */
	public function preview(): array {
		global $wpdb;
		$tables = array();
		foreach ( $this->table_names() as $table ) {
			$rows = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL -- name checked by table_names().
			self::check_db();
			$tables[ $table ] = (int) $rows;
		}
		$options = $this->option_names();
		$meta    = array();
		foreach ( array_keys( self::META_RULES ) as $type ) {
			$meta[ $type ] = $this->meta_counts( $type );
		}
		return array(
			'tables'            => $tables,
			'options'           => $options,
			'meta'              => $meta,
			'user_meta_skipped' => self::skips_user_meta(),
			'empty'             => array() === $tables && array() === $options && array() === array_filter( $meta ),
		);
	}

	/**
	 * True when any WPML data is left (cheap: no row counts).
	 */
	public function has_data(): bool {
		if ( array() !== $this->table_names() || array() !== $this->option_names() ) {
			return true;
		}
		foreach ( array_keys( self::META_RULES ) as $type ) {
			if ( array() !== $this->meta_counts( $type, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Delete the WPML data. The list is computed again here, under the import lock; each item is
	 * added to the record (OPTION) as soon as it is gone.
	 *
	 * @param string $word   The confirmation word as typed (see word_ok()).
	 * @param bool   $backup The user confirmed a full backup.
	 * @return array The record, merged with earlier runs (see OPTION).
	 * @throws ImportError confirm, backup, locked, multisite, not_migrated, running, wpml_active, empty, failed.
	 */
	public function run( string $word, bool $backup ): array {
		if ( ! self::word_ok( $word ) ) {
			/* translators: %s: the confirmation word (IMPORT or ȘTERGE). */
			throw new ImportError( 'confirm', sprintf( __( 'Type %s, in capital letters, to confirm.', 'devorba' ), self::WORD ) );
		}
		if ( true !== $backup ) {
			throw new ImportError( 'backup', __( 'Confirm that you made a full backup of the database and the files.', 'devorba' ) );
		}
		return ( new Engine() )->exclusive(
			function ( array $state, Engine $engine ): array {
				$blockers = $this->blockers( $state );
				if ( array() !== $blockers ) {
					throw new ImportError( $blockers[0]['reason'], $blockers[0]['message'] );
				}
				$plan = $this->preview();
				if ( $plan['empty'] ) {
					throw new ImportError( 'empty', __( 'There is no WPML data left to delete.', 'devorba' ) );
				}
				$this->engine  = $engine;
				$this->renewed = time();
				$this->start_record();
				try {
					$this->drop_tables( $plan['tables'] );
					$this->delete_options( $plan['options'] );
					foreach ( $plan['meta'] as $type => $keys ) {
						$this->delete_meta( $type, array_keys( $keys ) );
					}
				} catch ( \Throwable $e ) {
					$this->log( 'wpml_data_partial' );
					throw $e instanceof ImportError ? $e : new ImportError( 'failed', $e->getMessage(), $e );
				} finally {
					$this->engine = null;
				}
				$this->record['complete'] = true;
				$this->save_record();
				$this->log( 'wpml_data_deleted' );
				return $this->record;
			}
		);
	}

	/**
	 * What deleting removes, in words (one line per family), for the screen and the CLI.
	 *
	 * @return string[]
	 */
	public static function description(): array {
		global $wpdb;
		$lines = array(
			/* translators: %s: table name prefix. */
			sprintf( __( 'Database tables whose name starts with %s.', 'devorba' ), $wpdb->prefix . self::TABLE_PREFIX ),
			sprintf(
				/* translators: 1: list of option name prefixes, 2: list of name prefixes. */
				__( 'Options whose name starts with %1$s, and the transients whose name starts with %2$s (upper or lower case).', 'devorba' ),
				implode( ', ', array_merge( self::OPTION_PREFIXES, self::WPML_FAMILIES ) ),
				implode( ', ', self::WPML_FAMILIES )
			),
			__( 'The term hierarchies WPML stored per language (options named {taxonomy}_children_{language}).', 'devorba' ),
			/* translators: %s: list of meta keys. */
			sprintf( __( 'Post meta: %s.', 'devorba' ), self::rule_text( 'post' ) ),
			/* translators: %s: list of meta keys. */
			sprintf( __( 'Term meta: %s.', 'devorba' ), self::rule_text( 'term' ) ),
		);
		if ( self::skips_user_meta() ) {
			$lines[] = __( 'User meta: not deleted on a multisite, where user meta is shared by every site.', 'devorba' );
		} else {
			/* translators: %s: list of meta keys. */
			$lines[] = sprintf( __( 'User meta: %s.', 'devorba' ), self::rule_text( 'user' ) );
		}
		$lines[] = __( 'Nothing else: the DeVorbaWP data, your content, the widget copies and the ACF field settings stay.', 'devorba' );
		$skipped = self::skipped_strings();
		if ( array() !== $skipped ) {
			$named = array();
			foreach ( $skipped as $domain => $n ) {
				$named[] = $domain . ' ' . (int) $n;
			}
			$lines[] = sprintf(
				/* translators: 1: number of strings, 2: comma-separated "domain count" pairs. */
				__( 'Warning: the last import skipped %1$d strings whose text domain matches no installed plugin or theme (%2$s). Their translations are deleted with the WPML data. If a domain in the list is still used on this site, first run the whole import again with: wp devorba import-wpml --reset --all-string-domains (it replaces the DeVorbaWP translation links and strings with the WPML data again: string translations edited in DeVorbaWP since the migration are lost).', 'devorba' ),
				(int) array_sum( array_map( 'intval', $skipped ) ),
				implode( ', ', $named )
			);
		}
		return $lines;
	}

	/**
	 * The strings the last import skipped as missing_domain: [ domain => n ] (its report).
	 *
	 * @return array<string,int>
	 */
	private static function skipped_strings(): array {
		$report = get_option( Engine::REPORT, array() );
		return isset( $report['steps']['strings']['missing_domains'] ) && is_array( $report['steps']['strings']['missing_domains'] ) ? $report['steps']['strings']['missing_domains'] : array();
	}

	private static function rule_text( string $type ): string {
		$rule  = self::meta_rules( $type );
		$parts = array();
		foreach ( $rule['prefixes'] as $prefix ) {
			$parts[] = $prefix . '*';
		}
		return implode( ', ', array_merge( $parts, $rule['exact'] ) );
	}

	/**
	 * A preview for display: [ section, item, value ] rows, first a summary row per family (zero
	 * included), then every item.
	 */
	public static function rows( array $preview ): array {
		$rows   = array();
		$add    = static function ( string $section, string $item, string $value ) use ( &$rows ): void {
			$rows[] = array(
				'section' => $section,
				'item'    => $item,
				'value'   => $value,
			);
		};
		$counts = static function ( array $keys ): string {
			return sprintf(
				/* translators: 1: number of rows, 2: number of keys. */
				__( '%1$s rows in %2$s keys', 'devorba' ),
				number_format_i18n( array_sum( $keys ) ),
				number_format_i18n( count( $keys ) )
			);
		};
		$labels  = self::meta_labels();
		$summary = __( 'Summary', 'devorba' );
		$add(
			$summary,
			__( 'Tables', 'devorba' ),
			sprintf(
				/* translators: 1: number of tables, 2: number of rows. */
				__( '%1$s tables, %2$s rows', 'devorba' ),
				number_format_i18n( count( $preview['tables'] ) ),
				number_format_i18n( array_sum( $preview['tables'] ) )
			)
		);
		/* translators: %s: number of options. */
		$add( $summary, __( 'Options', 'devorba' ), sprintf( __( '%s options (transients included)', 'devorba' ), number_format_i18n( count( $preview['options'] ) ) ) );
		foreach ( $labels as $type => $label ) {
			if ( 'user' === $type && ! empty( $preview['user_meta_skipped'] ) ) {
				$add( $summary, $label, __( 'not deleted on a multisite (shared by every site)', 'devorba' ) );
				continue;
			}
			$add( $summary, $label, $counts( (array) ( $preview['meta'][ $type ] ?? array() ) ) );
		}
		foreach ( $preview['tables'] as $table => $n ) {
			/* translators: %s: number of rows. */
			$add( __( 'Tables', 'devorba' ), (string) $table, sprintf( _n( '%s row', '%s rows', (int) $n, 'devorba' ), number_format_i18n( (int) $n ) ) );
		}
		foreach ( $preview['options'] as $option ) {
			$add( __( 'Options', 'devorba' ), (string) $option, '' );
		}
		foreach ( $labels as $type => $label ) {
			foreach ( (array) ( $preview['meta'][ $type ] ?? array() ) as $key => $n ) {
				/* translators: %s: number of rows. */
				$add( $label, (string) $key, sprintf( _n( '%s row', '%s rows', (int) $n, 'devorba' ), number_format_i18n( (int) $n ) ) );
			}
		}
		return $rows;
	}

	private static function meta_labels(): array {
		return array(
			'post' => __( 'Post meta', 'devorba' ),
			'term' => __( 'Term meta', 'devorba' ),
			'user' => __( 'User meta', 'devorba' ),
		);
	}

	/* ------------------------------------------------------------ matching */

	/**
	 * Tables of this site named {$wpdb->prefix}icl_*: listed with LIKE (wildcards escaped), then
	 * kept only on an exact prefix match and a plain name (letters, digits, _ and $).
	 *
	 * @return string[]
	 */
	private function table_names(): array {
		global $wpdb;
		$prefix = $wpdb->prefix . self::TABLE_PREFIX;
		$names  = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		self::check_db();
		$out = array();
		foreach ( (array) $names as $name ) {
			$name = (string) $name;
			if ( self::is_wpml_table( $name ) ) {
				$out[] = $name;
			}
		}
		sort( $out );
		return array_values( array_unique( $out ) );
	}

	private static function is_wpml_table( string $name ): bool {
		global $wpdb;
		$prefix = $wpdb->prefix . self::TABLE_PREFIX;
		return strlen( $name ) > strlen( $prefix ) && 0 === strpos( $name, $prefix ) && 1 === preg_match( '/^[A-Za-z0-9_$]+$/', $name );
	}

	/**
	 * Every option name prefix that marks WPML data (see OPTION_PREFIXES).
	 *
	 * @return string[]
	 */
	private static function option_prefixes(): array {
		$out = array_merge( self::OPTION_PREFIXES, self::WPML_FAMILIES );
		foreach ( self::TRANSIENT_PREFIXES as $transient ) {
			foreach ( self::WPML_FAMILIES as $family ) {
				$out[] = $transient . $family;
			}
		}
		return $out;
	}

	/**
	 * Names of the WPML options of this site's options table.
	 *
	 * @return string[]
	 */
	private function option_names(): array {
		global $wpdb;
		$where = array();
		$args  = array();
		foreach ( self::option_prefixes() as $prefix ) {
			$where[] = 'option_name LIKE %s';
			$args[]  = $wpdb->esc_like( $prefix ) . '%';
		}
		$hierarchies = self::hierarchy_options();
		if ( array() !== $hierarchies ) {
			$where[] = 'option_name IN (' . implode( ',', array_fill( 0, count( $hierarchies ), '%s' ) ) . ')';
			$args    = array_merge( $args, $hierarchies );
		}
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE " . implode( ' OR ', $where ) . ' ORDER BY option_name', $args ) );
		self::check_db();
		$out = array();
		foreach ( (array) $names as $name ) {
			$name = (string) $name;
			if ( self::is_wpml_option( $name, $hierarchies ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * @param string[] $hierarchies hierarchy_options(), read once by the caller.
	 */
	private static function is_wpml_option( string $name, array $hierarchies ): bool {
		return self::has_prefix( $name, self::option_prefixes() ) || in_array( $name, $hierarchies, true );
	}

	/**
	 * Names of the options where WPML keeps the term hierarchy of a taxonomy per language.
	 *
	 * @return string[]
	 */
	private static function hierarchy_options(): array {
		$suffixes = array_merge( array_map( 'strval', (array) \DeVorba\Core\Settings::get()['languages'] ), array( 'all', '' ) );
		$out      = array();
		foreach ( get_taxonomies() as $taxonomy ) {
			foreach ( $suffixes as $suffix ) {
				$name = $taxonomy . '_children_' . $suffix;
				// Never the hierarchy WordPress stores for a taxonomy with such a name.
				if ( '_children' !== substr( $name, -9 ) ) {
					$out[] = $name;
				}
			}
		}
		return $out;
	}

	/**
	 * Case-insensitive prefix match, with something after the prefix.
	 *
	 * @param string[] $prefixes
	 */
	private static function has_prefix( string $name, array $prefixes ): bool {
		foreach ( $prefixes as $prefix ) {
			if ( strlen( $name ) > strlen( $prefix ) && 0 === strncasecmp( $name, $prefix, strlen( $prefix ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Prefixes and exact keys of a meta type; user meta adds {$wpdb->prefix}wpml_.
	 */
	private static function meta_rules( string $type ): array {
		global $wpdb;
		$rule = self::META_RULES[ $type ];
		if ( 'user' === $type ) {
			$rule['prefixes'][] = $wpdb->prefix . 'wpml_';
		}
		return $rule;
	}

	/**
	 * Table and id column of a meta type.
	 */
	private static function meta_table( string $type ): string {
		global $wpdb;
		$tables = array(
			'post' => $wpdb->postmeta,
			'term' => $wpdb->termmeta,
			'user' => $wpdb->usermeta,
		);
		return $tables[ $type ];
	}

	private static function is_wpml_meta( string $type, string $key ): bool {
		$rule = self::meta_rules( $type );
		foreach ( $rule['exact'] as $exact ) {
			if ( 0 === strcasecmp( $key, $exact ) ) {
				return true;
			}
		}
		return self::has_prefix( $key, $rule['prefixes'] );
	}

	/**
	 * WPML meta keys of a type => rows ([] for user meta on a multisite). With $any, stop at the
	 * first key (row count 1): an existence check.
	 */
	private function meta_counts( string $type, bool $any = false ): array {
		global $wpdb;
		if ( 'user' === $type && self::skips_user_meta() ) {
			return array();
		}
		$rule  = self::meta_rules( $type );
		$where = array();
		$args  = array();
		foreach ( $rule['prefixes'] as $prefix ) {
			$where[] = 'meta_key LIKE %s';
			$args[]  = $wpdb->esc_like( $prefix ) . '%';
		}
		foreach ( $rule['exact'] as $exact ) {
			$where[] = 'meta_key = %s';
			$args[]  = $exact;
		}
		$table = self::meta_table( $type );
		$sql   = $any
			? "SELECT meta_key, 1 AS n FROM {$table} WHERE " . implode( ' OR ', $where ) . ' LIMIT 1'
			: "SELECT meta_key, COUNT(*) AS n FROM {$table} WHERE " . implode( ' OR ', $where ) . ' GROUP BY meta_key';
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		self::check_db();
		$out = array();
		foreach ( (array) $rows as $row ) {
			$key = (string) $row['meta_key'];
			if ( self::is_wpml_meta( $type, $key ) ) {
				$out[ $key ] = (int) $row['n'];
			}
		}
		ksort( $out );
		return $out;
	}

	/* ------------------------------------------------------------ deleting */

	/**
	 * DROP TABLE (this commits any open transaction: MySQL DDL).
	 *
	 * @param array $tables name => rows.
	 */
	private function drop_tables( array $tables ): void {
		global $wpdb;
		foreach ( $tables as $table => $rows ) {
			$table = (string) $table;
			if ( ! self::is_wpml_table( $table ) ) {
				throw new ImportError( 'failed', 'Refusing to drop a table that is not a WPML table: ' . $table );
			}
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery.SchemaChange -- name checked above.
			self::check_db();
			$this->record['tables'][ $table ] = (int) $rows;
			$this->save_record();
			$this->tick();
		}
	}

	/**
	 * @param string[] $options
	 */
	private function delete_options( array $options ): void {
		global $wpdb;
		$hierarchies = self::hierarchy_options();
		try {
			foreach ( $options as $option ) {
				$option = (string) $option;
				if ( ! self::is_wpml_option( $option, $hierarchies ) ) {
					throw new ImportError( 'failed', 'Refusing to delete an option that is not a WPML option: ' . $option );
				}
				// Straight from the table: delete_option() would run the hooks of WPML-named options.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $option ) );
				self::check_db();
				wp_cache_delete( $option, 'options' );
				if ( ! in_array( $option, $this->record['options'], true ) ) {
					$this->record['options'][] = $option;
				}
				$this->save_record();
				$this->tick();
			}
		} finally {
			// Also after a failure: no stale autoloaded value of a deleted option stays cached.
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/**
	 * Delete the meta of each key in chunks, recording the rows as they go.
	 *
	 * @param string[] $keys
	 */
	private function delete_meta( string $type, array $keys ): void {
		global $wpdb;
		if ( array() === $keys ) {
			return;
		}
		$table = self::meta_table( $type );
		$chunk = max( 1, (int) apply_filters( 'devorba/import/cleanup_chunk', self::CHUNK ) );
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( ! self::is_wpml_meta( $type, $key ) ) {
				throw new ImportError( 'failed', 'Refusing to delete meta that is not WPML meta: ' . $key );
			}
			do {
				$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE meta_key = %s LIMIT %d", $key, $chunk ) );
				self::check_db();
				$this->record['meta'][ $type ][ $key ] = (int) ( $this->record['meta'][ $type ][ $key ] ?? 0 ) + $n;
				$this->save_record();
				$this->tick();
			} while ( $n >= $chunk );
		}
		$group = $type . '_meta';
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( $group );
		} else {
			wp_cache_flush();
		}
	}

	/**
	 * Load the record of earlier runs (or a new one) and mark a new run.
	 */
	private function start_record(): void {
		$last         = self::last();
		$record       = array_replace(
			array(
				'started'  => time(),
				'time'     => time(),
				'runs'     => 0,
				'complete' => false,
				'user'     => 0,
				'tables'   => array(),
				'options'  => array(),
				'meta'     => array(),
			),
			null === $last ? array() : $last
		);
		$record['meta'] = array_replace(
			array(
				'post' => array(),
				'term' => array(),
				'user' => array(),
			),
			(array) $record['meta']
		);
		$record['runs']     = (int) $record['runs'] + 1;
		$record['time']     = time();
		$record['complete'] = false;
		$record['user']     = get_current_user_id();
		$this->record       = $record;
		$this->save_record();
	}

	private function save_record(): void {
		update_option( self::OPTION, $this->record, false );
	}

	/**
	 * Seconds between two renewals of the lock: the filter devorba/import/cleanup_renew_interval,
	 * kept within 0 (renew at every item) and half the lock TTL, so that the lock never expires
	 * between two renewals.
	 */
	public static function renew_interval(): int {
		$interval = (int) apply_filters( 'devorba/import/cleanup_renew_interval', self::RENEW_INTERVAL );
		return max( 0, min( $interval, (int) ( Engine::LOCK_TTL / 2 ) ) );
	}

	/**
	 * Renew the import lock when renew_interval() seconds passed since the last renewal.
	 */
	private function tick(): void {
		if ( null === $this->engine ) {
			return;
		}
		if ( time() - $this->renewed >= self::renew_interval() ) {
			$this->engine->renew_lock();
			$this->renewed = time();
		}
	}

	/**
	 * One entry per run in the import log: kind cleanup, translation_id = time, element_id = user,
	 * reason wpml_data_deleted (complete) or wpml_data_partial (stopped).
	 */
	private function log( string $reason ): void {
		global $wpdb;
		$wpdb->replace(
			Installer::import_log_table(),
			array(
				'kind'           => 'cleanup',
				'trid'           => 0,
				'translation_id' => time(),
				'group_id'       => 0,
				'element_type'   => '',
				'element_id'     => get_current_user_id(),
				'lang'           => '',
				'reason'         => $reason,
			)
		);
	}

	/**
	 * @throws ImportError failed, on the last database error.
	 */
	private static function check_db(): void {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error ) {
			throw new ImportError( 'failed', (string) $wpdb->last_error );
		}
	}
}
