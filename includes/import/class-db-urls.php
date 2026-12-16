<?php
/**
 * The URLs of a WPML site read from its database (capture-urls --from-db, 0.9.1), for a site whose
 * sitemap cannot be read: per active WPML language, its home, the published posts of the viewable
 * post types (no password, no attachments) and the terms with posts of the viewable taxonomies that
 * WPML gives that language (icl_translations). Read-only.
 *
 * Meant for the copy where WPML still runs: the URLs come from WPML's own functions (the language
 * is switched with wpml_switch_language, each link goes through the wpml_permalink filter), so they
 * are the URLs WPML serves.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

defined( 'ABSPATH' ) || exit;

class DbUrls {

	/**
	 * Rows read per query.
	 */
	const CHUNK = 500;

	/**
	 * Test seam: whether WPML counts as active (null: the real check).
	 *
	 * @internal
	 * @var bool|null
	 */
	public static $running_override = null;

	/**
	 * Whether WPML itself is running (DeVorbaWP never defines ICL_SITEPRESS_VERSION).
	 */
	public static function source_running(): bool {
		if ( null !== self::$running_override && defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING ) {
			return (bool) self::$running_override;
		}
		return defined( 'ICL_SITEPRESS_VERSION' );
	}

	/**
	 * The URLs, unique, at most $max.
	 *
	 * @param callable|null $link fn( string $kind, int $id, string $lang, string $taxonomy ): string,
	 *                            $kind home (id 0), post or term (term_id); null: WPML's links.
	 * @return string[]
	 */
	public static function build( ?callable $link = null, int $max = Verify::MAX_CAPTURE ): array {
		$source = new Source();
		$link   = null === $link ? array( __CLASS__, 'wpml_link' ) : $link;
		$urls   = array();
		$add    = static function ( $url ) use ( &$urls ): void {
			if ( is_string( $url ) && preg_match( '#^https?://#i', $url ) ) {
				$urls[ $url ] = true;
			}
		};
		if ( ! $source->table_exists( 'translations' ) ) {
			return array();
		}
		$types      = self::post_types();
		$taxonomies = self::taxonomies();
		try {
			foreach ( $source->active_languages() as $lang ) {
				do_action( 'wpml_switch_language', $lang );
				$add( $link( 'home', 0, $lang, '' ) );
				foreach ( self::posts( $source, $lang, $types ) as $id ) {
					if ( count( $urls ) >= $max ) {
						break 2;
					}
					$add( $link( 'post', $id, $lang, '' ) );
				}
				foreach ( self::terms( $source, $lang, $taxonomies ) as $term ) {
					if ( count( $urls ) >= $max ) {
						break 2;
					}
					$add( $link( 'term', (int) $term['term_id'], $lang, (string) $term['taxonomy'] ) );
				}
			}
		} finally {
			do_action( 'wpml_switch_language', null );
		}
		return array_slice( array_keys( $urls ), 0, $max );
	}

	/**
	 * A URL as WPML serves it: the link of the element (or the home) through wpml_permalink.
	 */
	public static function wpml_link( string $kind, int $id, string $lang, string $taxonomy = '' ): string {
		if ( 'home' === $kind ) {
			$url = home_url( '/' );
		} elseif ( 'post' === $kind ) {
			$url = get_permalink( $id );
		} else {
			$url = get_term_link( $id, $taxonomy );
		}
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		return (string) apply_filters( 'wpml_permalink', $url, $lang, true );
	}

	/**
	 * Viewable post types, without attachments.
	 *
	 * @return string[]
	 */
	private static function post_types(): array {
		$out = array();
		foreach ( get_post_types( array(), 'names' ) as $type ) {
			if ( 'attachment' !== $type && is_post_type_viewable( $type ) ) {
				$out[] = (string) $type;
			}
		}
		return $out;
	}

	/**
	 * Viewable taxonomies.
	 *
	 * @return string[]
	 */
	private static function taxonomies(): array {
		$out = array();
		foreach ( get_taxonomies( array(), 'names' ) as $taxonomy ) {
			if ( is_taxonomy_viewable( $taxonomy ) ) {
				$out[] = (string) $taxonomy;
			}
		}
		return $out;
	}

	/**
	 * IDs of the published posts in $lang (by ID, in chunks, caches primed per chunk).
	 *
	 * @param string[] $types
	 * @return \Generator<int>
	 */
	private static function posts( Source $source, string $lang, array $types ): \Generator {
		global $wpdb;
		if ( array() === $types ) {
			return;
		}
		$element_types = array();
		foreach ( $types as $type ) {
			$element_types[] = 'post_' . $type;
		}
		$after = 0;
		do {
			// The element type is compared in PHP: the WPML table and the posts table may not share
			// a collation (no string comparison across them in SQL).
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT p.ID, p.post_type, t.element_type FROM ' . $source->table( 'translations' ) . " t JOIN {$wpdb->posts} p ON p.ID = t.element_id"
					. ' WHERE t.language_code = %s AND t.element_type IN (' . implode( ',', array_fill( 0, count( $element_types ), '%s' ) ) . ") AND p.post_status = 'publish' AND p.post_password = '' AND p.ID > %d ORDER BY p.ID LIMIT %d",
					array_merge( array( $lang ), $element_types, array( $after, self::CHUNK ) )
				),
				ARRAY_A
			);
			$ids = array();
			foreach ( $rows as $row ) {
				if ( 'post_' . $row['post_type'] === (string) $row['element_type'] ) {
					$ids[] = (int) $row['ID'];
				}
			}
			if ( $rows ) {
				_prime_post_caches( $ids, false, false );
				$after = (int) end( $rows )['ID'];
			}
			foreach ( $ids as $id ) {
				yield $id;
			}
		} while ( count( $rows ) === self::CHUNK );
	}

	/**
	 * Terms with posts in $lang: [ term_id, taxonomy ] rows (by term_taxonomy_id, in chunks).
	 *
	 * @param string[] $taxonomies
	 * @return \Generator<array>
	 */
	private static function terms( Source $source, string $lang, array $taxonomies ): \Generator {
		global $wpdb;
		if ( array() === $taxonomies ) {
			return;
		}
		$element_types = array();
		foreach ( $taxonomies as $taxonomy ) {
			$element_types[] = 'tax_' . $taxonomy;
		}
		$after = 0;
		do {
			// The element type is compared in PHP (see posts()).
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT tt.term_taxonomy_id, tt.term_id, tt.taxonomy, t.element_type FROM ' . $source->table( 'translations' ) . " t JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = t.element_id"
					. ' WHERE t.language_code = %s AND t.element_type IN (' . implode( ',', array_fill( 0, count( $element_types ), '%s' ) ) . ') AND tt.count > 0 AND tt.term_taxonomy_id > %d ORDER BY tt.term_taxonomy_id LIMIT %d',
					array_merge( array( $lang ), $element_types, array( $after, self::CHUNK ) )
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$after = (int) $row['term_taxonomy_id'];
				if ( 'tax_' . $row['taxonomy'] === (string) $row['element_type'] ) {
					yield $row;
				}
			}
		} while ( count( $rows ) === self::CHUNK );
	}
}
