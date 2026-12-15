<?php
/**
 * The update of a WooCommerce site from 0.6.x (spec §6), and the "Resync products" tool.
 *
 * Installer::migrate() (activation and the upgrade on load) calls migrate(), which queues the
 * work and runs it as soon as WooCommerce's types are registered, outside front-end views:
 * - the types translatable through the WooCommerce config (products, categories, tags, then
 *   variations and attributes) get a language row: the default language, a variation its
 *   product's (Ruling R8);
 * - the global attribute labels are registered as strings (R10);
 * - (0.6.x sites) variations made by hand on a translation are linked to the original variation
 *   with the same attributes (Variations::adopt()), so they are synced and share its stock
 *   instead of being duplicated; the ones that match none are listed in the admin notice;
 * - (0.6.x sites, and 0.7.0 sites at the update to 0.7.1) the originals whose translations miss
 *   variations are resynced (as Resync products does for one product), so every translated
 *   variable product gets its variations without pressing the button;
 * - once (option ALIGNED, R4): the stock of every translation group is set to the smallest stock
 *   of the group, the old values kept in _devorba_stock_before_align (the values before the latest alignment), and
 *   the admin notice lists the products changed;
 * - the review figures of every group are recounted (R14);
 * - (the WooCommerce switch turned on again after a time off, Toggle::on_enabled()) the old-site
 *   work above, stock alignment included, then every original with translations resynced, as
 *   Resync products does (edits made while off did not reach the translations).
 * The work is done within a time budget per request; a task stays queued, with its cursor
 * (STATE), until it is finished, and the next admin request continues it.
 * The same queue runs when WooCommerce is activated and when the site goes from one active
 * language to two or more.
 *
 * resync_all() saves every original product again so its translations get the copied fields,
 * the variations and the lookup rows (POST devorba/v1/woo/resync, Settings → Advanced).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Settings;
use DeVorba\Core\Sync;
use DeVorba\Core\Translations;
use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class Upgrade {

	/**
	 * Version of DeVorbaWP that aligned the stock (the alignment never runs again).
	 */
	const ALIGNED = 'devorba_woo_stock_aligned';

	/**
	 * Queued work: list of task names (backfill, labels, link, variations, align, reviews, resync); empty
	 * when none.
	 */
	const PENDING = 'devorba_woo_upgrade_pending';

	/**
	 * The admin notice: [ 'stock' => ids whose stock the alignment changed, 'unmatched' => hand-made
	 * variations linked to no original, 'time' => when the last of them was noted ]. Each run of
	 * the alignment (and of the linking) replaces its own list (fresh_start()), and turning the
	 * switch off deletes it (Toggle::on_disabled()): an old notice never reads as a new alignment.
	 */
	const NOTICE = 'devorba_notice_woo_stock_aligned';

	/**
	 * Stock a product held before the alignment.
	 */
	const BACKUP_META = '_devorba_stock_before_align';

	/**
	 * Last original product id handled by an unfinished resync.
	 */
	const RESYNC_CURSOR = 'devorba_woo_resync_cursor';

	const DISMISS_ACTION = 'devorba_dismiss_woo_stock_aligned';

	/**
	 * Progress of the tasks that work item by item (link, variations, align, reviews):
	 * task => [ 'cursor' => last id done, 'item' => id being done, 'tries' => attempts on it ].
	 */
	const STATE = 'devorba_woo_upgrade_state';

	/**
	 * Items read per query.
	 */
	const BATCH = 200;

	/**
	 * Attempts on one item before it is skipped (an item that stops the request every time).
	 */
	const MAX_TRIES = 3;

	/**
	 * Seconds of work per request in cron and WP-CLI (TIME_BUDGET_ADMIN in other requests: an admin
	 * page or an AJAX call must stay quick); filter devorba/woo/upgrade_time_budget. The rest
	 * continues on the next request (upgrade) or the next call (resync). At least one item is done.
	 */
	const TIME_BUDGET = 20;

	const TIME_BUDGET_ADMIN = 5;

	/**
	 * Lock held while run() works (value: when it expires, a Unix time): requests that overlap
	 * (several tabs, the heartbeat) do not do the same work twice.
	 */
	const LOCK = 'devorba_woo_upgrade_lock';

	/**
	 * Lock held while resync_all() works (same format as LOCK): a second tab or a double click
	 * gets a "busy" answer instead of resyncing the same products and counting their tries.
	 */
	const RESYNC_LOCK = 'devorba_woo_resync_lock';

	/**
	 * Seconds a lock outlives the time budget (the last item may run past it).
	 */
	const LOCK_MARGIN = 120;

	/**
	 * Resync product in progress: [ 'item' => id, 'tries' => attempts ].
	 */
	const RESYNC_ITEM = 'devorba_woo_resync_item';

	/**
	 * Hooks needed whether WooCommerce is active or not (Plugin::boot()).
	 */
	public static function register(): void {
		add_action( 'activated_plugin', array( __CLASS__, 'on_activated_plugin' ), 10, 1 );
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'on_settings_updated' ), 10, 2 );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_run' ) );
	}

	/**
	 * Work for a site that had translations before 0.7 (0.6.x), in this order: hand-made
	 * variations linked to their originals, the missing variations of the translations created,
	 * the stock aligned (once), the review figures recounted.
	 */
	const OLD_SITE_TASKS = array( 'link', 'variations', 'align', 'reviews' );

	/**
	 * Every task, in the order run() does them.
	 */
	const ORDER = array( 'backfill', 'labels', 'link', 'variations', 'align', 'reviews', 'resync' );

	/**
	 * Installer::migrate(): queue the WooCommerce part of the migration from schema $from (0 on a
	 * new install) and run it now when possible.
	 */
	public static function migrate( int $from ): void {
		if ( 0 === $from && ! get_option( self::ALIGNED ) ) {
			// No translation of 0.6.x to align.
			update_option( self::ALIGNED, DEVORBA_VERSION, false );
		}
		// From schema 6 (0.7.x) the work of 0.7 is done, or waits for the switch. With the switch
		// off nothing is queued (not even an empty queue): Toggle::on_enabled() queues the work,
		// the old-site part included while the stock was never aligned.
		if ( $from >= 6 || ! Toggle::enabled() ) {
			return;
		}
		$tasks = array( 'backfill', 'labels' );
		if ( $from > 0 ) {
			$tasks = array_merge( $tasks, self::OLD_SITE_TASKS );
		}
		// Without WooCommerce: on_activated_plugin() queues the work when it is turned on.
		if ( class_exists( 'WooCommerce' ) ) {
			self::queue( $tasks );
		}
	}

	/**
	 * Add $tasks to the queue, then run it when WooCommerce is ready.
	 *
	 * @param string[] $tasks
	 */
	public static function queue( array $tasks ): void {
		self::enqueue( $tasks );
		if ( self::ready() ) {
			self::run();
		}
	}

	/**
	 * Add $tasks to the queue and nothing else (no run): for callers inside an option hook, where
	 * maybe_run() picks the queue up on the next admin, cron or WP-CLI request.
	 *
	 * @param string[] $tasks
	 */
	public static function enqueue( array $tasks ): void {
		$pending = get_option( self::PENDING, array() );
		$pending = array_values( array_unique( array_merge( is_array( $pending ) ? $pending : array(), $tasks ) ) );
		// Autoloaded and kept (empty) once done: the check of every admin request costs no query.
		update_option( self::PENDING, $pending, true );
	}

	/**
	 * WooCommerce active, the integration loaded (not so in the request that activates a plugin:
	 * it starts after plugins_loaded) and the types registered (init has run).
	 */
	private static function ready(): bool {
		return class_exists( 'WooCommerce' ) && Module::$inits > 0 && did_action( 'init' ) > 0 && post_type_exists( 'product' );
	}

	/**
	 * wp_loaded: run the queued work in the admin, cron or WP-CLI, never on a front-end view, and
	 * not while a WPML import is running (it turns the switch on after its translations step). The
	 * import flag is read from the autoloaded options, as Admin\ImportNotices does: no query, also
	 * when the flag is absent (get_option() would query for a missing option until the
	 * notoptions cache knows it).
	 */
	public static function maybe_run(): void {
		$cli = defined( 'WP_CLI' ) && WP_CLI;
		if ( ! ( is_admin() || wp_doing_cron() || $cli ) || ! self::ready() ) {
			return;
		}
		$all = wp_load_alloptions();
		if ( isset( $all[ \DeVorba\Import\Engine::ACTIVE ] ) ) {
			return;
		}
		if ( get_option( self::PENDING ) ) {
			self::run();
		}
	}

	/**
	 * Run the queued work, task after task, within the time budget. A task leaves the queue only
	 * when it is finished; the next admin request continues where this one stopped.
	 */
	public static function run(): void {
		$budget = self::budget();
		$token  = self::lock( $budget + self::LOCK_MARGIN );
		if ( null === $token ) {
			// Another request is on it.
			return;
		}
		try {
			$deadline = microtime( true ) + $budget;
			foreach ( self::ORDER as $task ) {
				$pending = self::pending();
				if ( ! in_array( $task, $pending, true ) ) {
					continue;
				}
				if ( ! self::run_task( $task, $deadline ) ) {
					return;
				}
				update_option( self::PENDING, array_values( array_diff( self::pending(), array( $task ) ) ), true );
			}
		} finally {
			self::unlock( $token );
		}
	}

	/**
	 * The queue, read from the database (another request may have changed it).
	 *
	 * @return string[]
	 */
	private static function pending(): array {
		wp_cache_delete( self::PENDING, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$pending = get_option( self::PENDING, array() );
		return is_array( $pending ) ? $pending : array();
	}

	/**
	 * Seconds of work allowed to this request.
	 */
	private static function budget(): float {
		$default = ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ? self::TIME_BUDGET : self::TIME_BUDGET_ADMIN;
		/**
		 * Seconds of WooCommerce upgrade or resync work per request (at least one item is done).
		 *
		 * @param int $default 20 in cron and WP-CLI, 5 otherwise.
		 */
		return max( 0.0, (float) apply_filters( 'devorba/woo/upgrade_time_budget', $default ) );
	}

	/**
	 * Take the lock $name (LOCK or RESYNC_LOCK) for $seconds: a token, or null while another
	 * request holds it. Atomic in the database (INSERT IGNORE, or taking over an expired lock
	 * with a conditional UPDATE).
	 */
	public static function lock( float $seconds, string $name = self::LOCK ): ?string {
		global $wpdb;
		$now   = microtime( true );
		$token = sprintf( '%.6F', $now + $seconds );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$taken = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $token ) );
		if ( 0 === $taken ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$taken = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS DECIMAL(20,6)) < %f", $token, $name, $now ) );
		}
		wp_cache_delete( $name, 'options' );
		return 1 === $taken ? $token : null;
	}

	/**
	 * Release the lock $name taken with $token (a lock taken over since by another request stays).
	 */
	public static function unlock( string $token, string $name = self::LOCK ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $token ) );
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Run one task. Returns whether it finished.
	 */
	private static function run_task( string $task, float $deadline ): bool {
		switch ( $task ) {
			case 'backfill':
				self::backfill();
				return true;
			case 'labels':
				Attributes::register_labels();
				return true;
			case 'link':
				self::fresh_start( 'link', 'unmatched' );
				return self::steps( 'link', array( __CLASS__, 'translated_products' ), array( __CLASS__, 'link_product' ), $deadline );
			case 'variations':
				// Resync products creates variations too: never both at once (duplicates). While a
				// resync runs, the task waits for the next request.
				$token = self::lock( max( 0.0, $deadline - microtime( true ) ) + self::LOCK_MARGIN, self::RESYNC_LOCK );
				if ( null === $token ) {
					return false;
				}
				try {
					return self::steps( 'variations', array( __CLASS__, 'missing_variations' ), array( __CLASS__, 'resync_product' ), $deadline );
				} finally {
					self::unlock( $token, self::RESYNC_LOCK );
				}
			case 'align':
				if ( get_option( self::ALIGNED ) ) {
					return true;
				}
				if ( self::fresh_start( 'align', 'stock' ) ) {
					// The backups say what the stock was before this alignment (the notice says so):
					// those of an earlier one go. A resumed run keeps the ones it wrote.
					delete_metadata( 'post', 0, self::BACKUP_META, '', true );
				}
				$done = self::steps( 'align', array( __CLASS__, 'stock_groups' ), array( __CLASS__, 'align_and_note' ), $deadline );
				if ( $done ) {
					update_option( self::ALIGNED, DEVORBA_VERSION, false );
				}
				return $done;
			case 'reviews':
				return ! Module::active() || self::steps( 'reviews', array( __CLASS__, 'review_groups' ), array( __CLASS__, 'recount_group' ), $deadline );
			case 'resync':
				// Every original with translations saved again (as Resync products does), after the
				// switch was off (Toggle::on_enabled()). Never at the same time as a resync.
				$token = self::lock( max( 0.0, $deadline - microtime( true ) ) + self::LOCK_MARGIN, self::RESYNC_LOCK );
				if ( null === $token ) {
					return false;
				}
				try {
					return self::steps( 'resync', array( __CLASS__, 'resync_originals' ), array( __CLASS__, 'resync_product' ), $deadline );
				} finally {
					self::unlock( $token, self::RESYNC_LOCK );
				}
		}
		return true;
	}

	/**
	 * A run of $task that starts from the first item (no cursor stored: never run, finished
	 * before, or reset) drops the $list of the notice left by an earlier run: the notice then
	 * lists only what this run changes. A run continued after an interruption keeps it. Returns
	 * whether the run starts from the first item.
	 */
	private static function fresh_start( string $task, string $list ): bool {
		$state = get_option( self::STATE, array() );
		if ( is_array( $state ) && isset( $state[ $task ] ) ) {
			return false;
		}
		$notice = self::notice_lists();
		if ( ! $notice[ $list ] ) {
			return true;
		}
		$notice[ $list ] = array();
		if ( $notice['stock'] || $notice['unmatched'] ) {
			update_option( self::NOTICE, $notice, false );
		} else {
			delete_option( self::NOTICE );
		}
		return true;
	}

	/**
	 * Handle the items of $task one by one after its stored cursor, until none is left (true) or
	 * the deadline passed (false). The cursor and the item in progress are stored before each item:
	 * an item that stopped the request MAX_TRIES times is skipped.
	 *
	 * @param callable $next   ( int $after, int $limit ) => int[] ids in ascending order.
	 * @param callable $handle ( int $id ) => void.
	 */
	private static function steps( string $task, callable $next, callable $handle, float $deadline ): bool {
		$state  = get_option( self::STATE, array() );
		$state  = is_array( $state ) ? $state : array();
		$mine   = isset( $state[ $task ] ) && is_array( $state[ $task ] ) ? $state[ $task ] : array();
		$cursor = isset( $mine['cursor'] ) ? (int) $mine['cursor'] : 0;
		$item   = isset( $mine['item'] ) ? (int) $mine['item'] : 0;
		$tries  = isset( $mine['tries'] ) ? (int) $mine['tries'] : 0;
		$save   = static function ( array $value ) use ( $task ): void {
			$all = get_option( self::STATE, array() );
			$all = is_array( $all ) ? $all : array();
			if ( $value ) {
				$all[ $task ] = $value;
			} else {
				unset( $all[ $task ] );
			}
			update_option( self::STATE, $all, false );
		};
		for ( ;; ) {
			$ids = array_map( 'intval', (array) call_user_func( $next, $cursor, self::BATCH ) );
			if ( ! $ids ) {
				$save( array() );
				return true;
			}
			foreach ( $ids as $id ) {
				$tries = $id === $item ? $tries + 1 : 1;
				$item  = $id;
				if ( $tries <= self::MAX_TRIES ) {
					$save(
						array(
							'cursor' => $cursor,
							'item'   => $id,
							'tries'  => $tries,
						)
					);
					call_user_func( $handle, $id );
				}
				$cursor = $id;
				if ( microtime( true ) >= $deadline ) {
					$save( array( 'cursor' => $cursor ) );
					return false;
				}
			}
			$save( array( 'cursor' => $cursor ) );
		}
	}

	/**
	 * activated_plugin: WooCommerce turned on. Its types are not registered in this request; the
	 * work runs on the next admin request.
	 *
	 * @param mixed $plugin Plugin file.
	 */
	public static function on_activated_plugin( $plugin ): void {
		// Switch off: nothing to do; turning it on queues the work (Toggle::on_enabled()).
		if ( 'woocommerce/woocommerce.php' !== $plugin || ! Toggle::enabled() ) {
			return;
		}
		$tasks = array( 'backfill', 'labels' );
		if ( ! get_option( self::ALIGNED ) ) {
			// WooCommerce was off at the update from 0.6.x: its translations still need the work.
			$tasks = array_merge( $tasks, self::OLD_SITE_TASKS );
		}
		self::queue( $tasks );
	}

	/**
	 * After the plugin was updated from $previous (the stored devorba_version, '' when none): a
	 * site updated from 0.7.0 kept the translations of 0.6.x without their variations unless
	 * "Resync products" was pressed, so it gets the variations task. Only queued: the work runs
	 * on the next admin, cron or WP-CLI request (maybe_run()), never on a front-end view.
	 */
	public static function after_update( string $previous ): void {
		// Also with WooCommerce off: maybe_run() waits until it is active and ready.
		// Switch off (decided before this, in Installer::decide()): the site has no translated
		// products, so no translation misses its variations.
		if ( '' === $previous || version_compare( $previous, '0.7.0', '<' ) || version_compare( $previous, '0.7.1', '>=' ) || ! Toggle::enabled() ) {
			return;
		}
		$pending = get_option( self::PENDING, array() );
		$pending = is_array( $pending ) ? $pending : array();
		if ( ! in_array( 'variations', $pending, true ) ) {
			$pending[] = 'variations';
			update_option( self::PENDING, $pending, true );
		}
	}

	/**
	 * Drop the cursors of the item-by-item tasks (old-site work and resync), so their next run
	 * starts from the first item.
	 */
	public static function reset_cursors(): void {
		$state = get_option( self::STATE, array() );
		if ( is_array( $state ) && $state ) {
			update_option( self::STATE, array_diff_key( $state, array_flip( array_merge( self::OLD_SITE_TASKS, array( 'resync' ) ) ) ), false );
		}
	}

	/**
	 * The WPML import finished (Import\Engine::finish()): the imported product groups are in the
	 * state of a 0.6.x site (each translation with its own stock, variations of translations
	 * missing or unlinked, review figures per product). Queue the same work as the update from
	 * 0.6.x, from the start: the alignment marker of the fresh install is reset for this run and
	 * the cursors of the item-by-item tasks are dropped. Only queued (the import request stays
	 * short); without WooCommerce, its activation queues the work (on_activated_plugin()).
	 */
	public static function after_import(): void {
		delete_option( self::ALIGNED );
		self::reset_cursors();
		// Without WooCommerce or with the switch off: activating it, or turning the switch on,
		// queues the work (the marker is reset, so the old-site part comes with it).
		if ( ! class_exists( 'WooCommerce' ) || ! Toggle::enabled() ) {
			return;
		}
		$pending = get_option( self::PENDING, array() );
		$pending = array_values( array_unique( array_merge( is_array( $pending ) ? $pending : array(), array( 'backfill', 'labels' ), self::OLD_SITE_TASKS ) ) );
		update_option( self::PENDING, $pending, true );
	}

	/**
	 * update_option_devorba_settings: the site goes from one active language to two or more (the
	 * WooCommerce types become translatable in practice).
	 *
	 * @param mixed $old
	 * @param mixed $new
	 */
	public static function on_settings_updated( $old, $new ): void {
		$count = static function ( $value ): int {
			return is_array( $value ) && isset( $value['languages'] ) ? count( (array) $value['languages'] ) : 0;
		};
		$on = is_array( $new ) && ! empty( $new['integrations']['woocommerce'] );
		if ( $on && $count( $old ) < 2 && $count( $new ) >= 2 && class_exists( 'WooCommerce' ) ) {
			// Write only: this runs inside an option hook; maybe_run() starts the queue later.
			self::enqueue( array( 'backfill', 'labels' ) );
		}
	}

	/* ------------------------------------------------------------ Language rows ------------------------------------------------------------ */

	/**
	 * The types translatable through a config file (no choice in Settings → Content) get a
	 * language row for each item without one. A variation takes its product's language.
	 */
	private static function backfill(): void {
		Settings::flush_cache();
		$settings = Settings::get();
		$names    = Settings::translatable_names();
		// Types chosen in the settings were completed when they were saved.
		$done = array();
		foreach ( $names as $group => $list ) {
			$done[ $group ] = array();
			foreach ( $list as $name ) {
				if ( isset( $settings[ $group ][ $name ] ) ) {
					$done[ $group ][] = $name;
				}
			}
		}
		// Products first: their variations follow them.
		if ( in_array( 'product', $names['post_types'], true ) && ! in_array( 'product', $done['post_types'], true ) ) {
			Settings::backfill_language( 'post_types', 'product' );
			$done['post_types'][] = 'product';
		}
		if ( in_array( 'product_variation', $names['post_types'], true ) ) {
			self::backfill_variations();
		}
		Settings::backfill_enabled( $done );
	}

	/**
	 * Variations without a language row get their product's language, each in a group of its own.
	 */
	private static function backfill_variations(): void {
		global $wpdb;
		$table = Installer::table();
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT v.ID AS id, p.lang FROM {$wpdb->posts} v INNER JOIN {$table} p ON p.element_type = 'post_product' AND p.element_id = v.post_parent LEFT JOIN {$table} t ON t.element_type = 'post_product_variation' AND t.element_id = v.ID WHERE v.post_type = 'product_variation' AND t.id IS NULL ORDER BY v.ID LIMIT %d", self::BATCH ) );
			if ( ! $rows ) {
				break;
			}
			$values = array();
			$ids    = array();
			foreach ( $rows as $row ) {
				$values[] = $wpdb->prepare( "(0, 'post_product_variation', %d, %s)", (int) $row->id, (string) $row->lang );
				$ids[]    = (int) $row->id;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$inserted = (int) $wpdb->query( "INSERT IGNORE INTO {$table} (group_id, element_type, element_id, lang) VALUES " . implode( ',', $values ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "UPDATE {$table} SET group_id = id WHERE group_id = 0 AND element_type = 'post_product_variation' AND element_id IN (" . implode( ',', $ids ) . ')' );
			Translations::forget( 'post_product_variation', $ids );
		} while ( $inserted > 0 && count( $rows ) === self::BATCH );
	}

	/* ------------------------------------------------------------ Hand-made variations ------------------------------------------------------------ */

	/**
	 * Translated products after $after (ids ascending).
	 *
	 * @return int[]
	 */
	public static function translated_products( int $after, int $limit ): array {
		global $wpdb;
		$table = Installer::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT element_id FROM {$table} WHERE element_type = 'post_product' AND source_lang IS NOT NULL AND element_id > %d ORDER BY element_id LIMIT %d", $after, $limit ) ) );
	}

	/**
	 * Link the variations made by hand on a translated product (0.6.x) to the original variations
	 * with the same attributes (Variations::adopt()); the ones that match none go to the notice.
	 */
	public static function link_product( int $product_id ): void {
		if ( ! Module::active() || ! devorba_is_translatable_post_type( 'product_variation' ) ) {
			return;
		}
		$row      = Translations::row( 'post_product', $product_id );
		$original = null;
		foreach ( null === $row ? array() : Translations::group( (int) $row['group_id'] ) as $member ) {
			if ( 'post_product' === $member['type'] && null === $member['source'] ) {
				$original = (int) $member['id'];
			}
		}
		if ( null === $row || null === $original || $original === $product_id ) {
			return;
		}
		$result = Variations::adopt( $original, $product_id, (string) $row['lang'] );
		self::add_to_notice( 'unmatched', $result['unmatched'] );
	}

	/**
	 * Original products after $after (ids ascending) with a translation that misses the
	 * translation of one of their variations (not trashed): the 0.6.x translations, duplicated
	 * without variations. The variations task resyncs them.
	 *
	 * @return int[]
	 */
	public static function missing_variations( int $after, int $limit ): array {
		global $wpdb;
		$table = Installer::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT t.element_id FROM {$table} t INNER JOIN {$table} tr ON tr.group_id = t.group_id AND tr.element_type = 'post_product' AND tr.element_id <> t.element_id INNER JOIN {$wpdb->posts} v ON v.post_parent = t.element_id AND v.post_type = 'product_variation' AND v.post_status NOT IN ('trash', 'auto-draft') LEFT JOIN {$table} vr ON vr.element_type = 'post_product_variation' AND vr.element_id = v.ID WHERE t.element_type = 'post_product' AND t.source_lang IS NULL AND t.element_id > %d AND NOT EXISTS (SELECT 1 FROM {$table} x WHERE x.element_type = 'post_product_variation' AND x.group_id = vr.group_id AND x.lang = tr.lang) ORDER BY t.element_id LIMIT %d", $after, $limit ) ) );
	}

	/* ------------------------------------------------------------ Stock alignment ------------------------------------------------------------ */

	/**
	 * Groups of products or variations with more than one member, after $after (ascending).
	 *
	 * @return int[]
	 */
	public static function stock_groups( int $after, int $limit ): array {
		global $wpdb;
		$table = Installer::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT group_id FROM {$table} WHERE element_type IN ('post_product', 'post_product_variation') AND group_id > %d GROUP BY group_id HAVING COUNT(*) > 1 ORDER BY group_id LIMIT %d", $after, $limit ) ) );
	}

	/**
	 * Set the stock of every member of each translation group (products, variations) that
	 * manages its stock to the smallest stock of the group. Each member changed keeps its old
	 * stock in BACKUP_META (written once per alignment, the queued run dropping those of an earlier
	 * alignment when it starts over: a run repeated after an interruption keeps the true old
	 * value). Returns [ 'changed' => [ id => [ before, after ] ], 'groups' => groups changed ].
	 */
	public static function align_stock(): array {
		$changed = array();
		$groups  = 0;
		$last    = 0;
		do {
			$ids = self::stock_groups( $last, self::BATCH );
			foreach ( $ids as $group_id ) {
				$last = $group_id;
				$done = self::align_group( $group_id );
				if ( $done ) {
					++$groups;
					$changed += $done;
				}
			}
		} while ( count( $ids ) === self::BATCH );
		return array(
			'changed' => $changed,
			'groups'  => $groups,
		);
	}

	/**
	 * Align one group (step of the queued alignment): the changed members go to the notice.
	 */
	public static function align_and_note( int $group_id ): void {
		self::align_group( $group_id, true );
	}

	/**
	 * Align the stock of one group. Returns the members changed: id => [ before, after ]. With
	 * $note, they are added to the notice before the first write (an interrupted group is listed).
	 */
	private static function align_group( int $group_id, bool $note = false ): array {
		global $wpdb;
		$table = Installer::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT t.element_id, s.meta_value AS stock FROM {$table} t INNER JOIN {$wpdb->postmeta} s ON s.post_id = t.element_id AND s.meta_key = '_stock' INNER JOIN {$wpdb->postmeta} m ON m.post_id = t.element_id AND m.meta_key = '_manage_stock' AND m.meta_value = 'yes' WHERE t.group_id = %d AND t.element_type IN ('post_product', 'post_product_variation') ORDER BY t.element_id", $group_id ) );
		$stocks = array();
		foreach ( $rows as $row ) {
			if ( is_numeric( $row->stock ) ) {
				$stocks[ (int) $row->element_id ] = wc_stock_amount( $row->stock );
			}
		}
		if ( count( $stocks ) < 2 || count( array_unique( $stocks ) ) < 2 ) {
			return array();
		}
		$min = min( $stocks );
		// Every old value is kept before the first write: Stock copies a write to the siblings.
		$changed = array();
		foreach ( $stocks as $id => $qty ) {
			if ( $qty !== $min ) {
				add_post_meta( $id, self::BACKUP_META, $qty, true );
				$changed[ $id ] = array( $qty, $min );
			}
		}
		if ( $note ) {
			self::add_to_notice( 'stock', array_keys( $changed ) );
		}
		foreach ( array_keys( $changed ) as $id ) {
			$product = wc_get_product( $id );
			if ( $product instanceof \WC_Product ) {
				wc_update_product_stock( $product, $min, 'set' );
			}
		}
		return $changed;
	}

	/* ------------------------------------------------------------ Reviews ------------------------------------------------------------ */

	/**
	 * Groups of products with more than one member, after $after (ascending).
	 *
	 * @return int[]
	 */
	public static function review_groups( int $after, int $limit ): array {
		global $wpdb;
		$table = Installer::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT group_id FROM {$table} WHERE element_type = 'post_product' AND group_id > %d GROUP BY group_id HAVING COUNT(*) > 1 ORDER BY group_id LIMIT %d", $after, $limit ) ) );
	}

	/**
	 * Recount the review figures of one group (written on every member).
	 */
	public static function recount_group( int $group_id ): void {
		foreach ( Translations::group( $group_id ) as $member ) {
			if ( 'post_product' === $member['type'] ) {
				Reviews::recount( (int) $member['id'] );
				return;
			}
		}
	}

	/* ------------------------------------------------------------ Resync ------------------------------------------------------------ */

	/**
	 * Resync the next original products that have translations (from where the previous call
	 * stopped, the cursor saved after each product): their translations get the copied fields,
	 * the variations and the lookup rows. Stops after $batch products or the time budget (at
	 * least one product). $restart starts again from the first product. Returns
	 * [ 'done' => products resynced by this call, 'remaining' => products left, 'busy' => false ],
	 * or [ 'done' => 0, 'remaining' => products left, 'busy' => true ] without doing anything
	 * (no try counted, no restart) while another request resyncs, or while the upgrade queue
	 * creates missing variations (its variations task holds RESYNC_LOCK too).
	 */
	public static function resync_all( int $batch = 50, bool $restart = false ): array {
		$budget = self::budget();
		$token  = self::lock( $budget + self::LOCK_MARGIN, self::RESYNC_LOCK );
		if ( null === $token ) {
			return array(
				'done'      => 0,
				'remaining' => self::resync_remaining( (int) get_option( self::RESYNC_CURSOR, 0 ) ),
				'busy'      => true,
			);
		}
		try {
			if ( $restart ) {
				self::restart_resync();
			}
			return self::resync_batch( max( 1, $batch ), microtime( true ) + $budget );
		} finally {
			self::unlock( $token, self::RESYNC_LOCK );
		}
	}

	/**
	 * Where clause of the originals left to resync after a cursor (%d).
	 */
	private static function resync_where(): string {
		$table = Installer::table();
		return "t.element_type = 'post_product' AND t.source_lang IS NULL AND t.element_id > %d AND EXISTS (SELECT 1 FROM {$table} o WHERE o.group_id = t.group_id AND o.element_type = 'post_product' AND o.element_id <> t.element_id)";
	}

	/**
	 * Originals with translations after $after (ids ascending): the items of the resync task.
	 *
	 * @return int[]
	 */
	public static function resync_originals( int $after, int $limit ): array {
		global $wpdb;
		$table = Installer::table();
		$where = self::resync_where();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT t.element_id FROM {$table} t WHERE {$where} ORDER BY t.element_id LIMIT %d", $after, $limit ) ) );
	}

	/**
	 * Number of originals left to resync after $cursor.
	 */
	private static function resync_remaining( int $cursor ): int {
		global $wpdb;
		$table = Installer::table();
		$where = self::resync_where();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} t WHERE {$where}", $cursor ) );
	}

	/**
	 * One resync_all() batch, the lock held.
	 */
	private static function resync_batch( int $batch, float $deadline ): array {
		global $wpdb;
		$cursor   = (int) get_option( self::RESYNC_CURSOR, 0 );
		$table    = Installer::table();
		$where    = self::resync_where();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT t.element_id FROM {$table} t WHERE {$where} ORDER BY t.element_id LIMIT %d", $cursor, $batch ) ) );
		$done = 0;
		foreach ( $ids as $id ) {
			// The product in progress is recorded first: one that stops the request is retried,
			// and skipped after MAX_TRIES attempts.
			$item  = get_option( self::RESYNC_ITEM, array() );
			$tries = is_array( $item ) && isset( $item['item'], $item['tries'] ) && (int) $item['item'] === $id ? (int) $item['tries'] + 1 : 1;
			if ( $tries <= self::MAX_TRIES ) {
				update_option(
					self::RESYNC_ITEM,
					array(
						'item'  => $id,
						'tries' => $tries,
					),
					false
				);
				self::resync_product( $id );
				++$done;
			}
			delete_option( self::RESYNC_ITEM );
			update_option( self::RESYNC_CURSOR, $id, false );
			$cursor = $id;
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		$remaining = self::resync_remaining( $cursor );
		if ( 0 === $remaining ) {
			delete_option( self::RESYNC_CURSOR );
		}
		return array(
			'done'      => $done,
			'remaining' => $remaining,
			'busy'      => false,
		);
	}

	/**
	 * Whether a resync stopped before the end (the next resync_all() continues it).
	 */
	public static function resync_unfinished(): bool {
		return (int) get_option( self::RESYNC_CURSOR, 0 ) > 0;
	}

	/**
	 * Start the next resync_all() from the first product.
	 */
	public static function restart_resync(): void {
		delete_option( self::RESYNC_CURSOR );
		delete_option( self::RESYNC_ITEM );
	}

	/**
	 * Save an original product again for its translations (Sync, then the WooCommerce listeners
	 * of devorba/synced: CRUD save, lookup row, attributes, variations).
	 */
	public static function resync_product( int $product_id ): void {
		if ( ! Module::active() || 'product' !== get_post_type( $product_id ) ) {
			return;
		}
		Products::refresh_lookup( $product_id );
		Sync::resync( $product_id );
	}

	/* ------------------------------------------------------------ Notice ------------------------------------------------------------ */

	/**
	 * Add $ids to a list of the notice ('stock': stock changed by the alignment; 'unmatched':
	 * hand-made variations of a translation that match no original variation).
	 *
	 * @param int[] $ids
	 */
	private static function add_to_notice( string $list, array $ids ): void {
		if ( ! $ids ) {
			return;
		}
		$notice          = self::notice_lists();
		$notice[ $list ] = array_values( array_unique( array_merge( $notice[ $list ], array_map( 'intval', $ids ) ) ) );
		$notice['time']  = time();
		update_option( self::NOTICE, $notice, false );
	}

	/**
	 * The lists of the notice: [ 'stock' => ids, 'unmatched' => ids, 'time' => timestamp, 0 when
	 * unknown (a notice stored by 0.8.0) ].
	 */
	public static function notice_lists(): array {
		$stored = get_option( self::NOTICE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'stock'     => isset( $stored['stock'] ) ? array_map( 'intval', (array) $stored['stock'] ) : array(),
			'unmatched' => isset( $stored['unmatched'] ) ? array_map( 'intval', (array) $stored['unmatched'] ) : array(),
			'time'      => isset( $stored['time'] ) ? (int) $stored['time'] : 0,
		);
	}

	/**
	 * Links to the edit screens of $ids (a variation: its product's), at most 20, then "and N more".
	 *
	 * @param int[] $ids
	 */
	private static function notice_links( array $ids ): string {
		$links = array();
		foreach ( $ids as $id ) {
			// A variation is edited on its product's screen.
			$edit_id = 'product_variation' === get_post_type( $id ) ? (int) wp_get_post_parent_id( $id ) : $id;
			if ( $edit_id > 0 && ! isset( $links[ $edit_id ] ) ) {
				$links[ $edit_id ] = '<a href="' . esc_url( admin_url( 'post.php?post=' . $edit_id . '&action=edit' ) ) . '">' . esc_html( get_the_title( $edit_id ) ) . '</a>';
			}
		}
		$more = count( $links ) - 20;
		$html = implode( ', ', array_slice( $links, 0, 20 ) );
		if ( $more > 0 ) {
			/* translators: %d: number of products not listed. */
			$html .= ' ' . esc_html( sprintf( __( 'and %d more', 'devorba' ), $more ) );
		}
		return $html;
	}

	/**
	 * admin_notices: the products whose stock the alignment changed and the variations it could
	 * not link, until dismissed.
	 */
	public static function notice(): void {
		$lists = self::notice_lists();
		if ( ( ! $lists['stock'] && ! $lists['unmatched'] ) || ! ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION );
		$html    = '<div class="notice notice-warning devorba-woo-stock-aligned">';
		if ( $lists['stock'] ) {
			$count = count( $lists['stock'] );
			$title = $lists['time'] > 0
				/* translators: %s: date and time of the alignment, in the site's formats and timezone. */
				? sprintf( __( 'DeVorbaWP aligned the stock of your translated products on %s.', 'devorba' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $lists['time'] ) )
				: __( 'DeVorbaWP aligned the stock of your translated products.', 'devorba' );
			$html .= '<p><strong>' . esc_html( $title ) . '</strong> '
				. esc_html(
					sprintf(
						/* translators: %d: number of products and variations. */
						_n( 'The stock of %d product or variation was different in its translations. Each translation now has the smallest stock of its group, so nothing is sold beyond what is in stock. Check it and correct it by hand if needed; the old value is kept in the custom field _devorba_stock_before_align.', 'The stock of %d products and variations was different in their translations. Each translation now has the smallest stock of its group, so nothing is sold beyond what is in stock. Check them and correct them by hand if needed; the old values are kept in the custom field _devorba_stock_before_align.', $count, 'devorba' ),
						$count
					)
				)
				. '</p><p>' . self::notice_links( $lists['stock'] ) . '</p>';
		}
		if ( $lists['unmatched'] ) {
			$html .= '<p>' . esc_html__( 'Some translated products have variations that match no variation of the original product. They were left as they are, with a stock of their own: delete them or make their attributes match the original.', 'devorba' ) . '</p>'
				. '<p>' . self::notice_links( $lists['unmatched'] ) . '</p>';
		}
		$html .= '<p><a class="button" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Got it, hide this notice', 'devorba' ) . '</a></p></div>';
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}

	/**
	 * admin-post: hide the notice for good, then go back.
	 *
	 * @param bool $redirect Redirect back (false in tests).
	 */
	public static function dismiss_notice( $redirect = true ): void {
		if ( ! ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'devorba' ), 403 );
		}
		if ( false !== $redirect ) {
			check_admin_referer( self::DISMISS_ACTION );
		}
		delete_option( self::NOTICE );
		if ( false !== $redirect ) {
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
			exit;
		}
	}
}
