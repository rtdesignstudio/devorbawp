<?php
/**
 * Import engine: a resumable state machine that runs the import steps in batches.
 *
 * Steps run in order (settings, translations, acf, strings, verify), then the state is done.
 * Each step is a callable( array $state, int $batch ): array $state that processes one batch
 * from $state['cursor'] and returns the new state; it sets $state['step_complete'] = true when
 * the step has nothing left. An unregistered step fails (a site must never be marked migrated
 * with nothing imported); only under the test runner (DEVORBA_TESTING) is it a no-op. The state
 * is saved in an option (not autoloaded) only after a batch succeeds, so an interrupted batch is
 * simply run again.
 * A transient lock keeps two batches from running at the same time; it expires after five
 * minutes, so a crashed batch never blocks the import for good.
 *
 * When the last step completes the import is finished: the DeVorba caches are dropped, the
 * rewrite rules are regenerated, maintenance (V6) is turned off, the WooCommerce upgrade work is
 * queued for the imported product groups, the report is saved in
 * devorba_import_report (not autoloaded) and devorba_migrated_at is set, all before the done
 * state is saved: if finishing fails, the state stays on the verify step (run again) and the
 * error is reported.
 *
 * While an import is started and not finished, cancelled or reset, the small autoloaded option
 * devorba_import_active is set: the admin notice (Admin\ImportNotices) reads it, so sites
 * without an import never read the state option (not autoloaded) on every admin screen.
 *
 * Finishing and cancelling register the site strings again (title, tagline, declared admin
 * texts, widget titles; insert-only): start empties the string table, and only WPML strings
 * with complete translations are imported.
 *
 * Maintenance covers the data steps only: it is turned off when the verify step starts (the
 * data is in place and checking URLs can take long), when a step fails and on cancel; a later
 * successful batch of a data step turns it back on.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

use DeVorba\Core\Context;
use DeVorba\Core\Links;
use DeVorba\Core\Router;
use DeVorba\Core\Settings;
use DeVorba\Installer;
use DeVorba\Plugin;
use DeVorba\Strings\Options;
use DeVorba\Strings\Scanner;
use DeVorba\Strings\Store;
use DeVorba\Strings\Widgets;

defined( 'ABSPATH' ) || exit;

class Engine {

	const STATE    = 'devorba_import_state';
	const SNAPSHOT = 'devorba_import_snapshot';
	const LOCK     = 'devorba_import_lock';
	const LOCK_TTL = 300;
	const REPORT   = 'devorba_import_report';
	const ACTIVE   = 'devorba_import_active';

	const STEPS = array( 'settings', 'translations', 'acf', 'strings', 'verify' );
	const DONE  = 'done';

	const DEFAULT_BATCH = 200;
	const MAX_BATCH     = 2000;
	const LOG_LINES     = 20;

	/**
	 * Registered steps: name => callable.
	 *
	 * @var callable[]
	 */
	private static $steps = array();

	/**
	 * Token of the lock this instance holds ('' when none).
	 *
	 * @var string
	 */
	private $token = '';

	/**
	 * Register the callable of a step (one of STEPS), replacing the previous one.
	 */
	public static function register_step( string $name, callable $step ): void {
		if ( ! in_array( $name, self::STEPS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown import step: ' . $name );
		}
		self::$steps[ $name ] = $step;
	}

	/**
	 * Forget the registered steps (tests register their own).
	 */
	public static function reset_steps(): void {
		self::$steps = array();
	}

	/**
	 * The callable of a step. An unregistered step throws (run_batch() reports the step as
	 * failed); it is a no-op only under the test runner.
	 *
	 * @throws \LogicException
	 */
	private static function step_callable( string $name ): callable {
		if ( isset( self::$steps[ $name ] ) ) {
			return self::$steps[ $name ];
		}
		if ( ! defined( 'DEVORBA_TESTING' ) || ! DEVORBA_TESTING ) {
			/* translators: %s: step name. */
			throw new \LogicException( sprintf( __( 'The import step %s is not available.', 'devorba' ), $name ) );
		}
		return static function ( array $state ): array {
			$state['step_complete'] = true;
			return $state;
		};
	}

	public static function defaults(): array {
		return array(
			'step'    => '',
			'cursor'  => 0,
			'totals'  => array(),
			'done'    => false,
			'started' => 0,
			'updated' => 0,
			'log'     => array(),
			'opts'    => array(
				'batch'              => self::DEFAULT_BATCH,
				'maintenance'        => 0,
				// URLs of the list captured before the migration: the verification fails when a
				// list was given and not compared.
				'compare'            => 0,
				// 1: also import the strings of plugins and themes that are not installed.
				'all_string_domains' => 0,
			),
			'error'   => '',
		);
	}

	/**
	 * The saved state (idle defaults when no import was started): step ('' when idle), cursor,
	 * totals, done, started, updated, log (last 20 lines), opts, error.
	 */
	public function state(): array {
		$stored = get_option( self::STATE, array() );
		$state  = array_replace( self::defaults(), is_array( $stored ) ? $stored : array() );
		$state['log']  = array_values( (array) $state['log'] );
		$state['opts'] = array_replace( self::defaults()['opts'], (array) $state['opts'] );
		return $state;
	}

	/**
	 * Start an import: snapshot the DeVorba settings, empty the DeVorba translation and string
	 * tables, and set the first step. Refused on a migrated site, while an import is in progress
	 * or while the lock is held.
	 *
	 * @param array $opts batch (rows per batch), maintenance (0/1), compare_urls (URLs captured
	 *                    before the migration, checked by the verify step), all_string_domains
	 *                    (0/1: also import the strings of plugins and themes not installed).
	 * @throws ImportError
	 */
	public function start( array $opts ): void {
		$this->lock();
		try {
			if ( false !== get_option( Checks::MIGRATED_OPTION, false ) ) {
				throw new ImportError( 'migrated', __( 'This site was already migrated. Reset the import first.', 'devorba' ) );
			}
			$current = $this->fresh_state();
			if ( '' !== $current['step'] && empty( $current['done'] ) ) {
				throw new ImportError( 'running', __( 'An import is already in progress. Resume it or cancel it first.', 'devorba' ) );
			}
			$this->begin( $opts, false );
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Start over on a migrated site: reset() and start() under one lock, so that no other
	 * process runs in between and a start that fails before it writes anything (the lock, then
	 * the snapshot, come first) leaves the migration marker, the finished state and its report in
	 * place.
	 * The caller must have asked the user for an explicit confirmation.
	 *
	 * @param array $opts As for start().
	 * @throws ImportError confirm, running, locked.
	 */
	public function restart( bool $confirmed, array $opts ): void {
		if ( true !== $confirmed ) {
			throw new ImportError( 'confirm', __( 'A reset needs an explicit confirmation.', 'devorba' ) );
		}
		$this->lock();
		try {
			$current = $this->fresh_state();
			if ( '' !== $current['step'] && empty( $current['done'] ) ) {
				throw new ImportError( 'running', __( 'An import is in progress. Cancel it instead.', 'devorba' ) );
			}
			$this->begin( $opts, true );
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Put the site language (WPLANG) back as it was before the import: absent (false) or its value.
	 * Stored as it was, also a locale whose language pack is not installed (WordPress's sanitizing
	 * would keep the import's value then).
	 *
	 * @param mixed $previous
	 */
	private static function restore_site_language( $previous ): void {
		if ( false === $previous ) {
			delete_option( 'WPLANG' );
			return;
		}
		$previous = is_scalar( $previous ) ? (string) $previous : '';
		$keep     = static function ( $value, $option = '', $original = null ) use ( $previous ) {
			return $original === $previous ? $previous : $value;
		};
		add_filter( 'sanitize_option_WPLANG', $keep, 10, 3 );
		try {
			update_option( 'WPLANG', $previous );
		} finally {
			remove_filter( 'sanitize_option_WPLANG', $keep, 10 );
		}
	}

	/**
	 * The writes of a start (the caller holds the lock and checked the preconditions), in this
	 * order: the snapshot (with $restart, also copies of the tables), the state of an import in
	 * progress, then prepare(): the migration marker and the old report go before the tables are
	 * emptied. A request that dies on the way never leaves a site marked migrated without its
	 * DeVorba data (the deletion of the WPML data needs the marker), and can always be cancelled.
	 */
	private function begin( array $opts, bool $restart ): void {
		// The strings step reads the active code afresh (kept for the rest of this run).
		StringDomains::reset();
		// The compare list first: a list the database refuses stops the start before it writes
		// anything else (never an import that silently skips the comparison).
		Verify::cleanup();
		$compare  = Verify::save_compare_list( isset( $opts['compare_urls'] ) && is_array( $opts['compare_urls'] ) ? $opts['compare_urls'] : array() );
		$settings = get_option( Settings::OPTION, null );
		$previous = null;
		if ( $restart ) {
			// What a cancel puts back: the earlier migration (its tables, marker, report and state).
			$this->back_up_tables();
			$previous = array(
				'migrated' => get_option( Checks::MIGRATED_OPTION, false ),
				'report'   => get_option( self::REPORT, false ),
				'state'    => get_option( self::STATE, false ),
			);
		}
		// Throws when the database refuses it: nothing was emptied yet.
		Verify::store(
			self::SNAPSHOT,
			array(
				'previous'    => $previous,
				'exists'      => null !== $settings,
				'settings'    => $settings,
				// The stock alignment marker: the import resets it (Upgrade::after_import()); a cancel
				// that leaves the WooCommerce switch off puts it back.
				'aligned'     => get_option( \DeVorba\Integrations\Woocommerce\Upgrade::ALIGNED, false ),
				'pending'     => get_option( \DeVorba\Integrations\Woocommerce\Upgrade::PENDING, false ),
				'dismissed'   => get_option( \DeVorba\Integrations\Woocommerce\Toggle::DISMISSED, false ),
				'was_off'     => get_option( \DeVorba\Integrations\Woocommerce\Toggle::WAS_OFF, false ),
				// The settings step may set the site language (WPLANG, a core option): false when absent.
				'wplang'      => get_option( 'WPLANG', false ),
				// The settings step writes the admin texts of WPML String Translation: false when absent.
				'admin_texts' => get_option( \DeVorba\Config\Reader::IMPORTED_OPTION, false ),
				'taken'       => time(),
			)
		);
		$batch = isset( $opts['batch'] ) ? (int) $opts['batch'] : self::DEFAULT_BATCH;
		$state = array_replace(
			self::defaults(),
			array(
				'step'      => self::STEPS[0],
				// Until the tables are empty: a request that dies before leaves an import in progress,
				// which empties them when it continues, and which can be cancelled.
				'preparing' => true,
				'started'   => time(),
				'opts'    => array(
					'batch'              => $batch > 0 ? min( $batch, self::MAX_BATCH ) : self::DEFAULT_BATCH,
					'maintenance'        => empty( $opts['maintenance'] ) ? 0 : 1,
					'compare'            => $compare,
					'all_string_domains' => empty( $opts['all_string_domains'] ) ? 0 : 1,
				),
			)
		);
		$state   = self::log( $state, __( 'Import started.', 'devorba' ) );
		$warning = Verify::compare_warning( isset( $opts['compare_urls'] ) && is_array( $opts['compare_urls'] ) ? $opts['compare_urls'] : array() );
		if ( '' !== $warning ) {
			$state = self::log( $state, $warning );
		}
		$this->save( $state );
		update_option( self::ACTIVE, 1, true );
		$this->save( $this->prepare( $state ) );
		if ( $state['opts']['maintenance'] ) {
			Maintenance::on();
		} elseif ( $restart ) {
			Maintenance::off();
		}
	}

	/**
	 * Remove the marker and report of an earlier migration, then empty the tables (see begin()).
	 * Returns the state without the 'preparing' flag, not saved.
	 */
	private function prepare( array $state ): array {
		delete_option( Checks::MIGRATED_OPTION );
		delete_option( self::REPORT );
		$this->empty_tables();
		unset( $state['preparing'] );
		return $state;
	}

	/**
	 * A cancel that stopped halfway emptied the tables: the import can only be cancelled again.
	 *
	 * @throws ImportError cancelling.
	 */
	private static function refuse_cancelling( array $state ): void {
		if ( ! empty( $state['cancelling'] ) ) {
			throw new ImportError( 'cancelling', __( 'The cancel of this import did not finish, so the import cannot continue. Cancel it again.', 'devorba' ) );
		}
	}

	/**
	 * Give the list of URLs captured before the migration to an import in progress (a resumed
	 * CLI import with --compare-urls), as long as the verification has not queued its URLs yet.
	 * Returns the URLs kept.
	 *
	 * @param string[] $urls
	 * @throws ImportError not_started, compare_late, locked.
	 */
	public function attach_compare_list( array $urls ): int {
		$this->lock();
		try {
			$state = $this->fresh_state();
			if ( '' === $state['step'] || ! empty( $state['done'] ) ) {
				throw new ImportError( 'not_started', __( 'No import is in progress.', 'devorba' ) );
			}
			self::refuse_cancelling( $state );
			if ( 'verify' === $state['step'] && isset( $state[ Verify::PHASE ] ) ) {
				throw new ImportError( 'compare_late', __( 'The verification of this import already queued its URLs: the list cannot be added now. Run the command again without --compare-urls to finish the import, or start the import again with the list.', 'devorba' ) );
			}
			$kept                     = Verify::save_compare_list( $urls );
			$state['opts']['compare'] = $kept;
			$this->save( $state );
			return $kept;
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Run one batch of the current step and advance when the step is complete. Returns the new
	 * state (unchanged once done).
	 *
	 * @throws ImportError not_started, locked, step_failed.
	 */
	public function run_batch(): array {
		$state = $this->state();
		if ( '' === $state['step'] ) {
			throw new ImportError( 'not_started', __( 'No import is in progress.', 'devorba' ) );
		}
		if ( ! empty( $state['done'] ) ) {
			return $state;
		}
		$this->lock();
		try {
			// Read again under the lock: another batch may have finished meanwhile.
			$state = $this->fresh_state();
			if ( '' === $state['step'] || ! empty( $state['done'] ) ) {
				return $state;
			}
			self::refuse_cancelling( $state );
			// Set again when the start died before it (nothing is written when it is there).
			update_option( self::ACTIVE, 1, true );
			if ( ! empty( $state['preparing'] ) ) {
				$state = $this->prepare( $state );
				$this->save( $state );
			}
			$step = (string) $state['step'];
			try {
				$next = call_user_func( self::step_callable( $step ), $state, (int) $state['opts']['batch'] );
			} catch ( \Throwable $e ) {
				Maintenance::off();
				$state['error'] = $e->getMessage();
				/* translators: 1: step name, 2: error message. */
				$this->save( self::log( $state, sprintf( __( 'Step %1$s failed: %2$s', 'devorba' ), $step, $e->getMessage() ) ) );
				/* translators: 1: step name, 2: error message. */
				throw new ImportError( 'step_failed', sprintf( __( 'Step %1$s failed: %2$s', 'devorba' ), $step, $e->getMessage() ), $e );
			}
			if ( ! is_array( $next ) ) {
				$next = $state;
			}
			// The engine owns these keys.
			foreach ( array( 'step', 'started', 'opts', 'done' ) as $key ) {
				$next[ $key ] = $state[ $key ];
			}
			$next['error'] = '';
			// Engine-owned too: whether enable_shop() already ran (after the translations step).
			$next['shop'] = ! empty( $state['shop'] );
			if ( ! empty( $next['step_complete'] ) ) {
				$index          = array_search( $step, self::STEPS, true );
				$following      = false === $index ? null : ( self::STEPS[ $index + 1 ] ?? null );
				$next['step']   = null === $following ? self::DONE : $following;
				$next['cursor'] = 0;
				$next['done']   = null === $following;
				/* translators: %s: step name. */
				$next = self::log( $next, sprintf( __( 'Step %s complete.', 'devorba' ), $step ) );
			}
			if ( 'translations' === $step && ! empty( $next['step_complete'] ) ) {
				// The shop items are translatable from here on, so the verification samples them.
				self::enable_shop();
				$next['shop'] = true;
			}
			unset( $next['step_complete'] );
			if ( $next['done'] ) {
				$next = self::log( $next, __( 'Import finished.', 'devorba' ) );
				try {
					$this->finish( $next );
				} catch ( \Throwable $e ) {
					Maintenance::off();
					// Not done: the verify step runs again from its start, then finishing again.
					$retry = $state;
					unset( $retry[ Verify::PHASE ] );
					$retry['cursor'] = 0;
					$retry['error']  = $e->getMessage();
					/* translators: %s: error message. */
					$this->save( self::log( $retry, sprintf( __( 'Finishing the import failed: %s', 'devorba' ), $e->getMessage() ) ) );
					/* translators: %s: error message. */
					throw new ImportError( 'finish_failed', sprintf( __( 'Finishing the import failed: %s', 'devorba' ), $e->getMessage() ), $e );
				}
				try {
					$this->save( $next );
				} catch ( ImportError $e ) {
					// Not marked migrated while the saved state is not done.
					delete_option( Checks::MIGRATED_OPTION );
					throw $e;
				}
				// Only now nothing is left to cancel, and the queued shop work may run.
				delete_option( self::ACTIVE );
				$snapshot = get_option( self::SNAPSHOT, false );
				delete_option( self::SNAPSHOT );
				if ( is_array( $snapshot ) && ! empty( $snapshot['previous'] ) ) {
					self::drop_backup();
				}
			} else {
				$this->save( $next );
				if ( 'verify' === $next['step'] ) {
					Maintenance::off();
				} elseif ( $next['opts']['maintenance'] && ! Maintenance::active() ) {
					Maintenance::on();
				}
			}
			return $this->state();
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Cancel an import in progress (V7): restore the settings snapshot, empty the DeVorba
	 * tables the import fills and register the site strings again. WPML data is never touched.
	 * No-op when nothing was started. Not undone: the devorba_lang key the settings step added to
	 * widget instances and the devorba_translate key the ACF step added to field settings (both
	 * read by DeVorbaWP only). The site is not migrated afterwards (the marker goes too), unless
	 * the import replaced an earlier migration (restart()): its translation links, strings, marker
	 * and report are put back.
	 *
	 * While a batch holds the lock it throws 'locked' with a message to try again; a lock left by
	 * a batch that died is reclaimed by lock() after LOCK_TTL (5 minutes). The lock is never
	 * broken here: a live batch would then save its state over the cancel.
	 *
	 * @throws ImportError locked, finished.
	 */
	public function cancel(): void {
		$current = $this->fresh_state();
		if ( '' === $current['step'] ) {
			return;
		}
		try {
			$this->lock();
		} catch ( ImportError $e ) {
			throw new ImportError( 'locked', __( 'An import batch is running (or stopped less than 5 minutes ago): try the cancel again in a few minutes (the lock expires after 5 minutes).', 'devorba' ), $e );
		}
		try {
			// Read again under the lock: a batch may have finished the import meanwhile.
			$state = $this->fresh_state();
			if ( '' === $state['step'] ) {
				return;
			}
			if ( ! empty( $state['done'] ) ) {
				throw new ImportError( 'finished', __( 'The import is finished and cannot be cancelled. Use a reset to import again.', 'devorba' ) );
			}
			// From here on the import cannot continue, only be cancelled again (refuse_cancelling()).
			$state['cancelling'] = true;
			$this->save( $state );
			// The switcher items the import created in menus (also those of a batch whose state
			// was not saved: they carry the import's marker).
			SwitcherMenus::remove_created(
				array_merge(
					(array) ( $state['report']['switcher']['created'] ?? array() ),
					SwitcherMenus::marked( (string) (int) ( $state['started'] ?? 0 ) )
				)
			);
			$snapshot = get_option( self::SNAPSHOT, false );
			if ( is_array( $snapshot ) ) {
				// Restoring the settings may turn the WooCommerce switch off again (the import turned
				// it on): not a "no" to the offer to turn it on.
				$dismissed = array_key_exists( 'dismissed', $snapshot ) ? $snapshot['dismissed'] : get_option( \DeVorba\Integrations\Woocommerce\Toggle::DISMISSED, false );
				if ( ! empty( $snapshot['exists'] ) ) {
					// Throws when the database refuses it: the import can be cancelled again.
					Verify::store( Settings::OPTION, $snapshot['settings'], null );
				} else {
					delete_option( Settings::OPTION );
				}
				if ( false === $dismissed ) {
					delete_option( \DeVorba\Integrations\Woocommerce\Toggle::DISMISSED );
				}
				if ( array_key_exists( 'wplang', $snapshot ) ) {
					self::restore_site_language( $snapshot['wplang'] );
				}
				if ( array_key_exists( 'admin_texts', $snapshot ) ) {
					delete_option( \DeVorba\Config\Reader::IMPORTED_OPTION );
					if ( false !== $snapshot['admin_texts'] ) {
						add_option( \DeVorba\Config\Reader::IMPORTED_OPTION, $snapshot['admin_texts'], '', false );
					}
				}
				Settings::flush_cache();
				if ( ! \DeVorba\Integrations\Woocommerce\Toggle::enabled() ) {
					// Back off: the shop work the import queued must not run when the switch is turned
					// on later (on_enabled() queues it again), and the alignment marker is as before.
					delete_option( \DeVorba\Integrations\Woocommerce\Upgrade::PENDING );
					if ( array_key_exists( 'was_off', $snapshot ) ) {
						// Turning the switch off again marked it for a resync: as before the import.
						if ( false === $snapshot['was_off'] ) {
							delete_option( \DeVorba\Integrations\Woocommerce\Toggle::WAS_OFF );
						} else {
							update_option( \DeVorba\Integrations\Woocommerce\Toggle::WAS_OFF, $snapshot['was_off'], false );
						}
					}
					if ( array_key_exists( 'aligned', $snapshot ) ) {
						if ( false === $snapshot['aligned'] ) {
							delete_option( \DeVorba\Integrations\Woocommerce\Upgrade::ALIGNED );
						} else {
							update_option( \DeVorba\Integrations\Woocommerce\Upgrade::ALIGNED, $snapshot['aligned'], false );
						}
					}
				}
				if ( ! empty( $snapshot['previous'] ) && \DeVorba\Integrations\Woocommerce\Toggle::enabled() ) {
					// The shop data of the earlier migration is back: so is the state of its upgrade.
					foreach ( array( 'aligned' => \DeVorba\Integrations\Woocommerce\Upgrade::ALIGNED, 'pending' => \DeVorba\Integrations\Woocommerce\Upgrade::PENDING ) as $key => $option ) {
						if ( false === ( $snapshot[ $key ] ?? false ) ) {
							delete_option( $option );
						} else {
							update_option( $option, $snapshot[ $key ], 'pending' === $key );
						}
					}
				}
				// Dropped, not rebuilt here: the restored settings may turn the WooCommerce
				// integration off (or on), and it is loaded (or not) at boot, so only the next request
				// builds the rules with the right routes.
				delete_option( 'rewrite_rules' );
				Context::reset();
			}
			$previous = is_array( $snapshot ) && isset( $snapshot['previous'] ) && is_array( $snapshot['previous'] ) ? $snapshot['previous'] : null;
			$this->empty_tables();
			if ( null !== $previous ) {
				// Throws when a copy fails: the import stays in progress and can be cancelled again.
				$this->restore_tables();
			}
			Verify::cleanup();
			// A cancelled import never leaves the site marked migrated (a start removes an older
			// marker; a finish whose state was not saved may have set it), except by the earlier
			// migration that a restarted import replaced, which is back.
			if ( null !== $previous && false !== $previous['report'] ) {
				Verify::store( self::REPORT, $previous['report'] );
			}
			if ( null !== $previous && false !== $previous['migrated'] ) {
				Verify::store( Checks::MIGRATED_OPTION, $previous['migrated'], true );
			} else {
				delete_option( Checks::MIGRATED_OPTION );
			}
			Maintenance::off();
			self::register_site_strings();
			// The state after everything it stands for, then what a second cancel would need.
			if ( null !== $previous && false !== $previous['state'] ) {
				Verify::store( self::STATE, $previous['state'] );
			} else {
				delete_option( self::STATE );
			}
			delete_option( self::ACTIVE );
			delete_option( self::SNAPSHOT );
			if ( null !== $previous ) {
				self::drop_backup();
			}
		} finally {
			$this->unlock();
		}
	}

	/**
	 * WooCommerce: a site with translated products (WooCommerce Multilingual) keeps its shop
	 * translated, so the switch is turned on (which queues the shop migration): align the stock of
	 * the imported groups, create the missing variations of the translations and recount the
	 * reviews, in the background (queued only; Upgrade::maybe_run() waits for the import to end).
	 * after_import() first: it resets the alignment marker, so that turning the switch on queues the
	 * old-site tasks too (also when WooCommerce is inactive now).
	 */
	private static function enable_shop(): void {
		\DeVorba\Integrations\Woocommerce\Upgrade::after_import();
		if ( \DeVorba\Integrations\Woocommerce\Toggle::translated_count() > 0 ) {
			\DeVorba\Integrations\Woocommerce\Toggle::set( true );
		}
	}

	/**
	 * Finish the import (called with the done state, before it is saved): caches, rewrite
	 * rules, maintenance off, report, the site strings (after the verification counted the
	 * imported ones), then the migration marker, so that a failure before the end leaves the site
	 * not migrated.
	 */
	private function finish( array $state ): void {
		self::clear_caches();
		Router::flush();
		// The stored term hierarchies were built before the import (by WPML or an older version).
		Plugin::clear_term_hierarchies();
		Maintenance::off();
		Verify::store( self::REPORT, Verify::build_report( $state ) );
		self::register_site_strings();
		// Done when the translations step finished; here only for an import whose translations
		// step ended under an older version (no 'shop' flag). Not twice: after_import() would drop
		// the alignment marker and the cursors of work already queued again.
		if ( empty( $state['shop'] ) ) {
			self::enable_shop();
		}
		// Autoloaded explicitly: Compat\Wpml\TermSlugs::active() reads it from the autoloaded
		// options, and the site's default (wp_default_autoload_value) may say otherwise.
		update_option( Checks::MIGRATED_OPTION, time(), true );
		Verify::cleanup();
	}

	/**
	 * Register the site strings again (insert-only): the title, tagline and declared admin
	 * texts, and the widget titles. start() emptied the string table.
	 */
	private static function register_site_strings(): void {
		Options::register_all();
		Widgets::register_all();
	}

	/**
	 * Drop every DeVorba cache: translation rows and string maps (object cache group), the
	 * strings version, the settings memo, the slug map and the language context.
	 */
	public static function clear_caches(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( Store::CACHE_GROUP );
		} else {
			wp_cache_flush();
		}
		Store::invalidate();
		// The Overview numbers count translation links, written here with plain SQL.
		\DeVorba\Admin\Stats::forget();
		Settings::flush_cache();
		Links::flush_slug_cache();
		Context::reset();
	}

	/**
	 * Allow a new import on a migrated site: forget the migration marker, the finished state and
	 * its report. The caller must have asked the user for an explicit confirmation.
	 *
	 * @throws ImportError confirm, running, locked.
	 */
	public function reset( bool $confirmed ): void {
		if ( true !== $confirmed ) {
			throw new ImportError( 'confirm', __( 'A reset needs an explicit confirmation.', 'devorba' ) );
		}
		$this->lock();
		try {
			$state = $this->fresh_state();
			if ( '' !== $state['step'] && empty( $state['done'] ) ) {
				throw new ImportError( 'running', __( 'An import is in progress. Cancel it instead.', 'devorba' ) );
			}
			self::drop_backup();
			StringDomains::reset();
			delete_option( Checks::MIGRATED_OPTION );
			delete_option( self::SNAPSHOT );
			delete_option( self::STATE );
			delete_option( self::REPORT );
			delete_option( self::ACTIVE );
			Verify::cleanup();
			Maintenance::off();
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Run $fn( array $state, Engine $engine ) while holding the import lock (the state is read
	 * again under it), so that no import batch, cancel, reset or other exclusive operation runs at
	 * the same time. A long $fn calls $engine->renew_lock() now and then. Returns what $fn returns.
	 *
	 * @return mixed
	 * @throws ImportError locked.
	 */
	public function exclusive( callable $fn ) {
		$this->lock();
		try {
			return $fn( $this->fresh_state(), $this );
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Extend the lock this instance holds by another LOCK_TTL (its time is now): for work that may
	 * run longer than the TTL. Throws when the lock is no longer ours (it expired and was taken or
	 * purged), so that the caller stops instead of running unprotected.
	 *
	 * @throws ImportError locked.
	 */
	public function renew_lock(): void {
		global $wpdb;
		$lost = new ImportError( 'locked', __( 'The import lock was lost (it expired). Nothing more was changed; run the operation again.', 'devorba' ) );
		if ( '' === $this->token ) {
			throw $lost;
		}
		$token = (string) strstr( $this->token, '|', true ) . '|' . time();
		if ( wp_using_ext_object_cache() ) {
			if ( get_transient( self::LOCK ) !== $this->token ) {
				throw $lost;
			}
			set_transient( self::LOCK, $token, self::LOCK_TTL );
		} else {
			$name    = '_transient_' . self::LOCK;
			$timeout = '_transient_timeout_' . self::LOCK;
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, $this->token ) );
			self::forget_lock_cache();
			if ( 1 !== (int) $changed && $token !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) ) {
				throw $lost;
			}
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", (string) ( time() + self::LOCK_TTL ), $timeout ) );
			self::forget_lock_cache();
		}
		$this->token = $token;
	}

	/**
	 * State read past the object cache (another process may have written it).
	 */
	private function fresh_state(): array {
		wp_cache_delete( self::STATE, 'options' );
		return $this->state();
	}

	/**
	 * Save the state, only while this instance still holds the lock (a batch whose lock expired
	 * and was taken by another process, or by a cancel, must not write its state over theirs).
	 * A state the database refuses (invalid data, a lost connection) throws: the next batch would
	 * otherwise run the same work again, forever.
	 *
	 * @throws ImportError locked, save_failed.
	 */
	private function save( array $state ): void {
		if ( ! $this->holds_lock() ) {
			throw new ImportError( 'locked', __( 'This import batch lost its lock (it ran too long, and another process took over): it stopped without saving.', 'devorba' ) );
		}
		$state['updated'] = time();
		$state['log']     = array_slice( array_values( (array) $state['log'] ), -self::LOG_LINES );
		Verify::store( self::STATE, $state );
	}

	/**
	 * Append a timestamped line to the state log (steps use it for their summaries).
	 */
	public static function log( array $state, string $line ): array {
		$state['log'][] = gmdate( 'H:i:s' ) . ' ' . $line;
		return $state;
	}

	/**
	 * Empty the DeVorba translation, import log, string and string location tables (DELETE, not TRUNCATE: TRUNCATE commits
	 * an open transaction) and drop every cached read of them.
	 */
	private function empty_tables(): void {
		global $wpdb;
		foreach ( self::tables() as $table ) {
			if ( ! self::sql( "DELETE FROM {$table}" ) ) {
				/* translators: 1: option name, 2: database error. */
				throw new ImportError( 'save_failed', sprintf( __( 'The import could not save %1$s: %2$s', 'devorba' ), $table, $wpdb->last_error ) );
			}
		}
		self::forget_tables();
	}

	/**
	 * The tables the import fills.
	 *
	 * @return string[]
	 */
	private static function tables(): array {
		return array( Installer::table(), Installer::import_log_table(), Store::strings_table(), Store::translations_table(), Store::locations_table() );
	}

	/**
	 * Suffix of the copies of the tables kept while a restarted import runs.
	 */
	const BACKUP_SUFFIX = '_bak';

	/**
	 * TEMPORARY under the test runner: creating and dropping such a table does not end the
	 * transaction a test runs in.
	 */
	private static function backup_kind(): string {
		return defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING ? 'TEMPORARY TABLE' : 'TABLE';
	}

	/**
	 * Copy the tables before a restarted import empties them.
	 *
	 * @throws ImportError backup_failed: nothing was changed.
	 */
	private function back_up_tables(): void {
		self::drop_backup();
		foreach ( self::tables() as $table ) {
			$copy = $table . self::BACKUP_SUFFIX;
			if ( ! self::sql( 'CREATE ' . self::backup_kind() . " {$copy} LIKE {$table}" ) || ! self::sql( "INSERT INTO {$copy} SELECT * FROM {$table}" ) ) {
				self::drop_backup();
				throw new ImportError( 'backup_failed', __( 'The DeVorbaWP data of the earlier migration could not be copied (it is put back if you cancel the new import). Nothing was changed. Check the free space of the database and its CREATE TABLE privilege.', 'devorba' ) );
			}
		}
	}

	/**
	 * Fill the tables (emptied by the caller) from their copies. The copies stay until
	 * drop_backup(), so a restore that stops halfway can run again.
	 *
	 * @throws ImportError restore_failed.
	 */
	private function restore_tables(): void {
		foreach ( self::tables() as $table ) {
			if ( ! self::sql( "INSERT INTO {$table} SELECT * FROM {$table}" . self::BACKUP_SUFFIX ) ) {
				throw new ImportError( 'restore_failed', __( 'The DeVorbaWP data of the earlier migration could not be put back. Its copy is kept: cancel the import again.', 'devorba' ) );
			}
		}
		self::forget_tables();
	}

	/**
	 * Drop the copies of the tables.
	 */
	private static function drop_backup(): void {
		foreach ( self::tables() as $table ) {
			self::sql( 'DROP ' . self::backup_kind() . " IF EXISTS {$table}" . self::BACKUP_SUFFIX );
		}
	}

	/**
	 * Run a statement on the plugin's own tables; false when it fails.
	 */
	private static function sql( string $sql ): bool {
		global $wpdb;
		return false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB -- table names only.
	}

	/**
	 * Drop what is cached of the tables, after they were emptied or restored.
	 */
	private static function forget_tables(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( Store::CACHE_GROUP );
		} else {
			wp_cache_flush();
		}
		// A new strings version: maps cached under the old one are never served again.
		update_option( Store::VERSION_OPTION, str_replace( '.', '', (string) microtime( true ) ) . '-' . wp_generate_password( 8, false ), true );
		Store::reset_state();
		Store::forget_stats();
		\DeVorba\Admin\Stats::forget();
		// Its string ids are gone.
		delete_option( Scanner::LAST_SCAN_OPTION );
	}

	/**
	 * Take the lock atomically, or throw. With a persistent object cache the transient lives in
	 * the cache (wp_cache_add is atomic); otherwise in the options table, as the usual transient
	 * rows (value and timeout):
	 * - the lock row holds "token|time taken"; an expired lock is purged with one conditional
	 *   DELETE of both rows, which matches only while the timeout row is in the past AND the
	 *   lock row itself is older than the TTL: a lock another process renewed or just took (its
	 *   timeout row not written yet) is never removed;
	 * - both rows are inserted with one INSERT IGNORE, and the lock is ours only if its row holds
	 *   our token. A row left alone by a crash heals: a lone lock row gets a timeout row here (so
	 *   it expires), a lone timeout row is overwritten by the process that takes the lock.
	 *
	 * @throws ImportError locked.
	 */
	private function lock(): void {
		global $wpdb;
		$token = wp_generate_uuid4() . '|' . time();
		if ( wp_using_ext_object_cache() ) {
			$taken = wp_cache_add( self::LOCK, $token, 'transient', self::LOCK_TTL );
		} else {
			$name    = '_transient_' . self::LOCK;
			$timeout = '_transient_timeout_' . self::LOCK;
			$wpdb->query(
				$wpdb->prepare(
					"DELETE l, t FROM {$wpdb->options} l JOIN {$wpdb->options} t ON t.option_name = %s WHERE l.option_name = %s AND CAST( t.option_value AS UNSIGNED ) < %d AND CAST( SUBSTRING_INDEX( l.option_value, '|', -1 ) AS UNSIGNED ) < %d",
					$timeout,
					$name,
					time(),
					time() - self::LOCK_TTL
				)
			);
			$expires = (string) ( time() + self::LOCK_TTL );
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no'), (%s, %s, 'no')", $name, $token, $timeout, $expires ) );
			$taken = $token === $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( $taken ) {
				// The timeout row may predate us (left by a crash): make it ours.
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $expires, $timeout ) );
			}
			self::forget_lock_cache();
		}
		if ( ! $taken ) {
			throw new ImportError( 'locked', __( 'Another import batch is running. Try again in a moment; if the import was stopped by force, wait up to 5 minutes.', 'devorba' ) );
		}
		$this->token = $token;
	}

	/**
	 * Release the lock if this instance still holds it (never another process's lock).
	 */
	private function unlock(): void {
		global $wpdb;
		if ( '' === $this->token ) {
			return;
		}
		if ( wp_using_ext_object_cache() ) {
			if ( get_transient( self::LOCK ) === $this->token ) {
				delete_transient( self::LOCK );
			}
		} else {
			$name    = '_transient_' . self::LOCK;
			$timeout = '_transient_timeout_' . self::LOCK;
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $this->token ) );
			// The timeout row goes only while no lock row exists (another process may hold one now).
			$wpdb->query( $wpdb->prepare( "DELETE t FROM {$wpdb->options} t LEFT JOIN {$wpdb->options} l ON l.option_name = %s WHERE t.option_name = %s AND l.option_id IS NULL", $name, $timeout ) );
			self::forget_lock_cache();
		}
		$this->token = '';
	}

	/**
	 * Whether the lock is still the one this instance took (read from the database, not a cache).
	 */
	private function holds_lock(): bool {
		global $wpdb;
		if ( '' === $this->token ) {
			return false;
		}
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_get( self::LOCK, 'transient', true ) === $this->token;
		}
		return $this->token === $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . self::LOCK ) );
	}

	private static function forget_lock_cache(): void {
		wp_cache_delete( '_transient_' . self::LOCK, 'options' );
		wp_cache_delete( '_transient_timeout_' . self::LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
