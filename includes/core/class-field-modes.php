<?php
/**
 * How each custom field is handled when a translation is created or synced.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

use DeVorba\Config\Reader;

defined( 'ABSPATH' ) || exit;

class FieldModes {

	const DEFAULT_MODE = 'copy_once';

	/**
	 * Keys that are never copied. _thumbnail_id is mapped per language elsewhere.
	 */
	const INTERNAL = array(
		'_edit_lock',
		'_edit_last',
		'_wp_old_slug',
		'_wp_old_date',
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_desired_post_slug',
		'_encloseme',
		'_pingme',
		'_thumbnail_id',
	);

	/**
	 * Mode for a meta key: internal keys ignored, then settings, then the devorba/field_mode filter
	 * (integrations return a mode or null), then the XML config, then copy_once.
	 *
	 * @param string $meta_key Meta key.
	 * @param int    $post_id  Post (or 0 when not tied to one) the key belongs to.
	 */
	public static function mode( string $meta_key, int $post_id = 0 ): string {
		if ( in_array( $meta_key, self::INTERNAL, true ) ) {
			return 'ignore';
		}
		// An ACF reference meta (`_{name}` holding a `field_…` key) always follows its value's mode (S3),
		// settings included, so a value is never copied without its reference or the reverse.
		// The base key has one underscore less, so the recursion ends.
		if ( $post_id > 0 && '_' === substr( $meta_key, 0, 1 ) && strlen( $meta_key ) > 1 ) {
			$ref = get_post_meta( $post_id, $meta_key, true );
			if ( is_string( $ref ) && 0 === strpos( $ref, 'field_' ) ) {
				return self::mode( substr( $meta_key, 1 ), $post_id );
			}
		}
		$settings = Settings::get()['fields'];
		$hit      = self::lookup( $settings, $meta_key );
		if ( null !== $hit ) {
			return $hit;
		}
		$filtered = apply_filters( 'devorba/field_mode', null, $meta_key, $post_id );
		// Only known modes are accepted from integrations; anything else falls through.
		if ( is_string( $filtered ) && in_array( $filtered, Settings::FIELD_MODES, true ) ) {
			return $filtered;
		}
		$hit = self::lookup( Reader::get()['custom_fields'], $meta_key );
		return null !== $hit ? $hit : self::DEFAULT_MODE;
	}

	/**
	 * Exact match first, then keys with a * wildcard.
	 */
	private static function lookup( array $map, string $meta_key ): ?string {
		if ( isset( $map[ $meta_key ] ) ) {
			return (string) $map[ $meta_key ];
		}
		foreach ( $map as $pattern => $mode ) {
			if ( false !== strpos( (string) $pattern, '*' ) && fnmatch( (string) $pattern, $meta_key ) ) {
				return (string) $mode;
			}
		}
		return null;
	}
}
