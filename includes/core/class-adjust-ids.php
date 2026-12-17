<?php
/**
 * IDs of another language adjusted to the current one (setting `adjust_ids`, WPML's "Adjust IDs
 * for multilingual functionality", auto_adjust_ids), beyond links (Links): theme and plugin code
 * that passes or reads a fixed ID gets the element of the language being read.
 *
 * - Query arguments (pre_get_posts, every query but the main one): term IDs in `cat` (also the
 *   `category` of get_posts() and wp_get_recent_posts()), `category__in`, `category__and`,
 *   `category__not_in`, `tag_id`, `tag__in`, `tag__and`, `tag__not_in` and `tax_query` clauses
 *   by `term_id` or `term_taxonomy_id`; post IDs in `p`, `page_id`, `post__in`, `post__not_in`,
 *   `post_parent`, `post_parent__in` and `post_parent__not_in` (so get_pages() `include`,
 *   `exclude` and `parent` too). As WPML's query parser (WPML_Query_Parser) does.
 * - get_term (WPML's get_term_adjust_id, WPML_Term_Adjust_Id): a term of another language read by
 *   ID becomes its translation, so get_term(), get_category(), get_term_by( 'id' ) and the terms
 *   that get_terms() builds through get_term() are in the current language.
 * - get_the_terms() (so get_the_category(), get_the_tags(), the_terms()): the terms of a post in
 *   the current language. wp_get_object_terms() and wp_get_post_terms() give the stored terms,
 *   unlike WPML: WordPress and plugins cache their result per object, not per language
 *   (update_object_term_cache(), get_the_terms(), is_object_in_term()), and the admin would
 *   then read, and save, the terms of another language.
 * - get_terms arguments `include`, `exclude`, `exclude_tree`, `child_of` and `parent`.
 *
 * Posts read by ID (get_post(), get_the_title( <ID> )) are not adjusted, as with WPML: WordPress
 * has no filter there and WPML adds none. Attachments are left alone (as Links does).
 *
 * Only where Links::adjusts() says so (front-end pages and AJAX, not the admin, REST, cron, WP-CLI,
 * XML-RPC, core sitemaps or without_adjust()), and on pages only once the request is parsed and
 * its main query run (the `wp` action): routing, the main query and its queried object stay
 * exactly what the URL asked for. An ID without a translation in the current language (or
 * whose post translation is not viewable) is kept. Lookups are batched through the translations
 * cache (for term lists: the rows of all the list's terms at the first one not cached); nothing
 * runs while the setting is off. What WordPress caches without a language stays as stored: the
 * terms of objects are read as stored, and term queries run while adjusting are cached under a
 * key of their own per language.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class AdjustIds {

	/**
	 * Query vars holding one post ID.
	 */
	const POST_VARS = array( 'p', 'page_id', 'post_parent' );

	/**
	 * Query vars holding lists of post IDs.
	 */
	const POST_LIST_VARS = array( 'post__in', 'post__not_in', 'post_parent__in', 'post_parent__not_in' );

	/**
	 * Query vars holding lists of term IDs: var => taxonomy.
	 */
	const TERM_LIST_VARS = array(
		'category__in'     => 'category',
		'category__and'    => 'category',
		'category__not_in' => 'category',
		'tag__in'          => 'post_tag',
		'tag__and'         => 'post_tag',
		'tag__not_in'      => 'post_tag',
	);

	/**
	 * get_terms arguments holding term IDs.
	 */
	const TERMS_ARGS = array( 'include', 'exclude', 'exclude_tree', 'child_of', 'parent' );

	public static function init(): void {
		// Late: arguments set by the theme's own pre_get_posts callbacks are adjusted too.
		add_action( 'pre_get_posts', array( __CLASS__, 'adjust_query' ), 1000 );
		// Early, as WPML (priority 1): later get_term filters see the adjusted term.
		add_filter( 'get_term', array( __CLASS__, 'filter_term' ), 1, 1 );
		add_filter( 'get_terms_args', array( __CLASS__, 'filter_terms_args' ), 10, 1 );
		add_action( 'wp', array( __CLASS__, 'pin_queried_object' ), -1000 );
		// Term lists: their translation rows are read in batch, and what WordPress caches stays exact.
		add_filter( 'terms_clauses', array( __CLASS__, 'mark_terms_clauses' ), PHP_INT_MAX, 1 );
		add_filter( 'terms_pre_query', array( __CLASS__, 'open_term_query' ), PHP_INT_MAX, 2 );
		add_filter( 'get_terms', array( __CLASS__, 'close_term_query' ), 1, 4 );
		add_filter( 'wp_get_object_terms_args', array( __CLASS__, 'open_object_terms' ), PHP_INT_MAX, 1 );
		add_filter( 'get_object_terms', array( __CLASS__, 'close_object_terms' ), 1, 1 );
		add_filter( 'get_the_terms', array( __CLASS__, 'filter_the_terms' ), 1, 1 );
	}

	/**
	 * Term queries running (terms_pre_query), newest last: [ WP_Term_Query, primed ].
	 *
	 * @var array<int,array{0:\WP_Term_Query,1:bool}>
	 */
	private static $term_queries = array();

	/**
	 * Depth of wp_get_object_terms() calls: their terms are read as stored. WordPress, and plugins,
	 * cache what it returns per object ({taxonomy}_relationships: update_object_term_cache(),
	 * get_the_terms(), is_object_in_term()), not per language; get_the_terms() adjusts on the way
	 * out.
	 *
	 * @var int
	 */
	private static $raw = 0;

	/**
	 * term_taxonomy_ids of terms wp_get_object_terms() returned while adjusting, whose rows are
	 * read in batch at the first term not cached (taxonomy => [ tt => true ]).
	 *
	 * @var array<string,array<int,bool>>
	 */
	private static $pending = array();

	/**
	 * Whether IDs are adjusted now: Links::adjusts(), and on a page the main query is done.
	 */
	public static function active(): bool {
		if ( empty( Settings::get()['adjust_ids'] ) || ! Links::adjusts() ) {
			return false;
		}
		return wp_doing_ajax() || did_action( 'wp' ) > 0;
	}

	/**
	 * wp (first): the queried term of a term archive is read once, exactly, so a later
	 * get_queried_object() is the term the URL asked for, never its translation.
	 *
	 * @param mixed $wp
	 */
	public static function pin_queried_object( $wp = null ): void {
		global $wp_query;
		if ( empty( Settings::get()['adjust_ids'] ) || ! $wp_query instanceof \WP_Query || ! ( $wp_query->is_category() || $wp_query->is_tag() || $wp_query->is_tax() ) ) {
			return;
		}
		Links::without_adjust(
			static function () use ( $wp_query ) {
				return $wp_query->get_queried_object();
			}
		);
	}

	/**
	 * pre_get_posts: the ID arguments of a secondary query, in the language of the query (the
	 * current one, or its devorba_lang).
	 *
	 * @param mixed $query
	 */
	public static function adjust_query( $query ): void {
		if ( ! $query instanceof \WP_Query || $query->is_main_query() || ! self::active() ) {
			return;
		}
		$lang = Query::target_language( $query->get( Query::ARG ) );
		if ( null === $lang ) {
			return;
		}

		// Post IDs.
		$ids = array();
		foreach ( self::POST_VARS as $var ) {
			$ids[] = $query->get( $var );
		}
		foreach ( self::POST_LIST_VARS as $var ) {
			$ids = array_merge( $ids, self::id_list( $query->get( $var ) ) );
		}
		$map = self::post_map( $ids, $lang );
		if ( array() !== $map ) {
			foreach ( self::POST_VARS as $var ) {
				$value = $query->get( $var );
				if ( self::is_id( $value ) && isset( $map[ (int) $value ] ) ) {
					$query->set( $var, $map[ (int) $value ] );
				}
			}
			foreach ( self::POST_LIST_VARS as $var ) {
				$value = $query->get( $var );
				if ( is_array( $value ) && array() !== $value ) {
					$query->set( $var, self::replace_list( $value, $map ) );
				}
			}
		}

		// Term IDs.
		$ids = array_merge( self::cat_ids( $query->get( 'cat' ) ), array( $query->get( 'tag_id' ) ) );
		foreach ( array_keys( self::TERM_LIST_VARS ) as $var ) {
			$ids = array_merge( $ids, self::id_list( $query->get( $var ) ) );
		}
		$tax_query = $query->get( 'tax_query' );
		$tt_ids    = array();
		if ( is_array( $tax_query ) ) {
			self::collect_tax_query_ids( $tax_query, $ids, $tt_ids );
		}
		$map    = self::term_map( $ids, $lang );
		$tt_map = self::tt_map( $tt_ids, $lang );
		if ( array() === $map && array() === $tt_map ) {
			return;
		}
		$cat = $query->get( 'cat' );
		if ( '' !== $cat && null !== $cat && array() !== $map ) {
			$query->set( 'cat', self::replace_cat( $cat, $map ) );
		}
		$tag_id = $query->get( 'tag_id' );
		if ( self::is_id( $tag_id ) && isset( $map[ (int) $tag_id ] ) ) {
			$query->set( 'tag_id', $map[ (int) $tag_id ] );
		}
		foreach ( array_keys( self::TERM_LIST_VARS ) as $var ) {
			$value = $query->get( $var );
			if ( is_array( $value ) && array() !== $value ) {
				$query->set( $var, self::replace_list( $value, $map ) );
			}
		}
		if ( is_array( $tax_query ) ) {
			$query->set( 'tax_query', self::replace_tax_query( $tax_query, $map, $tt_map ) );
		}
	}

	/**
	 * get_term: a term of another language becomes its translation in the current language.
	 *
	 * @param mixed $term
	 * @return mixed
	 */
	public static function filter_term( $term ) {
		if ( self::$raw > 0 || ! $term instanceof \WP_Term || ! devorba_is_translatable_taxonomy( $term->taxonomy ) || ! self::active() ) {
			return $term;
		}
		$lang = Context::current();
		$type = 'tax_' . $term->taxonomy;
		$tt   = (int) $term->term_taxonomy_id;
		if ( ! Translations::is_cached( $type, $tt ) ) {
			self::prime_term_queries( $type, $tt, $lang );
		}
		$row  = Translations::row( $type, $tt );
		// Untagged terms are in the default language and have no translations.
		if ( null === $row || $row['lang'] === $lang ) {
			return $term;
		}
		$target = Translations::translation( $type, $tt, $lang );
		if ( null === $target || $target === $tt ) {
			return $term;
		}
		$term_ids = self::term_ids_of( array( $target ) );
		if ( ! isset( $term_ids[ $target ] ) ) {
			return $term;
		}
		$translation = Links::without_adjust(
			static function () use ( $term_ids, $target, $term ) {
				return get_term( $term_ids[ $target ], $term->taxonomy );
			}
		);
		return $translation instanceof \WP_Term ? $translation : $term;
	}

	/**
	 * terms_clauses (last): a term query run while terms are adjusted gets a mark in its SQL, so
	 * WordPress caches its (adjusted) result under a key of its own, per language: the same
	 * query in the admin, or in another language, never gets these terms from the cache.
	 *
	 * @param mixed $clauses
	 * @return mixed
	 */
	public static function mark_terms_clauses( $clauses ) {
		if ( ! is_array( $clauses ) || self::$raw > 0 || ! self::active() ) {
			return $clauses;
		}
		$clauses['join'] = ( isset( $clauses['join'] ) ? (string) $clauses['join'] : '' ) . ' /* devorba_adjust:' . preg_replace( '/[^a-z0-9_-]/', '', Context::current() ) . ' */';
		return $clauses;
	}

	/**
	 * terms_pre_query (last): a term query starts building its terms (through get_term()). Kept
	 * so that the first term whose translation row is not cached reads the rows of all its
	 * terms at once (prime_term_queries()).
	 *
	 * @param mixed $terms
	 * @param mixed $query
	 * @return mixed
	 */
	public static function open_term_query( $terms, $query = null ) {
		if ( null !== $terms || ! $query instanceof \WP_Term_Query || self::$raw > 0 || ! self::active() ) {
			return $terms;
		}
		self::$term_queries[] = array( $query, false );
		// Queries built without get_terms() never reach close_term_query(): keep the last few.
		if ( count( self::$term_queries ) > 8 ) {
			array_shift( self::$term_queries );
		}
		return $terms;
	}

	/**
	 * get_terms (first): the term query is done.
	 *
	 * @param mixed $terms
	 * @param mixed $taxonomies
	 * @param mixed $args
	 * @param mixed $query
	 * @return mixed
	 */
	public static function close_term_query( $terms, $taxonomies = null, $args = null, $query = null ) {
		foreach ( self::$term_queries as $i => $open ) {
			if ( $open[0] === $query ) {
				self::$term_queries = array_slice( self::$term_queries, 0, $i );
				break;
			}
		}
		return $terms;
	}

	/**
	 * A term ($type, $tt) of a running term query has no cached row: read the rows of every term
	 * of that query (newest first) in batch, until the term's row is cached.
	 */
	private static function prime_term_queries( string $type, int $tt, string $lang ): void {
		global $wpdb;
		if ( array() !== self::$pending ) {
			$by_tax        = array_map( 'array_keys', self::$pending );
			self::$pending = array();
			self::prime_tts( $by_tax, $lang );
			if ( Translations::is_cached( $type, $tt ) ) {
				return;
			}
		}
		for ( $i = count( self::$term_queries ) - 1; $i >= 0; $i-- ) {
			if ( self::$term_queries[ $i ][1] ) {
				continue;
			}
			self::$term_queries[ $i ][1] = true;
			$sql  = (string) self::$term_queries[ $i ][0]->request;
			$from = strpos( $sql, 'FROM ' . $wpdb->terms . ' AS t ' );
			if ( false === $from ) {
				continue;
			}
			// The same query, for the term_taxonomy_id and taxonomy of its terms (no DISTINCT: an
			// ORDER BY on a column not selected is refused with it; repeats are harmless).
			$suppress = $wpdb->suppress_errors( true );
			$rows     = $wpdb->get_results( 'SELECT tt.term_taxonomy_id, tt.taxonomy ' . substr( $sql, $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- WordPress's own query.
			$wpdb->suppress_errors( $suppress );
			$by_tax = array();
			foreach ( (array) $rows as $row ) {
				$by_tax[ (string) $row['taxonomy'] ][] = (int) $row['term_taxonomy_id'];
			}
			self::prime_tts( $by_tax, $lang );
			if ( Translations::is_cached( $type, $tt ) ) {
				return;
			}
		}
	}

	/**
	 * Read in batch what adjusting these terms needs: their rows and groups, the rows of their
	 * translations in $lang, the term IDs of those and the terms themselves.
	 *
	 * @param array<string,int[]> $by_tax taxonomy => term_taxonomy_ids.
	 */
	private static function prime_tts( array $by_tax, string $lang ): void {
		$targets = array();
		foreach ( $by_tax as $taxonomy => $tts ) {
			if ( ! devorba_is_translatable_taxonomy( (string) $taxonomy ) ) {
				continue;
			}
			$type  = 'tax_' . $taxonomy;
			$found = self::translated_tts( $type, $tts, $lang );
			if ( array() !== $found ) {
				Translations::prime_rows( $type, array_values( $found ) );
				$targets = array_merge( $targets, array_values( $found ) );
			}
		}
		if ( array() === $targets ) {
			return;
		}
		$term_ids = self::term_ids_of( $targets );
		if ( array() !== $term_ids ) {
			_prime_term_caches( array_values( $term_ids ), false );
		}
	}

	/**
	 * Read in batch what adjusting a list of terms needs (prime_tts()).
	 *
	 * @param mixed $terms
	 */
	private static function prime_terms( $terms, string $lang ): void {
		$by_tax = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$by_tax[ $term->taxonomy ][] = (int) $term->term_taxonomy_id;
			}
		}
		if ( array() !== $by_tax ) {
			self::prime_tts( $by_tax, $lang );
		}
	}

	/**
	 * wp_get_object_terms_args (last): the terms of objects are read as stored (see $raw).
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public static function open_object_terms( $args ) {
		self::$raw++;
		return $args;
	}

	/**
	 * get_object_terms (first): the wp_get_object_terms() call is done. While adjusting, its terms
	 * are noted, so that the first one get_the_terms() (or get_term()) adjusts reads the rows of
	 * all of them at once.
	 *
	 * @param mixed $terms
	 * @return mixed
	 */
	public static function close_object_terms( $terms ) {
		self::$raw = max( 0, self::$raw - 1 );
		if ( 0 === self::$raw && is_array( $terms ) && array() !== $terms && self::active() ) {
			foreach ( $terms as $term ) {
				if ( $term instanceof \WP_Term && count( self::$pending[ $term->taxonomy ] ?? array() ) < 2000 ) {
					self::$pending[ $term->taxonomy ][ (int) $term->term_taxonomy_id ] = true;
				}
			}
		}
		return $terms;
	}

	/**
	 * get_the_terms (first): the terms of a post, in the current language (they come as stored
	 * from wp_get_object_terms(), or adjusted by get_term() from the relationships cache).
	 *
	 * @param mixed $terms
	 * @return mixed
	 */
	public static function filter_the_terms( $terms ) {
		if ( ! is_array( $terms ) || array() === $terms || self::$raw > 0 || ! self::active() ) {
			return $terms;
		}
		self::prime_terms( $terms, Context::current() );
		foreach ( $terms as $key => $term ) {
			$terms[ $key ] = self::filter_term( $term );
		}
		return $terms;
	}

	/**
	 * get_terms_args: the term IDs of include, exclude, exclude_tree, child_of and parent.
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public static function filter_terms_args( $args ) {
		if ( ! is_array( $args ) || ! self::active() ) {
			return $args;
		}
		$lang = Query::target_language( $args[ Query::ARG ] ?? null );
		if ( null === $lang ) {
			return $args;
		}
		$ids = array();
		foreach ( self::TERMS_ARGS as $key ) {
			if ( isset( $args[ $key ] ) ) {
				$ids = array_merge( $ids, self::id_list( $args[ $key ] ) );
			}
		}
		$map = self::term_map( $ids, $lang );
		if ( array() === $map ) {
			return $args;
		}
		foreach ( self::TERMS_ARGS as $key ) {
			if ( ! isset( $args[ $key ] ) || '' === $args[ $key ] ) {
				continue;
			}
			if ( is_array( $args[ $key ] ) ) {
				$args[ $key ] = self::replace_list( $args[ $key ], $map );
			} elseif ( self::is_id( $args[ $key ] ) ) {
				$args[ $key ] = $map[ (int) $args[ $key ] ] ?? $args[ $key ];
			} elseif ( is_string( $args[ $key ] ) ) {
				// A comma or space separated list (wp_parse_id_list()).
				$args[ $key ] = implode( ',', self::replace_list( wp_parse_id_list( $args[ $key ] ), $map ) );
			}
		}
		return $args;
	}

	/**
	 * Post IDs of another language => their translation in $lang: translatable posts (not
	 * attachments) whose translation is publicly viewable or readable by the current user. IDs
	 * that stay as they are are left out. Three queries at most for a cold cache.
	 *
	 * @param mixed[] $ids
	 * @return array<int,int>
	 */
	public static function post_map( array $ids, string $lang ): array {
		$ids = self::clean_ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		_prime_post_caches( $ids, false, false );
		$by_type = array();
		foreach ( $ids as $id ) {
			$type = get_post_type( $id );
			if ( is_string( $type ) && 'attachment' !== $type && devorba_is_translatable_post_type( $type ) ) {
				$by_type[ 'post_' . $type ][] = $id;
			}
		}
		$targets = array();
		foreach ( $by_type as $type => $list ) {
			Translations::prime( $type, $list );
			foreach ( $list as $id ) {
				$row = Translations::row( $type, $id );
				if ( null === $row || $row['lang'] === $lang ) {
					continue;
				}
				$target = Translations::translation( $type, $id, $lang );
				if ( null !== $target && $target !== $id ) {
					$targets[ $id ] = $target;
				}
			}
		}
		if ( array() === $targets ) {
			return array();
		}
		_prime_post_caches( array_values( $targets ), false, false );
		$out = array();
		foreach ( $targets as $id => $target ) {
			$post = get_post( $target );
			if ( $post instanceof \WP_Post && ( is_post_publicly_viewable( $post ) || current_user_can( 'read_post', $target ) ) ) {
				$out[ $id ] = $target;
			}
		}
		return $out;
	}

	/**
	 * Term IDs of another language => the term ID of their translation in $lang (translatable
	 * taxonomies only). IDs that stay as they are are left out.
	 *
	 * @param mixed[] $ids
	 * @return array<int,int>
	 */
	public static function term_map( array $ids, string $lang ): array {
		$ids = self::clean_ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		$terms = Links::without_adjust(
			static function () use ( $ids ) {
				_prime_term_caches( $ids, false );
				$out = array();
				foreach ( $ids as $id ) {
					$term = get_term( $id );
					if ( $term instanceof \WP_Term ) {
						$out[ $id ] = $term;
					}
				}
				return $out;
			}
		);
		$by_tax = array();
		foreach ( $terms as $id => $term ) {
			if ( devorba_is_translatable_taxonomy( $term->taxonomy ) ) {
				$by_tax[ $term->taxonomy ][ $id ] = (int) $term->term_taxonomy_id;
			}
		}
		$targets = array();
		foreach ( $by_tax as $taxonomy => $tts ) {
			$found = self::translated_tts( 'tax_' . $taxonomy, array_values( $tts ), $lang );
			foreach ( $tts as $id => $tt ) {
				if ( isset( $found[ $tt ] ) ) {
					$targets[ $id ] = $found[ $tt ];
				}
			}
		}
		if ( array() === $targets ) {
			return array();
		}
		$term_ids = self::term_ids_of( array_values( $targets ) );
		$out      = array();
		foreach ( $targets as $id => $tt ) {
			if ( isset( $term_ids[ $tt ] ) && $term_ids[ $tt ] !== $id ) {
				$out[ $id ] = $term_ids[ $tt ];
			}
		}
		return $out;
	}

	/**
	 * term_taxonomy_ids of another language => the term_taxonomy_id of their translation in $lang.
	 *
	 * @param mixed[] $tt_ids
	 * @return array<int,int>
	 */
	public static function tt_map( array $tt_ids, string $lang ): array {
		global $wpdb;
		$tt_ids = self::clean_ids( $tt_ids );
		if ( array() === $tt_ids ) {
			return array();
		}
		$taxonomies = $wpdb->get_results( 'SELECT term_taxonomy_id, taxonomy FROM ' . $wpdb->term_taxonomy . ' WHERE term_taxonomy_id IN (' . implode( ',', $tt_ids ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integers.
		$by_tax     = array();
		foreach ( (array) $taxonomies as $row ) {
			if ( devorba_is_translatable_taxonomy( (string) $row['taxonomy'] ) ) {
				$by_tax[ (string) $row['taxonomy'] ][] = (int) $row['term_taxonomy_id'];
			}
		}
		$out = array();
		foreach ( $by_tax as $taxonomy => $list ) {
			$out += self::translated_tts( 'tax_' . $taxonomy, $list, $lang );
		}
		return $out;
	}

	/**
	 * Translations in $lang of the elements $ids of $type that are in another language.
	 *
	 * @param int[] $ids
	 * @return array<int,int>
	 */
	private static function translated_tts( string $type, array $ids, string $lang ): array {
		Translations::prime( $type, $ids );
		$out = array();
		foreach ( $ids as $id ) {
			$row = Translations::row( $type, $id );
			if ( null === $row || $row['lang'] === $lang ) {
				continue;
			}
			$target = Translations::translation( $type, $id, $lang );
			if ( null !== $target && $target !== $id ) {
				$out[ $id ] = $target;
			}
		}
		return $out;
	}

	/**
	 * term_id of each term_taxonomy_id (object cache, one query for the missing ones).
	 *
	 * @param int[] $tt_ids
	 * @return array<int,int>
	 */
	private static function term_ids_of( array $tt_ids ): array {
		global $wpdb;
		$out     = array();
		$missing = array();
		foreach ( self::clean_ids( $tt_ids ) as $tt ) {
			$found = false;
			$id    = wp_cache_get( 'tt_term:' . $tt, Translations::CACHE_GROUP, false, $found );
			if ( $found ) {
				if ( (int) $id > 0 ) {
					$out[ $tt ] = (int) $id;
				}
			} else {
				$missing[] = $tt;
			}
		}
		if ( array() !== $missing ) {
			$rows = $wpdb->get_results( 'SELECT term_taxonomy_id, term_id FROM ' . $wpdb->term_taxonomy . ' WHERE term_taxonomy_id IN (' . implode( ',', $missing ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integers.
			$got  = array();
			foreach ( (array) $rows as $row ) {
				$got[ (int) $row['term_taxonomy_id'] ] = (int) $row['term_id'];
			}
			foreach ( $missing as $tt ) {
				wp_cache_set( 'tt_term:' . $tt, $got[ $tt ] ?? 0, Translations::CACHE_GROUP );
				if ( isset( $got[ $tt ] ) ) {
					$out[ $tt ] = $got[ $tt ];
				}
			}
		}
		return $out;
	}

	/**
	 * Term IDs of the tax_query clauses by term_id (the default field) or term_taxonomy_id.
	 *
	 * @param int[] $ids    Collected term IDs.
	 * @param int[] $tt_ids Collected term_taxonomy_ids.
	 */
	private static function collect_tax_query_ids( array $tax_query, array &$ids, array &$tt_ids ): void {
		foreach ( $tax_query as $key => $clause ) {
			if ( 'relation' === $key || ! is_array( $clause ) ) {
				continue;
			}
			if ( ! isset( $clause['terms'] ) ) {
				self::collect_tax_query_ids( $clause, $ids, $tt_ids );
				continue;
			}
			$field = isset( $clause['field'] ) ? (string) $clause['field'] : 'term_id';
			if ( 'term_id' === $field || 'id' === $field ) {
				$ids = array_merge( $ids, self::id_list( $clause['terms'] ) );
			} elseif ( 'term_taxonomy_id' === $field ) {
				$tt_ids = array_merge( $tt_ids, self::id_list( $clause['terms'] ) );
			}
		}
	}

	/**
	 * A tax_query with its term_id and term_taxonomy_id clauses mapped.
	 *
	 * @param array<int,int> $map    Term IDs.
	 * @param array<int,int> $tt_map term_taxonomy_ids.
	 */
	private static function replace_tax_query( array $tax_query, array $map, array $tt_map ): array {
		foreach ( $tax_query as $key => $clause ) {
			if ( 'relation' === $key || ! is_array( $clause ) ) {
				continue;
			}
			if ( ! isset( $clause['terms'] ) ) {
				$tax_query[ $key ] = self::replace_tax_query( $clause, $map, $tt_map );
				continue;
			}
			$field = isset( $clause['field'] ) ? (string) $clause['field'] : 'term_id';
			$use   = ( 'term_id' === $field || 'id' === $field ) ? $map : ( 'term_taxonomy_id' === $field ? $tt_map : array() );
			if ( array() === $use ) {
				continue;
			}
			if ( is_array( $clause['terms'] ) ) {
				$tax_query[ $key ]['terms'] = self::replace_list( $clause['terms'], $use );
			} elseif ( self::is_id( $clause['terms'] ) ) {
				$tax_query[ $key ]['terms'] = $use[ (int) $clause['terms'] ] ?? $clause['terms'];
			} elseif ( is_string( $clause['terms'] ) ) {
				$tax_query[ $key ]['terms'] = self::replace_list( wp_parse_id_list( $clause['terms'] ), $use );
			}
		}
		return $tax_query;
	}

	/**
	 * Term IDs of a `cat` value ("1,-3", an integer or a list), without their sign.
	 *
	 * @param mixed $cat
	 * @return int[]
	 */
	private static function cat_ids( $cat ): array {
		if ( is_int( $cat ) || ( is_string( $cat ) && '' !== $cat ) ) {
			$cat = preg_split( '/[,\s]+/', (string) $cat );
		}
		if ( ! is_array( $cat ) ) {
			return array();
		}
		$out = array();
		foreach ( $cat as $id ) {
			if ( is_scalar( $id ) && preg_match( '/^-?\d+$/', trim( (string) $id ) ) ) {
				$out[] = abs( (int) $id );
			}
		}
		return $out;
	}

	/**
	 * A `cat` value with its IDs mapped, signs (exclusions) and format kept.
	 *
	 * @param mixed          $cat
	 * @param array<int,int> $map
	 * @return mixed
	 */
	private static function replace_cat( $cat, array $map ) {
		$one = static function ( $id ) use ( $map ) {
			$raw = trim( (string) $id );
			if ( ! preg_match( '/^-?\d+$/', $raw ) ) {
				return $id;
			}
			$n = abs( (int) $raw );
			if ( ! isset( $map[ $n ] ) ) {
				return $id;
			}
			return ( 0 === strpos( $raw, '-' ) ? '-' : '' ) . $map[ $n ];
		};
		if ( is_array( $cat ) ) {
			return array_map( $one, $cat );
		}
		if ( is_int( $cat ) ) {
			return isset( $map[ $cat ] ) ? $map[ $cat ] : $cat;
		}
		return implode( ',', array_map( $one, (array) preg_split( '/\s*,\s*/', trim( (string) $cat ) ) ) );
	}

	/**
	 * A list of IDs with the mapped ones replaced (order and value types kept).
	 *
	 * @param array<int,int> $map
	 */
	private static function replace_list( array $list, array $map ): array {
		foreach ( $list as $key => $value ) {
			if ( self::is_id( $value ) && isset( $map[ (int) $value ] ) ) {
				$list[ $key ] = is_string( $value ) ? (string) $map[ (int) $value ] : $map[ (int) $value ];
			}
		}
		return $list;
	}

	/**
	 * IDs of a list value: an array, or a comma/space separated string.
	 *
	 * @param mixed $value
	 * @return mixed[]
	 */
	private static function id_list( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( self::is_id( $value ) ) {
			return array( $value );
		}
		return is_string( $value ) && '' !== $value ? wp_parse_id_list( $value ) : array();
	}

	/**
	 * Whether a value is a positive ID (integer or digit string).
	 *
	 * @param mixed $value
	 */
	private static function is_id( $value ): bool {
		return ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && preg_match( '/^\d+$/', $value ) && (int) $value > 0 );
	}

	/**
	 * Positive, unique integer IDs.
	 *
	 * @param mixed[] $ids
	 * @return int[]
	 */
	private static function clean_ids( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( self::is_id( $id ) ) {
				$out[ (int) $id ] = true;
			}
		}
		return array_keys( $out );
	}
}
