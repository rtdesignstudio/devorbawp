<?php
/**
 * ACF/SCF relational fields on duplication and sync: IDs point at the translation in the target
 * language, internal link URLs go through devorba_translate_url().
 *
 * Works on the devorba/duplicate/meta_value filter, which runs whenever a value is copied
 * (duplicate, and sync of "copy" fields), so every mode that copies a value is covered.
 * Shapes are kept: a number stays a number, a string a string, an array an array in the same order.
 * An ID without a translation stays as it is (an attachment gets its copy when media duplication is on).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Acf;

use DeVorba\Core\Duplicator;
use DeVorba\Core\Links;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;

defined( 'ABSPATH' ) || exit;

class Relations {

	/**
	 * Field types holding post IDs (attachments included).
	 */
	const POST_TYPES = array( 'post_object', 'relationship', 'page_link', 'image', 'file', 'gallery' );

	public static function init(): void {
		add_filter( 'devorba/duplicate/meta_value', array( __CLASS__, 'map_value' ), 10, 5 );
	}

	/**
	 * devorba/duplicate/meta_value.
	 *
	 * @param mixed  $value
	 * @param string $meta_key
	 * @param int    $source_id
	 * @param int    $target_id
	 * @param string $lang
	 * @return mixed
	 */
	public static function map_value( $value, $meta_key, $source_id, $target_id, $lang ) {
		if ( ! is_scalar( $value ) && ! is_array( $value ) ) {
			return $value;
		}
		$field = Fields::field_for_meta( (string) $meta_key, (int) $source_id );
		if ( null === $field || empty( $field['type'] ) ) {
			return $value;
		}
		$lang = (string) $lang;
		$type = (string) $field['type'];
		if ( in_array( $type, self::POST_TYPES, true ) ) {
			return self::map_ids( $value, static function ( array $ids ) use ( $lang ): array {
				return self::post_map( $ids, $lang );
			} );
		}
		if ( 'taxonomy' === $type ) {
			return self::map_ids( $value, static function ( array $ids ) use ( $lang ): array {
				return self::term_map( $ids, $lang );
			} );
		}
		if ( 'link' === $type ) {
			return self::map_link( $value, $lang );
		}
		return $value;
	}

	/**
	 * Replace the numeric IDs of a value with $mapper's result, keeping its shape.
	 *
	 * @param mixed    $value
	 * @param callable $mapper Receives the distinct IDs, returns [ old id => new id ].
	 * @return mixed
	 */
	private static function map_ids( $value, callable $mapper ) {
		$items = is_array( $value ) ? $value : array( $value );
		$ids   = array();
		foreach ( $items as $item ) {
			if ( self::is_id( $item ) ) {
				$ids[ (int) $item ] = (int) $item;
			}
		}
		if ( array() === $ids ) {
			return $value;
		}
		$map = $mapper( array_values( $ids ) );
		foreach ( $items as $i => $item ) {
			if ( self::is_id( $item ) && isset( $map[ (int) $item ] ) ) {
				$items[ $i ] = is_int( $item ) ? (int) $map[ (int) $item ] : (string) $map[ (int) $item ];
			}
		}
		return is_array( $value ) ? $items : $items[0];
	}

	/**
	 * @param mixed $item
	 */
	private static function is_id( $item ): bool {
		return ( is_int( $item ) && $item > 0 ) || ( is_string( $item ) && ctype_digit( $item ) && (int) $item > 0 );
	}

	/**
	 * Post (and attachment) IDs to their translation in $lang.
	 *
	 * @param int[] $ids
	 * @return array<int,int>
	 */
	private static function post_map( array $ids, string $lang ): array {
		_prime_post_caches( $ids, false, false );
		$types = array();
		foreach ( $ids as $id ) {
			$type = get_post_type( $id );
			if ( $type ) {
				$types[ $type ][] = $id;
			}
		}
		$map = array();
		foreach ( $types as $type => $list ) {
			Translations::prime( 'post_' . $type, $list );
			foreach ( $list as $id ) {
				$translated = Duplicator::translated_post( $id, $lang );
				if ( null === $translated && 'attachment' === $type && ! empty( Settings::get()['media_duplicate'] ) ) {
					$copy = Duplicator::duplicate( $id, $lang );
					if ( is_int( $copy ) ) {
						$translated = $copy;
					}
				}
				if ( null !== $translated ) {
					$map[ $id ] = $translated;
				}
			}
		}
		return $map;
	}

	/**
	 * term_id values (what ACF stores) to the term_id of the translation in $lang.
	 *
	 * @param int[] $ids
	 * @return array<int,int>
	 */
	private static function term_map( array $ids, string $lang ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT term_id, term_taxonomy_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE term_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$ids
			)
		);
		$by_tax = array();
		foreach ( (array) $rows as $row ) {
			if ( devorba_is_translatable_taxonomy( (string) $row->taxonomy ) ) {
				$by_tax[ (string) $row->taxonomy ][ (int) $row->term_id ] = (int) $row->term_taxonomy_id;
			}
		}
		$pairs = array();
		foreach ( $by_tax as $taxonomy => $tts ) {
			$type = 'tax_' . $taxonomy;
			Translations::prime( $type, array_values( $tts ) );
			foreach ( $tts as $term_id => $tt ) {
				$translated = Translations::translation( $type, $tt, $lang );
				if ( null !== $translated ) {
					$pairs[ $term_id ] = $translated;
				}
			}
		}
		$map = array();
		if ( array() === $pairs ) {
			return $map;
		}
		// One query for the translations' term_ids, then one cache fill.
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT term_taxonomy_id, term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN (" . implode( ',', array_fill( 0, count( $pairs ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_values( $pairs )
			)
		);
		$term_of = array();
		foreach ( (array) $found as $row ) {
			$term_of[ (int) $row->term_taxonomy_id ] = (int) $row->term_id;
		}
		_prime_term_caches( array_values( $term_of ), false );
		foreach ( $pairs as $term_id => $tt ) {
			if ( isset( $term_of[ $tt ] ) ) {
				$map[ $term_id ] = $term_of[ $tt ];
			}
		}
		return $map;
	}

	/**
	 * A link's internal URL goes to the translation of the post or term it points at (query string and
	 * fragment kept); any other URL is kept, except the home URL, which goes to the language home.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	private static function map_link( $value, string $lang ) {
		if ( ! is_array( $value ) || empty( $value['url'] ) || ! is_string( $value['url'] ) ) {
			return $value;
		}
		$translated = self::translate_link_url( $value['url'], $lang );
		if ( null !== $translated ) {
			$value['url'] = $translated;
		}
		return $value;
	}

	/**
	 * An internal URL (absolute, or root-relative) translated into $lang: the translation of the
	 * post or term it points at (query string and fragment kept), the language home for the home
	 * URL. Null when it does not change: external URLs, media and wp-* paths, elements without a
	 * translation in $lang.
	 */
	public static function translate_link_url( string $url, string $lang ): ?string {
		if ( '' === $url ) {
			return null;
		}
		$relative = '/' === $url[0] && ( strlen( $url ) < 2 || '/' !== $url[1] );
		$origin   = self::home_origin();
		if ( $relative ) {
			$absolute = $origin . $url;
		} elseif ( self::is_internal( $url ) ) {
			// Same host with another scheme: judge it on the home's scheme.
			$absolute = preg_replace( '#^https?://#i', preg_replace( '#^(https?://).*$#i', '$1', $origin ), $url );
		} else {
			return null;
		}
		$parsed = wp_parse_url( $absolute );
		$path   = isset( $parsed['path'] ) ? $parsed['path'] : '';
		$home   = untrailingslashit( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ) );
		if ( preg_match( '#^' . preg_quote( $home, '#' ) . '/wp-(content|includes|admin)(/|$)#', $path ) ) {
			return null;
		}
		$fragment = isset( $parsed['fragment'] ) ? '#' . $parsed['fragment'] : '';
		if ( ! isset( $parsed['query'] ) && self::is_home_url( $absolute ) ) {
			// The home goes to the language home; its fragment is kept.
			$translated = devorba_translate_url( explode( '#', $absolute, 2 )[0], $lang ) . $fragment;
		} elseif ( isset( $parsed['query'] ) && self::is_home_url( $absolute ) ) {
			// On the home, only a query naming a post (?p=, ?page_id=) is a translatable target;
			// search, archives by query and ?attachment_id= stay as they are.
			$translated = self::map_post_query( (string) $parsed['query'], $lang );
			if ( null === $translated ) {
				return null;
			}
			$translated .= $fragment;
		} else {
			// Only a post or term with a translation changes; everything else is kept as it is.
			$translated = Links::resolved_translation( $absolute, $lang, false, false );
			if ( null === $translated ) {
				return null;
			}
		}
		$translated = $relative && 0 === strpos( $translated, $origin ) ? substr( $translated, strlen( $origin ) ) : $translated;
		return $translated === $url ? null : $translated;
	}

	/**
	 * Translated permalink for a home query naming a post (p or page_id), with the query's other
	 * arguments kept as written; null when the query names no post or the post has no translation.
	 */
	private static function map_post_query( string $query, string $lang ): ?string {
		$post_id = 0;
		$rest    = array();
		foreach ( explode( '&', $query ) as $pair ) {
			$kv = explode( '=', $pair, 2 );
			if ( 0 === $post_id && in_array( urldecode( $kv[0] ), array( 'p', 'page_id' ), true ) && isset( $kv[1] ) && ctype_digit( $kv[1] ) ) {
				$post_id = (int) $kv[1];
				continue;
			}
			if ( '' !== $pair ) {
				$rest[] = $pair;
			}
		}
		if ( $post_id <= 0 ) {
			return null;
		}
		$link = Links::post_translation( $post_id, $lang );
		if ( null === $link ) {
			return null;
		}
		return array() === $rest ? $link : $link . ( false === strpos( $link, '?' ) ? '?' : '&' ) . implode( '&', $rest );
	}

	/**
	 * Scheme and host (with port) of the home URL.
	 */
	private static function home_origin(): string {
		$home = (string) get_option( 'home' );
		$p    = wp_parse_url( $home );
		if ( empty( $p['host'] ) ) {
			return '';
		}
		return ( isset( $p['scheme'] ) ? $p['scheme'] : 'http' ) . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/**
	 * Whether an absolute URL is on the home URL (scheme-insensitive host, port and path prefix).
	 */
	private static function is_internal( string $url ): bool {
		$u = wp_parse_url( $url );
		$h = wp_parse_url( (string) get_option( 'home' ) );
		if ( empty( $u['host'] ) || empty( $h['host'] ) || 0 !== strcasecmp( $u['host'], $h['host'] ) ) {
			return false;
		}
		if ( ( isset( $u['port'] ) ? $u['port'] : null ) !== ( isset( $h['port'] ) ? $h['port'] : null ) ) {
			return false;
		}
		$base = isset( $h['path'] ) ? untrailingslashit( $h['path'] ) : '';
		$path = isset( $u['path'] ) ? $u['path'] : '';
		return '' === $base || $path === $base || 0 === strpos( $path, $base . '/' );
	}

	/**
	 * Whether a URL is the home of any active language.
	 */
	private static function is_home_url( string $url ): bool {
		$url = untrailingslashit( preg_split( '/[?#]/', $url, 2 )[0] );
		foreach ( (array) Settings::get()['languages'] as $code ) {
			if ( untrailingslashit( devorba_home_url( (string) $code ) ) === $url ) {
				return true;
			}
		}
		return false;
	}
}
