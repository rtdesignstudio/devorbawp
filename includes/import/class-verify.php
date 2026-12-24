<?php
/**
 * Import step "verify" (V5) and the import report.
 *
 * Phases, each in batches that fit the time limit:
 * - prepare: compare the counts (translation links expected vs imported, per element type and
 *   language; strings; slugs; only the groups and strings the import logged count as imported:
 *   what themes, plugins and editors added on the site meanwhile is reported as extra and does
 *   not fail the verification), then queue the URLs to check: up to 50 random published items
 *   per language (posts, pages and terms of the translatable, viewable types) and, when the
 *   import was started with a list captured before the migration, every URL of that list;
 * - urls: request the queued URLs over loopback (wp_remote_get, 10 s timeout, sslverify as the
 *   site's https_local_ssl_verify) within BUDGET seconds per batch (filter
 *   devorba/import/verify_budget, 1 to BUDGET): no request outlives the batch deadline, and a
 *   URL whose request the deadline cut short is checked again, first, in the next batch (the
 *   first URL of a batch is recorded whatever happens, so every batch makes progress); a
 *   sampled URL must answer 200 itself (a canonical permalink that redirects is a problem), or
 *   send visitors with a temporary redirect (302, 303, 307) to a page of the same host and language
 *   that answers 200, as course and membership plugins do: those are counted apart (0.9.4), and
 *   are a problem only when they all lead to one page and nothing but that page and the home page
 *   answers 200 (a "coming soon" or login page: nothing was checked); a listed URL may
 *   follow up to 3 redirects on the same host and is then reported as redirected with its
 *   final URL; one that answers 404/410 is missing, any other code (an off-host redirect
 *   included) is reported with the code;
 * - extra (with a list only): read the site's sitemap now and report the URLs it has that the
 *   list did not have (informative: they do not fail the verification).
 *
 * The verification fails (0.8.2) when a database query of the step failed (the errors are in
 * the report: a failing query reads as "no rows" and must not pass as "nothing to check"), when
 * the sample of a language is empty while that language has published items, and when a list
 * of URLs was given and not compared in full.
 *
 * Listed URLs are compared by path and query (scheme, host, fragment, trailing slash and
 * percent-encoding ignored), so a list captured on the live site can be checked on a copy at
 * another address. A line of the list may end with the HTTP status the site answered under WPML
 * ("https://www.example.com/en/category/news/ 301", as in a crawler's export). A listed URL of
 * another language that now redirects to the default language (untranslated) is reported "as
 * with WPML" only when its line says WPML redirected it too (3xx): capture-urls lists hold no
 * status unless asked to (--status), and a URL WPML put in its sitemap was answered with its own page.
 * One whose line says WPML answered it with the error it gives now (a members' page that is a 404
 * for visitors, an archive the theme breaks) is listed apart and is not a problem (0.9.5).
 *
 * Maintenance is off while this step runs (the engine turns it off when the step starts), so
 * loopbacks need no bypass. Every request is made with redirection 0, redirects are followed
 * by hand on the same host and port only, and its arguments pass through the filter
 * devorba/import/verify_request_args (for example to add basic auth headers on a staging
 * site). Problems are reported, they never fail the step: the import is done either way.
 *
 * capture() reads the URLs of a site from its sitemap over HTTP (WordPress core wp-sitemap.xml,
 * or the sitemap_index.xml of Yoast SEO and Rank Math, or sitemap.xml), following sitemap
 * indexes and redirects on the same host only, with a limit on URLs, sitemaps, hops and time; with
 * the languages in directories, their own sitemap indexes too (/{lang}/sitemap_index.xml, 0.9.2).
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

use DeVorba\Core\HiddenLanguages;
use DeVorba\Core\Links;
use DeVorba\Core\Settings;
use DeVorba\Installer;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class Verify {

	/**
	 * Options (not autoloaded) used while the step runs.
	 */
	const QUEUE   = 'devorba_import_verify_queue';
	const COMPARE = 'devorba_import_compare';

	/**
	 * Keys of the listed URLs whose line says WPML redirected them (a 3xx status after the URL):
	 * key => true. Not autoloaded, kept with the compare list.
	 */
	const COMPARE_REDIRECTS = 'devorba_import_compare_redirects';

	/**
	 * The listed URLs whose line says WPML answered an error (a status of 400 or more): key => code.
	 * Not autoloaded, kept with the compare list.
	 */
	const COMPARE_ERRORS = 'devorba_import_compare_errors';

	/**
	 * Option counting the runs of the "extra" phase (sitemap read): bounded by MAX_EXTRA_RUNS, so
	 * a phase that cannot finish (a request that dies, a state that cannot be saved) never loops.
	 */
	const EXTRA_RUNS     = 'devorba_import_verify_extra_runs';
	const MAX_EXTRA_RUNS = 3;

	/**
	 * Header line of a captured URL list: the home URL of the site it was captured from, so that
	 * the list is compared on a copy whose WordPress is in another folder.
	 */
	const HOME_HEADER = '# home: ';

	/**
	 * Filter of the arguments of every verification request: ( array $args, string $url ).
	 */
	const ARGS_FILTER = 'devorba/import/verify_request_args';

	/**
	 * Filter of the seconds a batch of URL checks may take: ( float $seconds ), kept within 1 and
	 * BUDGET (a batch must fit a 20-second request with room to spare).
	 */
	const BUDGET_FILTER = 'devorba/import/verify_budget';

	/**
	 * State key of the current phase.
	 */
	const PHASE = 'verify_phase';

	const SAMPLE       = 50;
	const TIMEOUT      = 10;
	const BUDGET       = 12;
	const EXTRA_BUDGET = 12;
	const MIN_REQUEST  = 0.5;
	const MAX_LISTED   = 200;
	const MAX_COMPARE  = 50000;
	const MAX_CAPTURE  = 10000;
	const MAX_SITEMAPS = 200;
	const MAX_BYTES    = 20971520;
	const MAX_HOPS     = 3;

	/**
	 * Redirected URLs of the sample shown per language in the text report, as examples.
	 */
	const SHOWN_REDIRECTS = 5;

	/**
	 * Sampled URLs answering 200 kept per language: two are enough to find one that is not the
	 * page the redirects lead to.
	 */
	const OK_KEPT = 2;

	/**
	 * Sitemap locations tried in order.
	 */
	const SITEMAPS = array( '/wp-sitemap.xml', '/sitemap_index.xml', '/sitemap.xml' );

	/**
	 * String skip reasons of the strings step that concern a whole string (not a translation).
	 */
	const STRING_SKIPS = array( 'wordpress', 'acf_field_group', 'gutenberg', 'invalid', 'missing_domain', 'too_long' );

	public static function register(): void {
		Engine::register_step( 'verify', array( __CLASS__, 'run' ) );
	}

	/**
	 * Store the list of URLs captured before the migration (called by Engine::start). Lines that
	 * are not http(s) URLs or absolute paths are dropped; duplicates are merged. Each URL is kept
	 * relative to the home of the site it was captured from (the HOME_HEADER line written by
	 * capture-urls; without it, the path of this site's home is stripped when present), so it is
	 * requested under this site's home, also when the WordPress folders differ.
	 *
	 * @param string[] $lines
	 * @return int URLs kept.
	 * @throws ImportError save_failed: the list could not be stored (never ignored silently).
	 */
	public static function save_compare_list( array $lines ): int {
		$source = self::source_home( $lines );
		$base   = '' !== $source ? self::home_path( $source ) : self::home_path( (string) get_option( 'home' ) );
		$list      = array();
		$redirects = array();
		$errors    = array();
		foreach ( $lines as $line ) {
			if ( ! is_string( $line ) ) {
				continue;
			}
			list( $line, $status ) = self::line_status( $line );
			if ( '' === self::normalize_url( $line ) ) {
				continue;
			}
			$path = self::relative_path( self::request_path( $line ), $base );
			$key  = self::normalize_url( $path );
			if ( '' === $key || isset( $list[ $key ] ) ) {
				continue;
			}
			$list[ $key ] = $path;
			if ( $status >= 300 && $status < 400 ) {
				$redirects[ $key ] = true;
			} elseif ( $status >= 400 ) {
				$errors[ $key ] = $status;
			}
			if ( count( $list ) >= self::MAX_COMPARE ) {
				break;
			}
		}
		if ( array() === $list ) {
			delete_option( self::COMPARE );
		} else {
			self::store( self::COMPARE, $list );
		}
		if ( array() === $redirects ) {
			delete_option( self::COMPARE_REDIRECTS );
		} else {
			self::store( self::COMPARE_REDIRECTS, $redirects );
		}
		if ( array() === $errors ) {
			delete_option( self::COMPARE_ERRORS );
		} else {
			self::store( self::COMPARE_ERRORS, $errors );
		}
		return count( $list );
	}

	/**
	 * A list line without the HTTP status it may end with ("<url> 301"), and that status (0 when
	 * none). Only spaces or tabs separate the status: "," and ";" belong to the URL
	 * (/a/?ids=12,345, /p;301), and a URL part ending with one of them ("url, 200") is not split.
	 *
	 * @return array{0:string,1:int}
	 */
	private static function line_status( string $line ): array {
		$line = trim( $line );
		if ( preg_match( '/^(\S*[^\s,;])[ \t]+([1-5]\d\d)$/', $line, $m ) ) {
			return array( $m[1], (int) $m[2] );
		}
		return array( $line, 0 );
	}

	/**
	 * The URLs with the HTTP status each answers now after it, as line_status() reads them back
	 * (capture-urls --status). A redirect is not followed. A URL that did not answer, or whose line
	 * would be read as another URL, stays without a status.
	 *
	 * @param string[] $urls
	 * @return array{0:string[],1:int} The lines, and how many URLs answered an error (400 or more).
	 */
	public static function with_status( array $urls ): array {
		$own    = self::host_key( (string) get_option( 'home' ) );
		$errors = 0;
		$lines  = array();
		foreach ( $urls as $url ) {
			$local = self::host_key( $url ) === $own;
			$args  = array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'sslverify'           => $local ? apply_filters( 'https_local_ssl_verify', false ) : true,
				'limit_response_size' => 1024,
			);
			// The filter may add credentials: for this site's own URLs only.
			$args     = $local ? self::request_args( $args, $url ) : $args;
			$response = wp_remote_get( $url, $args );
			if ( is_wp_error( $response ) && self::may_retry() ) {
				$response = wp_remote_get( $url, $args );
				self::note_retry( is_wp_error( $response ) );
			}
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$line     = $url . ' ' . $code;
			$lines[]  = array( $url, $code ) === self::line_status( $line ) ? $line : $url;
			$errors  += $code >= 400 ? 1 : 0;
		}
		return array( $lines, $errors );
	}

	/**
	 * Retries in a row that got no answer either.
	 *
	 * @var int
	 */
	private static $failed_retries = 0;

	/**
	 * After this many, the site does not answer at all: no more second requests.
	 */
	const MAX_FAILED_RETRIES = 5;

	/**
	 * Filter: seconds to wait before a request that got no answer is made again.
	 */
	const RETRY_WAIT_FILTER = 'devorba/verify_retry_wait';

	/**
	 * A server that limits the requests of a site at the same time leaves some of them without an
	 * answer (0.9.7: 29 of 422 on a live site, every one of which answered when asked again). Such a
	 * URL is asked once more, after a pause.
	 */
	private static function may_retry(): bool {
		if ( self::$failed_retries >= self::MAX_FAILED_RETRIES ) {
			return false;
		}
		$wait = apply_filters( self::RETRY_WAIT_FILTER, 1.0 );
		usleep( (int) ( 1000000 * max( 0.0, min( 5.0, is_numeric( $wait ) ? (float) $wait : 1.0 ) ) ) );
		return true;
	}

	private static function note_retry( bool $failed ): void {
		self::$failed_retries = $failed ? self::$failed_retries + 1 : 0;
	}

	/**
	 * update_option() that fails loudly: a value the database refuses must not leave the
	 * verification without its data.
	 *
	 * @param mixed $value
	 * @throws ImportError save_failed.
	 */
	public static function store( string $option, $value, ?bool $autoload = false ): void {
		global $wpdb;
		$wpdb->flush();
		update_option( $option, $value, $autoload );
		if ( '' !== $wpdb->last_error ) {
			/* translators: 1: option name, 2: database error. */
			throw new ImportError( 'save_failed', sprintf( __( 'The import could not save %1$s: %2$s', 'devorba' ), $option, $wpdb->last_error ) );
		}
	}

	/**
	 * The home URL given by the HOME_HEADER line of a captured list ('' when none).
	 *
	 * @param string[] $lines
	 */
	public static function source_home( array $lines ): string {
		foreach ( $lines as $line ) {
			if ( is_string( $line ) && 0 === stripos( ltrim( $line ), trim( self::HOME_HEADER ) ) ) {
				$url = trim( substr( ltrim( $line ), strlen( trim( self::HOME_HEADER ) ) ) );
				if ( preg_match( '#^https?://#i', $url ) ) {
					return $url;
				}
			}
		}
		return '';
	}

	/**
	 * Why a list may be compared wrongly: it has no HOME_HEADER line and none of its URLs is under
	 * the folder of this site's home, so each one is requested as it is and may be reported
	 * missing. '' when there is nothing to say (a header, a URL under this folder, a site at the
	 * root of its host, no URL).
	 *
	 * @param string[] $lines
	 */
	public static function compare_warning( array $lines ): string {
		if ( '' !== self::source_home( $lines ) ) {
			return '';
		}
		$base = self::home_path( (string) get_option( 'home' ) );
		$urls = self::url_lines( $lines );
		if ( '' === $base || array() === $urls ) {
			return '';
		}
		foreach ( $urls as $url ) {
			$path = self::request_path( self::line_status( $url )[0] );
			if ( $path === $base || 0 === strpos( $path, $base . '/' ) || 0 === strpos( $path, $base . '?' ) ) {
				return '';
			}
		}
		return sprintf(
			/* translators: 1: folder of this site, such as /site/, 2: the line to add, such as "# home: https://www.example.com". */
			__( 'The URL list has no "# home:" line and none of its URLs is under the folder of this site (%1$s): each URL is requested as it is, so they may all be reported missing. Capture the list with capture-urls, which writes that line, or add a first line such as %2$s with the address of the site the list comes from.', 'devorba' ),
			$base . '/',
			'"' . self::HOME_HEADER . 'https://www.example.com"'
		);
	}

	/**
	 * The HOME_HEADER line of a list, as a one-item array (empty when none), to pass on with its
	 * URLs.
	 *
	 * @param string[] $lines
	 * @return string[]
	 */
	public static function home_header( array $lines ): array {
		$home = self::source_home( $lines );
		return '' === $home ? array() : array( self::HOME_HEADER . $home );
	}

	/**
	 * Path of a home URL without trailing slash ('' at the root of the host).
	 */
	private static function home_path( string $home ): string {
		$path = wp_parse_url( self::encode_bytes( $home ), PHP_URL_PATH );
		return is_string( $path ) ? untrailingslashit( $path ) : '';
	}

	/**
	 * $path (path and query) without the leading $base folder, when it starts with it.
	 */
	private static function relative_path( string $path, string $base ): string {
		if ( '' === $base ) {
			return $path;
		}
		if ( $path === $base ) {
			return '/';
		}
		foreach ( array( '/', '?' ) as $next ) {
			if ( 0 === strpos( $path, $base . $next ) ) {
				$rest = substr( $path, strlen( $base ) );
				return '?' === $next ? '/' . $rest : $rest;
			}
		}
		return $path;
	}

	/**
	 * Percent-encode the bytes parse_url() mangles (it turns some non-ASCII bytes into "_",
	 * which breaks UTF-8): every byte outside printable ASCII, spaces included.
	 */
	private static function encode_bytes( string $url ): string {
		return (string) preg_replace_callback(
			'/[^\x21-\x7E]/',
			static function ( array $m ): string {
				return sprintf( '%%%02X', ord( $m[0] ) );
			},
			$url
		);
	}

	/**
	 * The URLs of a captured list (CLI file or admin upload): lines trimmed, empty lines and
	 * # comments dropped, lines that are not http(s) URLs or absolute paths dropped.
	 *
	 * @param string[] $lines
	 * @return string[]
	 */
	public static function url_lines( array $lines ): array {
		$urls = array();
		foreach ( $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' !== $line && '#' !== $line[0] && '' !== self::normalize_url( self::line_status( $line )[0] ) ) {
				$urls[] = $line;
			}
		}
		return $urls;
	}

	/**
	 * Remove what the step keeps while it runs (queue, compare list).
	 */
	public static function cleanup(): void {
		delete_option( self::QUEUE );
		delete_option( self::COMPARE );
		delete_option( self::COMPARE_REDIRECTS );
		delete_option( self::COMPARE_ERRORS );
		delete_option( self::EXTRA_RUNS );
	}

	/**
	 * Run one batch of the current phase.
	 *
	 * @param array $state Engine state.
	 * @param int   $batch Most URLs requested in this batch.
	 */
	public static function run( array $state, int $batch = 1000 ): array {
		$state['report'] = isset( $state['report'] ) && is_array( $state['report'] ) ? $state['report'] : array();
		$phase           = isset( $state[ self::PHASE ] ) ? (string) $state[ self::PHASE ] : 'prepare';
		$report          = isset( $state['report']['verify'] ) && is_array( $state['report']['verify'] ) ? $state['report']['verify'] : array();

		if ( 'prepare' === $phase ) {
			$report = self::prepare( $state );
			$phase  = 'urls';
			$state['cursor'] = 0;
			$queued = get_option( self::QUEUE, array() );
			$state['totals']['urls'] = is_array( $queued ) ? count( $queued ) : 0;
		} elseif ( 'urls' === $phase ) {
			$queue    = get_option( self::QUEUE, array() );
			$queue    = is_array( $queue ) ? $queue : array();
			$cursor   = isset( $state['cursor'] ) ? (int) $state['cursor'] : 0;
			$deadline = microtime( true ) + self::budget();
			$done     = 0;
			while ( $cursor < count( $queue ) && $done < max( 1, $batch ) && microtime( true ) < $deadline ) {
				$checked = self::check( $report, $queue[ $cursor ], $deadline, $done > 0 );
				if ( null === $checked ) {
					// Cut short by the deadline: checked again, first, in the next batch.
					break;
				}
				$report = $checked;
				if ( isset( $report['hop'] ) ) {
					// Its first answer is kept: the next batch starts at the page it redirects to.
					break;
				}
				$cursor++;
				$done++;
			}
			$state['cursor'] = $cursor;
			if ( $cursor >= count( $queue ) ) {
				$phase = null === $report['compare'] ? 'end' : 'extra';
			}
		} elseif ( 'extra' === $phase ) {
			$errors = array(
				'own'   => isset( $report['sql_errors'] ) ? (array) $report['sql_errors'] : array(),
				'other' => isset( $report['other_sql_errors'] ) ? (array) $report['other_sql_errors'] : array(),
			);
			// Counted before the work: a run that never ends (killed, or its state not saved) is
			// not repeated more than MAX_EXTRA_RUNS times.
			$runs = (int) get_option( self::EXTRA_RUNS, 0 ) + 1;
			self::store( self::EXTRA_RUNS, $runs );
			if ( $runs > self::MAX_EXTRA_RUNS ) {
				$report['compare']['extra_complete'] = false;
				$report['compare']['extra_skipped']  = true;
			} else {
				$report = self::watch_sql(
					$errors,
					static function () use ( $report ): array {
						return self::extra( $report );
					}
				);
			}
			$report['sql_errors']       = $errors['own'];
			$report['other_sql_errors'] = $errors['other'];
			$phase  = 'end';
		}

		if ( 'end' === $phase ) {
			$report['ok']              = self::ok( $report );
			$state['report']['verify'] = $report;
			unset( $state[ self::PHASE ] );
			// The compare list stays until the engine finished (a failed finish runs this step again).
			delete_option( self::QUEUE );
			$state = Engine::log(
				$state,
				$report['ok']
					? __( 'Verification passed.', 'devorba' )
					: __( 'Verification found problems: see the report.', 'devorba' )
			);
			$state['step_complete'] = true;
			return $state;
		}
		$state['report']['verify'] = $report;
		$state[ self::PHASE ]      = $phase;
		return $state;
	}

	/**
	 * Counts and URL queue.
	 */
	private static function prepare( array $state ): array {
		$languages = array();
		foreach ( (array) Settings::get()['languages'] as $code ) {
			$languages[] = strtolower( (string) $code );
		}
		// A new verification: the runs of the extra phase of an earlier one do not count.
		delete_option( self::EXTRA_RUNS );
		$errors = array(
			'own'   => array(),
			'other' => array(),
		);
		$urls   = array();
		$queue  = array();
		// Hidden languages: anonymous requests (the loopbacks) are redirected to the default
		// language, so their URLs are not requested; the report says why.
		$hidden = array_map( 'strtolower', array_map( 'strval', HiddenLanguages::codes() ) );
		foreach ( $languages as $lang ) {
			$urls[ $lang ] = array(
				'checked'   => 0,
				'ok'        => 0,
				'failed'    => array(),
				// Temporary redirects to a page that answers 200, and where they lead.
				'redirected'    => 0,
				'redirected_to' => array(),
				// The first URLs that answered 200 themselves, the home page left out (OK_KEPT).
				'ok_urls'       => array(),
				// Published items of the language when the sample found none (0 otherwise).
				'unsampled' => 0,
			);
			if ( in_array( $lang, $hidden, true ) ) {
				$urls[ $lang ]['hidden'] = 1;
				continue;
			}
			$sample = self::watch_sql(
				$errors,
				static function () use ( $lang ): array {
					return self::sample( $lang );
				}
			);
			if ( array() === $sample ) {
				$urls[ $lang ]['unsampled'] = (int) self::watch_sql(
					$errors,
					static function () use ( $lang ): int {
						return self::published( $lang );
					}
				);
			}
			foreach ( $sample as $url ) {
				$queue[] = array(
					'k' => 's',
					'l' => $lang,
					'u' => $url,
				);
			}
		}
		$compare = get_option( self::COMPARE, array() );
		$compare = is_array( $compare ) ? $compare : array();
		// URLs of the list given at the start (engine option): a list given but gone is not compared.
		$given = isset( $state['opts']['compare'] ) ? (int) $state['opts']['compare'] : 0;
		// Listed paths are relative to the home: requested under this site's home (its folder).
		$home    = (string) get_option( 'home' );
		$base    = self::origin( $home ) . self::home_path( $home );
		$skipped = array();
		foreach ( $compare as $key => $path ) {
			if ( array() !== $hidden && in_array( self::path_language( (string) $key, $languages ), $hidden, true ) ) {
				$skipped[] = (string) $key;
				continue;
			}
			$queue[] = array(
				'k' => 'c',
				'p' => (string) $key,
				'u' => $base . $path,
			);
		}
		self::store( self::QUEUE, $queue );

		$counts = self::watch_sql(
			$errors,
			static function () use ( $state ): array {
				return self::counts( $state );
			}
		);
		return array(
			'counts'     => $counts,
			'urls'       => $urls,
			// Errors of the verification's own queries (DeVorbaWP and WPML tables, the language
			// filters included): any fails it. Errors of other queries (another plugin hooked into
			// a permalink, say) are reported only.
			'sql_errors'       => $errors['own'],
			'other_sql_errors' => $errors['other'],
			'given'      => max( $given, count( $compare ) ),
			'compare'    => array() === $compare ? null : array(
				'total'          => count( $compare ),
				'checked'        => 0,
				'ok'             => 0,
				'missing'        => array(),
				'missing_count'  => 0,
				'non_200'        => array(),
				'non_200_count'  => 0,
				'redirected'     => array(),
				'redirect_count' => 0,
				// Listed URLs of another language redirected to the default language (untranslated).
				'untranslated'       => array(),
				'untranslated_count' => 0,
				// Of those, the ones the list says WPML redirected too (keys, at most MAX_LISTED).
				'untranslated_wpml'       => array(),
				'untranslated_wpml_count' => 0,
				// Listed URLs that answer the error the list says they answered under WPML.
				'same_error'       => array(),
				'same_error_count' => 0,
				'extra'          => array(),
				'extra_count'    => 0,
				'extra_complete' => false,
				// Listed URLs under the prefix of a hidden language: not requested.
				'hidden'         => array_slice( $skipped, 0, self::MAX_LISTED ),
				'hidden_count'   => count( $skipped ),
			),
			'ok'         => false,
		);
	}

	/**
	 * Language of a listed URL key (a path relative to the home): the code of its first segment
	 * when that is an active language, '' otherwise (the default language, unprefixed).
	 *
	 * @param string[] $languages Active codes, lowercase.
	 */
	private static function path_language( string $key, array $languages ): string {
		$segments = explode( '/', ltrim( (string) preg_replace( '/[?#].*$/s', '', $key ), '/' ), 2 );
		$first    = strtolower( rawurldecode( $segments[0] ) );
		return '' !== $first && in_array( $first, $languages, true ) ? $first : '';
	}

	/**
	 * Run $fn and add the SQL errors of the queries it ran to $errors['own'] (queries that read a
	 * DeVorbaWP or WPML table: the verification's own, the DeVorbaWP language filters included)
	 * or $errors['other'] (at most MAX_LISTED each, each once). wpdb keeps only the error and the
	 * text of its last query: they are read when the next query starts (the query filter runs
	 * before wpdb clears them) and once at the end.
	 *
	 * @param array $errors own => string[], other => string[].
	 * @return mixed What $fn returns.
	 */
	private static function watch_sql( array &$errors, callable $fn ) {
		global $wpdb;
		$found = array();
		$wpdb->flush();
		$watch = static function ( $query ) use ( &$found, $wpdb ) {
			if ( '' !== $wpdb->last_error ) {
				$found[] = array( (string) $wpdb->last_error, (string) $wpdb->last_query );
			}
			return $query;
		};
		add_filter( 'query', $watch, PHP_INT_MAX );
		try {
			$result = $fn();
		} finally {
			remove_filter( 'query', $watch, PHP_INT_MAX );
		}
		if ( '' !== $wpdb->last_error ) {
			$found[] = array( (string) $wpdb->last_error, (string) $wpdb->last_query );
			$wpdb->flush();
		}
		$ours = array( $wpdb->prefix . 'devorba_', $wpdb->prefix . 'icl_' );
		foreach ( $found as $pair ) {
			$own = false;
			foreach ( $ours as $name ) {
				$own = $own || false !== strpos( $pair[1], $name );
			}
			$key = $own ? 'own' : 'other';
			if ( ! in_array( $pair[0], $errors[ $key ], true ) && count( $errors[ $key ] ) < self::MAX_LISTED ) {
				$errors[ $key ][] = $pair[0];
			}
		}
		return $result;
	}

	/**
	 * Published items of $lang the sample could pick: the predicates of sample(), with the
	 * element type matched against literals (( element_type = 'post_page' AND post_type = 'page' )
	 * OR ...) instead of CONCAT() on the core column, so the count works even when the core and
	 * DeVorbaWP tables cannot be compared: when the sample is empty, this tells an empty language
	 * from a sample that failed.
	 */
	private static function published( string $lang ): int {
		global $wpdb;
		list( $post_types, $taxonomies ) = self::sampled_types();
		$table = Installer::table();
		$n     = 0;
		if ( $post_types ) {
			$n += (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} t JOIN {$wpdb->posts} p ON p.ID = t.element_id AND (" . implode( ' OR ', array_fill( 0, count( $post_types ), '( t.element_type = %s AND p.post_type = %s )' ) ) . ") WHERE t.lang = %s AND p.post_status = 'publish' AND p.post_password = ''", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
					array_merge( self::type_pairs( $post_types, 'post_' ), array( $lang ) )
				)
			);
		}
		if ( $taxonomies ) {
			$n += (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = t.element_id AND (" . implode( ' OR ', array_fill( 0, count( $taxonomies ), '( t.element_type = %s AND tt.taxonomy = %s )' ) ) . ') WHERE t.lang = %s AND tt.count > 0', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
					array_merge( self::type_pairs( $taxonomies, 'tax_' ), array( $lang ) )
				)
			);
		}
		return $n;
	}

	/**
	 * [ 'post_page', 'page', 'post_post', 'post', ... ]: each element type and its core name.
	 *
	 * @param string[] $types Element types with $prefix.
	 */
	private static function type_pairs( array $types, string $prefix ): array {
		$out = array();
		foreach ( $types as $type ) {
			$out[] = $type;
			$out[] = substr( $type, strlen( $prefix ) );
		}
		return $out;
	}

	/**
	 * Element types the sample reads: [ post types as post_X, taxonomies as tax_X ] (translatable
	 * and viewable).
	 */
	private static function sampled_types(): array {
		$post_types = array();
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' !== $type && is_post_type_viewable( $type ) && devorba_is_translatable_post_type( $type ) ) {
				$post_types[] = 'post_' . $type;
			}
		}
		$taxonomies = array();
		foreach ( get_taxonomies( array( 'public' => true ) ) as $tax ) {
			if ( is_taxonomy_viewable( $tax ) && devorba_is_translatable_taxonomy( $tax ) ) {
				$taxonomies[] = 'tax_' . $tax;
			}
		}
		return array( $post_types, $taxonomies );
	}

	/**
	 * Expected vs imported: links per element type and language, strings, slugs.
	 */
	private static function counts( array $state ): array {
		global $wpdb;
		$source = new Source();
		$links  = array();
		$add    = static function ( array $rows, string $field, int $sign ) use ( &$links ): void {
			foreach ( $rows as $row ) {
				$type = (string) $row['element_type'];
				$lang = strtolower( (string) $row['lang'] );
				if ( ! isset( $links[ $type ][ $lang ] ) ) {
					$links[ $type ][ $lang ] = array(
						'expected' => 0,
						'imported' => 0,
					);
				}
				$links[ $type ][ $lang ][ $field ] += $sign * (int) $row['n'];
			}
		};
		if ( $source->table_exists( 'translations' ) ) {
			$add( (array) $wpdb->get_results( 'SELECT element_type, language_code AS lang, COUNT(*) AS n FROM ' . $source->table( 'translations' ) . ' WHERE ' . Source::types_sql() . ' GROUP BY element_type, language_code', ARRAY_A ), 'expected', 1 );
		}
		$add( (array) $wpdb->get_results( 'SELECT element_type, lang, COUNT(*) AS n FROM ' . Installer::import_log_table() . " WHERE kind = 'skip' GROUP BY element_type, lang", ARRAY_A ), 'expected', -1 );
		// Imported: the rows of the groups the translations step logged. Rows created on the site
		// while the import ran (an editor's new post) are extra, and only reported.
		$log  = Installer::import_log_table();
		$rows = (array) $wpdb->get_results( 'SELECT element_type, lang, COUNT(*) AS n FROM ' . Installer::table() . " WHERE group_id IN ( SELECT group_id FROM {$log} WHERE kind = 'group' ) GROUP BY element_type, lang", ARRAY_A );
		$add( $rows, 'imported', 1 );
		$links_extra = max( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Installer::table() ) - (int) array_sum( array_column( $rows, 'n' ) ) );
		$links_ok = true;
		foreach ( $links as $type => $langs ) {
			foreach ( $langs as $lang => $pair ) {
				if ( 0 === $pair['expected'] && 0 === $pair['imported'] ) {
					unset( $links[ $type ][ $lang ] );
				} elseif ( $pair['expected'] !== $pair['imported'] ) {
					$links_ok = false;
				}
			}
			if ( array() === $links[ $type ] ) {
				unset( $links[ $type ] );
			} else {
				ksort( $links[ $type ] );
			}
		}
		ksort( $links );

		$skipped = isset( $state['report']['strings']['skipped'] ) && is_array( $state['report']['strings']['skipped'] ) ? $state['report']['strings']['skipped'] : array();
		$skip    = 0;
		foreach ( self::STRING_SKIPS as $reason ) {
			$skip += isset( $skipped[ $reason ] ) ? (int) $skipped[ $reason ] : 0;
		}
		$expected = max( 0, $source->strings_count() - $skip );
		// Imported: the strings the strings step logged. Strings registered by themes and plugins
		// while the import ran (they run on every request) are extra, and only reported.
		$imported = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::strings_table() . " s JOIN {$log} l ON l.kind = 'string' AND l.trid = s.id" );
		$all      = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::strings_table() );

		$slugs_expected = 0;
		if ( $source->table_exists( 'strings' ) && $source->table_exists( 'string_translations' ) ) {
			$slugs_expected = (int) $wpdb->get_var(
				'SELECT COUNT(*) FROM ' . $source->table( 'strings' ) . " s WHERE s.context = 'WordPress' AND ( s.name LIKE 'URL slug: %' OR s.name LIKE 'URL % tax slug' ) AND " . $source->translated_sql()
			);
		}
		$slugs_imported = 0;
		foreach ( (array) Settings::get()['slugs'] as $types ) {
			$slugs_imported += is_array( $types ) ? count( array_filter( $types ) ) : 0;
		}

		return array(
			'links'       => $links,
			'links_ok'    => $links_ok,
			// Informative: links created on the site while the import ran.
			'links_extra' => $links_extra,
			'strings'     => array(
				'expected' => $expected,
				'imported' => $imported,
				'ok'       => $expected === $imported,
				// Informative: strings registered on the site while the import ran.
				'extra'    => max( 0, $all - $imported ),
			),
			// Informative: types without rewrite rules or unknown here are skipped on purpose.
			'slugs'       => array(
				'expected' => $slugs_expected,
				'imported' => $slugs_imported,
			),
		);
	}

	/**
	 * Permalinks of up to SAMPLE random published items in $lang: posts of the translatable,
	 * viewable post types (not password-protected) and terms of the translatable, viewable
	 * taxonomies that have posts.
	 *
	 * @return string[]
	 */
	private static function sample( string $lang ): array {
		global $wpdb;
		list( $post_types, $taxonomies ) = self::sampled_types();
		$table = Installer::table();
		$parts = array();
		if ( $post_types ) {
			$parts[] = $wpdb->prepare(
				"SELECT t.element_type, t.element_id FROM {$table} t JOIN {$wpdb->posts} p ON p.ID = t.element_id AND t.element_type = CONCAT( 'post_', p.post_type )
				WHERE t.lang = %s AND t.element_type IN (" . implode( ',', array_fill( 0, count( $post_types ), '%s' ) ) . ") AND p.post_status = 'publish' AND p.post_password = ''",
				array_merge( array( $lang ), $post_types )
			); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
		}
		if ( $taxonomies ) {
			$parts[] = $wpdb->prepare(
				"SELECT t.element_type, t.element_id FROM {$table} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = t.element_id AND t.element_type = CONCAT( 'tax_', tt.taxonomy )
				WHERE t.lang = %s AND t.element_type IN (" . implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) ) . ') AND tt.count > 0',
				array_merge( array( $lang ), $taxonomies )
			); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
		}
		if ( ! $parts ) {
			return array();
		}
		$rows = $wpdb->get_results( 'SELECT x.element_type, x.element_id FROM ( (' . implode( ') UNION ALL (', $parts ) . ') ) x ORDER BY RAND() LIMIT ' . self::SAMPLE, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// Each element at its own URL: links are not adjusted to the current language here.
		return Links::without_adjust(
			static function () use ( $rows ): array {
				return self::sample_urls( (array) $rows );
			}
		);
	}

	/**
	 * URLs of the sampled elements.
	 *
	 * @param array[] $rows element_type, element_id.
	 * @return string[]
	 */
	private static function sample_urls( array $rows ): array {
		$urls = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['element_id'];
			if ( 0 === strpos( (string) $row['element_type'], 'post_' ) ) {
				$url = get_permalink( $id );
			} else {
				// Every language: term queries are otherwise limited to the current one.
				$terms = get_terms(
					array(
						'term_taxonomy_id' => $id,
						'hide_empty'       => false,
						'devorba_lang'     => 'all',
					)
				);
				$url   = is_array( $terms ) && $terms && $terms[0] instanceof \WP_Term ? get_term_link( $terms[0] ) : false;
			}
			if ( is_string( $url ) && '' !== $url ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	/**
	 * Request one queued URL and record the result. Null: the deadline cut it short, check it
	 * again. A sampled URL whose redirect was read but whose target the deadline cut short leaves
	 * its first answer in $report['hop'] and is not recorded; the next check of the same URL
	 * requests only the target and records the result whatever happens, so no request outlives
	 * the deadline and every second batch at worst makes progress.
	 */
	private static function check( array $report, array $item, float $deadline = 0.0, bool $defer = false ): ?array {
		if ( 's' === $item['k'] ) {
			$hop = isset( $report['hop']['u'] ) && $report['hop']['u'] === (string) $item['u'] ? $report['hop'] : null;
			unset( $report['hop'] );
			$result = null === $hop ? self::request( (string) $item['u'], 0, $deadline ) : $hop;
			if ( $result['cut'] && $defer ) {
				return null;
			}
			$code  = $result['code'];
			$lang  = (string) $item['l'];
			$final = '';
			$why   = array();
			if ( in_array( $code, array( 302, 303, 307 ), true ) && '' !== $result['next'] ) {
				$target = self::request( $result['next'], self::MAX_HOPS - 1, $deadline );
				if ( $target['cut'] && null === $hop ) {
					$report['hop'] = array(
						'u'    => (string) $item['u'],
						'code' => $code,
						'next' => $result['next'],
						'cut'  => false,
					);
					return $report;
				}
				if ( 200 === $target['code'] && self::in_home( $target['url'] ) && self::url_language( $target['url'] ) === strtolower( $lang ) ) {
					$final = $target['url'];
				} else {
					$why = array( $target['url'], $target['code'] );
				}
			}
			$report['urls'][ $lang ]['checked']++;
			if ( 200 === $code ) {
				$report['urls'][ $lang ]['ok']++;
				// No list: a run started before it was kept (only_target() then stays silent).
				if ( isset( $report['urls'][ $lang ]['ok_urls'] ) && count( $report['urls'][ $lang ]['ok_urls'] ) < self::OK_KEPT && ! self::is_home( (string) $item['u'] ) ) {
					$report['urls'][ $lang ]['ok_urls'][] = (string) $item['u'];
				}
			} elseif ( '' !== $final ) {
				$report['urls'][ $lang ]['redirected']      = (int) ( $report['urls'][ $lang ]['redirected'] ?? 0 ) + 1;
				$report['urls'][ $lang ]['redirected_to'][] = array( (string) $item['u'], $final );
			} elseif ( count( $report['urls'][ $lang ]['failed'] ) < self::MAX_LISTED ) {
				$report['urls'][ $lang ]['failed'][] = array_merge( array( (string) $item['u'], $code ), $why );
			}
			return $report;
		}
		$result = self::request( (string) $item['u'], self::MAX_HOPS, $deadline );
		if ( $result['cut'] && $defer ) {
			return null;
		}
		$code = $result['code'];
		$report['compare']['checked']++;
		if ( 200 === $code && 0 === $result['hops'] ) {
			$report['compare']['ok']++;
		} elseif ( 200 === $code && self::to_default_language( (string) $item['p'], $result['url'] ) ) {
			// Not translated: sent to the default language (setting untranslated). "As with WPML"
			// only when the list says WPML redirected it too.
			$report['compare']['untranslated_count'] = (int) ( $report['compare']['untranslated_count'] ?? 0 ) + 1;
			if ( count( (array) ( $report['compare']['untranslated'] ?? array() ) ) < self::MAX_LISTED ) {
				$report['compare']['untranslated'][] = array( (string) $item['p'], $result['url'] );
			}
			$redirects = get_option( self::COMPARE_REDIRECTS, array() );
			if ( is_array( $redirects ) && isset( $redirects[ (string) $item['p'] ] ) ) {
				$report['compare']['untranslated_wpml_count'] = (int) ( $report['compare']['untranslated_wpml_count'] ?? 0 ) + 1;
				if ( count( (array) ( $report['compare']['untranslated_wpml'] ?? array() ) ) < self::MAX_LISTED ) {
					$report['compare']['untranslated_wpml'][] = (string) $item['p'];
				}
			}
		} elseif ( 200 === $code ) {
			$report['compare']['redirect_count']++;
			if ( count( $report['compare']['redirected'] ) < self::MAX_LISTED ) {
				$report['compare']['redirected'][] = array( (string) $item['p'], $result['url'] );
			}
		} elseif ( self::same_error( (string) $item['p'], $code ) ) {
			$report['compare']['same_error_count'] = (int) ( $report['compare']['same_error_count'] ?? 0 ) + 1;
			if ( count( (array) ( $report['compare']['same_error'] ?? array() ) ) < self::MAX_LISTED ) {
				$report['compare']['same_error'][] = array( (string) $item['p'], $code );
			}
		} elseif ( 404 === $code || 410 === $code ) {
			$report['compare']['missing_count']++;
			if ( count( $report['compare']['missing'] ) < self::MAX_LISTED ) {
				$report['compare']['missing'][] = (string) $item['p'];
			}
		} else {
			$report['compare']['non_200_count']++;
			if ( count( $report['compare']['non_200'] ) < self::MAX_LISTED ) {
				$report['compare']['non_200'][] = array( (string) $item['p'], $code );
			}
		}
		return $report;
	}

	/**
	 * Whether the list says a URL answered this error under WPML too (404 and 410 count as one).
	 */
	private static function same_error( string $key, int $code ): bool {
		$errors = $code >= 400 ? get_option( self::COMPARE_ERRORS, array() ) : array();
		if ( ! is_array( $errors ) || ! isset( $errors[ $key ] ) ) {
			return false;
		}
		$gone = array( 404, 410 );
		return $code === (int) $errors[ $key ] || ( in_array( $code, $gone, true ) && in_array( (int) $errors[ $key ], $gone, true ) );
	}

	/**
	 * Whether a listed path of a non-default language was redirected to a URL of the default
	 * language (by path: its language prefix, else the default language).
	 */
	private static function to_default_language( string $key, string $final ): bool {
		$settings  = Settings::get();
		$languages = array_map( 'strtolower', array_map( 'strval', (array) $settings['languages'] ) );
		$default   = strtolower( (string) $settings['default_language'] );
		$from      = self::path_language( $key, $languages );
		if ( '' === $from || $from === $default ) {
			return false;
		}
		return self::url_language( $final ) === $default;
	}

	/**
	 * Language of a URL of this site by its path (no language prefix: the default language).
	 */
	private static function url_language( string $url ): string {
		$settings  = Settings::get();
		$languages = array_map( 'strtolower', array_map( 'strval', (array) $settings['languages'] ) );
		$path      = self::relative_path( self::request_path( $url ), self::home_path( (string) get_option( 'home' ) ) );
		$lang      = self::path_language( $path, $languages );
		return '' === $lang ? strtolower( (string) $settings['default_language'] ) : $lang;
	}

	/**
	 * Whether a URL of this host is under this site's home (its folder).
	 */
	private static function in_home( string $url ): bool {
		$path = self::request_path( $url );
		$base = self::home_path( (string) get_option( 'home' ) );
		return '' === $base || self::relative_path( $path, $base ) !== $path;
	}

	/**
	 * Whether a URL of this site is the home page of a language.
	 */
	private static function is_home( string $url ): bool {
		$settings  = Settings::get();
		$languages = array_map( 'strtolower', array_map( 'strval', (array) $settings['languages'] ) );
		$path      = self::relative_path( self::page_key( $url ), self::home_path( (string) get_option( 'home' ) ) );
		return '' === trim( $path, '/' ) || self::path_language( $path, $languages ) === strtolower( trim( $path, '/' ) );
	}

	/**
	 * Path of a URL without its query and trailing slash.
	 */
	private static function page_key( string $url ): string {
		return untrailingslashit( (string) preg_replace( '/\?.*$/s', '', self::request_path( $url ) ) );
	}

	/**
	 * The one page every redirect of a language's sample leads to, when nothing else was checked:
	 * no URL but that page and the home page answered 200 ('' otherwise; the query is ignored).
	 *
	 * @param array $lang Result of a language ($report['urls'][ code ]).
	 */
	private static function only_target( array $lang ): string {
		if ( ! isset( $lang['ok_urls'] ) ) {
			return '';
		}
		$pages = array();
		foreach ( (array) ( $lang['redirected_to'] ?? array() ) as $pair ) {
			$pages[ self::page_key( (string) $pair[1] ) ] = (string) preg_replace( '/[?#].*$/s', '', (string) $pair[1] );
		}
		if ( 1 !== count( $pages ) ) {
			return '';
		}
		foreach ( (array) $lang['ok_urls'] as $url ) {
			if ( ! isset( $pages[ self::page_key( (string) $url ) ] ) ) {
				return '';
			}
		}
		return (string) reset( $pages );
	}

	/**
	 * Arguments of a verification request, after the filter (redirection always 0: redirects
	 * are followed by hand).
	 */
	private static function request_args( array $args, string $url ): array {
		$filtered = apply_filters( self::ARGS_FILTER, $args, $url );
		$args     = is_array( $filtered ) ? $filtered : $args;
		$args['redirection'] = 0;
		return $args;
	}

	/**
	 * Loopback GET of $url, following at most $hops redirects that stay on the same host and
	 * port. Returns code (of the last response, 0 when the request failed), url (the last URL
	 * requested), hops (redirects followed), next (where the last response redirects on the same
	 * host, '' otherwise) and cut: true when the deadline (microtime, 0 = none)
	 * left less than MIN_REQUEST seconds for a request, or a request failed while its timeout had
	 * been shortened to meet the deadline (the result says nothing about the URL then).
	 */
	private static function request( string $url, int $hops, float $deadline = 0.0 ): array {
		$host    = self::host_key( $url );
		$retried = false;
		for ( $i = 0; ; $i++ ) {
			$timeout = self::TIMEOUT;
			if ( $deadline > 0 ) {
				$left = $deadline - microtime( true );
				if ( $left < self::MIN_REQUEST ) {
					return array(
						'code' => 0,
						'url'  => $url,
						'hops' => $i,
						'next' => '',
						'cut'  => true,
					);
				}
				$timeout = $left < $timeout ? $left : $timeout;
			}
			$response = wp_remote_get(
				$url,
				self::request_args(
					array(
						'timeout'             => $timeout,
						'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
						'limit_response_size' => 1048576,
					),
					$url
				)
			);
			if ( $retried ) {
				self::note_retry( is_wp_error( $response ) );
			}
			if ( is_wp_error( $response ) && ! $retried && $timeout >= self::TIMEOUT && self::may_retry() ) {
				$retried = true;
				--$i;
				continue; // The same URL again; the deadline is checked first.
			}
			$retried = false;
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$next = $code >= 300 && $code < 400 ? self::redirect_target( $response, $url, $host ) : '';
			if ( '' === $next || $i >= $hops ) {
				return array(
					'code' => $code,
					'url'  => $url,
					'hops' => $i,
					'next' => $next,
					'cut'  => is_wp_error( $response ) && $timeout < self::TIMEOUT,
				);
			}
			$url = $next;
		}
	}

	/**
	 * Absolute target of a redirect response when it stays on $host ('' otherwise).
	 *
	 * @param array|\WP_Error $response
	 */
	private static function redirect_target( $response, string $from, string $host ): string {
		$location = wp_remote_retrieve_header( $response, 'location' );
		$location = is_array( $location ) ? (string) end( $location ) : (string) $location;
		if ( '' === $location ) {
			return '';
		}
		$target = \WP_Http::make_absolute_url( $location, $from );
		return preg_match( '#^https?://#i', $target ) && self::host_key( $target ) === $host ? $target : '';
	}

	/**
	 * host:port of a URL (port 0 when not given), lowercased; '' when it has no host.
	 */
	private static function host_key( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		return strtolower( (string) $parts['host'] ) . ':' . ( isset( $parts['port'] ) ? (int) $parts['port'] : 0 );
	}

	/**
	 * Seconds a batch of URL checks may take (filtered, kept within 1 and BUDGET).
	 */
	private static function budget(): float {
		$budget = apply_filters( self::BUDGET_FILTER, (float) self::BUDGET );
		return is_numeric( $budget ) ? max( 1.0, min( (float) self::BUDGET, (float) $budget ) ) : (float) self::BUDGET;
	}

	/**
	 * URLs of the site's sitemap now that were not in the list.
	 */
	private static function extra( array $report ): array {
		$compare = get_option( self::COMPARE, array() );
		$compare = is_array( $compare ) ? $compare : array();
		$now     = self::capture(
			(string) get_option( 'home' ),
			array(
				'deadline'  => microtime( true ) + self::EXTRA_BUDGET,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'filter'    => true,
			)
		);
		$base = self::home_path( (string) get_option( 'home' ) );
		foreach ( $now['urls'] as $url ) {
			$key = '' === self::normalize_url( $url ) ? '' : self::normalize_url( self::relative_path( self::request_path( $url ), $base ) );
			if ( '' === $key || isset( $compare[ $key ] ) ) {
				continue;
			}
			$report['compare']['extra_count']++;
			if ( count( $report['compare']['extra'] ) < self::MAX_LISTED ) {
				$report['compare']['extra'][] = $key;
			}
		}
		$report['compare']['extra_complete'] = $now['complete'];
		return $report;
	}

	private static function ok( array $report ): bool {
		if ( ! empty( $report['sql_errors'] ) ) {
			return false;
		}
		if ( empty( $report['counts']['links_ok'] ) || empty( $report['counts']['strings']['ok'] ) ) {
			return false;
		}
		foreach ( (array) $report['urls'] as $lang ) {
			// An empty sample of a language that has published items checked nothing.
			if ( $lang['ok'] + (int) ( $lang['redirected'] ?? 0 ) !== $lang['checked'] || ! empty( $lang['unsampled'] ) || '' !== self::only_target( $lang ) ) {
				return false;
			}
		}
		// Redirected and extra URLs are informative.
		$c = $report['compare'];
		if ( null === $c ) {
			// A list given at the start must have been compared.
			return empty( $report['given'] );
		}
		// URLs skipped because their language is hidden count as compared.
		$skipped = (int) ( $c['hidden_count'] ?? 0 );
		return $c['checked'] + $skipped === $c['total'] && $c['total'] >= (int) ( $report['given'] ?? 0 ) && 0 === $c['missing_count'] && 0 === $c['non_200_count'];
	}

	/**
	 * Comparison key of a URL or absolute path: the decoded path without trailing slash ('/' for
	 * the home), plus the query. Scheme, host and fragment are ignored. '' when it is neither
	 * an http(s) URL nor an absolute path.
	 */
	public static function normalize_url( string $url ): string {
		// Raw non-ASCII bytes are encoded first: parse_url() would mangle them.
		$url = self::encode_bytes( trim( $url ) );
		if ( preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $url ) ) {
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
				return '';
			}
		} elseif ( '' !== $url && '/' === $url[0] && 0 !== strpos( $url, '//' ) ) {
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) ) {
				return '';
			}
		} else {
			return '';
		}
		// Decoded, then its non-ASCII bytes encoded again (uppercase escapes): the raw and the
		// encoded forms of one URL give the same key, and a key is ASCII, so it can be stored in any
		// character set (display_path() decodes it for the report).
		$path  = isset( $parts['path'] ) ? self::encode_bytes( rawurldecode( (string) $parts['path'] ) ) : '/';
		$path  = '/' . trim( $path, '/' );
		$query = isset( $parts['query'] ) && '' !== $parts['query']
			? (string) preg_replace_callback(
				'/%[0-9a-f]{2}/i',
				static function ( array $m ): string {
					return strtoupper( $m[0] );
				},
				(string) $parts['query']
			)
			: '';
		return $path . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * A key of normalize_url() as people read it: decoded when that gives valid UTF-8 without
	 * 4-byte characters (the text report is stored too, and a utf8mb3 options table refuses them).
	 */
	public static function display_path( string $key ): string {
		$decoded = rawurldecode( $key );
		return preg_match( '//u', $decoded ) && ! preg_match( '/[\x{10000}-\x{10FFFF}]/u', $decoded ) ? $decoded : $key;
	}

	/**
	 * Path and query of a URL as given (what is requested on this site).
	 */
	private static function request_path( string $url ): string {
		$parts = wp_parse_url( self::encode_bytes( trim( $url ) ) );
		$path  = is_array( $parts ) && isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/';
		return $path . ( is_array( $parts ) && isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}

	/**
	 * scheme://host[:port] of a URL.
	 */
	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		return ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'http' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * Read the public URLs of a site from its sitemap.
	 *
	 * @param string $base Site URL (its sitemap is looked up under its path, then at the root of its host).
	 * @param array  $opts max (URLs, default 10000), deadline (microtime, 0 = none), sslverify
	 *                     (default true), filter (apply devorba/import/verify_request_args: for
	 *                     the site's own sitemap only), languages (codes of the languages in
	 *                     directories: their own sitemap index, /{lang}/sitemap_index.xml and
	 *                     /{lang}/ + the file name of the sitemap found, as Yoast SEO serves under
	 *                     WPML, is read too and merged; one that does not answer is skipped).
	 * @return array urls (unique, in sitemap order), complete (false when a limit was hit, a
	 *               sitemap failed or none was found), sitemap (the URL found, '' when none),
	 *               indexes_only (true when every sitemap read was a sitemap index: a broken
	 *               sitemap plugin answering the index for each of its sitemaps).
	 */
	public static function capture( string $base, array $opts = array() ): array {
		$max      = isset( $opts['max'] ) ? max( 1, (int) $opts['max'] ) : self::MAX_CAPTURE;
		$deadline = isset( $opts['deadline'] ) ? (float) $opts['deadline'] : 0.0;
		$args     = array(
			'sslverify' => isset( $opts['sslverify'] ) ? (bool) $opts['sslverify'] : true,
			'filter'    => ! empty( $opts['filter'] ),
		);
		$origin   = self::origin( $base );
		$result   = array(
			'urls'         => array(),
			'complete'     => false,
			'sitemap'      => '',
			'indexes_only' => false,
		);
		if ( '' === $origin ) {
			return $result;
		}
		$host  = self::host_key( $origin );
		$queue = array();
		// A WordPress in a sub folder serves its sitemap under that folder: look there first,
		// then at the root of the host.
		$bases = array( $origin );
		$path  = wp_parse_url( $base, PHP_URL_PATH );
		$path  = is_string( $path ) ? untrailingslashit( $path ) : '';
		if ( '' !== $path ) {
			array_unshift( $bases, $origin . $path );
		}
		foreach ( $bases as $root ) {
			foreach ( self::SITEMAPS as $sitemap ) {
				if ( $deadline > 0 && microtime( true ) >= $deadline ) {
					return $result;
				}
				$body = self::fetch( $root . $sitemap, $host, $args, $deadline );
				if ( null !== $body && preg_match( '/<(urlset|sitemapindex)\b/i', $body ) ) {
					$result['sitemap'] = $root . $sitemap;
					$queue[]           = array( $root . $sitemap, $body );
					break 2;
				}
			}
		}
		if ( ! $queue ) {
			return $result;
		}
		$seen     = array( $result['sitemap'] => true );
		$urls     = array();
		$complete = true;
		$urlsets  = 0;
		// The sitemap indexes of the languages in directories, read once the site's own is done
		// (outside the MAX_SITEMAPS budget of the site's own index: two per language at most;
		// one the site's index listed already is not read again).
		$later = array();
		$root  = substr( $result['sitemap'], 0, strrpos( $result['sitemap'], '/' ) );
		$file  = substr( $result['sitemap'], strlen( $root ) );
		foreach ( isset( $opts['languages'] ) && is_array( $opts['languages'] ) ? $opts['languages'] : array() as $lang ) {
			if ( ! is_string( $lang ) || ! preg_match( '/^[a-z0-9_-]+$/i', $lang ) ) {
				continue;
			}
			foreach ( array_unique( array( '/sitemap_index.xml', $file ) ) as $name ) {
				$loc           = $root . '/' . $lang . $name;
				$later[ $loc ] = array( $loc, null, true );
			}
		}
		while ( $queue || $later ) {
			if ( ! $queue ) {
				$queue = array_values( array_diff_key( $later, $seen ) );
				$later = array();
				foreach ( $queue as $entry ) {
					$seen[ $entry[0] ] = true;
				}
				if ( ! $queue ) {
					break;
				}
			}
			$entry    = array_shift( $queue );
			$url      = $entry[0];
			$body     = $entry[1];
			$optional = ! empty( $entry[2] );
			if ( null === $body ) {
				if ( $deadline > 0 && microtime( true ) >= $deadline ) {
					$complete = false;
					break;
				}
				$body = self::fetch( $url, $host, $args, $deadline );
				if ( null === $body || ( $optional && ! preg_match( '/<(urlset|sitemapindex)\b/i', $body ) ) ) {
					// A language without its own sitemap index is not a failure.
					$complete = $complete && $optional;
					continue;
				}
			}
			$index = (bool) preg_match( '/<sitemapindex\b/i', $body );
			$urlsets += $index ? 0 : 1;
			foreach ( self::locs( $body ) as $loc ) {
				if ( self::host_key( $loc ) !== $host ) {
					continue;
				}
				if ( $index ) {
					if ( ! isset( $seen[ $loc ] ) ) {
						if ( count( $seen ) >= self::MAX_SITEMAPS ) {
							$complete = false;
							continue;
						}
						$seen[ $loc ] = true;
						$queue[]      = array( $loc, null );
					}
					continue;
				}
				$key = self::normalize_url( $loc );
				if ( '' === $key || isset( $urls[ $key ] ) ) {
					continue;
				}
				if ( count( $urls ) >= $max ) {
					$complete = false;
					break 2;
				}
				$urls[ $key ] = $loc;
			}
		}
		$result['urls']         = array_values( $urls );
		$result['complete']     = $complete;
		$result['indexes_only'] = 0 === $urlsets;
		return $result;
	}

	/**
	 * Body of a 200 response, null otherwise. Redirects are followed by hand, at most MAX_HOPS,
	 * and only while they stay on $host: nothing (filtered headers included) goes elsewhere.
	 */
	private static function fetch( string $url, string $host, array $args, float $deadline ): ?string {
		for ( $i = 0; $i <= self::MAX_HOPS; $i++ ) {
			$timeout = self::TIMEOUT;
			if ( $deadline > 0 ) {
				$timeout = max( 1, min( self::TIMEOUT, (int) ceil( $deadline - microtime( true ) ) ) );
			}
			$request = array(
				'timeout'             => $timeout,
				'redirection'         => 0,
				'sslverify'           => $args['sslverify'],
				'limit_response_size' => self::MAX_BYTES,
			);
			$response = wp_remote_get( $url, $args['filter'] ? self::request_args( $request, $url ) : $request );
			if ( is_wp_error( $response ) ) {
				return null;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 === $code ) {
				return (string) wp_remote_retrieve_body( $response );
			}
			$url = $code >= 300 && $code < 400 ? self::redirect_target( $response, $url, $host ) : '';
			if ( '' === $url ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * The <loc> values of a sitemap (entities decoded, CDATA unwrapped, http(s) only). Read with
	 * a regular expression: no XML parser, so no entity expansion or external entities.
	 *
	 * @return string[]
	 */
	private static function locs( string $body ): array {
		if ( ! preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*(.*?)\s*(?:\]\]>)?\s*</loc>#is', $body, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( $m[1] as $loc ) {
			$loc = trim( html_entity_decode( $loc, ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
			if ( preg_match( '#^https?://#i', $loc ) ) {
				$out[] = $loc;
			}
		}
		return $out;
	}

	/**
	 * The report saved at the end of an import (option Engine::REPORT): the step reports,
	 * totals, log and timestamps, plus the same as text.
	 */
	public static function build_report( array $state ): array {
		$report = array(
			'version'  => 1,
			'started'  => isset( $state['started'] ) ? (int) $state['started'] : 0,
			'finished' => time(),
			'steps'    => isset( $state['report'] ) && is_array( $state['report'] ) ? $state['report'] : array(),
			'totals'   => isset( $state['totals'] ) && is_array( $state['totals'] ) ? $state['totals'] : array(),
			'log'      => isset( $state['log'] ) && is_array( $state['log'] ) ? array_values( $state['log'] ) : array(),
			'ok'       => ! empty( $state['report']['verify']['ok'] ),
		);
		$report['text'] = self::text( $report );
		return $report;
	}

	/**
	 * Plain-text version of a report.
	 */
	public static function text( array $report ): string {
		$steps = $report['steps'];
		$lines = array( __( 'DeVorbaWP import report', 'devorba' ) );
		/* translators: 1: start time, 2: end time (UTC). */
		$lines[] = sprintf( __( 'Started %1$s, finished %2$s (UTC).', 'devorba' ), gmdate( 'Y-m-d H:i:s', (int) $report['started'] ), gmdate( 'Y-m-d H:i:s', (int) $report['finished'] ) );
		$lines[] = $report['ok'] ? __( 'Verification: passed.', 'devorba' ) : __( 'Verification: problems found.', 'devorba' );

		if ( isset( $steps['settings'] ) ) {
			$unknown = array_merge( (array) ( $steps['settings']['unknown_post_types'] ?? array() ), (array) ( $steps['settings']['unknown_taxonomies'] ?? array() ) );
			if ( $unknown ) {
				/* translators: %s: comma-separated type names. */
				$lines[] = sprintf( __( 'Types not registered on this site (skipped): %s', 'devorba' ), implode( ', ', $unknown ) );
			}
		}
		if ( isset( $steps['translations'] ) ) {
			$t = $steps['translations'];
			/* translators: 1: imported links, 2: normalised sources. */
			$lines[] = sprintf( __( 'Translation links: %1$d imported, %2$d sources normalised.', 'devorba' ), (int) ( $t['imported'] ?? 0 ), (int) ( $t['normalized'] ?? 0 ) );
			foreach ( (array) ( $t['skipped'] ?? array() ) as $reason => $n ) {
				$lines[] = '  ' . sprintf( '%s: %d', $reason, (int) $n );
			}
		}
		if ( isset( $steps['acf'] ) ) {
			$a = $steps['acf'];
			/* translators: 1: updated fields, 2: fields kept, 3: local fields. */
			$lines[] = sprintf( __( 'ACF fields: %1$d updated with their WPML mode, %2$d kept their own mode, %3$d local (JSON or PHP) left on the compatibility fallback.', 'devorba' ), (int) ( $a['updated'] ?? 0 ), (int) ( $a['kept'] ?? 0 ), (int) ( $a['local'] ?? 0 ) );
		}
		if ( isset( $steps['strings'] ) ) {
			$s = $steps['strings'];
			/* translators: 1: strings, 2: translations. */
			$lines[] = sprintf( __( 'Strings: %1$d strings, %2$d translations.', 'devorba' ), (int) ( $s['strings'] ?? 0 ), (int) ( $s['translations'] ?? 0 ) );
			if ( ! empty( $s['needs_update'] ) ) {
				/* translators: %d: number of string translations. */
				$lines[] = '  ' . sprintf( __( 'Translations marked "needs update" in WPML, imported as translated (WPML shows them): %d', 'devorba' ), (int) $s['needs_update'] );
			}
			if ( ! empty( $s['acf_labels'] ) ) {
				/* translators: %d: number of strings. */
				$lines[] = '  ' . sprintf( __( 'ACF field group texts (labels, choices, instructions): %d', 'devorba' ), (int) $s['acf_labels'] );
			}
			if ( ! empty( $s['core_gettext'] ) ) {
				/* translators: %d: number of strings. */
				$lines[] = '  ' . sprintf( __( 'Texts of the WordPress context (default text domain): %d', 'devorba' ), (int) $s['core_gettext'] );
			}
			foreach ( (array) ( $s['skipped'] ?? array() ) as $reason => $n ) {
				$lines[] = '  ' . sprintf( '%s: %d', $reason, (int) $n );
			}
		}
		$lines = array_merge( $lines, ReportNotes::lines( $steps ) );

		$v = isset( $steps['verify'] ) && is_array( $steps['verify'] ) ? $steps['verify'] : null;
		if ( null !== $v ) {
			$lines[] = '';
			$lines[] = __( 'Links (expected / imported):', 'devorba' );
			foreach ( (array) $v['counts']['links'] as $type => $langs ) {
				foreach ( $langs as $lang => $pair ) {
					$lines[] = sprintf( '  %s %s: %d / %d%s', $type, $lang, $pair['expected'], $pair['imported'], $pair['expected'] === $pair['imported'] ? '' : '  <-- ' . __( 'mismatch', 'devorba' ) );
				}
			}
			if ( ! empty( $v['counts']['links_extra'] ) ) {
				/* translators: %d: number of translation links. */
				$lines[] = sprintf( __( 'Translation links created on this site during the import (not from WPML, informative): %d', 'devorba' ), (int) $v['counts']['links_extra'] );
			}
			/* translators: 1: expected strings, 2: imported strings. */
			$lines[] = sprintf( __( 'Strings (expected / imported): %1$d / %2$d', 'devorba' ), $v['counts']['strings']['expected'], $v['counts']['strings']['imported'] );
			if ( ! empty( $v['counts']['strings']['extra'] ) ) {
				/* translators: %d: number of strings. */
				$lines[] = sprintf( __( 'Strings registered on this site during the import (not from WPML, informative): %d', 'devorba' ), (int) $v['counts']['strings']['extra'] );
			}
			/* translators: 1: WPML translated slugs, 2: imported slug types. */
			$lines[] = sprintf( __( 'Translated slugs (WPML / imported): %1$d / %2$d', 'devorba' ), $v['counts']['slugs']['expected'], $v['counts']['slugs']['imported'] );
			$lines[] = '';
			$lines[] = __( 'URLs answering 200 (random sample per language):', 'devorba' );
			foreach ( (array) $v['urls'] as $lang => $u ) {
				if ( ! empty( $u['hidden'] ) ) {
					/* translators: %s: language code. */
					$lines[] = '  ' . sprintf( __( '%s: hidden language, not requested (visitors are redirected to the default language)', 'devorba' ), $lang );
					continue;
				}
				if ( empty( $u['redirected'] ) ) {
					$lines[] = sprintf( '  %s: %d / %d', $lang, $u['ok'], $u['checked'] );
				} else {
					// "0 / 50" alone reads as 50 problems.
					/* translators: 1: language code, 2: URLs answering 200, 3: URLs checked, 4: URLs redirected. */
					$lines[] = '  ' . sprintf( __( '%1$s: %2$d / %3$d, and %4$d redirected to a page that answers 200', 'devorba' ), $lang, $u['ok'], $u['checked'], $u['redirected'] );
				}
				if ( ! empty( $u['unsampled'] ) ) {
					/* translators: %d: number of published items. */
					$lines[] = '    <-- ' . sprintf( __( 'No URL was sampled, but this language has %d published items: nothing was checked.', 'devorba' ), (int) $u['unsampled'] );
				}
				if ( ! empty( $u['redirected'] ) ) {
					$only = self::only_target( $u );
					if ( '' !== $only ) {
						/* translators: %s: URL. */
						$lines[] = '    <-- ' . sprintf( __( 'The redirects all lead to the same page and no other page answers 200, so nothing was checked: %s', 'devorba' ), $only );
					} else {
						$lines[] = '    ' . __( 'Temporary redirects to another page of the site, as course and membership plugins make (not a problem):', 'devorba' );
						foreach ( array_slice( (array) $u['redirected_to'], 0, self::SHOWN_REDIRECTS ) as $pair ) {
							$lines[] = sprintf( '      %s -> %s', $pair[0], $pair[1] );
						}
					}
				}
				foreach ( $u['failed'] as $failed ) {
					// A temporary redirect that is not accepted: where it leads and what that answers.
					$lines[] = sprintf( '    %d %s', $failed[1], $failed[0] ) . ( isset( $failed[3] ) ? sprintf( ' -> %s (%d)', $failed[2], $failed[3] ) : '' );
				}
			}
			if ( ! empty( $v['sql_errors'] ) ) {
				$lines[] = '';
				/* translators: %d: number of errors. */
				$lines[] = sprintf( __( 'Database errors during the verification (it cannot pass): %d', 'devorba' ), count( (array) $v['sql_errors'] ) );
				foreach ( (array) $v['sql_errors'] as $error ) {
					$lines[] = '  ' . $error;
				}
			}
			if ( ! empty( $v['other_sql_errors'] ) ) {
				$lines[] = '';
				/* translators: %d: number of errors. */
				$lines[] = sprintf( __( 'Database errors of other code during the verification (maybe another plugin; they do not fail it): %d', 'devorba' ), count( (array) $v['other_sql_errors'] ) );
				foreach ( (array) $v['other_sql_errors'] as $error ) {
					$lines[] = '  ' . $error;
				}
			}
			if ( null === $v['compare'] && ! empty( $v['given'] ) ) {
				$lines[] = '';
				/* translators: %d: number of URLs. */
				$lines[] = sprintf( __( 'A list of %d URLs captured before the migration was given, but it was not compared.', 'devorba' ), (int) $v['given'] );
			}
			if ( null !== $v['compare'] ) {
				$c       = $v['compare'];
				$lines[] = '';
				if ( empty( $c['untranslated_count'] ) ) {
					/* translators: 1: URLs answering 200, 2: URLs in the list. */
					$lines[] = sprintf( __( 'URLs captured before the migration: %1$d of %2$d answer 200 without a redirect.', 'devorba' ), $c['ok'], $c['total'] );
				} else {
					/* translators: 1: URLs answering 200, 2: URLs in the list, 3: URLs redirected to the default language. */
					$lines[] = sprintf( __( 'URLs captured before the migration: %1$d of %2$d answer 200 without a redirect, %3$d redirect to the default language (not translated).', 'devorba' ), $c['ok'], $c['total'], (int) $c['untranslated_count'] );
				}
				if ( $c['checked'] + (int) ( $c['hidden_count'] ?? 0 ) < $c['total'] || $c['total'] < (int) ( $v['given'] ?? 0 ) ) {
					/* translators: 1: URLs checked, 2: URLs given. */
					$lines[] = sprintf( __( 'Only %1$d of the %2$d URLs given were checked.', 'devorba' ), (int) $c['checked'], max( (int) $c['total'], (int) ( $v['given'] ?? 0 ) ) );
				}
				if ( ! empty( $c['hidden_count'] ) ) {
					/* translators: %d: number of URLs. */
					$lines[] = sprintf( __( 'Skipped, their language is hidden (visitors are redirected to the default language): %d', 'devorba' ), (int) $c['hidden_count'] );
					foreach ( (array) ( $c['hidden'] ?? array() ) as $path ) {
						$lines[] = '  ' . self::display_path( (string) $path );
					}
				}
				/* translators: %d: number of URLs. */
				$lines[] = sprintf( __( 'Missing (404/410): %d', 'devorba' ), $c['missing_count'] );
				foreach ( $c['missing'] as $path ) {
					$lines[] = '  ' . self::display_path( (string) $path );
				}
				/* translators: %d: number of URLs. */
				$lines[] = sprintf( __( 'Other status codes: %d', 'devorba' ), $c['non_200_count'] );
				foreach ( $c['non_200'] as $pair ) {
					$lines[] = sprintf( '  %s %s', 0 === (int) $pair[1] ? __( 'no answer, asked twice:', 'devorba' ) : (string) (int) $pair[1], self::display_path( (string) $pair[0] ) );
				}
				if ( ! empty( $c['same_error_count'] ) ) {
					/* translators: %d: number of URLs. */
					$lines[] = sprintf( __( 'The same error as before the migration (not a problem of the migration): %d', 'devorba' ), (int) $c['same_error_count'] );
					foreach ( (array) $c['same_error'] as $pair ) {
						$lines[] = sprintf( '  %d %s', $pair[1], self::display_path( (string) $pair[0] ) );
					}
				}
				if ( ! empty( $c['untranslated_count'] ) ) {
					$wpml = (array) ( $c['untranslated_wpml'] ?? array() );
					if ( (int) ( $c['untranslated_wpml_count'] ?? 0 ) === (int) $c['untranslated_count'] ) {
						/* translators: %d: number of URLs. */
						$lines[] = sprintf( __( 'Redirect to the default language (not translated, as with WPML): %d', 'devorba' ), (int) $c['untranslated_count'] );
						$wpml = array();
					} else {
						/* translators: %d: number of URLs. */
						$lines[] = sprintf( __( 'Redirects to the default language (untranslated): %d', 'devorba' ), (int) $c['untranslated_count'] );
					}
					foreach ( (array) ( $c['untranslated'] ?? array() ) as $pair ) {
						$line = sprintf( '  %s -> %s', self::display_path( (string) $pair[0] ), $pair[1] );
						if ( in_array( (string) $pair[0], $wpml, true ) ) {
							$line .= ' ' . __( '(as with WPML)', 'devorba' );
						}
						$lines[] = $line;
					}
				}
				/* translators: %d: number of URLs. */
				$lines[] = sprintf( __( 'Redirected on this site (final URL answers 200): %d', 'devorba' ), $c['redirect_count'] );
				foreach ( $c['redirected'] as $pair ) {
					$lines[] = sprintf( '  %s -> %s', self::display_path( (string) $pair[0] ), $pair[1] );
				}
				/* translators: %d: number of URLs. */
				$lines[] = sprintf( __( 'In the sitemap now but not in the list: %d', 'devorba' ), $c['extra_count'] );
				foreach ( $c['extra'] as $path ) {
					$lines[] = '  ' . self::display_path( (string) $path );
				}
				if ( ! empty( $c['extra_skipped'] ) ) {
					/* translators: %d: number of attempts. */
					$lines[] = sprintf( __( 'The sitemap of this site was not read: the attempt did not finish %d times.', 'devorba' ), self::MAX_EXTRA_RUNS );
				} elseif ( empty( $c['extra_complete'] ) ) {
					$lines[] = __( 'The sitemap could not be read completely: the list above may be partial.', 'devorba' );
				}
			}
		}
		if ( $report['log'] ) {
			$lines[] = '';
			$lines[] = __( 'Log:', 'devorba' );
			foreach ( $report['log'] as $line ) {
				$lines[] = '  ' . $line;
			}
		}
		return implode( "\n", $lines ) . "\n";
	}
}
