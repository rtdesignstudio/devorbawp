<?php
/**
 * Reads wpml-config.xml / devorba-config.xml files and merges them into one cached config.
 *
 * @package DeVorba
 */

namespace DeVorba\Config;

defined( 'ABSPATH' ) || exit;

class Reader {

	const OPTION = 'devorba_config_cache';

	/**
	 * File names looked up in every theme and plugin directory.
	 */
	const FILE_COMPAT = 'wpml-config.xml';
	const FILE_NATIVE = 'devorba-config.xml';

	/**
	 * Admin texts the WPML import found registered in WPML String Translation
	 * (_icl_admin_option_names) and no config file declares: option => declaration, as the
	 * admin_texts of a parsed config. Not autoloaded: read only when the cache is rebuilt, and
	 * merged under the declarations of the config files. Deleting it removes them (the cache is
	 * rebuilt).
	 */
	const IMPORTED_OPTION = 'devorba_admin_texts_imported';

	/**
	 * Maps the XML action attribute to a field mode.
	 */
	const ACTIONS = array(
		'copy'      => 'copy',
		'copy-once' => 'copy_once',
		'copy_once' => 'copy_once',
		'translate' => 'translate',
		'ignore'    => 'ignore',
	);

	/**
	 * Per-request memo of get().
	 *
	 * @var array|null
	 */
	private static $memo = null;

	public static function empty_config(): array {
		return array(
			'post_types'    => array(),
			'taxonomies'    => array(),
			'custom_fields' => array(),
			'admin_texts'   => array(),
		);
	}

	/**
	 * Set by drop_stored(): this request does not write the cache again.
	 *
	 * @var bool
	 */
	private static $no_store = false;

	/**
	 * Drop the stored cache for the next request, and keep this request from storing it again
	 * (the WooCommerce switch changed: this request's config files are those of the old state).
	 * The memo of this request stays.
	 */
	public static function drop_stored(): void {
		self::$no_store = true;
		delete_option( self::OPTION );
	}

	/**
	 * A new request (tests): the cache may be stored again.
	 */
	public static function reset_request(): void {
		self::$no_store = false;
	}

	/**
	 * Drop the stored cache and the per-request memo.
	 */
	public static function flush(): void {
		self::$memo = null;
		delete_option( self::OPTION );
	}

	/**
	 * Rebuild the cache when the active theme or plugin set changes.
	 */
	public static function init(): void {
		foreach ( array( 'switch_theme', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'add_option_' . self::IMPORTED_OPTION, 'update_option_' . self::IMPORTED_OPTION ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush' ), 10, 0 );
		}
		add_action( 'deleted_option', array( __CLASS__, 'on_deleted_option' ), 10, 1 );
	}

	/**
	 * deleted_option: the imported admin texts were removed.
	 *
	 * @param mixed $option
	 */
	public static function on_deleted_option( $option ): void {
		if ( self::IMPORTED_OPTION === $option ) {
			self::flush();
		}
	}

	/**
	 * The stored imported admin-text declarations (IMPORTED_OPTION), cleaned: option =>
	 * true or a nested array of key => declaration.
	 */
	public static function imported_admin_texts(): array {
		$value = get_option( self::IMPORTED_OPTION, array() );
		return is_array( $value ) ? self::declarations( $value ) : array();
	}

	/**
	 * Admin-text declarations from a nested array of names (WPML's _icl_admin_option_names, or
	 * the stored ones): a truthy scalar marks a string (true), an array a level of keys; empty
	 * names and levels without keys are dropped, and so is an option with a numeric name (WPML
	 * leaves a stray "0" => false in its list; a number is no option of a theme or plugin).
	 *
	 * A falsy leaf is a key WPML took from a config file, not one registered by hand: $keep decides,
	 * without it the leaf is dropped.
	 *
	 * @param array         $names
	 * @param callable|null $keep  ( string $option, string[] $path ) => bool, for the falsy leaves
	 *                             ($path: the keys under the option, empty for a plain option).
	 * @param string[]      $path  Internal: the option and the keys above this level.
	 */
	public static function declarations( array $names, ?callable $keep = null, array $path = array() ): array {
		$out = array();
		foreach ( $names as $name => $value ) {
			$name = (string) $name;
			if ( '' === $name || ( array() === $path && is_numeric( $name ) ) ) {
				continue;
			}
			$here = array_merge( $path, array( $name ) );
			if ( is_array( $value ) ) {
				$value = self::declarations( $value, $keep, $here );
				if ( array() !== $value ) {
					$out[ $name ] = $value;
				}
			} elseif ( is_scalar( $value ) && ( $value || ( null !== $keep && $keep( $here[0], array_slice( $here, 1 ) ) ) ) ) {
				$out[ $name ] = true;
			}
		}
		return $out;
	}

	/**
	 * Rewrite the stored declarations without what declarations() drops: imports before 0.9.3 kept
	 * WPML's stray option "0". Run once after a plugin update.
	 */
	public static function clean_imported(): void {
		$stored = get_option( self::IMPORTED_OPTION, null );
		if ( ! is_array( $stored ) ) {
			return;
		}
		$clean = self::declarations( $stored );
		if ( array() === $clean ) {
			delete_option( self::IMPORTED_OPTION );
		} elseif ( $clean !== $stored ) {
			update_option( self::IMPORTED_OPTION, $clean, false );
		}
	}

	/**
	 * Pure parser: XML string to a config array. Broken XML yields an empty config
	 * and never raises a warning.
	 */
	public static function parse( string $xml ): array {
		$out = self::empty_config();
		if ( '' === trim( $xml ) ) {
			return $out;
		}
		$previous = libxml_use_internal_errors( true );
		$root     = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $root instanceof \SimpleXMLElement ) {
			return $out;
		}

		foreach ( array(
			'custom-types' => array( 'custom-type', 'post_types' ),
			'taxonomies'   => array( 'taxonomy', 'taxonomies' ),
		) as $group => $spec ) {
			foreach ( $root->{$group} as $node ) {
				foreach ( $node->{$spec[0]} as $item ) {
					$name = trim( (string) $item );
					$flag = isset( $item['translate'] ) ? trim( (string) $item['translate'] ) : '';
					if ( '' === $name || ! in_array( $flag, array( '0', '1', '2' ), true ) ) {
						continue;
					}
					// 2 ("display as translated") counts as translated.
					$out[ $spec[1] ][ $name ] = '0' === $flag ? 0 : 1;
				}
			}
		}

		foreach ( $root->{'custom-fields'} as $node ) {
			foreach ( $node->{'custom-field'} as $item ) {
				$name   = trim( (string) $item );
				$action = isset( $item['action'] ) ? strtolower( trim( (string) $item['action'] ) ) : '';
				if ( '' !== $name && isset( self::ACTIONS[ $action ] ) ) {
					$out['custom_fields'][ $name ] = self::ACTIONS[ $action ];
				}
			}
		}

		foreach ( $root->{'admin-texts'} as $node ) {
			$out['admin_texts'] = self::merge_texts( $out['admin_texts'], self::keys( $node ) );
		}
		return $out;
	}

	/**
	 * Child <key name="..."> elements as name => true (leaf) or name => nested array.
	 */
	private static function keys( \SimpleXMLElement $node ): array {
		$out = array();
		foreach ( $node->key as $key ) {
			$name = isset( $key['name'] ) ? trim( (string) $key['name'] ) : '';
			if ( '' === $name ) {
				continue;
			}
			$children      = self::keys( $key );
			$out[ $name ] = $children ? $children : true;
		}
		return $out;
	}

	/**
	 * Deep merge of admin-text trees; $b wins.
	 */
	private static function merge_texts( array $a, array $b ): array {
		foreach ( $b as $name => $value ) {
			if ( isset( $a[ $name ] ) && is_array( $a[ $name ] ) && is_array( $value ) ) {
				$a[ $name ] = self::merge_texts( $a[ $name ], $value );
			} else {
				$a[ $name ] = $value;
			}
		}
		return $a;
	}

	/**
	 * The admin texts of the config files alone (no cache, without the imported ones): what a
	 * dry run compares WPML's list with.
	 */
	public static function files_admin_texts(): array {
		$data = self::empty_config();
		foreach ( self::files() as $file ) {
			$xml  = file_get_contents( $file );
			$data = self::merge( $data, self::parse( false === $xml ? '' : $xml ) );
		}
		return $data['admin_texts'];
	}

	/**
	 * The part of $declarations that $declared does not cover (a key declared as a string covers
	 * everything under it; `*` and patterns as in Strings\Options).
	 */
	public static function undeclared( array $declarations, array $declared ): array {
		$out = array();
		foreach ( $declarations as $name => $declaration ) {
			$name  = (string) $name;
			$cover = null;
			if ( isset( $declared[ $name ] ) ) {
				$cover = $declared[ $name ];
			} else {
				foreach ( $declared as $pattern => $child ) {
					if ( false !== strpos( (string) $pattern, '*' ) && fnmatch( (string) $pattern, $name ) ) {
						$cover = $child;
						break;
					}
				}
			}
			if ( true === $cover ) {
				continue;
			}
			if ( is_array( $cover ) && is_array( $declaration ) ) {
				$rest = self::undeclared( $declaration, $cover );
				if ( array() !== $rest ) {
					$out[ $name ] = $rest;
				}
				continue;
			}
			$out[ $name ] = $declaration;
		}
		return $out;
	}

	/**
	 * Merge two parsed configs; $b wins.
	 */
	private static function merge( array $a, array $b ): array {
		foreach ( array( 'post_types', 'taxonomies', 'custom_fields' ) as $k ) {
			// array_replace, not array_merge: numeric names (e.g. a field called "100") keep their keys.
			$a[ $k ] = array_replace( $a[ $k ], $b[ $k ] );
		}
		$a['admin_texts'] = self::merge_texts( $a['admin_texts'], $b['admin_texts'] );
		return $a;
	}

	/**
	 * Existing config files, lowest priority first: active plugins, parent theme,
	 * child theme, then the devorba-config.xml files of the themes.
	 *
	 * @return string[]
	 */
	public static function files(): array {
		$plugin_dirs = array();
		$active      = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $active as $plugin ) {
			$dir = dirname( (string) $plugin );
			if ( '.' !== $dir && '' !== $dir ) {
				$plugin_dirs[ $dir ] = WP_PLUGIN_DIR . '/' . $dir;
			}
		}
		$theme_dirs = array_unique( array( get_template_directory(), get_stylesheet_directory() ) );

		$files = array();
		foreach ( $plugin_dirs as $dir ) {
			$files[] = $dir . '/' . self::FILE_COMPAT;
			$files[] = $dir . '/' . self::FILE_NATIVE;
		}
		foreach ( array( self::FILE_COMPAT, self::FILE_NATIVE ) as $name ) {
			foreach ( $theme_dirs as $dir ) {
				$files[] = $dir . '/' . $name;
			}
		}

		$files = (array) apply_filters( 'devorba/config_files', $files );
		$out   = array();
		foreach ( $files as $file ) {
			$file = (string) $file;
			if ( ! in_array( $file, $out, true ) && is_file( $file ) && is_readable( $file ) ) {
				$out[] = $file;
			}
		}
		return $out;
	}

	/**
	 * Whether this request looks for changed config files: admin screens and WP-CLI do;
	 * front-end, AJAX, REST and cron requests trust the cache (rebuilt on theme switch, plugin
	 * (de)activation and updates, and on the next admin screen after a file changes).
	 */
	private static function revalidate(): bool {
		$check = ( is_admin() && ! wp_doing_ajax() ) || ( defined( 'WP_CLI' ) && WP_CLI );
		/**
		 * Filters whether the config files are looked up and their modification times compared.
		 *
		 * @param bool $check
		 */
		return (bool) apply_filters( 'devorba/config_revalidate', $check );
	}

	/**
	 * Merged config of all files, over the admin texts imported from WPML (IMPORTED_OPTION, whose
	 * writes flush the cache). Stored in the autoloaded devorba_config_cache option, keyed by
	 * the file paths, their modification times and the plugin version.
	 */
	public static function load(): array {
		$cached = get_option( self::OPTION, array() );
		$valid  = is_array( $cached ) && isset( $cached['key'], $cached['data'], $cached['version'] ) && DEVORBA_VERSION === $cached['version'] && is_array( $cached['data'] );
		if ( $valid && ! self::revalidate() ) {
			return $cached['data'];
		}
		$files = self::files();
		$stamp = array();
		foreach ( $files as $file ) {
			$stamp[ $file ] = (int) filemtime( $file );
		}
		$key = md5( DEVORBA_VERSION . '|' . (string) wp_json_encode( $stamp ) );
		if ( $valid && $cached['key'] === $key ) {
			return $cached['data'];
		}
		$data                = self::empty_config();
		$data['admin_texts'] = self::imported_admin_texts();
		foreach ( $files as $file ) {
			$xml  = file_get_contents( $file );
			$data = self::merge( $data, self::parse( false === $xml ? '' : $xml ) );
		}
		if ( ! self::$no_store ) {
			update_option(
				self::OPTION,
				array(
					'key'     => $key,
					'version' => DEVORBA_VERSION,
					'data'    => $data,
				),
				true
			);
		}
		/**
		 * The config cache was rebuilt (first load, plugin update, theme or plugin switch, a
		 * config file changed). Listeners pick up new declarations, e.g. new admin texts.
		 *
		 * @param array $data The merged config.
		 */
		do_action( 'devorba/config_rebuilt', $data );
		return $data;
	}

	/**
	 * load() memoised for the request (hot paths); flush() clears it.
	 */
	public static function get(): array {
		if ( null === self::$memo ) {
			self::$memo = self::load();
		}
		return self::$memo;
	}
}
