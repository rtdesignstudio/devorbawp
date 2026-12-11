<?php
/**
 * Per-field translation mode for ACF/SCF fields.
 *
 * Every field gets a "Translation" setting (devorba_translate), stored with the field (in the
 * database or in the theme's acf-json files). The mode of a meta key is found through its ACF
 * reference (`_{name}` = `field_…`). Order (S2/S7): the field's own setting, then its ancestors'
 * settings (repeater, group, flexible content, clone; nearest first), then the
 * devorba/acf/field_mode_fallback filter (e.g. the compat preference) for the field, then for its
 * ancestors. The reference meta follows the mode of its field (S3). A "copy" subfield is only synced
 * when every ancestor's full mode is "copy" too (S4), because the number of rows may differ between languages.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Acf;

use DeVorba\Core\FieldModes;
use DeVorba\Core\Settings;

defined( 'ABSPATH' ) || exit;

class Fields {

	/**
	 * Name of the field setting.
	 */
	const SETTING = 'devorba_translate';

	/**
	 * Deepest parent chain followed (guards against a corrupt, cyclic chain).
	 */
	const MAX_DEPTH = 20;

	/**
	 * Most posts whose meta references are kept in memory.
	 */
	const CACHE_POSTS = 200;

	/**
	 * Field key referenced by a meta key, per post: post_id => [ meta_key => field key or '' ].
	 *
	 * @var array
	 */
	private static $refs = array();

	/**
	 * Resolved fields by key (false when the key is unknown).
	 *
	 * @var array
	 */
	private static $fields = array();

	/**
	 * Resolved mode by field key (null when neither the field nor its parents have one).
	 *
	 * @var array
	 */
	private static $modes = array();

	public static function init(): void {
		add_action( 'acf/render_field_settings', array( __CLASS__, 'render_setting' ), 10, 1 );
		add_filter( 'acf/update_field', array( __CLASS__, 'sanitize_setting' ), 10, 1 );
		add_action( 'acf/delete_field', array( __CLASS__, 'flush' ), 10, 0 );
		add_filter( 'devorba/field_mode', array( __CLASS__, 'filter_mode' ), 10, 3 );
		add_filter( 'devorba/sync/field_mode', array( __CLASS__, 'filter_sync_mode' ), 10, 3 );
		add_filter( 'devorba/field_catalog_modes', array( __CLASS__, 'catalog_modes' ), 10, 2 );
		// The catalog's references are cached with the listed meta keys and forgotten with them.
		add_action( 'delete_transient_' . self::META_KEYS_TRANSIENT, array( __CLASS__, 'forget_catalog' ), 10, 0 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'forget_meta' ), 10, 3 );
		}
		// The fallback depends on the settings (compat_wpml): forget resolved modes when they change.
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook ) {
			add_action( $hook . Settings::OPTION, array( __CLASS__, 'flush' ), 10, 0 );
		}
	}

	/**
	 * Forget everything resolved in this request.
	 */
	public static function flush(): void {
		self::$refs   = array();
		self::$fields = array();
		self::$modes  = array();
	}

	/**
	 * Mode choices: '' inherits (parent field, then the site configuration).
	 *
	 * @return array<string,string>
	 */
	public static function choices(): array {
		return array(
			''          => _x( 'Default', 'field translation mode', 'devorba' ),
			'ignore'    => __( "Don't translate", 'devorba' ),
			'copy'      => __( 'Copy', 'devorba' ),
			'copy_once' => __( 'Copy once', 'devorba' ),
			'translate' => __( 'Translate', 'devorba' ),
		);
	}

	/* ------------------------------------------------------------ Field setting ------------------------------------------------------------ */

	/**
	 * acf/render_field_settings: the "Translation" select, for every field type.
	 *
	 * @param array $field
	 */
	public static function render_setting( $field ): void {
		if ( ! is_array( $field ) || ! function_exists( 'acf_render_field_setting' ) ) {
			return;
		}
		acf_render_field_setting(
			$field,
			array(
				'label'        => __( 'Translation', 'devorba' ),
				'instructions' => __( 'Default: inherit from the parent field, then the site configuration.', 'devorba' ),
				'type'         => 'select',
				'name'         => self::SETTING,
				'choices'      => self::choices(),
				'ui'           => 0,
				'allow_null'   => 0,
			),
			true
		);
	}

	/**
	 * acf/update_field: keep only known values, and forget resolved modes.
	 *
	 * @param array $field
	 * @return array
	 */
	public static function sanitize_setting( $field ) {
		self::flush();
		if ( is_array( $field ) && array_key_exists( self::SETTING, $field ) ) {
			$field[ self::SETTING ] = self::valid( $field[ self::SETTING ] );
		}
		return $field;
	}

	/**
	 * A known mode, or ''.
	 *
	 * @param mixed $mode
	 */
	private static function valid( $mode ): string {
		return is_string( $mode ) && in_array( $mode, Settings::FIELD_MODES, true ) ? $mode : '';
	}

	/* ------------------------------------------------------------ Resolution ------------------------------------------------------------ */

	/**
	 * devorba/field_mode: the ACF mode of a post meta key, when it has one.
	 *
	 * @param string|null $mode
	 * @param string      $meta_key
	 * @param int         $post_id
	 * @return string|null
	 */
	public static function filter_mode( $mode, $meta_key, $post_id ) {
		$own = self::mode_for_meta( (string) $meta_key, (int) $post_id );
		return null !== $own ? $own : $mode;
	}

	/**
	 * Rows per query of catalog_modes().
	 */
	const CATALOG_CHUNK = 200;

	/**
	 * Transient of the ACF references found by catalog_refs(): [ 'hash' => md5 of the looked-up
	 * meta keys, 'refs' => [ key => field key ] ]. Kept as long as the listed meta keys
	 * (META_KEYS_TRANSIENT) and deleted with them.
	 */
	const CATALOG_TRANSIENT = 'devorba_acf_catalog_refs';

	/**
	 * The listed meta keys' transient (KEYS_TRANSIENT of the admin settings catalog), named here
	 * so the front end does not load the admin catalog to hook its deletion.
	 */
	const META_KEYS_TRANSIENT = 'devorba_meta_keys';

	/**
	 * devorba/field_catalog_modes: the ACF mode of each listed key that holds an ACF value on some
	 * post (found through its `_{key}` reference; when posts disagree, one reference is used).
	 * Keys whose field and parents have no mode are left out (their mode comes from elsewhere).
	 *
	 * @param array $modes key => [ 'mode', 'source' ] from other integrations.
	 * @param array $keys  Listed meta keys.
	 * @return array
	 */
	public static function catalog_modes( $modes, $keys ) {
		$modes = is_array( $modes ) ? $modes : array();
		$names = array();
		foreach ( is_array( $keys ) ? $keys : array() as $key ) {
			if ( is_string( $key ) && '' !== $key && ! isset( $modes[ $key ] ) ) {
				$names[] = '_' . $key;
			}
		}
		foreach ( self::catalog_refs( $names ) as $key => $ref ) {
			$mode = self::field_mode( (string) $ref );
			if ( null !== $mode ) {
				$modes[ (string) $key ] = array(
					'mode'   => $mode,
					'source' => 'acf',
				);
			}
		}
		return $modes;
	}

	/**
	 * The field key each of $names (`_{key}` reference meta keys) holds on some post: key =>
	 * field key. One query per CATALOG_CHUNK names, cached in CATALOG_TRANSIENT for the same names.
	 *
	 * @param string[] $names
	 * @return array<string,string>
	 */
	private static function catalog_refs( array $names ): array {
		global $wpdb;
		if ( array() === $names ) {
			return array();
		}
		$hash   = md5( implode( "\n", $names ) );
		$cached = get_transient( self::CATALOG_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['hash'], $cached['refs'] ) && $hash === $cached['hash'] && is_array( $cached['refs'] ) ) {
			return $cached['refs'];
		}
		$refs = array();
		foreach ( array_chunk( $names, self::CATALOG_CHUNK ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of %s placeholders.
					"SELECT meta_key, MIN(meta_value) AS ref FROM {$wpdb->postmeta} WHERE meta_key IN ($in) AND meta_value LIKE %s GROUP BY meta_key",
					array_merge( $chunk, array( $wpdb->esc_like( 'field_' ) . '%' ) )
				),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$ref = (string) $row['ref'];
				if ( self::is_field_key( $ref ) ) {
					$refs[ substr( (string) $row['meta_key'], 1 ) ] = $ref;
				}
			}
		}
		set_transient(
			self::CATALOG_TRANSIENT,
			array(
				'hash' => $hash,
				'refs' => $refs,
			),
			HOUR_IN_SECONDS
		);
		return $refs;
	}

	/**
	 * Forget the cached references (when the listed meta keys are forgotten).
	 */
	public static function forget_catalog(): void {
		delete_transient( self::CATALOG_TRANSIENT );
	}

	/**
	 * devorba/sync/field_mode: S4 for "copy" subfields, judged on the full mode of each ancestor's meta.
	 *
	 * @param string $mode
	 * @param string $meta_key
	 * @param int    $post_id
	 * @return string
	 */
	public static function filter_sync_mode( $mode, $meta_key, $post_id ) {
		if ( 'copy' !== $mode ) {
			return $mode;
		}
		$meta_key = (string) $meta_key;
		$post_id  = (int) $post_id;
		$key      = self::field_key_for_meta( $meta_key, $post_id );
		if ( null === $key ) {
			return $mode;
		}
		$field = self::field( $key );
		if ( null === $field ) {
			return $mode;
		}
		// A reference meta is judged like its value meta.
		if ( ! self::is_field_key( get_post_meta( $post_id, '_' . $meta_key, true ) ) ) {
			$meta_key = substr( $meta_key, 1 );
		}
		return self::effective_sync_mode( $field, $mode, $meta_key, $post_id );
	}

	/**
	 * Mode of a post meta key from its ACF field, or null when the key is not an ACF value or
	 * reference, or when neither the field nor its parents have a mode.
	 */
	public static function mode_for_meta( string $meta_key, int $post_id ): ?string {
		$key = self::field_key_for_meta( $meta_key, $post_id );
		return null !== $key ? self::field_mode( $key ) : null;
	}

	/**
	 * The ACF field a post meta key holds the value of (resolved through its `_{key}` reference), or
	 * null for any other key, including a reference meta itself.
	 */
	public static function field_for_meta( string $meta_key, int $post_id ): ?array {
		if ( '' === $meta_key || $post_id <= 0 ) {
			return null;
		}
		$key = self::field_key_for_meta( $meta_key, $post_id );
		// A reference meta resolves to the key it holds: it is not a value.
		if ( null === $key || get_post_meta( $post_id, $meta_key, true ) === $key ) {
			return null;
		}
		return self::field( $key );
	}

	/**
	 * S4: "copy" becomes "copy_once" for sync when any ancestor field's mode is not "copy".
	 * With $meta_key and $post_id, an ancestor's mode is the full mode (FieldModes, settings included)
	 * of its meta on that post; without them, or when that meta is not found, its ACF mode.
	 */
	public static function effective_sync_mode( array $field, string $mode, string $meta_key = '', int $post_id = 0 ): string {
		if ( 'copy' !== $mode ) {
			return $mode;
		}
		$parent = self::parent_key( $field );
		for ( $depth = 0; null !== $parent && $depth < self::MAX_DEPTH; $depth++ ) {
			$meta_key = '' !== $meta_key ? self::ancestor_meta( $meta_key, $field, $parent, $post_id ) : '';
			$ancestor = '' !== $meta_key ? FieldModes::mode( $meta_key, $post_id ) : self::field_mode( $parent );
			if ( 'copy' !== $ancestor ) {
				return 'copy_once';
			}
			$field = self::field( $parent );
			if ( null === $field ) {
				break;
			}
			$parent = self::parent_key( $field );
		}
		return $mode;
	}

	/**
	 * Meta key of the parent field's value, from a subfield's meta key: drop `_{name}`, then a row
	 * index (repeater, flexible content) when needed, and check the parent's reference. '' when not found.
	 */
	private static function ancestor_meta( string $meta_key, array $field, string $parent, int $post_id ): string {
		$name   = isset( $field['name'] ) ? (string) $field['name'] : '';
		$suffix = '_' . $name;
		if ( $post_id <= 0 || '' === $name || strlen( $meta_key ) <= strlen( $suffix ) || substr( $meta_key, -strlen( $suffix ) ) !== $suffix ) {
			return '';
		}
		$base       = substr( $meta_key, 0, -strlen( $suffix ) );
		$candidates = array( $base );
		if ( preg_match( '/^(.+)_\d+$/', $base, $m ) ) {
			$candidates[] = $m[1];
		}
		foreach ( $candidates as $candidate ) {
			if ( get_post_meta( $post_id, '_' . $candidate, true ) === $parent ) {
				return $candidate;
			}
		}
		return '';
	}

	/**
	 * Resolved mode of an ACF field (its setting, its ancestors', then the fallback), or null.
	 *
	 * @param array $field
	 */
	public static function mode_for_field( array $field ): ?string {
		$key = isset( $field['key'] ) ? $field['key'] : '';
		return self::is_field_key( $key ) ? self::field_mode( $key ) : null;
	}

	/**
	 * Field key referenced for a meta key: its own reference (`_{key}`), or, for a reference meta
	 * itself (`_{name}`), the key it holds.
	 */
	private static function field_key_for_meta( string $meta_key, int $post_id ): ?string {
		if ( $post_id <= 0 || '' === $meta_key ) {
			return null;
		}
		if ( ! isset( self::$refs[ $post_id ][ $meta_key ] ) ) {
			if ( ! isset( self::$refs[ $post_id ] ) && count( self::$refs ) >= self::CACHE_POSTS ) {
				self::$refs = array();
			}
			$ref = get_post_meta( $post_id, '_' . $meta_key, true );
			if ( ! self::is_field_key( $ref ) && '_' === $meta_key[0] ) {
				$ref = get_post_meta( $post_id, $meta_key, true );
			}
			self::$refs[ $post_id ][ $meta_key ] = self::is_field_key( $ref ) ? $ref : '';
		}
		$key = self::$refs[ $post_id ][ $meta_key ];
		return '' !== $key ? $key : null;
	}

	/**
	 * A reference meta changed: forget the post's resolved references (they are all `_`-prefixed).
	 *
	 * @param int|int[] $meta_id
	 * @param int       $object_id
	 * @param string    $meta_key
	 */
	public static function forget_meta( $meta_id, $object_id, $meta_key ): void {
		if ( is_string( $meta_key ) && '' !== $meta_key && '_' === $meta_key[0] ) {
			unset( self::$refs[ (int) $object_id ] );
		}
	}

	/**
	 * @param mixed $value
	 */
	private static function is_field_key( $value ): bool {
		return is_string( $value ) && 0 === strpos( $value, 'field_' ) && strlen( $value ) > 6;
	}

	/**
	 * Resolved mode of a field (S7): the nearest setting on the field or its ancestors, else the
	 * nearest fallback mode on the field or its ancestors, else null.
	 */
	private static function field_mode( string $key ): ?string {
		if ( array_key_exists( $key, self::$modes ) ) {
			return self::$modes[ $key ];
		}
		$chain = self::chain( $key );
		$mode  = null;
		foreach ( $chain as $field ) {
			$own = self::valid( isset( $field[ self::SETTING ] ) ? $field[ self::SETTING ] : '' );
			if ( '' !== $own ) {
				$mode = $own;
				break;
			}
		}
		if ( null === $mode ) {
			foreach ( $chain as $field ) {
				$own = self::fallback_mode( $field );
				if ( '' !== $own ) {
					$mode = $own;
					break;
				}
			}
		}
		self::$modes[ $key ] = $mode;
		return $mode;
	}

	/**
	 * The field and its ancestors, nearest first.
	 *
	 * @return array[]
	 */
	private static function chain( string $key ): array {
		$chain = array();
		$field = self::field( $key );
		while ( null !== $field && count( $chain ) <= self::MAX_DEPTH ) {
			$chain[] = $field;
			$parent  = self::parent_key( $field );
			$field   = null !== $parent ? self::field( $parent ) : null;
		}
		return $chain;
	}

	/**
	 * Mode from the devorba/acf/field_mode_fallback filter (e.g. the compat preference), or ''.
	 */
	private static function fallback_mode( array $field ): string {
		/**
		 * Mode of an ACF field when neither it nor its ancestors have a Translation setting.
		 * Asked for the field first, then for each ancestor.
		 *
		 * @param string $mode  '' (no mode).
		 * @param array  $field The ACF field.
		 */
		return self::valid( apply_filters( 'devorba/acf/field_mode_fallback', '', $field ) );
	}

	/**
	 * Key of the parent field, or null at the top (a field group) or when the parent is unknown.
	 * Database fields store the parent's post ID; local (PHP/JSON) fields store its key.
	 */
	private static function parent_key( array $field ): ?string {
		$parent = isset( $field['parent'] ) ? $field['parent'] : null;
		if ( self::is_field_key( $parent ) ) {
			return $parent;
		}
		if ( is_numeric( $parent ) && (int) $parent > 0 ) {
			$found = acf_get_field( (int) $parent );
			if ( is_array( $found ) && isset( $found['key'] ) && self::is_field_key( $found['key'] ) ) {
				return $found['key'];
			}
		}
		return null;
	}

	/**
	 * Field by key, memoized. A seamless clone stores references as `{clone key}_{field key}`:
	 * that resolves to the cloned field, whose parent becomes the clone field.
	 */
	private static function field( string $key ): ?array {
		if ( array_key_exists( $key, self::$fields ) ) {
			return false === self::$fields[ $key ] ? null : self::$fields[ $key ];
		}
		self::$fields[ $key ] = false;
		$field                = acf_get_field( $key );
		if ( ! is_array( $field ) ) {
			$field = null;
			$pos   = strrpos( $key, '_field_' );
			if ( false !== $pos && $pos > 0 ) {
				$original = self::field( substr( $key, $pos + 1 ) );
				if ( null !== $original ) {
					$field           = $original;
					$field['parent'] = substr( $key, 0, $pos );
				}
			}
		}
		self::$fields[ $key ] = null !== $field ? $field : false;
		return $field;
	}
}
