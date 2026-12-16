<?php
/**
 * Text domains of the WPML strings: which ones match no plugin or theme installed on this site
 * (often a plugin or theme removed since, such as an old security plugin). The import skips
 * their strings, unless it runs with --all-string-domains.
 *
 * Present: 'default'; the Text Domain and the folder (or single-file) slug of every installed
 * plugin, active or not, of every must-use plugin and of the plugins one folder down in
 * mu-plugins (loaded by a loader file); the Text Domain and stylesheet of every installed theme;
 * the domains DeVorbaWP itself registers strings in (site title and tagline, widget titles,
 * WooCommerce attributes); the autoregistered domains of the settings; all of it through the
 * filter devorba/import/present_string_domains. Compared case-insensitively.
 *
 * Also present: the text domains the code of the active theme (stylesheet and template) and of
 * the active plugins (network-active and must-use ones included) passes to the WordPress gettext
 * functions, as a string literal (themes often use domains unlike their folder or header). The
 * code is read only to look for the candidate domains (those otherwise missing): only the files
 * that contain one of them quoted are tokenized, then every domain they pass counts. It runs
 * only during the import analysis, dry run and import, never on the front end; vendor and
 * node_modules folders and files over 1 MB are skipped, as are unreadable folders; cached for the
 * request, and for an hour in a transient (the import runs in many requests) while the active theme
 * and plugins stay the same. A new analysis, dry run, import start or reset forgets it (reset()),
 * so a theme edited since is read again.
 *
 * Never missing: a context that is not slug-like (anything but lowercase a-z, 0-9, _ and -,
 * such as 'Theme Options', 'Footer' or the old WPML "plugin X" / "theme X"): it is a custom
 * context of the WPML string API, which code on the site may still read; and the contexts WPML
 * uses for site texts (KEEP_PREFIXES). Read-only.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

use DeVorba\Core\Settings;
use DeVorba\Integrations\Woocommerce\Attributes;
use DeVorba\Strings\Options;
use DeVorba\Strings\Widgets;

defined( 'ABSPATH' ) || exit;

class StringDomains {

	/**
	 * Contexts that never belong to a single plugin or theme: admin texts, widgets, WordPress
	 * (slugs), ACF and block contexts, WPML's own.
	 */
	const KEEP_PREFIXES = array( 'admin_texts_', 'Widgets', 'WordPress', 'acf-', 'gutenberg-', 'wpml' );

	/**
	 * A context can be missing only when it is slug-like, as text domains are.
	 */
	const SLUG_PATTERN = '/^[a-z0-9_-]+$/';

	/**
	 * The gettext functions, with the position (0-based) of their text domain argument.
	 */
	const GETTEXT_DOMAIN_ARG = array(
		'__'         => 1,
		'_e'         => 1,
		'_x'         => 2,
		'_ex'        => 2,
		'_n'         => 3,
		'_nx'        => 4,
		'_n_noop'    => 2,
		'_nx_noop'   => 3,
		'esc_html__' => 1,
		'esc_html_e' => 1,
		'esc_html_x' => 2,
		'esc_attr__' => 1,
		'esc_attr_e' => 1,
		'esc_attr_x' => 2,
		'translate'  => 1,
	);

	/**
	 * Folders never read for text domains (third-party code bundled with a theme or plugin).
	 */
	const SKIP_DIRS = array( 'vendor', 'node_modules', '.git' );

	/**
	 * Larger PHP files are not read for text domains (generated or bundled code).
	 */
	const MAX_FILE_BYTES = 1048576;

	/**
	 * Transient caching what the active code was read for (searched, found) across the import requests.
	 */
	const CACHE = 'devorba_import_code_domains';

	/**
	 * Whether the transient was read in this request.
	 *
	 * @var bool
	 */
	private static $loaded = false;

	/**
	 * PHP files of the active code, once per request (null until listed).
	 *
	 * @var string[]|null
	 */
	private static $files = null;

	/**
	 * Candidate domains already looked for in the active code: [ lowercased domain => true ].
	 *
	 * @var array<string,bool>
	 */
	private static $searched = array();

	/**
	 * Domains found in the active code so far: [ lowercased domain => true ].
	 *
	 * @var array<string,bool>
	 */
	private static $found = array();

	/**
	 * Files already tokenized: [ path => true ].
	 *
	 * @var array<string,bool>
	 */
	private static $tokenized = array();

	/**
	 * Forget what the active code was read for (the next call reads it again).
	 */
	public static function reset(): void {
		self::$files     = null;
		self::$searched  = array();
		self::$found     = array();
		self::$tokenized = array();
		self::$loaded    = false;
		delete_transient( self::CACHE );
	}

	/**
	 * What the cached results depend on: the active theme and plugins.
	 */
	private static function code_fingerprint(): string {
		return md5(
			(string) wp_json_encode(
				array(
					get_stylesheet(),
					get_template(),
					(array) get_option( 'active_plugins', array() ),
					is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array(),
					defined( 'WPMU_PLUGIN_DIR' ) ? array_map( 'basename', glob( WPMU_PLUGIN_DIR . '/*' ) ?: array() ) : array(),
				)
			)
		);
	}

	/**
	 * Set of the domains present on this site: [ lowercased domain => true ].
	 *
	 * @param string[] $candidates Domains about to be checked: those that would be missing are
	 *                             looked for in the active code (none: the code is not read).
	 * @return array<string,bool>
	 */
	public static function present( array $candidates = array() ): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$present = array(
			'default'            => true,
			Options::SITE_DOMAIN => true,
			Widgets::DOMAIN      => true,
			Attributes::DOMAIN   => true,
		);
		$add     = static function ( $domain ) use ( &$present ): void {
			$domain = is_scalar( $domain ) ? trim( (string) $domain ) : '';
			if ( '' !== $domain && '.' !== $domain ) {
				$present[ $domain ] = true;
			}
		};
		foreach ( array( get_plugins(), get_mu_plugins() ) as $plugins ) {
			foreach ( (array) $plugins as $file => $data ) {
				$add( isset( $data['TextDomain'] ) ? $data['TextDomain'] : '' );
				$folder = dirname( (string) $file );
				$add( '.' === $folder ? basename( (string) $file, '.php' ) : $folder );
			}
		}
		foreach ( self::mu_plugin_folders() as $folder => $domains ) {
			$add( $folder );
			foreach ( $domains as $domain ) {
				$add( $domain );
			}
		}
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$add( $theme->get( 'TextDomain' ) );
			$add( $stylesheet );
		}
		foreach ( (array) Settings::get()['strings_autoregister_domains'] as $domain ) {
			$add( $domain );
		}
		/**
		 * Filters the set of the text domains present on this site ([ domain => true ]): the WPML
		 * strings of the other domains are not imported (unless --all-string-domains is given).
		 *
		 * @param array $present Domains present.
		 */
		$filtered = apply_filters( 'devorba/import/present_string_domains', $present );
		$present  = array_change_key_case( is_array( $filtered ) ? $filtered : $present, CASE_LOWER );
		$unknown  = array();
		foreach ( $candidates as $domain ) {
			$domain = (string) $domain;
			if ( self::is_missing( $domain, $present ) ) {
				$unknown[ strtolower( $domain ) ] = true;
			}
		}
		return array() === $unknown ? $present : $present + self::code_domains( array_keys( $unknown ) );
	}

	/**
	 * Domains passed to the gettext functions by the active code, among the files that contain
	 * one of $candidates quoted (lowercased; cached for the request).
	 *
	 * @param string[] $candidates Lowercased domains.
	 * @return array<string,bool>
	 */
	private static function code_domains( array $candidates ): array {
		$fingerprint = self::code_fingerprint();
		if ( ! self::$loaded ) {
			self::$loaded = true;
			$cached       = get_transient( self::CACHE );
			if ( is_array( $cached ) && isset( $cached['key'], $cached['searched'], $cached['found'] ) && $fingerprint === $cached['key'] ) {
				self::$searched = (array) $cached['searched'];
				self::$found    = (array) $cached['found'];
			}
		}
		$new = array();
		foreach ( $candidates as $domain ) {
			if ( ! isset( self::$searched[ $domain ] ) ) {
				self::$searched[ $domain ] = true;
				$new[]                     = $domain;
			}
		}
		if ( array() === $new ) {
			return self::$found;
		}
		if ( null === self::$files ) {
			self::$files = self::active_code_files();
		}
		foreach ( self::$files as $file ) {
			if ( isset( self::$tokenized[ $file ] ) ) {
				continue;
			}
			$size = @filesize( $file );
			if ( false === $size || $size > self::MAX_FILE_BYTES ) {
				continue;
			}
			$code = @file_get_contents( $file );
			if ( ! is_string( $code ) || ! self::mentions( $code, $new ) ) {
				continue;
			}
			self::$tokenized[ $file ] = true;
			foreach ( self::gettext_domains( $code ) as $domain ) {
				self::$found[ strtolower( $domain ) ] = true;
			}
		}
		set_transient(
			self::CACHE,
			array(
				'key'      => $fingerprint,
				'searched' => self::$searched,
				'found'    => self::$found,
			),
			HOUR_IN_SECONDS
		);
		return self::$found;
	}

	/**
	 * Whether $code contains one of $domains as a quoted literal (case-insensitive).
	 *
	 * @param string[] $domains Lowercased domains.
	 */
	private static function mentions( string $code, array $domains ): bool {
		foreach ( $domains as $domain ) {
			if ( false !== stripos( $code, "'" . $domain . "'" ) || false !== stripos( $code, '"' . $domain . '"' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The PHP files of the active theme (stylesheet and template), of the active and
	 * network-active plugins, and of the must-use plugins (root files and one folder down).
	 *
	 * @return string[]
	 */
	private static function active_code_files(): array {
		$roots = array( get_stylesheet_directory(), get_template_directory() );
		$slugs = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$slugs = array_merge( $slugs, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $slugs as $slug ) {
			$slug = (string) $slug;
			if ( '' === $slug || false !== strpos( $slug, '..' ) ) {
				continue;
			}
			$folder  = dirname( $slug );
			$roots[] = '.' === $folder ? WP_PLUGIN_DIR . '/' . $slug : WP_PLUGIN_DIR . '/' . $folder;
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$roots = array_merge( $roots, glob( WPMU_PLUGIN_DIR . '/*.php' ) ?: array(), glob( WPMU_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) ?: array() );
		}
		$files = array();
		foreach ( array_unique( $roots ) as $root ) {
			$root = (string) $root;
			if ( is_file( $root ) ) {
				$files[ $root ] = true;
				continue;
			}
			if ( ! is_dir( $root ) ) {
				continue;
			}
			$dirs = new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
				static function ( $item ): bool {
					return $item->isDir() ? ! in_array( strtolower( $item->getFilename() ), self::SKIP_DIRS, true ) : 'php' === strtolower( $item->getExtension() );
				}
			);
			try {
				// CATCH_GET_CHILD: an unreadable subfolder is skipped, the rest of the root is read.
				foreach ( new \RecursiveIteratorIterator( $dirs, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD ) as $item ) {
					$files[ (string) $item->getPathname() ] = true;
				}
			} catch ( \UnexpectedValueException $e ) {
				// The root itself is unreadable.
				continue;
			}
		}
		return array_keys( $files );
	}

	/**
	 * The text domains $code passes to the gettext functions as a plain string literal (not to
	 * methods of the same name, not built from an expression).
	 *
	 * @return string[]
	 */
	public static function gettext_domains( string $code ): array {
		$tokens = @token_get_all( $code );
		$count  = count( $tokens );
		$out    = array();
		$skip   = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT );
		$next   = static function ( int $i ) use ( $tokens, $count, $skip ): int {
			for ( $i++; $i < $count; $i++ ) {
				if ( ! ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], $skip, true ) ) ) {
					return $i;
				}
			}
			return $count;
		};
		$name_types = array( T_STRING );
		if ( defined( 'T_NAME_FULLY_QUALIFIED' ) ) {
			$name_types[] = T_NAME_FULLY_QUALIFIED;
		}
		$not_after = array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST );
		if ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ) {
			$not_after[] = T_NULLSAFE_OBJECT_OPERATOR;
		}
		$prev = null;
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( is_array( $token ) && in_array( $token[0], $skip, true ) ) {
				continue;
			}
			$is_call = is_array( $token ) && in_array( $token[0], $name_types, true ) && ! ( is_array( $prev ) && in_array( $prev[0], $not_after, true ) );
			$prev    = $token;
			if ( ! $is_call ) {
				continue;
			}
			$name = strtolower( ltrim( (string) $token[1], '\\' ) );
			if ( ! isset( self::GETTEXT_DOMAIN_ARG[ $name ] ) ) {
				continue;
			}
			$open = $next( $i );
			if ( $open >= $count || '(' !== $tokens[ $open ] ) {
				continue;
			}
			// The arguments: for each, its meaningful tokens (at depth 1).
			$args  = array( array() );
			$depth = 0;
			for ( $j = $open; $j < $count; $j++ ) {
				$t = $tokens[ $j ];
				if ( is_array( $t ) && in_array( $t[0], $skip, true ) ) {
					continue;
				}
				$text = is_array( $t ) ? $t[1] : $t;
				if ( '(' === $text || '[' === $text || '{' === $text || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
					$depth++;
					if ( 1 === $depth ) {
						continue;
					}
				} elseif ( ')' === $text || ']' === $text || '}' === $text ) {
					$depth--;
					if ( 0 === $depth ) {
						break;
					}
				} elseif ( ',' === $text && 1 === $depth ) {
					$args[] = array();
					continue;
				}
				$args[ count( $args ) - 1 ][] = $t;
			}
			if ( array() === end( $args ) ) {
				// A trailing comma.
				array_pop( $args );
			}
			$arg = $args[ self::GETTEXT_DOMAIN_ARG[ $name ] ] ?? array();
			if ( 1 === count( $arg ) && is_array( $arg[0] ) && T_CONSTANT_ENCAPSED_STRING === $arg[0][0] ) {
				$domain = substr( (string) $arg[0][1], 1, -1 );
				if ( '' !== $domain && false === strpos( $domain, '\\' ) ) {
					$out[ $domain ] = true;
				}
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * Plugins one folder down in mu-plugins (WordPress loads only the files at its root, which
	 * often require them): [ folder => Text Domains of its PHP files ].
	 *
	 * @return array<string,string[]>
	 */
	private static function mu_plugin_folders(): array {
		$out = array();
		if ( ! defined( 'WPMU_PLUGIN_DIR' ) || ! is_dir( WPMU_PLUGIN_DIR ) ) {
			return $out;
		}
		foreach ( glob( WPMU_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) ?: array() as $dir ) {
			$domains = array();
			foreach ( glob( $dir . '/*.php' ) ?: array() as $file ) {
				$data = get_file_data( (string) $file, array( 'TextDomain' => 'Text Domain' ) );
				if ( '' !== $data['TextDomain'] ) {
					$domains[] = $data['TextDomain'];
				}
			}
			$out[ basename( (string) $dir ) ] = $domains;
		}
		return $out;
	}

	/**
	 * Whether the plugin or theme of $domain is missing from this site.
	 *
	 * @param string $domain  WPML context.
	 * @param array  $present As present() (lowercased keys).
	 */
	public static function is_missing( string $domain, array $present ): bool {
		if ( ! preg_match( self::SLUG_PATTERN, $domain ) || isset( $present[ strtolower( $domain ) ] ) ) {
			return false;
		}
		foreach ( self::KEEP_PREFIXES as $prefix ) {
			if ( 0 === strpos( $domain, $prefix ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * [ domain => n ] with the most strings first; equal counts by domain name (the same order
	 * whatever order the counts were added in).
	 *
	 * @param array<string,int> $counts Strings per domain.
	 * @return array<string,int>
	 */
	public static function sort_counts( array $counts ): array {
		uksort(
			$counts,
			static function ( $a, $b ) use ( $counts ): int {
				$d = (int) $counts[ $b ] <=> (int) $counts[ $a ];
				return 0 !== $d ? $d : strcmp( (string) $a, (string) $b );
			}
		);
		return $counts;
	}

	/**
	 * The missing domains among $domains (order kept).
	 *
	 * @param string[] $domains Domains.
	 * @return string[]
	 */
	public static function missing( array $domains ): array {
		$present = self::present( $domains );
		$out     = array();
		foreach ( $domains as $domain ) {
			if ( self::is_missing( (string) $domain, $present ) ) {
				$out[] = (string) $domain;
			}
		}
		return $out;
	}
}
