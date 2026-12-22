<?php
/**
 * WP-CLI: wp devorba strings scan | export | import | unsafe.
 *
 * The run*() methods hold the logic and return data (testable without WP-CLI output); the others
 * print. WP-CLI makes a subcommand of every public method that is not static, so run*() are static.
 *
 * @package DeVorba
 */

namespace DeVorba\Cli;

use DeVorba\Strings\Format;
use DeVorba\Strings\FormatGuard;
use DeVorba\Strings\Po;
use DeVorba\Strings\Scanner;
use DeVorba\Strings\Sources;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class StringsCommand {

	/**
	 * Register the command when running under WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'devorba strings', __CLASS__ );
		}
	}

	/**
	 * Scan PHP files for gettext strings and register them for translation.
	 *
	 * Finds __(), _e(), _x(), _n(), _nx() and their esc_* and *_noop variants with literal
	 * arguments, and registers each text under its domain (name = md5 of the text). Existing
	 * strings are left untouched. Prints a summary per domain.
	 *
	 * ## OPTIONS
	 *
	 * [--theme]
	 * : Scan the active theme and its parent. The default when no target is given.
	 *
	 * [--plugin=<slug>]
	 * : Scan the plugin in wp-content/plugins/<slug>.
	 *
	 * [--domain=<domain>]
	 * : Only register strings of this text domain.
	 *
	 * [--dry-run]
	 * : Report what would be registered without writing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba strings scan
	 *     wp devorba strings scan --plugin=my-plugin --domain=my-plugin --dry-run
	 *
	 * @param array $args       Positional arguments (none).
	 * @param array $assoc_args Flags.
	 */
	public function scan( $args = array(), $assoc_args = array() ): void {
		$result = self::run( (array) $assoc_args );
		if ( isset( $result['error'] ) ) {
			\WP_CLI::error( $result['error'] );
			return;
		}
		$rows = array();
		foreach ( $result['summary'] as $domain => $counts ) {
			$rows[] = array(
				'domain' => $domain,
				'found'  => $counts['found'],
				'new'    => $counts['new'],
			);
		}
		if ( array() === $rows ) {
			\WP_CLI::warning( __( 'No translatable strings found.', 'devorba' ) );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'domain', 'found', 'new' ) );
		$new = array_sum( array_column( $rows, 'new' ) );
		if ( ! empty( $result['dry_run'] ) ) {
			/* translators: %d: number of strings. */
			\WP_CLI::success( sprintf( __( 'Dry run: %d new strings would be registered.', 'devorba' ), $new ) );
		} else {
			/* translators: %d: number of strings. */
			\WP_CLI::success( sprintf( __( 'Registered %d new strings.', 'devorba' ), $new ) );
		}
	}

	/**
	 * Export the strings of a domain as a .po file.
	 *
	 * ## OPTIONS
	 *
	 * --domain=<domain>
	 * : Text domain to export.
	 *
	 * --lang=<lang>
	 * : Language code of the translations (for example en).
	 *
	 * [--file=<file>]
	 * : Write to this file instead of standard output.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba strings export --domain=my-theme --lang=en --file=my-theme-en_US.po
	 *
	 * @param array $args       Positional arguments (none).
	 * @param array $assoc_args Flags.
	 */
	public function export( $args = array(), $assoc_args = array() ): void {
		$result = self::run_export( (array) $assoc_args );
		if ( isset( $result['error'] ) ) {
			\WP_CLI::error( $result['error'] );
			return;
		}
		if ( isset( $result['file'] ) ) {
			/* translators: %s: file path. */
			\WP_CLI::success( sprintf( __( 'Exported to %s.', 'devorba' ), $result['file'] ) );
			return;
		}
		\WP_CLI::line( $result['content'] );
	}

	/**
	 * Import translations from a .po file into a language of a domain.
	 *
	 * Entries with an empty msgstr or marked fuzzy are skipped. Strings that do not exist are
	 * reported, or registered with --register-unknown.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path of the .po file.
	 *
	 * --domain=<domain>
	 * : Text domain to import into.
	 *
	 * --lang=<lang>
	 * : Language code of the translations (for example en).
	 *
	 * [--register-unknown]
	 * : Register strings found in the file that are not registered yet.
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba strings import my-theme-en_US.po --domain=my-theme --lang=en
	 *
	 * @param array $args       Positional arguments: the file.
	 * @param array $assoc_args Flags.
	 */
	public function import( $args = array(), $assoc_args = array() ): void {
		$result = self::run_import( isset( $args[0] ) ? (string) $args[0] : '', (array) $assoc_args );
		if ( isset( $result['error'] ) ) {
			\WP_CLI::error( $result['error'] );
			return;
		}
		foreach ( $result['unknown'] as $msgid ) {
			/* translators: %s: original text. */
			\WP_CLI::warning( sprintf( __( 'No matching string: %s', 'devorba' ), $msgid ) );
		}
		foreach ( $result['not_shown'] as $msgid ) {
			/* translators: %s: original text. */
			\WP_CLI::warning( sprintf( __( 'Imported but not shown (its placeholders do not match the original and would stop the page with an error): %s', 'devorba' ), $msgid ) );
		}
		foreach ( $result['fewer'] as $msgid ) {
			/* translators: %s: original text. */
			\WP_CLI::warning( sprintf( __( 'The translation leaves out a value (placeholder) of the original: %s', 'devorba' ), $msgid ) );
		}
		/* translators: 1: translations imported, 2: strings registered, 3: entries skipped. */
		\WP_CLI::success( sprintf( __( 'Imported %1$d translations, registered %2$d strings, skipped %3$d entries.', 'devorba' ), $result['updated'], $result['registered'], $result['skipped'] ) );
	}

	/**
	 * List the translations that are saved but not shown, because their placeholders do not match
	 * the original and sprintf() would stop the page with an error.
	 *
	 * The original text is shown instead of them. Correct each one on the Strings screen (filter
	 * "Not shown") or with a .po import. Exits with 1 when there is any, so it can be used as a check.
	 *
	 * A singular and its plural are two strings here, each compared with its own original; on the
	 * site they are judged together. So a form listed here may be shown (its other form takes more
	 * placeholders), and a form without a placeholder in its original ("One item") is not listed
	 * when its translation asks for more than the plural gives.
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<lang>]
	 * : Only this language.
	 *
	 * [--fewer]
	 * : Also list the translations that leave out a placeholder of the original. They are shown on
	 * the site and do not change the exit code.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - ids
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp devorba strings unsafe
	 *     wp devorba strings unsafe --lang=en --format=json
	 *
	 * @param array $args       Positional arguments (none).
	 * @param array $assoc_args Flags.
	 */
	public function unsafe( $args = array(), $assoc_args = array() ): void {
		$result = self::run_unsafe( (array) $assoc_args );
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_values( array_unique( array_column( $result['rows'], 'id' ) ) ) ) );
		} elseif ( 'count' === $format ) {
			\WP_CLI::line( (string) count( $result['rows'] ) );
		} elseif ( $result['rows'] || 'table' !== $format ) {
			\WP_CLI\Utils\format_items( $format, $result['rows'], array( 'id', 'domain', 'context', 'lang', 'status', 'source', 'translation' ) );
		}
		if ( 0 !== $result['exit'] ) {
			\WP_CLI::halt( $result['exit'] );
		}
		if ( 'table' === $format ) {
			\WP_CLI::success( __( 'Every saved translation can be shown.', 'devorba' ) );
		}
	}

	/**
	 * unsafe() logic: [ 'rows' => FormatGuard::find(), 'exit' => 1 when a translation is not shown ].
	 *
	 * @param array $assoc_args lang, fewer.
	 */
	public static function run_unsafe( array $assoc_args ): array {
		$langs = isset( $assoc_args['lang'] ) && '' !== (string) $assoc_args['lang'] ? array( strtolower( (string) $assoc_args['lang'] ) ) : array();
		$rows  = FormatGuard::find( $langs, empty( $assoc_args['fewer'] ) ? array( Format::UNSAFE ) : array( Format::UNSAFE, Format::FEWER ) );
		return array(
			'rows' => $rows,
			'exit' => in_array( Format::UNSAFE, array_column( $rows, 'status' ), true ) ? 1 : 0,
		);
	}

	/**
	 * Export logic. Returns [ 'content' => string ] (plus 'file' when written to --file) or
	 * [ 'error' => message ].
	 *
	 * @param array $assoc_args domain, lang, file.
	 */
	public static function run_export( array $assoc_args ): array {
		$domain = isset( $assoc_args['domain'] ) ? (string) $assoc_args['domain'] : '';
		$lang   = isset( $assoc_args['lang'] ) ? strtolower( (string) $assoc_args['lang'] ) : '';
		if ( '' === $domain || '' === $lang ) {
			return array( 'error' => __( 'Both --domain and --lang are required.', 'devorba' ) );
		}
		$content = Po::export( $domain, $lang );
		if ( isset( $assoc_args['file'] ) && '' !== (string) $assoc_args['file'] ) {
			$file = (string) $assoc_args['file'];
			if ( false === file_put_contents( $file, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI, user-chosen path.
				/* translators: %s: file path. */
				return array( 'error' => sprintf( __( 'Could not write %s.', 'devorba' ), $file ) );
			}
			return array(
				'content' => $content,
				'file'    => $file,
			);
		}
		return array( 'content' => $content );
	}

	/**
	 * Import logic. Returns Po::import()'s counts or [ 'error' => message ].
	 *
	 * @param string $file       Path of the .po file.
	 * @param array  $assoc_args domain, lang, register-unknown.
	 */
	public static function run_import( string $file, array $assoc_args ): array {
		$domain = isset( $assoc_args['domain'] ) ? (string) $assoc_args['domain'] : '';
		$lang   = isset( $assoc_args['lang'] ) ? strtolower( (string) $assoc_args['lang'] ) : '';
		if ( '' === $file || '' === $domain || '' === $lang ) {
			return array( 'error' => __( 'A file, --domain and --lang are required.', 'devorba' ) );
		}
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			/* translators: %s: file path. */
			return array( 'error' => sprintf( __( 'Cannot read %s.', 'devorba' ), $file ) );
		}
		if ( ! in_array( $lang, \DeVorba\Core\Settings::get()['languages'], true ) ) {
			/* translators: %s: language code. */
			return array( 'error' => sprintf( __( 'The language %s is not active.', 'devorba' ), $lang ) );
		}
		if ( empty( $assoc_args['register-unknown'] ) && ! in_array( $domain, Store::domains(), true ) ) {
			/* translators: %s: text domain. */
			return array( 'error' => sprintf( __( 'No strings are registered for the domain %s. Use --register-unknown to create them.', 'devorba' ), $domain ) );
		}
		$content = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI, user-chosen path.
		$result  = false === $content ? array( 'error' => true ) : Po::import( $content, $domain, $lang, ! empty( $assoc_args['register-unknown'] ) );
		if ( ! empty( $result['error'] ) ) {
			return array( 'error' => __( 'The file is not a valid PO file, or the language code is invalid.', 'devorba' ) );
		}
		return $result;
	}

	/**
	 * Run the scan. Returns [ 'dirs' => scanned directories, 'summary' => per-domain counts,
	 * 'dry_run' => bool ] or [ 'error' => message ].
	 *
	 * @param array $assoc_args theme, plugin, domain, dry-run.
	 */
	public static function run( array $assoc_args ): array {
		$dirs = self::directories( ! empty( $assoc_args['theme'] ), isset( $assoc_args['plugin'] ) ? (string) $assoc_args['plugin'] : '' );
		if ( is_string( $dirs ) ) {
			return array( 'error' => $dirs );
		}
		$found = array();
		foreach ( $dirs as $dir ) {
			$found = array_merge( $found, Scanner::scan_dir( $dir ) );
		}
		$dry_run = ! empty( $assoc_args['dry-run'] );
		$domain  = isset( $assoc_args['domain'] ) ? (string) $assoc_args['domain'] : '';
		$source  = self::source( ! empty( $assoc_args['theme'] ), isset( $assoc_args['plugin'] ) ? (string) $assoc_args['plugin'] : '' );
		return array(
			'dirs'    => $dirs,
			'summary' => Scanner::register( $found, $domain, $dry_run, $source ),
			'dry_run' => $dry_run,
		);
	}

	/**
	 * Source ids of the scan target (Sources, comma-separated): the active theme and its parent,
	 * the plugin (its first plugin file). '' when the plugin folder has no plugin file.
	 */
	private static function source( bool $theme, string $plugin ): string {
		$ids = array();
		if ( $theme || '' === $plugin ) {
			$ids[] = 'theme:' . get_stylesheet();
			$ids[] = 'theme:' . get_template();
		}
		if ( '' !== $plugin ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$files = array_keys( get_plugins( '/' . $plugin ) );
			if ( array() === $files ) {
				return '';
			}
			$ids[] = 'plugin:' . $plugin . '/' . $files[0];
		}
		return implode( Sources::SEPARATOR, array_values( array_unique( $ids ) ) );
	}

	/**
	 * Directories to scan: the active theme and its parent for --theme (and when no target is
	 * given), the plugin directory for --plugin. Returns an error message instead when the
	 * plugin is not found.
	 *
	 * @return string[]|string
	 */
	private static function directories( bool $theme, string $plugin ) {
		$dirs = array();
		if ( $theme || '' === $plugin ) {
			$dirs[] = get_stylesheet_directory();
			$dirs[] = get_template_directory();
		}
		if ( '' !== $plugin ) {
			$path = WP_PLUGIN_DIR . '/' . $plugin;
			if ( ! preg_match( '/^[A-Za-z0-9_.-]+$/', $plugin ) || '..' === $plugin || '.' === $plugin || ! is_dir( $path ) ) {
				/* translators: %s: plugin slug. */
				return sprintf( __( 'Plugin not found: %s', 'devorba' ), $plugin );
			}
			$dirs[] = $path;
		}
		return array_values( array_unique( array_map( 'untrailingslashit', $dirs ) ) );
	}
}
