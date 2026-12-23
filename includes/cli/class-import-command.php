<?php
/**
 * WP-CLI: wp devorba import-wpml (full import, or --dry-run), wp devorba capture-urls and
 * wp devorba cleanup-wpml (delete the WPML data after the migration).
 *
 * run_dry_run(), run_import(), run_capture() and run_cleanup() hold the logic and return data (testable
 * without WP-CLI output); the command methods print and set the exit code.
 *
 * @package DeVorba
 */

namespace DeVorba\Cli;

use DeVorba\Core\Links;
use DeVorba\Core\Settings;
use DeVorba\Import\Analysis;
use DeVorba\Import\Checks;
use DeVorba\Import\Cleanup;
use DeVorba\Import\DbUrls;
use DeVorba\Import\Engine;
use DeVorba\Import\FormatReport;
use DeVorba\Import\ImportError;
use DeVorba\Import\Source;
use DeVorba\Import\Verify;

defined( 'ABSPATH' ) || exit;

class ImportCommand {

	/**
	 * Rows per batch when --batch is not given.
	 */
	const CLI_BATCH = 1000;

	/**
	 * Most attempts while another process holds the import lock (2 s apart).
	 */
	const LOCK_RETRIES = 30;

	/**
	 * Register the commands when running under WP-CLI. Also while WPML is active: the dry run
	 * then tells the user to deactivate it, and capture-urls reads the site's sitemap.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'devorba import-wpml', __CLASS__ );
			\WP_CLI::add_command( 'devorba capture-urls', array( new self(), 'capture' ) );
			\WP_CLI::add_command( 'devorba cleanup-wpml', array( new self(), 'cleanup' ) );
		}
	}

	/**
	 * Import the WPML data of this site into DeVorbaWP.
	 *
	 * Runs the preflight checks, asks for a confirmation (make a backup
	 * first), then runs every step in batches with a progress bar: settings,
	 * translation links, ACF field modes, strings, verification. An import
	 * that was interrupted is resumed. WPML data is only read.
	 *
	 * Exit codes: 0 done and verified; 1 failed or refused (nothing is
	 * marked as migrated); 2 done, but the verification found problems.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Run the checks and the analysis only. Nothing is written.
	 *
	 * [--batch=<rows>]
	 * : Rows per batch.
	 * ---
	 * default: 1000
	 * ---
	 *
	 * [--[no-]maintenance]
	 * : Show visitors a 503 maintenance page during the import (default).
	 * Use --no-maintenance to keep the site open.
	 *
	 * [--compare-urls=<file>]
	 * : URLs captured before the migration (one per line, see capture-urls).
	 * The verification checks that each one still answers 200.
	 *
	 * [--reset]
	 * : Allow a new import on a migrated site (asks its own confirmation).
	 *
	 * [--all-string-domains]
	 * : Also import the strings of plugins and themes that are not installed on this site.
	 *
	 * [--yes]
	 * : Answer yes to the confirmations.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba import-wpml --dry-run
	 *     wp devorba import-wpml --compare-urls=urls-before.txt
	 *     wp devorba import-wpml --reset --yes
	 *     wp devorba import-wpml --reset --all-string-domains
	 *
	 * @param array $args       Positional arguments (none).
	 * @param array $assoc_args Flags.
	 */
	public function __invoke( $args = array(), $assoc_args = array() ): void {
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$this->dry_run_command( $assoc_args );
			return;
		}
		$yes = ! empty( $assoc_args['yes'] );
		$bar     = null;
		$last    = '';
		$index   = 0;
		$printed = false;
		$result  = $this->run_import(
			$assoc_args,
			array(
				'confirm_reset' => static function () use ( $yes ): void {
					if ( ! $yes ) {
						\WP_CLI::confirm( __( 'Reset the import? The migration marker and the last import report are removed so that the WPML data can be imported again; the new import replaces the DeVorbaWP languages, translation links and strings. If you cancel the new import before it finishes, the earlier migration is put back.', 'devorba' ) );
					}
				},
				'confirm'       => static function () use ( $yes ): void {
					if ( ! $yes ) {
						\WP_CLI::confirm( __( 'Make a full backup of the database before you continue. The import replaces the DeVorbaWP languages, settings, translation links and strings of this site with the WPML data (WPML data is only read). Continue?', 'devorba' ) );
					}
				},
				'warning'       => static function ( string $message ): void {
					\WP_CLI::warning( $message );
				},
				'checks'        => static function ( array $checks ) use ( &$printed ): void {
					if ( Checks::has_blocking( $checks ) ) {
						self::print_checks( $checks );
						$printed = true;
					}
				},
				'progress'      => static function ( array $state ) use ( &$bar, &$last, &$index ): void {
					if ( null === $bar ) {
						$bar = \WP_CLI\Utils\make_progress_bar( __( 'Importing', 'devorba' ), count( Engine::STEPS ) );
					}
					$line = (string) end( $state['log'] );
					if ( '' !== $line && $line !== $last ) {
						\WP_CLI::log( $line );
						$last = $line;
					}
					$now = array_search( $state['step'], Engine::STEPS, true );
					$now = false === $now ? count( Engine::STEPS ) : (int) $now;
					if ( $now > $index ) {
						$bar->tick( $now - $index );
						$index = $now;
					}
				},
			)
		);
		if ( null !== $bar ) {
			$bar->finish();
		}
		if ( 1 === $result['exit'] ) {
			\WP_CLI::error( $result['message'] );
			return;
		}
		\WP_CLI::line( '' );
		\WP_CLI::line( (string) $result['report']['text'] );
		if ( 2 === $result['exit'] ) {
			\WP_CLI::warning( $result['message'] );
			\WP_CLI::halt( 2 );
			return;
		}
		\WP_CLI::success( $result['message'] );
	}

	/**
	 * Full import, without output: checks, confirmation hooks, then the start (with reset, the
	 * reset and the start under one lock: Engine::restart), or the resume of an interrupted import; then every batch until done.
	 * Nothing is reset or started unless the checks passed and both confirmations were given.
	 * Any error ends in exit 1 with its message.
	 *
	 * @param array $a     Flags: reset, batch, no-maintenance (or maintenance => false, as WP-CLI
	 *                     parses --no-maintenance), compare-urls, all-string-domains.
	 * @param array $hooks confirm_reset() (with reset) then confirm(): called after the checks
	 *                     pass, before anything is written (they may exit or throw);
	 *                     checks( array $checks ); warning( string $message ) when the
	 *                     compare list may be compared wrongly (Verify::compare_warning()), before
	 *                     the confirmations; progress( array $state ) after each batch.
	 * @return array exit (0 done and verified, 1 failed or refused, 2 done with problems),
	 *               message, state, report (the saved report when done), checks.
	 */
	public function run_import( array $a, array $hooks = array() ): array {
		$engine = new Engine();
		$out    = array(
			'exit'    => 1,
			'message' => '',
			'state'   => array(),
			'report'  => null,
			'checks'  => array(),
		);
		try {
			$reset  = ! empty( $a['reset'] );
			$state  = $engine->state();
			$resume = '' !== $state['step'] && empty( $state['done'] );
			if ( $reset && $resume ) {
				$out['message'] = __( 'An import is in progress: run the command again without --reset to resume it, or cancel it.', 'devorba' );
				return $out;
			}
			// Not converted here: the collation of the translations table is aligned after the
			// confirmation (a resume needs none), see align_collation().
			$checks = Checks::run( array( 'reset' => $reset ) );
			$out['checks'] = $checks;
			if ( isset( $hooks['checks'] ) ) {
				$hooks['checks']( $checks );
			}
			if ( Checks::has_blocking( $checks ) ) {
				$out['message'] = self::blocking_message( $checks );
				return $out;
			}
			$compare = array();
			if ( isset( $a['compare-urls'] ) && '' !== (string) $a['compare-urls'] ) {
				$compare = self::read_url_file( (string) $a['compare-urls'] );
				if ( null === $compare ) {
					/* translators: %s: file path. */
					$out['message'] = sprintf( __( 'Cannot read URLs from %s: give a readable file with one URL per line.', 'devorba' ), (string) $a['compare-urls'] );
					return $out;
				}
				$warning = Verify::compare_warning( $compare );
				if ( '' !== $warning && isset( $hooks['warning'] ) ) {
					$hooks['warning']( $warning );
				}
			}
			if ( $resume && ! self::align_collation( $out ) ) {
				return $out;
			}
			if ( $resume && array() !== $compare ) {
				// A resumed import takes the list too (it was ignored before 0.8.2, and the
				// verification then passed without comparing it).
				$engine->attach_compare_list( $compare );
			}
			if ( ! $resume ) {
				if ( $reset && isset( $hooks['confirm_reset'] ) ) {
					$hooks['confirm_reset']();
				}
				if ( isset( $hooks['confirm'] ) ) {
					$hooks['confirm']();
				}
				if ( ! self::align_collation( $out ) ) {
					return $out;
				}
				$maintenance = empty( $a['no-maintenance'] ) && ! ( array_key_exists( 'maintenance', $a ) && in_array( $a['maintenance'], array( false, 'false', '0', 0 ), true ) );
				$opts        = array(
					'batch'              => isset( $a['batch'] ) ? (int) $a['batch'] : self::CLI_BATCH,
					'maintenance'        => $maintenance ? 1 : 0,
					'compare_urls'       => $compare,
					'all_string_domains' => empty( $a['all-string-domains'] ) ? 0 : 1,
				);
				if ( $reset ) {
					// Reset and start under one lock: a failed start keeps the migrated site as it was.
					$engine->restart( true, $opts );
				} else {
					$engine->start( $opts );
				}
			}
			$retries = 0;
			while ( true ) {
				try {
					$state = $engine->run_batch();
				} catch ( ImportError $e ) {
					if ( 'locked' === $e->reason() && $retries < self::LOCK_RETRIES ) {
						$retries++;
						sleep( 2 );
						continue;
					}
					throw $e;
				}
				$retries = 0;
				if ( isset( $hooks['progress'] ) ) {
					$hooks['progress']( $state );
				}
				if ( ! empty( $state['done'] ) ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			$out['message'] = $e->getMessage();
			$out['state']   = $engine->state();
			return $out;
		}
		$report         = get_option( Engine::REPORT, array() );
		$out['state']   = $state;
		$out['report']  = is_array( $report ) ? $report : array();
		$out['exit']    = empty( $out['report']['ok'] ) ? 2 : 0;
		$out['message'] = 0 === $out['exit']
			? __( 'The import is finished and verified.', 'devorba' )
			: __( 'The import is finished, but the verification found problems: see the report above.', 'devorba' );
		return $out;
	}

	/**
	 * Write the public URLs of a site, read from its sitemap, to a file (one per line).
	 *
	 * Reads wp-sitemap.xml (WordPress), sitemap_index.xml (Yoast SEO, Rank
	 * Math) or sitemap.xml over HTTP and follows sitemap indexes on the same
	 * host. The sitemap index of each language in a directory
	 * (/{lang}/sitemap_index.xml, which Yoast SEO serves under WPML) is read
	 * too and merged. Run it before the migration, for example against the live site,
	 * and give the file to `import-wpml --compare-urls` after. It works from
	 * any site where DeVorbaWP is active (such as a development copy) with
	 * --from set to the site. On a site where WPML is still active, DeVorbaWP
	 * cannot be activated: run `wp eval-file
	 * wp-content/plugins/devorbawp/includes/cli/capture-urls.php <file>
	 * [<from>]` there instead (it writes the same file).
	 *
	 * ## OPTIONS
	 *
	 * --file=<file>
	 * : Where to write the URLs.
	 *
	 * [--from=<url>]
	 * : The site to read. Default: this site.
	 *
	 * [--from-db]
	 * : Not done here: prints the command that builds the list from the
	 * database on the copy where WPML runs (the capture-urls.php script
	 * with from-db: every WPML language home, its published posts and its
	 * terms, empty ones too, then the published posts of the post types WPML
	 * does not translate, with WPML's own permalinks).
	 *
	 * [--max=<urls>]
	 * : Stop after this many URLs.
	 * ---
	 * default: 10000
	 * ---
	 *
	 * [--status]
	 * : Also request every URL, one by one, and write the HTTP status it answers
	 * after it. An address that answers an error under WPML too is then not
	 * reported as a problem of the migration. Slower: one request per URL.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba capture-urls --file=urls-before.txt
	 *     wp devorba capture-urls --from=https://www.example.com --file=urls-before.txt
	 *
	 * @param array $args       Positional arguments (none).
	 * @param array $assoc_args Flags.
	 */
	public function capture( $args = array(), $assoc_args = array() ): void {
		if ( ! empty( $assoc_args['from-db'] ) ) {
			// DeVorbaWP never runs next to WPML, whose functions give the URLs: the script does it.
			\WP_CLI::error( self::from_db_command( isset( $assoc_args['file'] ) ? (string) $assoc_args['file'] : '' ) );
			return;
		}
		self::print_capture( $this->run_capture( $assoc_args ) );
	}

	/**
	 * Print the result of run_capture() (the command and the capture-urls.php script).
	 *
	 * @param array $result run_capture().
	 */
	public static function print_capture( array $result ): void {
		if ( 0 !== $result['exit'] ) {
			\WP_CLI::error( $result['message'] );
			return;
		}
		if ( ! $result['complete'] ) {
			\WP_CLI::warning( __( 'The sitemap could not be read completely (a limit was reached or a sitemap failed): the list may be partial.', 'devorba' ) );
		}
		\WP_CLI::success( $result['message'] );
	}

	/**
	 * capture-urls without output: exit (0/1), message, count, complete.
	 *
	 * @param array $a file, from, max, status.
	 */
	public function run_capture( array $a ): array {
		$out  = array(
			'exit'     => 1,
			'message'  => '',
			'count'    => 0,
			'complete' => false,
		);
		$file = isset( $a['file'] ) ? (string) $a['file'] : '';
		if ( '' === $file ) {
			$out['message'] = __( 'Give the file to write with --file=<file>.', 'devorba' );
			return $out;
		}
		$max = isset( $a['max'] ) ? max( 1, (int) $a['max'] ) : Verify::MAX_CAPTURE;
		if ( ! empty( $a['from-db'] ) ) {
			return self::capture_from_db( $file, $max, $out, ! empty( $a['status'] ) );
		}
		$from = isset( $a['from'] ) && '' !== (string) $a['from'] ? esc_url_raw( (string) $a['from'] ) : (string) get_option( 'home' );
		$r    = Verify::capture(
			$from,
			array(
				'max'       => $max,
				'languages' => self::capture_languages(),
			)
		);
		if ( '' === $r['sitemap'] ) {
			/* translators: %s: site URL. */
			$out['message'] = sprintf( __( 'No sitemap found at %s (tried wp-sitemap.xml, sitemap_index.xml and sitemap.xml).', 'devorba' ), $from ) . ' ' . self::from_db_hint();
			return $out;
		}
		if ( array() === $r['urls'] ) {
			$out['message'] = $r['indexes_only']
				/* translators: %s: sitemap URL. */
				? sprintf( __( 'The sitemap at %s gave no URL: every sitemap answered a sitemap index (the sitemap plugin may be broken). Nothing was written.', 'devorba' ), $r['sitemap'] )
				/* translators: %s: sitemap URL. */
				: sprintf( __( 'The sitemap at %s gave no URL. Nothing was written.', 'devorba' ), $r['sitemap'] );
			$out['message'] .= ' ' . self::from_db_hint();
			return $out;
		}
		list( $lines, $errors ) = empty( $a['status'] ) ? array( $r['urls'], 0 ) : Verify::with_status( $r['urls'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		// The first line names the home of the captured site: the import maps its folder to this
		// site's (a copy in another folder, or at the root).
		if ( false === file_put_contents( $file, Verify::HOME_HEADER . untrailingslashit( $from ) . "\n" . implode( "\n", $lines ) . "\n" ) ) {
			/* translators: %s: file path. */
			$out['message'] = sprintf( __( 'Cannot write %s.', 'devorba' ), $file );
			return $out;
		}
		$out['exit']     = 0;
		$out['count']    = count( $r['urls'] );
		$out['complete'] = $r['complete'];
		/* translators: 1: number of URLs, 2: sitemap URL, 3: file path. */
		$out['message'] = sprintf( __( 'Wrote %1$d URLs from %2$s to %3$s.', 'devorba' ), $out['count'], $r['sitemap'], $file ) . self::errors_note( $errors );
		return $out;
	}

	/**
	 * The languages whose own sitemap index capture-urls reads too (those in URL directories): from
	 * DeVorbaWP's settings when it runs here in directory mode, else from WPML's settings (the
	 * capture-urls script on the copy where WPML runs).
	 *
	 * @return string[]
	 */
	private static function capture_languages(): array {
		if ( function_exists( 'devorba_active_languages' ) && ! DbUrls::source_running() && Links::directory_mode() ) {
			return Links::prefixed_languages( Settings::get() );
		}
		return ( new Source() )->directory_languages();
	}

	/**
	 * capture-urls --from-db on this command: the script command to run on the copy where WPML runs.
	 */
	private static function from_db_command( string $file ): string {
		/* translators: %s: the command to run. */
		return sprintf( __( '--from-db needs WPML running, which DeVorbaWP never runs next to. On the copy where WPML is active, run: %s', 'devorba' ), 'wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php ' . ( '' === $file ? '<file>' : $file ) . ' from-db' );
	}

	/**
	 * What to do when the sitemap cannot be used.
	 */
	private static function from_db_hint(): string {
		return __( 'On the copy where WPML still runs, build the list from the database instead: wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php <file> from-db', 'devorba' );
	}

	/**
	 * capture-urls --from-db: the URLs of the WPML site read from its database (DbUrls), while
	 * WPML is active (its own functions give the URLs).
	 *
	 * @param array $out    The result being built (exit 1, empty message).
	 * @param bool  $status Write the HTTP status of each URL after it.
	 */
	private static function capture_from_db( string $file, int $max, array $out, bool $status = false ): array {
		if ( ! DbUrls::source_running() ) {
			$out['message'] = __( 'from-db reads the URLs with WPML\'s own functions, and WPML is not running on this site: run the same command on the copy where WPML is active.', 'devorba' );
			return $out;
		}
		$urls = DbUrls::build( null, $max );
		if ( array() === $urls ) {
			$out['message'] = __( 'The database gave no URL (no WPML language or no published content). Nothing was written.', 'devorba' );
			return $out;
		}
		list( $lines, $errors ) = $status ? Verify::with_status( $urls ) : array( $urls, 0 );
		$home = untrailingslashit( (string) get_option( 'home' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $file, Verify::HOME_HEADER . $home . "\n" . implode( "\n", $lines ) . "\n" ) ) {
			/* translators: %s: file path. */
			$out['message'] = sprintf( __( 'Cannot write %s.', 'devorba' ), $file );
			return $out;
		}
		$out['exit']     = 0;
		$out['count']    = count( $urls );
		$out['complete'] = count( $urls ) < $max;
		/* translators: 1: number of URLs, 2: file path. */
		$out['message'] = sprintf( __( 'Wrote %1$d URLs from the database to %2$s.', 'devorba' ), $out['count'], $file ) . self::errors_note( $errors );
		return $out;
	}

	/**
	 * How many captured URLs already answer an error, to add to the message ('' when none).
	 */
	private static function errors_note( int $errors ): string {
		/* translators: %d: number of URLs. */
		return $errors > 0 ? ' ' . sprintf( __( 'URLs that already answer an error (400 or more): %d.', 'devorba' ), $errors ) : '';
	}

	/**
	 * Delete the WPML data of this site, after the migration. Cannot be undone.
	 *
	 * Lists what will be deleted (the WPML tables with their rows, the WPML
	 * options and transients, the WPML post, term and user meta), then asks
	 * you to confirm the backup and to type ȘTERGE (ŞTERGE and STERGE are
	 * accepted too). User meta is not deleted on a multisite. Refused on a
	 * site that is not migrated, while an import is in progress and while a
	 * WPML plugin or add-on is active. DeVorbaWP data and content are never
	 * touched.
	 *
	 * Exit codes: 0 deleted (or, with --dry-run, nothing blocks); 1 refused,
	 * failed or nothing to delete.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only list what would be deleted. Nothing is written.
	 *
	 * [--yes]
	 * : Skip the questions (the backup and the typed word).
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba cleanup-wpml --dry-run
	 *     wp devorba cleanup-wpml
	 *
	 * @param array $args       Positional arguments (none).
	 * @param array $assoc_args Flags.
	 */
	public function cleanup( $args = array(), $assoc_args = array() ): void {
		$result = $this->run_cleanup(
			$assoc_args,
			array(
				'list'    => static function ( array $preview ): void {
					self::print_cleanup( $preview );
				},
				'confirm' => static function (): string {
					\WP_CLI::confirm( __( 'Did you make a full backup of the database and the files? Deleting the WPML data cannot be undone.', 'devorba' ) );
					/* translators: %s: the confirmation word (ȘTERGE). */
					\WP_CLI::line( sprintf( __( 'Type %s to delete the WPML data:', 'devorba' ), Cleanup::WORD ) );
					$line = fgets( STDIN );
					return false === $line ? '' : rtrim( $line, "\r\n" );
				},
			)
		);
		if ( 0 !== $result['exit'] ) {
			\WP_CLI::error( $result['message'] );
			return;
		}
		\WP_CLI::success( $result['message'] );
	}

	/**
	 * cleanup-wpml without output: exit (0/1), message, preview, blockers, summary. The list
	 * shown and the one deleted are both computed on this site (run() computes it again).
	 *
	 * @param array $a     Flags: dry-run, yes.
	 * @param array $hooks list( array $preview ) before any question; confirm( array $preview ):
	 *                     the typed word, after the backup was confirmed (may exit or throw).
	 *                     Without --yes and without confirm, nothing is deleted.
	 */
	public function run_cleanup( array $a, array $hooks = array() ): array {
		$cleanup = new Cleanup();
		$out     = array(
			'exit'     => 1,
			'message'  => '',
			'preview'  => array(),
			'blockers' => array(),
			'summary'  => null,
		);
		try {
			$out['preview']  = $cleanup->preview();
			$out['blockers'] = $cleanup->blockers();
			if ( isset( $hooks['list'] ) ) {
				$hooks['list']( $out['preview'] );
			}
			if ( array() !== $out['blockers'] ) {
				$out['message'] = implode( ' ', array_column( $out['blockers'], 'message' ) );
				return $out;
			}
			if ( $out['preview']['empty'] ) {
				$out['message'] = __( 'There is no WPML data left to delete.', 'devorba' );
				return $out;
			}
			if ( ! empty( $a['dry-run'] ) ) {
				$out['exit']    = 0;
				$out['message'] = __( 'Dry run: nothing was deleted.', 'devorba' );
				return $out;
			}
			if ( ! empty( $a['yes'] ) ) {
				$word = Cleanup::WORD;
			} elseif ( isset( $hooks['confirm'] ) ) {
				$word = (string) $hooks['confirm']( $out['preview'] );
			} else {
				$word = '';
			}
			$out['summary'] = $cleanup->run( $word, true );
		} catch ( \Throwable $e ) {
			$out['message'] = $e->getMessage();
			return $out;
		}
		$out['exit']    = 0;
		$meta = 0;
		foreach ( (array) $out['summary']['meta'] as $keys ) {
			$meta += array_sum( (array) $keys );
		}
		$out['message'] = sprintf(
			/* translators: 1: tables, 2: options, 3: meta rows. */
			__( 'The WPML data was deleted: %1$d tables, %2$d options, %3$d meta rows (post, term and user meta).', 'devorba' ),
			count( $out['summary']['tables'] ),
			count( $out['summary']['options'] ),
			$meta
		);
		return $out;
	}

	/**
	 * The list of what cleanup-wpml deletes, as a table.
	 */
	private static function print_cleanup( array $preview ): void {
		if ( $preview['empty'] ) {
			return;
		}
		\WP_CLI::line( __( 'Deleting the WPML data removes exactly:', 'devorba' ) );
		foreach ( Cleanup::description() as $line ) {
			\WP_CLI::line( '  - ' . $line );
		}
		\WP_CLI::line( '' );
		\WP_CLI::line( __( 'WPML data to delete', 'devorba' ) );
		\WP_CLI\Utils\format_items( 'table', Cleanup::rows( $preview ), array( 'section', 'item', 'value' ) );
	}

	/**
	 * URL lines of a file (empty lines and # comments dropped), null when it cannot be read or
	 * holds no URL.
	 *
	 * @return string[]|null
	 */
	private static function read_url_file( string $file ): ?array {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}
		$lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( false === $lines ) {
			return null;
		}
		$urls = Verify::url_lines( $lines );
		// With the home header of capture-urls, if any.
		return $urls ? array_merge( Verify::home_header( $lines ), $urls ) : null;
	}

	/**
	 * Convert the translations table to the collation of the core tables when it differs (the
	 * pre-import check only warned). False, with the message in $out, when the joins still fail.
	 */
	private static function align_collation( array &$out ): bool {
		$state = \DeVorba\Installer::align_collation();
		if ( 'ok' === $state['kind'] ) {
			return true;
		}
		$out['message'] = '' !== $state['failed']
			/* translators: %s: database error. */
			? sprintf( __( 'The DeVorbaWP tables could not be converted to the collation of the WordPress tables: %s', 'devorba' ), $state['failed'] )
			/* translators: %s: database error. */
			: sprintf( __( 'The language joins fail: %s', 'devorba' ), $state['problem'] );
		return false;
	}

	private static function blocking_message( array $checks ): string {
		$failed = array();
		foreach ( $checks as $check ) {
			if ( empty( $check['ok'] ) && ! empty( $check['blocking'] ) ) {
				$failed[] = $check['message'];
			}
		}
		/* translators: %s: messages of the failed checks. */
		return sprintf( __( 'Blocking checks failed: fix them before importing. %s', 'devorba' ), implode( ' ', $failed ) );
	}

	/**
	 * The dry run: checks and analysis tables; error exit when a check blocks.
	 */
	private function dry_run_command( array $a = array() ): void {
		$result = $this->run_dry_run( $a );
		self::print_checks( $result['checks'] );
		\WP_CLI::line( '' );
		\WP_CLI::line( __( 'Analysis', 'devorba' ) );
		\WP_CLI\Utils\format_items( 'table', self::analysis_rows( $result['analysis'], $result['all_string_domains'] ), array( 'section', 'item', 'value' ) );
		if ( 0 !== $result['exit'] ) {
			\WP_CLI::error( __( 'Blocking checks failed: fix them before importing.', 'devorba' ) );
			return;
		}
		\WP_CLI::success( __( 'No blocking checks failed. Nothing was written.', 'devorba' ) );
	}

	/**
	 * Checks table, then the theme hits (file:line).
	 */
	private static function print_checks( array $checks ): void {
		$rows = array();
		foreach ( $checks as $check ) {
			$rows[] = array(
				'check'   => $check['id'],
				'status'  => self::status( $check ),
				'message' => $check['message'],
			);
		}
		\WP_CLI::line( __( 'Checks', 'devorba' ) );
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'check', 'status', 'message' ) );
		foreach ( $checks as $check ) {
			if ( 'theme' !== $check['id'] ) {
				continue;
			}
			foreach ( $check['details'] as $hit ) {
				\WP_CLI::line( sprintf( '  %s:%d  %s', $hit['file'], $hit['line'], $hit['code'] ) );
			}
		}
	}

	/**
	 * Dry run: [ 'checks' => Checks::run(), 'analysis' => Analysis::run(), 'exit' => 0|1,
	 * 'all_string_domains' => whether --all-string-domains was given (the strings of missing
	 * domains are then imported, not skipped) ].
	 *
	 * @param array $a Flags: all-string-domains.
	 */
	public function run_dry_run( array $a = array() ): array {
		$checks = Checks::run();
		return array(
			'checks'             => $checks,
			'analysis'           => Analysis::run( ! empty( $a['all-string-domains'] ) ),
			'exit'               => Checks::has_blocking( $checks ) ? 1 : 0,
			'all_string_domains' => ! empty( $a['all-string-domains'] ),
		);
	}

	private static function status( array $check ): string {
		if ( ! empty( $check['ok'] ) ) {
			return __( 'OK', 'devorba' );
		}
		return empty( $check['blocking'] ) ? __( 'WARNING', 'devorba' ) : __( 'FAIL', 'devorba' );
	}

	/**
	 * Flatten Analysis::run() into [ section, item, value ] table rows.
	 *
	 * @param bool $all_domains --all-string-domains was given: the strings of missing domains are
	 *                          imported, not skipped.
	 */
	public static function analysis_rows( array $a, bool $all_domains = false ): array {
		$rows = array();
		$add  = static function ( string $section, string $item, $value, string $lang = '' ) use ( &$rows ): void {
			$row = array(
				'section' => $section,
				'item'    => $item,
				'value'   => (string) $value,
			);
			if ( '' !== $lang ) {
				// The admin screen shows its flag; the CLI table lists the three columns above.
				$row['lang'] = $lang;
			}
			$rows[] = $row;
		};
		$hidden = isset( $a['hidden_languages'] ) ? (array) $a['hidden_languages'] : array();
		$add( __( 'Languages', 'devorba' ), __( 'hidden (stay hidden for visitors)', 'devorba' ), $hidden ? implode( ', ', $hidden ) : '-' );
		$planned = isset( $a['settings'] ) && is_array( $a['settings'] ) ? $a['settings'] : array();
		$section = __( 'Settings the import sets', 'devorba' );
		if ( isset( $planned['adjust_ids'] ) && is_scalar( $planned['adjust_ids'] ) ) {
			$add(
				$section,
				__( 'Adjust IDs', 'devorba' ),
				empty( $planned['adjust_ids'] )
					? __( 'off, as with WPML', 'devorba' )
					: __( 'on, as with WPML: links, query arguments, terms and ACF relationship values of another language give their translation', 'devorba' )
			);
		}
		if ( isset( $planned['untranslated'] ) && 'redirect' === $planned['untranslated'] ) {
			$add( $section, __( 'Content that is not translated', 'devorba' ), __( 'redirect (301) to the default language, as with WPML', 'devorba' ) );
		}
		if ( ! empty( $planned['acf_options_fallback_off'] ) ) {
			$add( $section, __( 'ACF options fallback', 'devorba' ), ! empty( $planned['acf_options_fallback_text'] ) ? __( 'only text fields set to Translate that were never saved in a language show the default language\'s value, as with WPML (ACFML); turn it on to fill every field', 'devorba' ) : __( 'off (ACFML): languages without their own values stay empty, as with WPML; turn it on to show the default language\'s values', 'devorba' ) );
		}
		if ( ! empty( $planned['acf_options_per_language'] ) ) {
			$add( $section, __( 'ACF options pages', 'devorba' ), __( 'per language (ACFML): every language has its own values, also for fields set to Copy, as with WPML', 'devorba' ) );
		}
		if ( ! empty( $planned['site_locale'] ) ) {
			$add(
				$section,
				__( 'Site language (WPLANG)', 'devorba' ),
				empty( $planned['site_locale_installed'] )
					/* translators: %s: locale, e.g. ro_RO. */
					? sprintf( __( '%s (its language pack is not installed: WordPress shows English until it is)', 'devorba' ), (string) $planned['site_locale'] )
					: (string) $planned['site_locale']
			);
		}
		foreach ( $a['links'] as $type => $langs ) {
			foreach ( $langs as $lang => $n ) {
				$add( __( 'Links', 'devorba' ), $type . ' / ' . $lang, $n, (string) $lang );
			}
		}
		$add( __( 'Orphan links (skipped)', 'devorba' ), __( 'total', 'devorba' ), $a['orphans'] );
		foreach ( $a['orphans_by_type'] as $type => $n ) {
			$add( __( 'Orphan links (skipped)', 'devorba' ), $type, $n );
		}
		$add( __( 'Groups to normalise', 'devorba' ), __( 'total', 'devorba' ), $a['normalize_groups'] );
		foreach ( $a['strings'] as $domain => $n ) {
			$add( __( 'Strings', 'devorba' ), $domain, $n );
		}
		$missing = $all_domains
			? __( 'Strings of text domains that match no installed plugin or theme (imported: --all-string-domains)', 'devorba' )
			: __( 'Strings skipped (text domain matches no installed plugin or theme: check the list)', 'devorba' );
		foreach ( isset( $a['missing_domains'] ) ? (array) $a['missing_domains'] : array() as $domain => $n ) {
			$add( $missing, (string) $domain, $n );
		}
		$formats = FormatReport::clean( isset( $a['formats'] ) ? $a['formats'] : null );
		if ( $formats['total'] > 0 ) {
			$section = __( 'Translations imported but not shown: they ask for more values than the original gives, or have an invalid placeholder, and would stop the page with an error', 'devorba' );
			$add( $section, __( 'total', 'devorba' ), $formats['total'] );
			foreach ( $formats['list'] as $row ) {
				$add( $section, $row['domain'] . ' / ' . $row['lang'], $row['source'], $row['lang'] );
			}
		}
		if ( $formats['fewer'] > 0 ) {
			$section = __( 'Translations that leave out a value of the original (shown; check them)', 'devorba' );
			$add( $section, __( 'total', 'devorba' ), $formats['fewer'] );
			foreach ( $formats['fewer_list'] as $row ) {
				$add( $section, $row['domain'] . ' / ' . $row['lang'], $row['source'], $row['lang'] );
			}
		}
		$add( __( 'Translated slugs', 'devorba' ), __( 'post types', 'devorba' ), $a['slugs']['post_type'] );
		$add( __( 'Translated slugs', 'devorba' ), __( 'taxonomies', 'devorba' ), $a['slugs']['taxonomy'] );
		foreach ( $a['field_modes']['non_acf'] as $mode => $n ) {
			/* translators: %s: field mode (copy, translate...). */
			$add( __( 'Custom fields', 'devorba' ), sprintf( __( 'not ACF: %s', 'devorba' ), $mode ), $n );
		}
		// The ACF names of WPML's custom field settings are not imported as custom fields: their mode
		// comes from the ACF field settings, counted below as the acf step counts them.
		$add( __( 'Custom fields', 'devorba' ), __( 'ACF names in WPML\'s custom field settings (their mode comes from the ACF fields below)', 'devorba' ), (int) $a['field_modes']['acf_db'] + (int) $a['field_modes']['acf_local'] );
		$acf = isset( $a['acf'] ) && is_array( $a['acf'] ) ? $a['acf'] : array();
		if ( empty( $acf['active'] ) ) {
			$add( __( 'Custom fields', 'devorba' ), __( 'ACF fields', 'devorba' ), __( 'ACF is not active: field translation modes will not be imported', 'devorba' ) );
		} else {
			$add( __( 'Custom fields', 'devorba' ), __( 'ACF fields: updated with their WPML mode', 'devorba' ), (int) ( $acf['updated'] ?? 0 ) );
			$add( __( 'Custom fields', 'devorba' ), __( 'ACF fields: keep their own mode', 'devorba' ), (int) ( $acf['kept'] ?? 0 ) );
			$add( __( 'Custom fields', 'devorba' ), __( 'ACF fields, local (JSON or PHP): left on the compatibility fallback', 'devorba' ), (int) ( $acf['local'] ?? 0 ) );
		}
		$add( __( 'Widgets', 'devorba' ), __( 'with a language', 'devorba' ), $a['widgets'] );
		foreach ( isset( $a['admin_texts'] ) && is_array( $a['admin_texts'] ) ? $a['admin_texts'] : array() as $option => $n ) {
			$add( __( 'Admin texts of WPML String Translation (declared for translation: option, strings)', 'devorba' ), (string) $option, (int) $n );
		}
		$add( __( 'Language switcher', 'devorba' ), __( 'template', 'devorba' ), null === $a['switcher_template'] ? '-' : $a['switcher_template'] );
		$add( __( 'Not imported', 'devorba' ), __( 'string packages (Gutenberg, page builders)', 'devorba' ), $a['not_imported']['packages'] );
		$add( __( 'Not imported', 'devorba' ), __( 'translation jobs', 'devorba' ), $a['not_imported']['jobs'] );
		$add( __( 'Not imported', 'devorba' ), __( 'untranslated strings', 'devorba' ), $a['not_imported']['untranslated_strings'] );
		$add( __( 'Not imported', 'devorba' ), __( 'links that are not posts or terms (comments, packages)', 'devorba' ), $a['not_imported']['other_links'] );
		return $rows;
	}
}
