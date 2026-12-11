<?php
/**
 * Gettext string scanner: finds translatable strings in PHP source files.
 *
 * scan_dir() is a pure function (no WordPress calls): it reads *.php files with token_get_all,
 * never executes them, and returns what the literal calls contain. register() writes a result
 * to the string store, with where each string appears (file:line), and records the scan in the
 * LAST_SCAN_OPTION option.
 *
 * Recognised functions (name => [ text args, context arg, domain arg ], 1-based positions):
 * __ _e esc_html__ esc_html_e esc_attr__ esc_attr_e, _x _ex esc_html_x esc_attr_x,
 * _n _n_noop (singular + plural) and _nx _nx_noop (singular + plural, with context).
 *
 * Only named function calls count (not $obj->__() nor Foo::__()), and only literal arguments:
 * quoted strings, nowdoc and heredoc without variables, joined with `.`. A call with any
 * non-literal argument it needs is skipped, as is one without a domain.
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

defined( 'ABSPATH' ) || exit;

class Scanner {

	/**
	 * Files larger than this are skipped (generated or minified code).
	 */
	const MAX_FILE_SIZE = 1048576;

	/**
	 * Directories that are never entered: dependencies.
	 */
	const SKIP_DIRS = array( 'vendor', 'node_modules', '.git' );

	/**
	 * Directories skipped only when they hold a copy of a plugin or theme (BiscuitWP ships
	 * dist/biscuitwp/ inside itself): a file with a "Plugin Name:" or "Theme Name:" header at
	 * their top level or one level down. Other build/ folders (blocks built with
	 * @wordpress/scripts: build/{block}/render.php) are scanned.
	 */
	const COPY_DIRS = array( 'dist', 'build' );

	/**
	 * Option (not autoloaded) with the last scan: [ 'time' => Unix time, 'source' => the scanned
	 * source id (Sources; several joined with commas; without one, the sources of the domains the
	 * scan found), 'new' => ids of the strings it registered ].
	 */
	const LAST_SCAN_OPTION = 'devorba_strings_last_scan';

	/**
	 * Option (not autoloaded): domain => source id of the theme or plugin whose scan found it
	 * (the first id when several were scanned). Sources gives a domain nothing installed claims
	 * to that source: a plugin whose code uses a domain other than its header's.
	 */
	const OWNERS_OPTION = 'devorba_strings_domain_owners';

	/**
	 * Function => [ text argument positions, context position (0 = none), domain position ].
	 */
	const FUNCTIONS = array(
		'__'            => array( array( 1 ), 0, 2 ),
		'_e'            => array( array( 1 ), 0, 2 ),
		'esc_html__'    => array( array( 1 ), 0, 2 ),
		'esc_html_e'    => array( array( 1 ), 0, 2 ),
		'esc_attr__'    => array( array( 1 ), 0, 2 ),
		'esc_attr_e'    => array( array( 1 ), 0, 2 ),
		'_x'            => array( array( 1 ), 2, 3 ),
		'_ex'           => array( array( 1 ), 2, 3 ),
		'esc_html_x'    => array( array( 1 ), 2, 3 ),
		'esc_attr_x'    => array( array( 1 ), 2, 3 ),
		'_n'            => array( array( 1, 2 ), 0, 4 ),
		'_n_noop'       => array( array( 1, 2 ), 0, 3 ),
		'_nx'           => array( array( 1, 2 ), 4, 5 ),
		'_nx_noop'      => array( array( 1, 2 ), 3, 4 ),
	);

	/**
	 * Scan a directory recursively. Returns rows of
	 * [ 'domain', 'context', 'text', 'file' (relative to $dir, with /), 'line' ],
	 * ordered by file path, then position. A plural call yields one row per form.
	 */
	public static function scan_dir( string $dir ): array {
		$dir = rtrim( $dir, '/\\' );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return array();
		}
		$paths = array();
		self::collect_files( $dir, '', $paths );
		sort( $paths );
		$out = array();
		foreach ( $paths as $relative ) {
			$code = @file_get_contents( $dir . '/' . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			if ( ! is_string( $code ) || '' === $code ) {
				continue;
			}
			foreach ( self::scan_code( $code ) as $row ) {
				$row['file'] = $relative;
				$out[]       = $row;
			}
		}
		return $out;
	}

	/**
	 * Collect the relative paths of the PHP files under $base/$prefix.
	 */
	private static function collect_files( string $base, string $prefix, array &$paths ): void {
		$entries = @scandir( $base . ( '' === $prefix ? '' : '/' . $prefix ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_array( $entries ) ) {
			return;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$relative = '' === $prefix ? $entry : $prefix . '/' . $entry;
			$full     = $base . '/' . $relative;
			if ( is_link( $full ) ) {
				continue; // No loops, nothing from outside the tree.
			}
			if ( is_dir( $full ) ) {
				if ( ! in_array( $entry, self::SKIP_DIRS, true ) && ! ( in_array( $entry, self::COPY_DIRS, true ) && self::holds_copy( $full ) ) ) {
					self::collect_files( $base, $relative, $paths );
				}
			} elseif ( 'php' === strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) ) && is_file( $full ) && filesize( $full ) <= self::MAX_FILE_SIZE ) {
				$paths[] = $relative;
			}
		}
	}

	/**
	 * Whether $dir holds a copy of a plugin or theme: a .php file or style.css with a plugin or
	 * theme header, in $dir or in one of its direct subfolders.
	 */
	private static function holds_copy( string $dir ): bool {
		$dirs    = array( $dir );
		$entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' !== $entry && '..' !== $entry && is_dir( $dir . '/' . $entry ) && ! is_link( $dir . '/' . $entry ) ) {
				$dirs[] = $dir . '/' . $entry;
			}
		}
		foreach ( $dirs as $folder ) {
			$files = @scandir( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			foreach ( is_array( $files ) ? $files : array() as $file ) {
				$path = $folder . '/' . $file;
				if ( ( 'style.css' !== $file && 'php' !== strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) ) || ! is_file( $path ) ) {
					continue;
				}
				$head = @file_get_contents( $path, false, null, 0, 8192 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				if ( is_string( $head ) && preg_match( '/^[ \t\/*#@]*(Plugin|Theme) Name\s*:/mi', $head ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Strings of one PHP source: rows of [ domain, context, text, line ].
	 */
	public static function scan_code( string $code ): array {
		$tokens = array();
		foreach ( token_get_all( $code ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$tokens[] = $token;
		}
		$count = count( $tokens );
		$out   = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$name = self::function_name( $tokens, $i );
			if ( null === $name || ! isset( $tokens[ $i + 1 ] ) || '(' !== $tokens[ $i + 1 ] ) {
				continue;
			}
			$args = self::parse_args( $tokens, $i + 2 );
			if ( null === $args ) {
				continue;
			}
			list( $texts, $context_pos, $domain_pos ) = self::FUNCTIONS[ $name ];
			$line = (int) $tokens[ $i ][2];
			if ( ! isset( $args[ $domain_pos ] ) ) {
				continue;
			}
			$domain  = self::literal( $args[ $domain_pos ] );
			$context = 0 === $context_pos ? '' : ( isset( $args[ $context_pos ] ) ? self::literal( $args[ $context_pos ] ) : null );
			if ( null === $domain || '' === $domain || null === $context ) {
				continue;
			}
			$found = array();
			foreach ( $texts as $pos ) {
				$text = isset( $args[ $pos ] ) ? self::literal( $args[ $pos ] ) : null;
				if ( null === $text || '' === $text ) {
					$found = array();
					break;
				}
				$found[] = $text;
			}
			foreach ( $found as $text ) {
				$out[] = array(
					'domain'  => $domain,
					'context' => $context,
					'text'    => $text,
					'line'    => $line,
				);
			}
		}
		return $out;
	}

	/**
	 * Name of the scanned function called at token $i, or null: the token must be a bare
	 * function name (maybe with a leading backslash), not a method, static call, definition,
	 * `new` or a namespaced name.
	 *
	 * @param array $tokens
	 */
	private static function function_name( array $tokens, int $i ): ?string {
		$token = $tokens[ $i ];
		if ( ! is_array( $token ) ) {
			return null;
		}
		$name = null;
		if ( T_STRING === $token[0] ) {
			$name = $token[1];
		} elseif ( defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $token[0] ) {
			$name = ltrim( $token[1], '\\' ); // PHP 8: `\__` is one token.
		}
		if ( null === $name || ! isset( self::FUNCTIONS[ $name ] ) ) {
			return null;
		}
		$blocked = array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_FUNCTION );
		if ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ) {
			$blocked[] = T_NULLSAFE_OBJECT_OPERATOR;
		}
		$prev = $i > 0 ? $tokens[ $i - 1 ] : null;
		if ( is_array( $prev ) && T_NS_SEPARATOR === $prev[0] ) {
			// PHP 7: `\__` is two tokens; `Foo\__` is a namespaced function, not WordPress's.
			$before = $i > 1 ? $tokens[ $i - 2 ] : null;
			if ( is_array( $before ) && T_STRING === $before[0] ) {
				return null;
			}
			$prev = $before;
		}
		if ( is_array( $prev ) && in_array( $prev[0], $blocked, true ) ) {
			return null;
		}
		return $name;
	}

	/**
	 * Split the arguments of a call that opens just before token $start. Returns the arguments
	 * as 1-based lists of tokens, or null when the call is not closed.
	 *
	 * @param array $tokens
	 */
	private static function parse_args( array $tokens, int $start ): ?array {
		$args  = array();
		$cur   = array();
		$depth = 0;
		$count = count( $tokens );
		for ( $j = $start; $j < $count; $j++ ) {
			$t = $tokens[ $j ];
			if ( '(' === $t || '[' === $t || '{' === $t || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				$depth++;
			} elseif ( ')' === $t || ']' === $t || '}' === $t ) {
				if ( 0 === $depth ) {
					if ( ')' !== $t ) {
						return null;
					}
					if ( array() !== $cur || array() !== $args ) {
						$args[] = $cur;
					}
					array_unshift( $args, null ); // 1-based.
					unset( $args[0] );
					return $args;
				}
				$depth--;
			} elseif ( ',' === $t && 0 === $depth ) {
				$args[] = $cur;
				$cur    = array();
				continue;
			}
			$cur[] = $t;
		}
		return null;
	}

	/**
	 * Value of an argument made only of string literals joined with `.`; null otherwise.
	 *
	 * @param array $tokens
	 */
	private static function literal( array $tokens ): ?string {
		$value  = '';
		$count  = count( $tokens );
		$expect = true; // A string comes next (otherwise a dot).
		$i      = 0;
		if ( 0 === $count ) {
			return null;
		}
		while ( $i < $count ) {
			$t = $tokens[ $i ];
			if ( ! $expect ) {
				if ( '.' !== $t ) {
					return null;
				}
				$expect = true;
				$i++;
				continue;
			}
			if ( ! is_array( $t ) ) {
				return null;
			}
			if ( T_CONSTANT_ENCAPSED_STRING === $t[0] ) {
				$value .= self::decode_quoted( $t[1] );
				$i++;
			} elseif ( T_START_HEREDOC === $t[0] ) {
				$piece = self::decode_heredoc( $tokens, $i );
				if ( null === $piece ) {
					return null;
				}
				$value .= $piece[0];
				$i      = $piece[1];
			} else {
				return null;
			}
			$expect = false;
		}
		return $expect ? null : $value;
	}

	/**
	 * Value of a quoted string token (quotes included).
	 */
	private static function decode_quoted( string $raw ): string {
		$body = substr( $raw, 1, -1 );
		if ( '"' === $raw[0] ) {
			return self::unescape( $body, true );
		}
		return str_replace( array( "\\\\", "\\'" ), array( '\\', "'" ), $body );
	}

	/**
	 * Read a heredoc or nowdoc starting at token $i. Returns [ value, next index ], or null when
	 * it has variables in it or is not closed.
	 *
	 * @param array $tokens
	 * @return array|null
	 */
	private static function decode_heredoc( array $tokens, int $i ): ?array {
		$nowdoc = false !== strpos( $tokens[ $i ][1], "'" );
		$j      = $i + 1;
		$body   = '';
		if ( isset( $tokens[ $j ] ) && is_array( $tokens[ $j ] ) && T_ENCAPSED_AND_WHITESPACE === $tokens[ $j ][0] ) {
			$body = $tokens[ $j ][1];
			$j++;
		}
		if ( ! isset( $tokens[ $j ] ) || ! is_array( $tokens[ $j ] ) || T_END_HEREDOC !== $tokens[ $j ][0] ) {
			return null; // Interpolation (or a broken file).
		}
		// The closing marker's indentation is removed from every line (PHP 7.3+).
		preg_match( '/^[ \t]*/', $tokens[ $j ][1], $indent );
		if ( '' !== $indent[0] ) {
			$body = (string) preg_replace( '/^' . preg_quote( $indent[0], '/' ) . '/m', '', $body );
		}
		$body = (string) preg_replace( '/\r?\n\z/', '', $body ); // The newline before the closing marker is not part of the text.
		return array( $nowdoc ? $body : self::unescape( $body, false ), $j + 1 );
	}

	/**
	 * UTF-8 encoding of a code point: mb_chr when mbstring is loaded, else hand-encoded.
	 */
	private static function utf8_chr( int $cp ): string {
		return function_exists( 'mb_chr' ) ? (string) mb_chr( $cp, 'UTF-8' ) : self::utf8_encode_cp( $cp );
	}

	/**
	 * Hand-encode a code point (0..0x10FFFF) as UTF-8. Public so tests can check it against mb_chr.
	 */
	public static function utf8_encode_cp( int $cp ): string {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		if ( $cp < 0x10000 ) {
			return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		return chr( 0xF0 | ( $cp >> 18 ) ) . chr( 0x80 | ( ( $cp >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	/**
	 * Decode the escape sequences of a double-quoted string or heredoc body.
	 */
	private static function unescape( string $s, bool $double_quoted ): string {
		if ( false === strpos( $s, '\\' ) ) {
			return $s;
		}
		$simple = array( 'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$' );
		return (string) preg_replace_callback(
			'/\\\\(u\{[0-9A-Fa-f]+\}|x[0-9A-Fa-f]{1,2}|[0-7]{1,3}|.)/s',
			static function ( array $m ) use ( $simple, $double_quoted ): string {
				$e = $m[1];
				if ( isset( $simple[ $e ] ) ) {
					return $simple[ $e ];
				}
				if ( '"' === $e && $double_quoted ) {
					return '"';
				}
				if ( 'u' === $e[0] && strlen( $e ) > 1 ) {
					$cp = hexdec( substr( $e, 2, -1 ) );
					return $cp <= 0x10FFFF ? self::utf8_chr( (int) $cp ) : $m[0];
				}
				if ( 'x' === $e[0] && strlen( $e ) > 1 ) {
					return chr( hexdec( substr( $e, 1 ) ) );
				}
				if ( ctype_digit( $e ) ) {
					return chr( octdec( $e ) & 255 );
				}
				return $m[0]; // Unknown escape: kept as written.
			},
			$s
		);
	}

	/**
	 * Whether a scanned file (path relative to the scanned root) is admin code: a folder named
	 * "admin" (any case) on its path, e.g. admin/, inc/Admin/, includes/admin/. File names are not
	 * looked at (admin.php, class-admin.php may print front-end texts too).
	 */
	public static function is_admin_file( string $file ): bool {
		return (bool) preg_match( '#(^|/)admin/#i', str_replace( '\\', '/', $file ) );
	}

	/**
	 * Register the scanned strings. Each distinct (domain, context, text) becomes one gettext
	 * string named md5( text ), in the default language. Existing strings are left alone.
	 * Where each string appears is stored too (Store::replace_locations(), at most
	 * Store::MAX_LOCATIONS per string, files relative to the scanned root), and the scan is
	 * recorded in LAST_SCAN_OPTION.
	 *
	 * With $source (what was scanned: a Sources id, several joined with commas), the locations of
	 * every domain the source owns are replaced, whether this scan found strings in it or not (a
	 * string removed from the code loses its old locations); strings of other domains keep theirs:
	 * a theme overriding a plugin's templates calls the plugin's domain, and those strings keep
	 * the locations of the plugin's own scan. Without it, the locations of every domain found are
	 * replaced.
	 * With $dry_run nothing is written. Returns per-domain counts:
	 * domain => [ 'found' => distinct strings, 'new' => strings not registered yet ].
	 *
	 * @param array  $found  Rows from scan_dir().
	 * @param string $domain Only this domain when not empty.
	 * @param string $source The scanned source id(s), comma-separated; '' when unknown.
	 */
	public static function register( array $found, string $domain = '', bool $dry_run = false, string $source = '' ): array {
		$rows      = array();
		$locations = array(); // key_hash => 'file:line' => [ file, line ].
		$admin     = array(); // key_hash => true while every occurrence is in admin code.
		foreach ( $found as $f ) {
			if ( '' !== $domain && $domain !== $f['domain'] ) {
				continue;
			}
			$name = Store::gettext_name( $f['text'] );
			$key  = Store::key_hash( $f['domain'], $f['context'], $name );
			if ( ! isset( $rows[ $key ] ) ) {
				$rows[ $key ]      = array(
					'domain'  => $f['domain'],
					'context' => $f['context'],
					'name'    => $name,
					'value'   => $f['text'],
				);
				$locations[ $key ] = array();
				$admin[ $key ]     = true;
			}
			// Every occurrence counts (not only the stored locations): one outside admin code
			// makes the string a front-end one.
			if ( ! isset( $f['file'] ) || ! self::is_admin_file( (string) $f['file'] ) ) {
				$admin[ $key ] = false;
			}
			if ( isset( $f['file'] ) && '' !== (string) $f['file'] && count( $locations[ $key ] ) < Store::MAX_LOCATIONS ) {
				$line = isset( $f['line'] ) ? (int) $f['line'] : 0;
				$locations[ $key ][ $f['file'] . ':' . $line ] = array( (string) $f['file'], $line );
			}
		}
		$summary = array();
		if ( array() === $rows ) {
			if ( ! $dry_run ) {
				// Nothing found: the strings of the scanned source are no longer in its code.
				Store::replace_locations( self::scoped_domains( array(), $domain, $source ), array() );
				self::record( $source, array(), array() );
			}
			return $summary;
		}
		$known = Store::known_hashes( array_unique( array_column( $rows, 'domain' ) ) );
		$new   = array();
		foreach ( $rows as $key => $row ) {
			$d = $row['domain'];
			if ( ! isset( $summary[ $d ] ) ) {
				$summary[ $d ] = array( 'found' => 0, 'new' => 0 );
			}
			$summary[ $d ]['found']++;
			if ( ! isset( $known[ $key ] ) ) {
				$summary[ $d ]['new']++;
				$new[] = $row;
			}
		}
		ksort( $summary );
		if ( $dry_run ) {
			return $summary;
		}
		if ( array() !== $new ) {
			Store::register_many( $new );
		}
		self::record_owners( array_keys( $summary ), $source );
		$scoped   = self::scoped_domains( array_keys( $summary ), $domain, $source );
		$in_scope = array_fill_keys( $scoped, true );
		$ids      = Store::ids_by_hash( array_keys( $rows ) );
		$places   = array();
		$fresh    = array();
		$by_scope = array(
			1 => array(),
			0 => array(),
		);
		foreach ( $rows as $key => $row ) {
			if ( ! isset( $ids[ $key ] ) ) {
				continue; // Not stored (the write failed).
			}
			if ( isset( $in_scope[ $row['domain'] ] ) ) {
				$by_scope[ $admin[ $key ] ? 1 : 0 ][] = $ids[ $key ];
			}
			if ( array() !== $locations[ $key ] && isset( $in_scope[ $row['domain'] ] ) ) {
				$places[ $ids[ $key ] ] = array_values( $locations[ $key ] );
			}
			if ( ! isset( $known[ $key ] ) ) {
				$fresh[] = $ids[ $key ];
			}
		}
		Store::replace_locations( $scoped, $places );
		Store::set_auto_admin( $by_scope[1], true );
		Store::set_auto_admin( $by_scope[0], false );
		self::record( $source, array_keys( $summary ), $fresh );
		return $summary;
	}

	/**
	 * Remember which theme or plugin a scan found $domains in (OWNERS_OPTION).
	 *
	 * @param string[] $domains
	 * @param string   $source  The scanned source id(s), comma-separated.
	 */
	private static function record_owners( array $domains, string $source ): void {
		$first = trim( explode( Sources::SEPARATOR, $source )[0] );
		if ( '' === $first || ! preg_match( '/^(theme|plugin|mu-plugin):/', $first ) || ! $domains ) {
			return;
		}
		$owners  = get_option( self::OWNERS_OPTION, array() );
		$owners  = is_array( $owners ) ? $owners : array();
		$changed = false;
		foreach ( $domains as $d ) {
			if ( ! isset( $owners[ $d ] ) || $owners[ $d ] !== $first ) {
				$owners[ (string) $d ] = $first;
				$changed               = true;
			}
		}
		if ( $changed ) {
			update_option( self::OWNERS_OPTION, $owners, false );
		}
	}

	/**
	 * The domains whose locations a scan replaces. With $source: every domain the source owns
	 * (only $domain when given), found by this scan or not, so a string removed from the code
	 * loses its old locations. Without: the domains the scan found.
	 *
	 * @param string[] $found  Domains the scan found.
	 * @param string   $domain The domain filter of the scan ('' = none).
	 * @param string   $source The scanned source id(s), comma-separated.
	 * @return string[]
	 */
	private static function scoped_domains( array $found, string $domain, string $source ): array {
		if ( '' === $source ) {
			return $found;
		}
		$owned = array();
		foreach ( explode( Sources::SEPARATOR, $source ) as $id ) {
			$owned = array_merge( $owned, Sources::domains_of( trim( $id ) ) );
		}
		if ( '' !== $domain ) {
			$owned = array_intersect( $owned, array( $domain ) );
		}
		return array_values( array_unique( $owned ) );
	}

	/**
	 * Save the last scan (LAST_SCAN_OPTION) and drop the cached per-source numbers.
	 *
	 * @param string   $source  The scanned source id(s); '' to use the sources of $domains.
	 * @param string[] $domains Domains the scan found.
	 * @param int[]    $new     Ids of the strings it registered.
	 */
	private static function record( string $source, array $domains, array $new ): void {
		if ( '' === $source ) {
			$sources = array();
			foreach ( $domains as $d ) {
				$sources[ Sources::source_of( (string) $d ) ] = true;
			}
			$sources = array_keys( $sources );
			sort( $sources );
			$source = implode( Sources::SEPARATOR, $sources );
		}
		// A scan classifies what it finds: the upgrade's request for a rescan is answered.
		delete_option( \DeVorba\Plugin::RESCAN_NOTICE );
		update_option(
			self::LAST_SCAN_OPTION,
			array(
				'time'   => time(),
				'source' => $source,
				'new'    => array_values( array_map( 'intval', $new ) ),
			),
			false
		);
		Store::forget_stats();
	}
}
