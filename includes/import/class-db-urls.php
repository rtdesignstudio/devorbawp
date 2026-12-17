<?php
/**
 * The URLs of a WPML site read from its database (capture-urls --from-db, 0.9.1), for a site whose
 * sitemap cannot be read: per active WPML language, its home (as WPML links it, and /{lang}/ when the
 * languages are in directories: WPML may answer it with a redirect, which Verify expects), the
 * published posts of the viewable post types (no password, no attachments) and the terms of the
 * viewable taxonomies, empty ones included (their archive answers too), that WPML gives that language
 * (icl_translations), the archives of the post types that have one and the posts page (0.9.2: every
 * one in every language, as WPML answers them) and the author archives of the authors of published
 * posts (every language). Then, in the default language, the published posts and the terms
 * (empty ones too) that WPML does not translate (no icl_translations row, e.g. a quiz plugin's post
 * type or a plugin's taxonomy). A URL is listed once: with and without its trailing slash count as
 * the same. Read-only.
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
	 * @param callable|null $link fn( string $kind, int $id, string $lang, string $name ): string,
	 *                            $kind home (id 0), post, term (term_id, $name = taxonomy),
	 *                            archive (id 0, $name = post type) or author (user ID); null:
	 *                            WPML's links.
	 * @return string[]
	 */
	public static function build( ?callable $link = null, int $max = Verify::MAX_CAPTURE ): array {
		$source = new Source();
		$link   = null === $link ? array( __CLASS__, 'wpml_link' ) : $link;
		$urls   = array();
		$add    = static function ( $url ) use ( &$urls ): void {
			if ( ! is_string( $url ) || ! preg_match( '#^https?://#i', $url ) ) {
				return;
			}
			if ( ! preg_match( '#^https?://[^/?\#]+/#i', $url ) ) {
				// The home without a path ("https://example.org") is "https://example.org/".
				$url = (string) preg_replace( '#^(https?://[^/?\#]+)#i', '$1/', $url );
			}
			$key = self::dedupe_key( $url );
			if ( ! isset( $urls[ $key ] ) ) {
				$urls[ $key ] = $url;
			}
		};
		if ( ! $source->table_exists( 'translations' ) ) {
			return array();
		}
		$types      = self::post_types();
		$taxonomies = self::taxonomies();
		$archives   = self::archive_types( $types );
		$authors    = self::authors();
		$default    = $source->default_language();
		try {
			foreach ( $source->active_languages() as $lang ) {
				do_action( 'wpml_switch_language', $lang );
				$add( $link( 'home', 0, $lang, '' ) );
				$add( self::language_home( $source, $lang, $default ) );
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
				// Every archive in every language: WPML answers them (200) also without posts in it.
				foreach ( $archives as $type ) {
					if ( count( $urls ) >= $max ) {
						break 2;
					}
					$add( $link( 'archive', 0, $lang, $type ) );
				}
				foreach ( $authors as $author ) {
					if ( count( $urls ) >= $max ) {
						break 2;
					}
					$add( $link( 'author', $author, $lang, '' ) );
				}
			}
			if ( '' !== $default && count( $urls ) < $max ) {
				do_action( 'wpml_switch_language', $default );
				foreach ( self::untranslated_posts( $source, $types ) as $id ) {
					if ( count( $urls ) >= $max ) {
						break;
					}
					$add( $link( 'post', $id, $default, '' ) );
				}
				foreach ( self::untranslated_terms( $source, $taxonomies ) as $term ) {
					if ( count( $urls ) >= $max ) {
						break;
					}
					$add( $link( 'term', (int) $term['term_id'], $default, (string) $term['taxonomy'] ) );
				}
			}
		} finally {
			do_action( 'wpml_switch_language', null );
		}
		return array_slice( array_values( $urls ), 0, $max );
	}

	/**
	 * The key two spellings of the same URL share: without the trailing slash of its path.
	 */
	private static function dedupe_key( string $url ): string {
		$parts = explode( '?', $url, 2 );
		return rtrim( $parts[0], '/' ) . ( isset( $parts[1] ) ? '?' . $parts[1] : '' );
	}

	/**
	 * The home of a language when WPML puts the languages in directories (/{lang}/; the default
	 * language at the root, unless it has a directory too), or '' for the other URL formats.
	 */
	private static function language_home( Source $source, string $lang, string $default ): string {
		$settings = $source->settings();
		if ( ! isset( $settings['language_negotiation_type'] ) || 1 !== (int) $settings['language_negotiation_type'] ) {
			return '';
		}
		$home = untrailingslashit( (string) get_option( 'home' ) ) . '/';
		if ( $lang === $default && empty( $settings['urls']['directory_for_default_language'] ) ) {
			return $home;
		}
		return $home . $lang . '/';
	}

	/**
	 * A URL as WPML serves it: the link of the element (or the home) through wpml_permalink.
	 */
	public static function wpml_link( string $kind, int $id, string $lang, string $taxonomy = '' ): string {
		$full = true;
		if ( 'home' === $kind ) {
			$url = home_url( '/' );
		} elseif ( 'post' === $kind ) {
			$url = get_permalink( $id );
		} elseif ( 'archive' === $kind || 'author' === $kind ) {
			// Built in the switched language (WPML translates the archive slug): only its
			// language part goes through wpml_permalink, there is no element to resolve.
			$url  = 'archive' === $kind ? get_post_type_archive_link( $taxonomy ) : get_author_posts_url( $id );
			$full = false;
		} else {
			$url = get_term_link( $id, $taxonomy );
		}
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		return (string) apply_filters( 'wpml_permalink', $url, $lang, $full );
	}

	/**
	 * Post types with an archive (has_archive), among $types, and 'post' when a page shows the
	 * posts (page_for_posts: its archive link is that page, prefixed in another language even when
	 * the page has no translation in it, as WPML serves it).
	 *
	 * @param string[] $types
	 * @return string[]
	 */
	private static function archive_types( array $types ): array {
		$out = array();
		if ( in_array( 'post', $types, true ) && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) > 0 ) {
			$out[] = 'post';
		}
		foreach ( $types as $type ) {
			$object = get_post_type_object( $type );
			if ( $object instanceof \WP_Post_Type && ! empty( $object->has_archive ) && 'post' !== $type ) {
				$out[] = $type;
			}
		}
		return $out;
	}

	/**
	 * IDs of the authors of published posts (post type post, no password), whatever their
	 * language: WPML answers their archive in every language.
	 *
	 * @return int[]
	 */
	private static function authors(): array {
		global $wpdb;
		$ids = (array) $wpdb->get_col( "SELECT DISTINCT p.post_author FROM {$wpdb->posts} p WHERE p.post_type = 'post' AND p.post_status = 'publish' AND p.post_password = '' AND p.post_author > 0 ORDER BY p.post_author" );
		return array_values( array_filter( array_map( 'intval', $ids ) ) );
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
	 * IDs of the published posts of the viewable post types that have no icl_translations row (the
	 * post types WPML does not translate), by type and ID, in chunks. Only literal strings are
	 * compared with the WPML table (see posts()).
	 *
	 * @param string[] $types
	 * @return \Generator<int>
	 */
	private static function untranslated_posts( Source $source, array $types ): \Generator {
		global $wpdb;
		foreach ( $types as $type ) {
			// Also lists orphans of translated types (no icl_translations row): WPML serves them too.
			$after = 0;
			do {
				$ids = array_map(
					'intval',
					(array) $wpdb->get_col(
						$wpdb->prepare(
							"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status = 'publish' AND p.post_password = '' AND p.ID > %d"
							. ' AND NOT EXISTS ( SELECT 1 FROM ' . $source->table( 'translations' ) . ' t WHERE t.element_id = p.ID AND t.element_type = %s ) ORDER BY p.ID LIMIT %d',
							$type,
							$after,
							'post_' . $type,
							self::CHUNK
						)
					)
				);
				if ( $ids ) {
					_prime_post_caches( $ids, false, false );
					$after = (int) end( $ids );
				}
				foreach ( $ids as $id ) {
					yield $id;
				}
			} while ( count( $ids ) === self::CHUNK );
		}
	}

	/**
	 * Terms of the viewable taxonomies that have no icl_translations row (the taxonomies WPML does
	 * not translate), empty ones included: [ term_id, taxonomy ] rows, by taxonomy and
	 * term_taxonomy_id, in chunks. Only literal strings are compared with the WPML table (see posts()).
	 *
	 * @param string[] $taxonomies
	 * @return \Generator<array>
	 */
	private static function untranslated_terms( Source $source, array $taxonomies ): \Generator {
		global $wpdb;
		foreach ( $taxonomies as $taxonomy ) {
			$after = 0;
			do {
				$rows = (array) $wpdb->get_results(
					$wpdb->prepare(
						"SELECT tt.term_taxonomy_id, tt.term_id, tt.taxonomy FROM {$wpdb->term_taxonomy} tt WHERE tt.taxonomy = %s AND tt.term_taxonomy_id > %d"
						. ' AND NOT EXISTS ( SELECT 1 FROM ' . $source->table( 'translations' ) . ' t WHERE t.element_id = tt.term_taxonomy_id AND t.element_type = %s ) ORDER BY tt.term_taxonomy_id LIMIT %d',
						$taxonomy,
						$after,
						'tax_' . $taxonomy,
						self::CHUNK
					),
					ARRAY_A
				);
				foreach ( $rows as $row ) {
					$after = (int) $row['term_taxonomy_id'];
					yield $row;
				}
			} while ( count( $rows ) === self::CHUNK );
		}
	}

	/**
	 * Terms in $lang, empty ones included: [ term_id, taxonomy ] rows (by term_taxonomy_id, in chunks).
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
					. ' WHERE t.language_code = %s AND t.element_type IN (' . implode( ',', array_fill( 0, count( $element_types ), '%s' ) ) . ') AND tt.term_taxonomy_id > %d ORDER BY tt.term_taxonomy_id LIMIT %d',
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
