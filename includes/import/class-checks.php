<?php
/**
 * Preflight checks of a WPML import. Every check returns
 * [ 'id', 'ok' => bool, 'blocking' => bool, 'message', 'details' => [] ]; the import runs only
 * when no blocking check fails (V1: never migrate half a site).
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

use DeVorba\Compat\Wpml\Guard;
use DeVorba\Core\Languages;

defined( 'ABSPATH' ) || exit;

class Checks {

	const MIN_VERSION     = '4.4';
	const MIN_MEMORY      = 134217728; // 128M.
	const MIN_TIME        = 20;
	const MIGRATED_OPTION = 'devorba_migrated_at';

	/**
	 * Theme scan limits: largest file read, most files read, most hits reported.
	 */
	const SCAN_MAX_BYTES = 1048576;
	const SCAN_MAX_FILES = 5000;
	const SCAN_MAX_HITS  = 100;

	/**
	 * Recommended replacement for a theme's WPML detection (DeVorbaWP defines it too).
	 */
	const THEME_REPLACEMENT = "defined( 'ICL_LANGUAGE_CODE' )";

	/**
	 * Run every check.
	 *
	 * @param array $args reset: bool (a migrated site does not block, the caller resets it);
	 *                    env: [ memory_limit, max_execution_time ] instead of the PHP settings;
	 *                    fix: bool (the import starts: convert the DeVorbaWP tables to the
	 *                    collation of the core tables now; a dry run only reports it).
	 */
	public static function run( array $args = array() ): array {
		$source = new Source();
		$env    = isset( $args['env'] ) && is_array( $args['env'] ) ? $args['env'] : array();
		return array(
			self::single_site(),
			self::wpml_inactive(),
			self::version( $source ),
			self::negotiation( $source ),
			self::languages( $source ),
			self::tables( $source ),
			self::memory( isset( $env['memory_limit'] ) ? (string) $env['memory_limit'] : (string) ini_get( 'memory_limit' ) ),
			self::time(
				isset( $env['max_execution_time'] ) ? (string) $env['max_execution_time'] : (string) ini_get( 'max_execution_time' ),
				! isset( $env['max_execution_time'] ) && defined( 'WP_CLI' ) && WP_CLI
			),
			self::not_migrated( ! empty( $args['reset'] ) ),
			self::collation( ! empty( $args['fix'] ) ),
			self::theme(),
			SeoPlugins::check(),
		);
	}

	/**
	 * True when at least one blocking check failed.
	 */
	public static function has_blocking( array $checks ): bool {
		foreach ( $checks as $check ) {
			if ( empty( $check['ok'] ) && ! empty( $check['blocking'] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function result( string $id, bool $ok, bool $blocking, string $message, array $details = array() ): array {
		return array(
			'id'       => $id,
			'ok'       => $ok,
			'blocking' => $blocking,
			'message'  => $message,
			'details'  => $details,
		);
	}

	/**
	 * Test seam, @internal: a forced answer for is_multisite(), honoured only while the test
	 * runner's DEVORBA_TESTING constant is true. There is deliberately no filter: nothing on a
	 * real site can switch the multisite refusal off.
	 *
	 * @internal
	 * @var bool|null
	 */
	public static $multisite_override = null;

	/**
	 * Whether this is a multisite install (the import and the WPML data deletion refuse it).
	 */
	public static function is_multisite(): bool {
		if ( null !== self::$multisite_override && defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING ) {
			return (bool) self::$multisite_override;
		}
		return is_multisite();
	}

	/**
	 * Multisite is not supported: the import and the WPML data deletion refuse it.
	 */
	private static function single_site(): array {
		$ok = ! self::is_multisite();
		return self::result(
			'multisite',
			$ok,
			true,
			$ok ? __( 'This is a single site.', 'devorba' ) : __( 'This is a multisite install. DeVorbaWP supports single sites only: the import cannot run here.', 'devorba' )
		);
	}

	private static function wpml_inactive(): array {
		$ok = ! Guard::wpml_active();
		return self::result(
			'wpml_inactive',
			$ok,
			true,
			$ok ? __( 'WPML is not active.', 'devorba' ) : __( 'WPML is active. Deactivate WPML (and its add-ons) before importing; its data stays in the database.', 'devorba' )
		);
	}

	private static function version( Source $source ): array {
		$version = $source->version();
		if ( null === $version ) {
			return self::result( 'version', false, true, __( 'No WPML version found: this site has no WPML data to import.', 'devorba' ) );
		}
		$ok = version_compare( $version, self::MIN_VERSION, '>=' );
		return self::result(
			'version',
			$ok,
			true,
			$ok
				/* translators: %s: WPML version. */
				? sprintf( __( 'WPML %s.', 'devorba' ), $version )
				/* translators: 1: WPML version found, 2: minimum version. */
				: sprintf( __( 'WPML %1$s is too old: the import needs WPML %2$s or newer. Update WPML on a copy of the site first.', 'devorba' ), $version, self::MIN_VERSION ),
			array( $version )
		);
	}

	private static function negotiation( Source $source ): array {
		$settings = $source->settings();
		$mode     = isset( $settings['language_negotiation_type'] ) && is_scalar( $settings['language_negotiation_type'] ) ? (int) $settings['language_negotiation_type'] : 0;
		$ok       = 1 === $mode;
		return self::result(
			'negotiation',
			$ok,
			true,
			$ok
				? __( 'Language URLs use directories.', 'devorba' )
				: __( 'Only the "different languages in directories" URL format can be imported. Switch WPML to directories on a copy of the site first.', 'devorba' ),
			array( $mode )
		);
	}

	private static function languages( Source $source ): array {
		$active = $source->active_languages();
		if ( array() === $active ) {
			return self::result( 'languages', false, true, __( 'No active WPML languages found.', 'devorba' ) );
		}
		$unknown = array();
		foreach ( $active as $code ) {
			if ( null === Languages::get( strtolower( $code ) ) ) {
				$unknown[] = $code;
			}
		}
		if ( $unknown ) {
			return self::result(
				'languages',
				false,
				true,
				/* translators: %s: comma-separated language codes. */
				sprintf( __( 'These active languages are not known to DeVorbaWP: %s.', 'devorba' ), implode( ', ', $unknown ) ),
				$unknown
			);
		}
		$default = $source->default_language();
		if ( ! in_array( $default, $active, true ) ) {
			return self::result(
				'languages',
				false,
				true,
				/* translators: %s: language code. */
				sprintf( __( 'The WPML default language (%s) is not an active language.', 'devorba' ), '' === $default ? '-' : $default ),
				array( $default )
			);
		}
		/* translators: %s: comma-separated language codes. */
		return self::result( 'languages', true, true, sprintf( __( 'Languages: %s.', 'devorba' ), implode( ', ', $active ) ), $active );
	}

	private static function tables( Source $source ): array {
		$missing = $source->missing_tables();
		return self::result(
			'tables',
			array() === $missing,
			true,
			array() === $missing
				? __( 'The WPML tables are present.', 'devorba' )
				/* translators: %s: comma-separated table names. */
				: sprintf( __( 'WPML tables are missing: %s.', 'devorba' ), implode( ', ', $missing ) ),
			$missing
		);
	}

	private static function memory( string $limit ): array {
		$bytes = '-1' === trim( $limit ) ? -1 : (int) wp_convert_hr_to_bytes( $limit );
		$ok    = -1 === $bytes || $bytes >= self::MIN_MEMORY;
		return self::result(
			'memory',
			$ok,
			true,
			$ok
				/* translators: %s: PHP memory limit. */
				? sprintf( __( 'PHP memory limit: %s.', 'devorba' ), $limit )
				/* translators: %s: PHP memory limit. */
				: sprintf( __( 'PHP memory limit is %s. Ask your host to raise memory_limit to at least 128M.', 'devorba' ), $limit ),
			array( $limit )
		);
	}

	/**
	 * @param string $limit max_execution_time.
	 * @param bool   $cli   The value is the one of this WP-CLI process (always 0 there), not the web server's.
	 */
	private static function time( string $limit, bool $cli = false ): array {
		$seconds = (int) $limit;
		$ok      = $seconds <= 0 || $seconds >= self::MIN_TIME;
		if ( $ok ) {
			$message = $cli && $seconds <= 0
				? __( 'PHP execution time is unlimited under WP-CLI (max_execution_time=0). This is the WP-CLI value: an import run from the web admin has the web server\'s own limit, which must be at least 20 seconds.', 'devorba' )
				: __( 'PHP execution time is enough.', 'devorba' );
		} else {
			/* translators: %s: seconds. */
			$message = sprintf( __( 'PHP execution time is %s seconds. Ask your host to raise max_execution_time to at least 20 seconds.', 'devorba' ), $limit );
		}
		return self::result( 'time', $ok, true, $message, array( $limit ) );
	}

	private static function not_migrated( bool $reset ): array {
		$migrated = false !== get_option( self::MIGRATED_OPTION, false );
		if ( ! $migrated ) {
			return self::result( 'not_migrated', true, true, __( 'This site has not been migrated yet.', 'devorba' ) );
		}
		return self::result(
			'not_migrated',
			false,
			! $reset,
			$reset
				? __( 'This site was already migrated; the reset allows a new import.', 'devorba' )
				: __( 'This site was already migrated. A new import needs a reset.', 'devorba' )
		);
	}

	/**
	 * The translations table must compare with the core tables: with two collations of one
	 * character set (an old site in utf8mb4_unicode_ci, DeVorbaWP tables in
	 * utf8mb4_unicode_520_ci) every language join fails and translated pages answer 404.
	 * $fix (the confirmed start of the import) converts the translations table to the collation
	 * of wp_posts; without it (dry run, analysis, CLI before its confirmation) a table the start
	 * will convert is a warning. Blocking: wp_posts and wp_term_taxonomy themselves differ (only
	 * the host can fix it), the conversion failed, or the joins fail for another reason.
	 */
	private static function collation( bool $fix ): array {
		global $wpdb;
		// Without $fix nothing is written (a dry run, the analysis): the notice probes on its own.
		$state = $fix ? \DeVorba\Installer::align_collation() : \DeVorba\Installer::check_collation( true, false );
		if ( ! empty( $state['locked'] ) ) {
			return self::result( 'collation', false, true, __( 'Another request is converting the DeVorbaWP translations table: try again in a moment.', 'devorba' ) );
		}
		if ( 'ok' === $state['kind'] && '' === $state['failed'] ) {
			return self::result(
				'collation',
				true,
				true,
				! empty( $state['converted'] )
					/* translators: 1: table name, 2: collation name. */
					? sprintf( __( 'The DeVorbaWP tables were converted to the collation of %1$s (%2$s).', 'devorba' ), $wpdb->posts, $state['core'] )
					: __( 'The DeVorbaWP tables use the collation of the WordPress tables.', 'devorba' )
			);
		}
		if ( $state['core_split'] ) {
			return self::result(
				'collation',
				false,
				true,
				sprintf(
					/* translators: 1: table name, 2: collation, 3: table name, 4: collation. */
					__( '%1$s (%2$s) and %3$s (%4$s) use different collations, so translated content cannot be found. Ask your host to convert the WordPress tables to one collation: the import cannot start until then.', 'devorba' ),
					$wpdb->posts,
					$state['core'],
					$wpdb->term_taxonomy,
					$state['terms']
				),
				array( $state['problem'] )
			);
		}
		if ( ! $fix && $state['fixable'] && '' === $state['failed'] ) {
			return self::result(
				'collation',
				false,
				false,
				sprintf(
					/* translators: 1: table name, 2: collation name. */
					__( 'The DeVorbaWP tables use another collation than %1$s (%2$s), so translated content would not be found. They will be converted to %2$s when the import starts.', 'devorba' ),
					$wpdb->posts,
					$state['core']
				),
				array( $state['ours'] )
			);
		}
		if ( '' !== $state['failed'] ) {
			$message = sprintf(
				/* translators: 1: table name, 2: database error. */
				__( 'The DeVorbaWP tables could not be converted to the collation of %1$s: %2$s', 'devorba' ),
				$wpdb->posts,
				$state['failed']
			);
		} elseif ( 'collation' === $state['kind'] ) {
			$message = sprintf(
				/* translators: 1: table name, 2: database error. */
				__( 'The DeVorbaWP tables cannot be compared with %1$s: %2$s Convert the WordPress tables to one collation (ask your host) before importing.', 'devorba' ),
				$wpdb->posts,
				$state['problem']
			);
		} else {
			/* translators: %s: database error. */
			$message = sprintf( __( 'A database check of DeVorbaWP failed: %s', 'devorba' ), $state['problem'] );
		}
		return self::result( 'collation', false, true, $message, array( '' !== $state['failed'] ? $state['failed'] : $state['problem'] ) );
	}

	/**
	 * V8 warning: theme code that detects WPML through ICL_SITEPRESS_VERSION, SitePress or
	 * $sitepress, which DeVorbaWP does not provide.
	 */
	private static function theme(): array {
		$hits = self::scan_theme( array( get_stylesheet_directory(), get_template_directory() ) );
		if ( array() === $hits ) {
			return self::result( 'theme', true, false, __( 'The theme does not test for WPML internals.', 'devorba' ) );
		}
		return self::result(
			'theme',
			false,
			false,
			sprintf(
				/* translators: 1: number of places, 2: recommended code. */
				__( 'The theme tests for WPML internals in %1$d places that will stop working. Replace those tests with %2$s.', 'devorba' ),
				count( $hits ),
				self::THEME_REPLACEMENT
			),
			$hits
		);
	}

	/**
	 * Scan the PHP files of the given theme directories (vendor and node_modules skipped, files
	 * over 1 MB skipped, symlinks not followed). Returns [ file, line, code, replacement ] per
	 * hit, file relative to the themes directory.
	 *
	 * @param string[] $dirs
	 */
	public static function scan_theme( array $dirs ): array {
		$hits  = array();
		$files = 0;
		foreach ( array_values( array_unique( array_filter( array_map( 'untrailingslashit', $dirs ) ) ) ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$base = dirname( $dir ) . '/';
			try {
				$iterator = new \RecursiveIteratorIterator(
					new \RecursiveCallbackFilterIterator(
						new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
						static function ( \SplFileInfo $file ): bool {
							if ( $file->isLink() ) {
								return false;
							}
							if ( $file->isDir() ) {
								return ! in_array( $file->getFilename(), array( 'vendor', 'node_modules', '.git' ), true );
							}
							return 'php' === strtolower( $file->getExtension() );
						}
					)
				);
				foreach ( $iterator as $file ) {
					if ( ++$files > self::SCAN_MAX_FILES || count( $hits ) >= self::SCAN_MAX_HITS ) {
						break 2;
					}
					if ( ! $file->isFile() || $file->getSize() > self::SCAN_MAX_BYTES || ! $file->isReadable() ) {
						continue;
					}
					$lines = file( $file->getPathname() );
					if ( false === $lines ) {
						continue;
					}
					foreach ( $lines as $i => $line ) {
						if ( preg_match( '/\bICL_SITEPRESS_VERSION\b|\bSitePress\b|\$sitepress\b/', $line ) ) {
							$path   = str_replace( '\\', '/', $file->getPathname() );
							$hits[] = array(
								'file'        => 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : $path,
								'line'        => $i + 1,
								'code'        => mb_substr( trim( $line ), 0, 200 ),
								'replacement' => self::THEME_REPLACEMENT,
							);
							if ( count( $hits ) >= self::SCAN_MAX_HITS ) {
								break;
							}
						}
					}
				}
			} catch ( \Exception $e ) {
				continue;
			}
		}
		return $hits;
	}
}
