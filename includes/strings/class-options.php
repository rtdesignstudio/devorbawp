<?php
/**
 * Translatable admin texts: options declared in the config (<admin-texts>), the site title and
 * the tagline.
 *
 * Naming follows WPML String Translation, so a later import is a straight copy:
 * - admin texts: domain `admin_texts_{option}`; name `[{option}]{key}` for nested leaves, deeper
 *   paths concatenate as `[{option}][{k1}]{k2}`; a plain option uses the option name as the name;
 * - site title and tagline: domain `WP`, names `Blog Title` and `Tagline`.
 *
 * Front end: `option_{name}` replaces the declared string leaves with their translation. The
 * request map comes from Gettext::current_map() (one query, none when cached), so the decision
 * "translate in this request?" is the gettext one; when the map holds nothing for the option's
 * domain the filter returns at once. Only declared string leaves are touched; wildcard keys
 * (`*`, `item_*`) match every key of that level. theme_mods are covered because get_theme_mod()
 * reads the `theme_mods_{stylesheet}` option.
 *
 * Saving: `add_option_{name}` and `update_option_{name}` register the string leaves in one call.
 * Nothing is registered on front requests.
 *
 * Front-end writes (read-modify-write, e.g. set_theme_mod() on /en/): `pre_update_option_{name}`
 * puts the original text back into every declared leaf that still holds the translation served
 * in this request, so a translation is never saved over the original. Leaves the caller changed
 * keep the new value.
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

use DeVorba\Config\Reader;

defined( 'ABSPATH' ) || exit;

class Options {

	const SITE_DOMAIN = 'WP';

	/**
	 * Always-translatable site options: option => string name.
	 */
	const SITE_OPTIONS = array(
		'blogname'        => 'Blog Title',
		'blogdescription' => 'Tagline',
	);

	/**
	 * Declared admin-text options: option => declaration (true or a nested array).
	 *
	 * @var array
	 */
	private static $declared = array();

	/**
	 * Options whose hooks are currently registered.
	 *
	 * @var string[]
	 */
	private static $hooked = array();

	/**
	 * Translations served by filter_option() in this request: option => [ leaf name => text ].
	 *
	 * @var array
	 */
	private static $served = array();

	public static function init(): void {
		add_action( 'devorba/config_rebuilt', array( __CLASS__, 'on_config_rebuilt' ), 10, 1 );
		self::reset();
	}

	/**
	 * The config cache was rebuilt: take the new declarations and register the current values
	 * of the declared options (insert-only, so only new admin texts are added).
	 *
	 * @param mixed $config
	 */
	public static function on_config_rebuilt( $config = null ): void {
		self::reset( is_array( $config ) ? $config : null );
		self::register_all();
	}

	/**
	 * Read the declarations again and re-hook the options (tests, config changes).
	 *
	 * @param array|null $config Merged config; null reads Reader::get().
	 */
	public static function reset( ?array $config = null ): void {
		// Read first: a rebuild fires devorba/config_rebuilt, which resets (and registers) itself
		// before the state below is replaced.
		$config = null === $config ? Reader::get() : $config;
		foreach ( self::$hooked as $option ) {
			remove_filter( 'option_' . $option, array( __CLASS__, 'filter_option' ), 10 );
			remove_action( 'add_option_' . $option, array( __CLASS__, 'on_add_option' ), 10 );
			remove_action( 'update_option_' . $option, array( __CLASS__, 'on_update_option' ), 10 );
			remove_filter( 'pre_update_option_' . $option, array( __CLASS__, 'restore_originals' ), 10 );
		}
		self::$hooked   = array();
		self::$served   = array();
		self::$declared = array();
		$declared       = isset( $config['admin_texts'] ) && is_array( $config['admin_texts'] ) ? $config['admin_texts'] : array();
		foreach ( $declared as $option => $declaration ) {
			if ( ! isset( self::SITE_OPTIONS[ $option ] ) ) {
				self::$declared[ (string) $option ] = $declaration;
			}
		}
		$options = array_merge( array_keys( self::SITE_OPTIONS ), array_keys( self::$declared ) );
		foreach ( $options as $option ) {
			add_filter( 'option_' . $option, array( __CLASS__, 'filter_option' ), 10, 2 );
			add_action( 'add_option_' . $option, array( __CLASS__, 'on_add_option' ), 10, 2 );
			add_action( 'update_option_' . $option, array( __CLASS__, 'on_update_option' ), 10, 3 );
			add_filter( 'pre_update_option_' . $option, array( __CLASS__, 'restore_originals' ), 10, 3 );
			self::$hooked[] = $option;
		}
	}

	/**
	 * Name of a leaf: option name for a plain option, `[opt]key` or `[opt][k1]k2` for nested ones.
	 */
	public static function leaf_name( string $option, array $path ): string {
		if ( array() === $path ) {
			return $option;
		}
		$last = (string) array_pop( $path );
		return '[' . $option . ']' . implode(
			'',
			array_map(
				static function ( $k ): string {
					return '[' . $k . ']';
				},
				$path
			)
		) . $last;
	}

	/**
	 * Apply $fn( name, string ) to every declared string leaf of $value and return the value
	 * with the results put back. Anything else is returned as is.
	 *
	 * @param mixed    $value
	 * @param mixed    $declaration true (leaf) or a nested array of declarations.
	 * @param callable $fn
	 * @return mixed
	 */
	private static function walk( $value, $declaration, string $option, array $path, callable $fn ) {
		if ( true === $declaration ) {
			return is_string( $value ) && '' !== $value ? (string) $fn( self::leaf_name( $option, $path ), $value ) : $value;
		}
		if ( ! is_array( $declaration ) || ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			$child = self::declaration_for( $declaration, (string) $key );
			if ( null !== $child ) {
				$value[ $key ] = self::walk( $item, $child, $option, array_merge( $path, array( (string) $key ) ), $fn );
			}
		}
		return $value;
	}

	/**
	 * Declaration of a key at one level: exact name first, then the first matching pattern
	 * (`*` and `item_*`). Null when the key is not declared.
	 *
	 * @return mixed
	 */
	private static function declaration_for( array $declaration, string $key ) {
		if ( isset( $declaration[ $key ] ) ) {
			return $declaration[ $key ];
		}
		foreach ( $declaration as $pattern => $child ) {
			$pattern = (string) $pattern;
			if ( false !== strpos( $pattern, '*' ) && ( '*' === $pattern || fnmatch( $pattern, $key ) ) ) {
				return $child;
			}
		}
		return null;
	}

	/**
	 * option_{name}: front end only (the map is empty elsewhere).
	 *
	 * @param mixed  $value
	 * @param string $option
	 * @return mixed
	 */
	public static function filter_option( $value, $option = '' ) {
		if ( ! is_string( $option ) || '' === $option || ( ! is_string( $value ) && ! is_array( $value ) ) ) {
			return $value;
		}
		$map = Gettext::current_map();
		if ( isset( self::SITE_OPTIONS[ $option ] ) ) {
			$name = self::SITE_OPTIONS[ $option ];
			if ( is_string( $value ) && isset( $map[ self::SITE_DOMAIN ][''][ $name ] ) ) {
				self::$served[ $option ][ $name ] = $map[ self::SITE_DOMAIN ][''][ $name ];
				return $map[ self::SITE_DOMAIN ][''][ $name ];
			}
			return $value;
		}
		$domain = 'admin_texts_' . $option;
		if ( ! isset( $map[ $domain ][''], self::$declared[ $option ] ) ) {
			return $value;
		}
		$translations = $map[ $domain ][''];
		$served       = array();
		$value        = self::walk(
			$value,
			self::$declared[ $option ],
			$option,
			array(),
			static function ( string $name, string $text ) use ( $translations, &$served ): string {
				if ( isset( $translations[ $name ] ) ) {
					$served[ $name ] = $translations[ $name ];
					return $translations[ $name ];
				}
				return $text;
			}
		);
		if ( array() !== $served ) {
			self::$served[ $option ] = isset( self::$served[ $option ] ) ? array_merge( self::$served[ $option ], $served ) : $served;
		}
		return $value;
	}

	/**
	 * pre_update_option_{name}: when this request served translations of the option, put the
	 * original text back into every declared leaf whose new value is still the served
	 * translation (a read-modify-write on the front end). Changed leaves are kept.
	 *
	 * @param mixed  $value
	 * @param mixed  $old
	 * @param string $option
	 * @return mixed
	 */
	public static function restore_originals( $value, $old = null, $option = '' ) {
		$option = (string) $option;
		if ( ! isset( self::$served[ $option ] ) || ( ! is_string( $value ) && ! is_array( $value ) ) || ! Gettext::applies() ) {
			return $value;
		}
		$served    = self::$served[ $option ];
		$originals = array();
		foreach ( self::rows( $option, self::raw_option( $option ) ) as $row ) {
			$originals[ $row['name'] ] = $row['value'];
		}
		$restore = static function ( string $name, string $text ) use ( $served, $originals ): string {
			return isset( $served[ $name ], $originals[ $name ] ) && $served[ $name ] === $text ? $originals[ $name ] : $text;
		};
		if ( isset( self::SITE_OPTIONS[ $option ] ) ) {
			return is_string( $value ) ? $restore( self::SITE_OPTIONS[ $option ], $value ) : $value;
		}
		if ( ! isset( self::$declared[ $option ] ) ) {
			return $value;
		}
		return self::walk( $value, self::$declared[ $option ], $option, array(), $restore );
	}

	/**
	 * add_option_{name}.
	 *
	 * @param string $option
	 * @param mixed  $value
	 */
	public static function on_add_option( $option, $value ): void {
		self::register_value( (string) $option, $value );
	}

	/**
	 * update_option_{name}.
	 *
	 * @param mixed  $old
	 * @param mixed  $value
	 * @param string $option
	 */
	public static function on_update_option( $old, $value, $option ): void {
		self::register_value( (string) $option, $value, $old );
	}

	/**
	 * Register the string leaves of an option value: new ones in one Store::register_many call,
	 * leaves whose text changed with Store::register (it updates the source text). Never on
	 * front requests.
	 *
	 * @param mixed $value
	 * @param mixed $old Previous value of the option (update only).
	 */
	private static function register_value( string $option, $value, $old = null ): void {
		if ( Gettext::applies() ) {
			return;
		}
		$rows = self::rows( $option, $value );
		if ( array() === $rows ) {
			return;
		}
		$previous = array();
		foreach ( self::rows( $option, $old ) as $row ) {
			$previous[ $row['name'] ] = $row['value'];
		}
		$new = array();
		foreach ( $rows as $row ) {
			if ( isset( $previous[ $row['name'] ] ) && $previous[ $row['name'] ] !== $row['value'] ) {
				Store::register( $row['domain'], $row['name'], $row['value'], $row['context'] );
			} else {
				$new[] = $row;
			}
		}
		if ( array() !== $new ) {
			Store::register_many( $new );
		}
	}

	/**
	 * Rows to register for an option value.
	 *
	 * @param mixed $value
	 */
	private static function rows( string $option, $value ): array {
		$rows = array();
		if ( isset( self::SITE_OPTIONS[ $option ] ) ) {
			if ( is_string( $value ) && '' !== $value ) {
				$rows[] = array( 'domain' => self::SITE_DOMAIN, 'context' => '', 'name' => self::SITE_OPTIONS[ $option ], 'value' => $value );
			}
			return $rows;
		}
		if ( ! isset( self::$declared[ $option ] ) ) {
			return $rows;
		}
		self::walk(
			$value,
			self::$declared[ $option ],
			$option,
			array(),
			static function ( string $name, string $text ) use ( &$rows, $option ): string {
				$rows[] = array( 'domain' => 'admin_texts_' . $option, 'context' => '', 'name' => $name, 'value' => $text );
				return $text;
			}
		);
		return $rows;
	}

	/**
	 * The stored value of an option, without this class's translating filter (the source text is
	 * registered, never a translation, whatever the language of the current request).
	 *
	 * @return mixed
	 */
	private static function raw_option( string $option ) {
		$hooked = in_array( $option, self::$hooked, true );
		if ( $hooked ) {
			remove_filter( 'option_' . $option, array( __CLASS__, 'filter_option' ), 10 );
		}
		$value = get_option( $option, null );
		if ( $hooked ) {
			add_filter( 'option_' . $option, array( __CLASS__, 'filter_option' ), 10, 2 );
		}
		return $value;
	}

	/**
	 * Register the current site title, tagline and declared options (activation and upgrade),
	 * so they show up for translation before anyone saves them again.
	 */
	public static function register_all(): void {
		$rows = array();
		foreach ( array_merge( array_keys( self::SITE_OPTIONS ), array_keys( self::$declared ) ) as $option ) {
			$rows = array_merge( $rows, self::rows( $option, self::raw_option( $option ) ) );
		}
		if ( array() !== $rows ) {
			Store::register_many( $rows );
		}
	}
}
