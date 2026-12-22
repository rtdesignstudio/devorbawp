<?php
/**
 * Translations store: maps elements (posts, terms) to translation groups.
 *
 * A group holds at most one element per language for a given element_type.
 * Reads are cached in the `devorba` object-cache group.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class Translations {

	const CACHE_GROUP = 'devorba';

	private static function row_key( string $type, int $id ): string {
		return 'row:' . $type . ':' . $id;
	}

	/**
	 * Key holding the element type of the row of a post whose type is not known yet, or, when the
	 * post has no row of a translatable type, the signature of the types asked for (post_rows()).
	 */
	private static function post_key( int $id ): string {
		return 'post_row:' . $id;
	}

	private static function group_key( int $group_id ): string {
		return 'group:' . $group_id;
	}

	/**
	 * Drop the cached row of an element, the cached listings of the given groups and the
	 * Overview numbers.
	 *
	 * @param int[] $group_ids
	 */
	private static function invalidate( string $type, int $id, array $group_ids ): void {
		// The Overview numbers count translation links.
		\DeVorba\Admin\Stats::forget();
		wp_cache_delete( self::row_key( $type, $id ), self::CACHE_GROUP );
		if ( 0 === strpos( $type, 'post_' ) ) {
			wp_cache_delete( self::post_key( $id ), self::CACHE_GROUP );
		}
		foreach ( array_unique( $group_ids ) as $group_id ) {
			if ( $group_id > 0 ) {
				wp_cache_delete( self::group_key( (int) $group_id ), self::CACHE_GROUP );
			}
		}
		/**
		 * The language record of an element was written or deleted (set(), remove()).
		 *
		 * @param string $type Element type, e.g. post_page.
		 * @param int    $id   Element id.
		 */
		do_action( 'devorba/translations/changed', $type, $id );
	}

	/**
	 * Drop the cached rows of elements written without set() (Settings::backfill_language()).
	 *
	 * @param int[] $ids Element ids.
	 */
	public static function forget( string $type, array $ids ): void {
		\DeVorba\Admin\Stats::forget();
		foreach ( $ids as $id ) {
			wp_cache_delete( self::row_key( $type, (int) $id ), self::CACHE_GROUP );
			if ( 0 === strpos( $type, 'post_' ) ) {
				wp_cache_delete( self::post_key( (int) $id ), self::CACHE_GROUP );
			}
		}
	}

	/**
	 * Insert or update the language record of an element (upsert on type + id).
	 *
	 * - $group null, row exists: keeps its group; lang and source are updated.
	 * - $group null, no row: starts a new group (group_id = id of the new row).
	 * - $group given: the element is moved into that group.
	 *
	 * Returns the group_id, or 0 when nothing was written: unknown language code,
	 * or the target group already holds a different element of the same type in
	 * that language.
	 */
	public static function set( string $type, int $id, string $lang, ?int $group = null, ?string $source = null ): int {
		global $wpdb;

		$lang = strtolower( $lang );
		if ( '' === $type || $id <= 0 || null === Languages::get( $lang ) ) {
			return 0;
		}
		if ( null !== $source ) {
			$source = strtolower( $source );
			if ( null === Languages::get( $source ) ) {
				$source = null;
			}
		}

		$table    = Installer::table();
		$existing = self::row( $type, $id );
		$old_group = $existing ? (int) $existing['group_id'] : 0;
		$target   = ( null !== $group && $group > 0 ) ? $group : $old_group;

		if ( $target > 0 ) {
			$clash = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE group_id = %d AND lang = %s AND element_type = %s AND element_id <> %d LIMIT 1",
					$target,
					$lang,
					$type,
					$id
				)
			);
			if ( $clash ) {
				return 0;
			}
		}

		if ( $existing ) {
			$wpdb->update(
				$table,
				array(
					'group_id'    => $target,
					'lang'        => $lang,
					'source_lang' => $source,
				),
				array( 'id' => (int) $existing['id'] ),
				array( '%d', '%s', '%s' ),
				array( '%d' )
			);
			$group_id = $target;
		} else {
			$wpdb->insert(
				$table,
				array(
					'group_id'     => $target,
					'element_type' => $type,
					'element_id'   => $id,
					'lang'         => $lang,
					'source_lang'  => $source,
				),
				array( '%d', '%s', '%d', '%s', '%s' )
			);
			$row_id = (int) $wpdb->insert_id;
			if ( $row_id <= 0 ) {
				return 0;
			}
			$group_id = $target;
			if ( $group_id <= 0 ) {
				$group_id = $row_id;
				$wpdb->update( $table, array( 'group_id' => $group_id ), array( 'id' => $row_id ), array( '%d' ), array( '%d' ) );
			}
		}

		self::invalidate( $type, $id, array( $old_group, $group_id ) );
		return $group_id;
	}

	/**
	 * Raw record of an element: id, group_id, element_type, element_id, lang, source_lang.
	 */
	public static function row( string $type, int $id ): ?array {
		global $wpdb;

		$key   = self::row_key( $type, $id );
		$found = false;
		$value = wp_cache_get( $key, self::CACHE_GROUP, false, $found );
		if ( $found ) {
			return is_array( $value ) ? $value : null;
		}

		$table = Installer::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, group_id, element_type, element_id, lang, source_lang FROM {$table} WHERE element_type = %s AND element_id = %d", $type, $id ),
			ARRAY_A
		);
		if ( $row ) {
			$row = array(
				'id'           => (int) $row['id'],
				'group_id'     => (int) $row['group_id'],
				'element_type' => (string) $row['element_type'],
				'element_id'   => (int) $row['element_id'],
				'lang'         => (string) $row['lang'],
				'source_lang'  => null === $row['source_lang'] ? null : (string) $row['source_lang'],
			);
		}
		wp_cache_set( $key, $row ? $row : 0, self::CACHE_GROUP );
		return $row ? $row : null;
	}

	/**
	 * Whether the row of an element is in the object cache (found or known missing): row() would
	 * not query.
	 */
	public static function is_cached( string $type, int $id ): bool {
		$found = false;
		wp_cache_get( self::row_key( $type, $id ), self::CACHE_GROUP, false, $found );
		return (bool) $found;
	}

	/**
	 * Whether the members of a group are in the object cache: translation() would not query.
	 */
	public static function is_group_cached( int $group_id ): bool {
		$found = false;
		wp_cache_get( self::group_key( $group_id ), self::CACHE_GROUP, false, $found );
		return (bool) $found;
	}

	/**
	 * Load the rows of many elements and the groups they belong to in two queries and fill the
	 * object cache, so per-element reads on a list page cost no further queries.
	 *
	 * @param int[] $ids
	 */
	public static function prime( string $type, array $ids ): void {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( '' === $type || array() === $ids ) {
			return;
		}
		// What is cached already is not read again (lists printed twice, terms read per post):
		// the rows missing, then the groups of the cached rows that are missing.
		$missing = array();
		$groups  = array();
		foreach ( $ids as $id ) {
			$found  = false;
			$cached = wp_cache_get( self::row_key( $type, $id ), self::CACHE_GROUP, false, $found );
			if ( ! $found ) {
				$missing[] = $id;
			} elseif ( is_array( $cached ) ) {
				$groups[] = (int) $cached['group_id'];
			}
		}
		$ids   = $missing;
		$table = Installer::table();
		$rows  = array() === $ids ? array() : $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, group_id, element_type, element_id, lang, source_lang FROM {$table} WHERE element_type = %s AND element_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( array( $type ), $ids )
			),
			ARRAY_A
		);
		$found = array();
		foreach ( (array) $rows as $row ) {
			$found[ (int) $row['element_id'] ] = true;
			$groups[]                           = (int) $row['group_id'];
			wp_cache_set(
				self::row_key( $type, (int) $row['element_id'] ),
				array(
					'id'           => (int) $row['id'],
					'group_id'     => (int) $row['group_id'],
					'element_type' => (string) $row['element_type'],
					'element_id'   => (int) $row['element_id'],
					'lang'         => (string) $row['lang'],
					'source_lang'  => null === $row['source_lang'] ? null : (string) $row['source_lang'],
				),
				self::CACHE_GROUP
			);
		}
		foreach ( $ids as $id ) {
			if ( ! isset( $found[ $id ] ) ) {
				wp_cache_set( self::row_key( $type, $id ), 0, self::CACHE_GROUP );
			}
		}
		$need = array();
		foreach ( array_unique( $groups ) as $group_id ) {
			$found_group = false;
			wp_cache_get( self::group_key( (int) $group_id ), self::CACHE_GROUP, false, $found_group );
			if ( ! $found_group ) {
				$need[] = (int) $group_id;
			}
		}
		$groups = $need;
		if ( array() === $groups ) {
			return;
		}
		// Term members come with their term_id (AdjustIds gives a term's translation by term_id):
		// no query of their own later.
		$terms   = 0 === strpos( $type, 'tax_' );
		$members = $wpdb->get_results(
			$wpdb->prepare(
				$terms
					? "SELECT g.group_id, g.element_type, g.element_id, g.lang, g.source_lang, tt.term_id FROM {$table} g LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = g.element_id WHERE g.group_id IN (" . implode( ',', array_fill( 0, count( $groups ), '%d' ) ) . ') ORDER BY g.id ASC' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					: "SELECT group_id, element_type, element_id, lang, source_lang FROM {$table} WHERE group_id IN (" . implode( ',', array_fill( 0, count( $groups ), '%d' ) ) . ') ORDER BY id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$groups
			),
			ARRAY_A
		);
		$built = array_fill_keys( $groups, array() );
		foreach ( (array) $members as $m ) {
			if ( $terms && 0 === strpos( (string) $m['element_type'], 'tax_' ) && null !== $m['term_id'] ) {
				wp_cache_set( 'tt_term:' . (int) $m['element_id'], (int) $m['term_id'], self::CACHE_GROUP );
			}
			$built[ (int) $m['group_id'] ][ $m['lang'] ] = array(
				'type'   => (string) $m['element_type'],
				'id'     => (int) $m['element_id'],
				'source' => null === $m['source_lang'] ? null : (string) $m['source_lang'],
			);
		}
		foreach ( $built as $group_id => $list ) {
			wp_cache_set( self::group_key( (int) $group_id ), $list, self::CACHE_GROUP );
		}
	}

	/**
	 * Load, in one query, the rows of the elements whose row is not cached yet (no groups).
	 * Hot paths (loops, menus, get_pages) need only each element's own language.
	 *
	 * @param int[] $ids
	 */
	public static function prime_rows( string $type, array $ids ): void {
		global $wpdb;

		$missing = array();
		foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
			$found = false;
			wp_cache_get( self::row_key( $type, $id ), self::CACHE_GROUP, false, $found );
			if ( ! $found ) {
				$missing[] = $id;
			}
		}
		if ( '' === $type || array() === $missing ) {
			return;
		}
		$table = Installer::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, group_id, element_type, element_id, lang, source_lang FROM {$table} WHERE element_type = %s AND element_id IN (" . implode( ',', array_fill( 0, count( $missing ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( array( $type ), $missing )
			),
			ARRAY_A
		);
		$found_ids = array();
		foreach ( (array) $rows as $row ) {
			$found_ids[ (int) $row['element_id'] ] = true;
			wp_cache_set( self::row_key( $type, (int) $row['element_id'] ), self::normalize_row( $row ), self::CACHE_GROUP );
		}
		foreach ( $missing as $id ) {
			if ( ! isset( $found_ids[ $id ] ) ) {
				wp_cache_set( self::row_key( $type, $id ), 0, self::CACHE_GROUP );
			}
		}
	}

	/**
	 * prime_rows() for elements of several types in one query: [ type => ids ]. For ids that are
	 * unique across the types (term_taxonomy_ids of several taxonomies, post IDs of several post
	 * types), so one `element_id IN` list serves them all.
	 *
	 * @param array<string,int[]> $by_type
	 */
	public static function prime_rows_many( array $by_type ): void {
		global $wpdb;

		$missing = array();
		foreach ( $by_type as $type => $ids ) {
			$type = (string) $type;
			if ( '' === $type ) {
				continue;
			}
			foreach ( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) as $id ) {
				$found = false;
				wp_cache_get( self::row_key( $type, $id ), self::CACHE_GROUP, false, $found );
				if ( ! $found ) {
					$missing[ $type ][] = $id;
				}
			}
		}
		if ( array() === $missing ) {
			return;
		}
		if ( 1 === count( $missing ) ) {
			self::prime_rows( (string) key( $missing ), current( $missing ) );
			return;
		}
		$types = array_keys( $missing );
		$ids   = array_values( array_unique( array_merge( ...array_values( $missing ) ) ) );
		$table = Installer::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, group_id, element_type, element_id, lang, source_lang FROM {$table} WHERE element_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND element_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( $types, $ids )
			),
			ARRAY_A
		);
		$wanted     = array_map( 'array_flip', $missing );
		$found_rows = array();
		foreach ( (array) $rows as $row ) {
			$type = (string) $row['element_type'];
			$id   = (int) $row['element_id'];
			if ( isset( $wanted[ $type ][ $id ] ) ) {
				$found_rows[ $type ][ $id ] = true;
				wp_cache_set( self::row_key( $type, $id ), self::normalize_row( $row ), self::CACHE_GROUP );
			}
		}
		foreach ( $missing as $type => $list ) {
			foreach ( $list as $id ) {
				if ( ! isset( $found_rows[ $type ][ $id ] ) ) {
					wp_cache_set( self::row_key( $type, $id ), 0, self::CACHE_GROUP );
				}
			}
		}
	}

	/**
	 * The rows of posts known by ID only, without loading the posts: [ id => row ], for the posts
	 * of a translatable type (attachments left out) that have one. One query at most, none for IDs
	 * asked before.
	 *
	 * @param int[] $ids
	 */
	public static function post_rows( array $ids ): array {
		global $wpdb;

		$names = array();
		foreach ( get_post_types() as $post_type ) {
			if ( 'attachment' !== $post_type && devorba_is_translatable_post_type( (string) $post_type ) ) {
				$names[] = 'post_' . $post_type;
			}
		}
		sort( $names );
		// "No row" is only true for the types asked for: a plugin that registers one may be off for a
		// while, or the type not translatable, and a persistent cache would keep the answer.
		$none    = 'none:' . md5( implode( ',', $names ) );
		$types   = array();
		$missing = array();
		foreach ( array_unique( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
			$type = wp_cache_get( self::post_key( $id ), self::CACHE_GROUP );
			if ( $none === $type ) {
				continue;
			}
			if ( ! is_string( $type ) || 0 !== strpos( $type, 'post_' ) ) {
				// A post read already names its type, and its row may be cached (listed posts).
				$post = wp_cache_get( $id, 'posts' );
				$name = is_object( $post ) && isset( $post->post_type ) ? 'post_' . $post->post_type : '';
				if ( '' === $name || ! self::is_cached( $name, $id ) ) {
					$missing[] = $id;
					continue;
				}
				$type = $name;
			}
			$types[ $id ] = $type;
		}
		if ( array() !== $missing ) {
			$rows = array();
			if ( array() !== $names ) {
				$table = Installer::table();
				$rows  = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, group_id, element_type, element_id, lang, source_lang FROM {$table} WHERE element_type IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ') AND element_id IN (' . implode( ',', array_fill( 0, count( $missing ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
						array_merge( $names, $missing )
					),
					ARRAY_A
				);
			}
			$got = array();
			foreach ( (array) $rows as $row ) {
				$id         = (int) $row['element_id'];
				$got[ $id ] = (string) $row['element_type'];
				wp_cache_set( self::row_key( $got[ $id ], $id ), self::normalize_row( $row ), self::CACHE_GROUP );
			}
			foreach ( $missing as $id ) {
				wp_cache_set( self::post_key( $id ), $got[ $id ] ?? $none, self::CACHE_GROUP );
			}
			$types += $got;
		}
		$out = array();
		foreach ( $types as $id => $type ) {
			$post_type = substr( $type, 5 );
			$row       = 'attachment' !== $post_type && devorba_is_translatable_post_type( $post_type ) ? self::row( $type, $id ) : null;
			if ( null !== $row ) {
				$out[ $id ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Most terms term_rows() reads at once, and the option set when a site has more.
	 */
	const MAX_TERMS          = 1000;
	const MANY_TERMS_OPTION = 'devorba_many_terms';

	/**
	 * Read the rows of every term of the translatable taxonomies (those without a row included)
	 * and their term_ids, in one query, so a template reading terms one by one costs no query for
	 * each. Only on a site with at most MAX_TERMS of them: a larger one is remembered
	 * (MANY_TERMS_OPTION, dropped by a plugin update) and keeps reading the rows it needs.
	 */
	public static function prime_all_terms(): void {
		global $wpdb;

		// From the autoloaded options: get_option() would query for an option that does not exist.
		if ( ! empty( wp_load_alloptions()[ self::MANY_TERMS_OPTION ] ) ) {
			return;
		}
		$taxonomies = array_values( array_filter( array_map( 'strval', get_taxonomies() ), 'devorba_is_translatable_taxonomy' ) );
		if ( array() === $taxonomies ) {
			return;
		}
		$table    = Installer::table();
		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tt.term_taxonomy_id, tt.term_id, tt.taxonomy, g.id, g.group_id, g.element_type, g.element_id, g.lang, g.source_lang FROM {$wpdb->term_taxonomy} tt LEFT JOIN {$table} g ON g.element_type = CONCAT('tax_', tt.taxonomy) AND g.element_id = tt.term_taxonomy_id WHERE tt.taxonomy IN (" . implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) ) . ') LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( $taxonomies, array( self::MAX_TERMS + 1 ) )
			),
			ARRAY_A
		);
		$wpdb->suppress_errors( $suppress );
		$rows = (array) $rows;
		if ( count( $rows ) > self::MAX_TERMS ) {
			update_option( self::MANY_TERMS_OPTION, 1, true );
		}
		$values = array();
		foreach ( $rows as $row ) {
			$tt                                                       = (int) $row['term_taxonomy_id'];
			$values[ self::row_key( 'tax_' . $row['taxonomy'], $tt ) ] = null === $row['id'] ? 0 : self::normalize_row( $row );
			$values[ 'tt_term:' . $tt ]                               = (int) $row['term_id'];
		}
		if ( array() !== $values ) {
			wp_cache_set_multiple( $values, self::CACHE_GROUP );
		}
	}

	/**
	 * Prime the language rows of a list of posts (translatable types only), one query per type.
	 * With $related, also the groups and the posts of their translations (list screens).
	 *
	 * @param mixed $posts WP_Post objects (other values are ignored).
	 */
	public static function prime_posts( $posts, bool $related = false ): void {
		if ( ! is_array( $posts ) || array() === $posts ) {
			return;
		}
		$by_type = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && devorba_is_translatable_post_type( $post->post_type ) ) {
				$by_type[ $post->post_type ][] = (int) $post->ID;
			}
		}
		if ( ! $related ) {
			foreach ( $by_type as $pt => $ids ) {
				self::prime_rows( 'post_' . $pt, $ids );
			}
			return;
		}
		$ids_all = array();
		foreach ( $by_type as $pt => $ids ) {
			self::prime( 'post_' . $pt, $ids );
			foreach ( $ids as $id ) {
				$ids_all = array_merge( $ids_all, array_values( devorba_get_translations( $id, 'post_' . $pt ) ) );
			}
		}
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$ids_all[] = (int) $post->ID;
			}
		}
		$ids_all = array_unique( $ids_all );
		if ( array() !== $ids_all ) {
			_prime_post_caches( $ids_all, false, false );
		}
	}

	private static function normalize_row( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'group_id'     => (int) $row['group_id'],
			'element_type' => (string) $row['element_type'],
			'element_id'   => (int) $row['element_id'],
			'lang'         => (string) $row['lang'],
			'source_lang'  => null === $row['source_lang'] ? null : (string) $row['source_lang'],
		);
	}

	/**
	 * Members of a group: lang => [ type, id, source ].
	 */
	public static function group( int $group_id ): array {
		global $wpdb;

		$key   = self::group_key( $group_id );
		$found = false;
		$value = wp_cache_get( $key, self::CACHE_GROUP, false, $found );
		if ( $found && is_array( $value ) ) {
			return $value;
		}

		$table  = Installer::table();
		$rows   = $wpdb->get_results(
			$wpdb->prepare( "SELECT element_type, element_id, lang, source_lang FROM {$table} WHERE group_id = %d ORDER BY id ASC", $group_id ),
			ARRAY_A
		);
		$result = array();
		foreach ( (array) $rows as $row ) {
			$result[ $row['lang'] ] = array(
				'type'   => (string) $row['element_type'],
				'id'     => (int) $row['element_id'],
				'source' => null === $row['source_lang'] ? null : (string) $row['source_lang'],
			);
		}
		wp_cache_set( $key, $result, self::CACHE_GROUP );
		return $result;
	}

	/**
	 * Id of the translation of an element in $lang (the element itself when it is in $lang).
	 */
	public static function translation( string $type, int $id, string $lang ): ?int {
		$row = self::row( $type, $id );
		if ( ! $row ) {
			return null;
		}
		$group = self::group( (int) $row['group_id'] );
		if ( isset( $group[ $lang ] ) && $group[ $lang ]['type'] === $type ) {
			return $group[ $lang ]['id'];
		}
		return null;
	}

	/**
	 * Delete the record of an element; the rest of its group is kept.
	 */
	public static function remove( string $type, int $id ): void {
		global $wpdb;

		$existing = self::row( $type, $id );
		if ( ! $existing ) {
			return;
		}
		$wpdb->delete( Installer::table(), array( 'id' => (int) $existing['id'] ), array( '%d' ) );
		self::invalidate( $type, $id, array( (int) $existing['group_id'] ) );
	}
}
