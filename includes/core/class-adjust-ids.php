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
 *   `exclude` and `parent` too). As WPML's query parser (WPML_Query_Parser) does. A term of
 *   another language without a translation in the query's language matches nothing where the
 *   query includes it (NO_TERM; exclusions keep it): WPML's language filter leaves it no post, also
 *   in queries that suppress filters (wp_get_recent_posts()). Menu item queries are left to Menus.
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
 * cache (for term lists: the rows of all the list's terms, of every taxonomy, at the first one not
 * cached; the terms of the main query's posts too), and the translation groups are read only for
 * elements of another language: a page whose elements are all in its language reads no group,
 * and the terms built by a term query filtered to the current language are not looked up (0.9.2
 * re-pilot: no query more than with the setting off on such a page). Nothing runs while the
 * setting is off. What WordPress caches without a language stays as stored: the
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

	/**
	 * Term ID (and term_taxonomy_id) put in place of a term of another language that has no
	 * translation in the language of a query, where the query includes it: no term has it, so the
	 * clause matches no post (WP_Tax_Query: an IN clause without terms, or an AND clause missing
	 * one, gives no results). Not 0 (dropped as empty) nor negative (`cat`: an exclusion).
	 */
	const NO_TERM = PHP_INT_MAX;

	public static function init(): void {
		// Late: arguments set by the theme's own pre_get_posts callbacks are adjusted too.
		add_action( 'pre_get_posts', array( __CLASS__, 'adjust_query' ), 1000 );
		// Early, as WPML (priority 1): later get_term filters see the adjusted term.
		add_filter( 'get_term', array( __CLASS__, 'filter_term' ), 1, 1 );
		add_filter( 'get_terms_args', array( __CLASS__, 'filter_terms_args' ), 10, 1 );
		add_action( 'wp', array( __CLASS__, 'pin_queried_object' ), -1000 );
		// Term lists: their translation rows are read in batch, and what WordPress caches stays exact.
		add_filter( 'terms_clauses', array( __CLASS__, 'mark_terms_clauses' ), PHP_INT_MAX, 3 );
		add_filter( 'terms_pre_query', array( __CLASS__, 'open_term_query' ), PHP_INT_MAX, 2 );
		add_filter( 'get_terms', array( __CLASS__, 'close_term_query' ), 1, 4 );
		add_filter( 'wp_get_object_terms_args', array( __CLASS__, 'open_object_terms' ), PHP_INT_MAX, 1 );
		add_filter( 'get_object_terms', array( __CLASS__, 'close_object_terms' ), 1, 1 );
		add_filter( 'get_the_terms', array( __CLASS__, 'filter_the_terms' ), 1, 1 );
	}

	/**
	 * Term queries running (terms_pre_query), newest last: [ WP_Term_Query, primed, the language
	 * Query filters it to ('' when not filtered) ].
	 *
	 * @var array<int,array{0:\WP_Term_Query,1:bool,2:string}>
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
		// The items of a menu (wp_get_nav_menu_items()): Menus gives each language its menu.
		if ( 'nav_menu_item' === $query->get( 'post_type' ) ) {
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
		$lone      = array();
		$tt_lone   = array();
		$map       = self::term_map( $ids, $lang, $lone );
		$tt_map    = self::tt_map( $tt_ids, $lang, $tt_lone );
		if ( array() === $map && array() === $tt_map && array() === $lone && array() === $tt_lone ) {
			return;
		}
		// Inclusions of a term of another language without a translation match nothing (as WPML,
		// whose language filter leaves them no post); exclusions keep the term.
		$in    = $map + array_fill_keys( $lone, self::NO_TERM );
		$tt_in = $tt_map + array_fill_keys( $tt_lone, self::NO_TERM );
		$cat   = $query->get( 'cat' );
		if ( '' !== $cat && null !== $cat && array() !== $in ) {
			$query->set( 'cat', self::replace_cat( $cat, $map, $in ) );
		}
		$tag_id = $query->get( 'tag_id' );
		if ( self::is_id( $tag_id ) && isset( $in[ (int) $tag_id ] ) ) {
			$query->set( 'tag_id', $in[ (int) $tag_id ] );
		}
		foreach ( self::TERM_LIST_VARS as $var => $taxonomy ) {
			$value = $query->get( $var );
			if ( is_array( $value ) && array() !== $value ) {
				$query->set( $var, self::replace_list( $value, '__not_in' === substr( $var, -8 ) ? $map : $in ) );
			}
		}
		if ( is_array( $tax_query ) ) {
			$query->set( 'tax_query', self::replace_tax_query( $tax_query, $map, $tt_map, $in, $tt_in ) );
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
		if ( self::in_hierarchy_query() ) {
			return $term;
		}
		$lang = Context::current();
		$type = 'tax_' . $term->taxonomy;
		$tt   = (int) $term->term_taxonomy_id;
		if ( ! Translations::is_cached( $type, $tt ) ) {
			// A term built by a term query filtered to the current language is in it already.
			if ( self::in_filtered_term_query( $lang ) ) {
				return $term;
			}
			self::read_all_terms();
		}
		// Not enough for this term yet: read in batch what the terms listed with it need too.
		if ( ! self::is_ready( $type, $tt, $lang ) ) {
			self::prime_term_queries( $type, $tt, $lang );
		}
		$row  = Translations::row( $type, $tt );
		// Untagged terms are in the default language and have no translations.
		if ( null === $row || $row['lang'] === $lang ) {
			return $term;
		}
		// The group with the term_ids of its terms (one query, none when cached).
		Translations::prime( $type, array( $tt ) );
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
	 * query in the admin, or in another language, never gets these terms from the cache. Not the
	 * hierarchy query, whose terms are never adjusted (a result cached before 0.9.4, adjusted, has
	 * the mark in its key, so it is not read again).
	 *
	 * @param mixed $clauses
	 * @param mixed $taxonomies
	 * @param mixed $args
	 * @return mixed
	 */
	public static function mark_terms_clauses( $clauses, $taxonomies = null, $args = null ) {
		if ( ! is_array( $clauses ) || ( is_array( $args ) && Query::is_term_hierarchy_query( $args ) ) || self::$raw > 0 || ! self::active() ) {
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
		self::prune_term_queries();
		// A count builds no term, and ends without setting its terms or reaching close_term_query():
		// never kept, so it cannot stay "running".
		if ( self::is_count( $query ) ) {
			return $terms;
		}
		// Filtered to the current language by Query (its condition is in the SQL): the terms it
		// builds need no lookup.
		$lang                 = Context::current();
		$filtered             = false !== strpos( (string) $query->request, Query::lang_condition( $lang ) ) ? $lang : '';
		self::$term_queries[] = array( $query, false, $filtered );
		// Queries built without get_terms() never reach close_term_query(): keep the last few.
		if ( count( self::$term_queries ) > 8 ) {
			array_shift( self::$term_queries );
		}
		return $terms;
	}

	/**
	 * Drop the term queries that are done (WP_Term_Query sets its terms when it ends; they are null
	 * while it builds them). Queries run without get_terms() (WP_Tax_Query's) never reach
	 * close_term_query(): left open, a later term would read their terms again.
	 */
	private static function prune_term_queries(): void {
		foreach ( self::$term_queries as $i => $open ) {
			if ( null !== $open[0]->terms || self::is_count( $open[0] ) ) {
				unset( self::$term_queries[ $i ] );
			}
		}
		self::$term_queries = array_values( self::$term_queries );
	}

	/**
	 * Whether a term query counts its terms (fields count, wp_count_terms()). Every other kind of
	 * query builds its terms (populate_terms()) and sets them when it ends, also when it finds none.
	 */
	private static function is_count( \WP_Term_Query $query ): bool {
		return isset( $query->query_vars['fields'] ) && 'count' === $query->query_vars['fields'];
	}

	/**
	 * Whether the term query building terms now (the newest one running) is filtered to $lang.
	 */
	private static function in_filtered_term_query( string $lang ): bool {
		self::prune_term_queries();
		$count = count( self::$term_queries );
		return $count > 0 && $lang === self::$term_queries[ $count - 1 ][2];
	}

	/**
	 * Whether the term query building terms now is the one of _get_term_hierarchy(). WordPress
	 * stores its result for every language ({taxonomy}_children), so its terms stay as stored:
	 * adjusted, each term became its translation and the stored map kept the parents of the
	 * language that built it only; child_of and parent then found nothing in the others.
	 */
	private static function in_hierarchy_query(): bool {
		if ( array() === self::$term_queries ) {
			return false;
		}
		self::prune_term_queries();
		$last = end( self::$term_queries );
		return false !== $last && Query::is_term_hierarchy_query( (array) $last[0]->query_vars );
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
	 * Whether this request read the rows of all terms already (Translations::prime_all_terms()).
	 *
	 * @var bool
	 */
	private static $all_terms = false;

	/**
	 * The first term row a page needs and does not have reads those of all terms, once per request.
	 */
	private static function read_all_terms(): void {
		if ( ! self::$all_terms ) {
			self::$all_terms = true;
			Translations::prime_all_terms();
		}
	}

	/**
	 * read_all_terms() when a row of these terms is not cached.
	 *
	 * @param int[] $tts
	 */
	private static function read_all_terms_for( string $type, array $tts ): void {
		foreach ( self::$all_terms ? array() : $tts as $tt ) {
			if ( ! Translations::is_cached( $type, (int) $tt ) ) {
				self::read_all_terms();
				return;
			}
		}
	}

	/**
	 * Forget what this request read (tests: the next call is a new request).
	 *
	 * @internal
	 */
	public static function reset(): void {
		self::$all_terms    = false;
		self::$pending      = array();
		self::$term_queries = array();
		self::$listed       = array();
	}

	/**
	 * Posts whose meta was read with a list (the_posts), whose field values were not looked at yet.
	 *
	 * @var array<int,bool>
	 */
	private static $listed = array();

	/**
	 * Most IDs read ahead from the fields of the listed posts, and longest value looked at.
	 */
	const MAX_AHEAD       = 500;
	const MAX_AHEAD_VALUE = 20000;

	/**
	 * Note the posts of a list: the first ACF field with post IDs reads the rows of the IDs in the
	 * fields of all of them (read_ahead()).
	 *
	 * @param mixed[] $posts
	 */
	public static function note_listed( array $posts ): void {
		if ( empty( Settings::get()['adjust_ids'] ) ) {
			return;
		}
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && count( self::$listed ) < 200 ) {
				self::$listed[ $post->ID ] = true;
			}
		}
	}

	/**
	 * Before the IDs of an ACF field of $post_id are adjusted: read, in one query, the rows of the
	 * IDs in the ACF values of that post and of the posts listed so far, from their cached meta. A
	 * value is taken by its shape (an ID or a list of IDs, with its field key next to it); a
	 * number that is no post costs nothing more.
	 *
	 * @param mixed $post_id
	 */
	public static function read_ahead( $post_id ): void {
		$posts = self::$listed;
		if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$posts[ (int) $post_id ] = true;
		}
		self::$listed = array();
		$ids          = array();
		foreach ( array_keys( $posts ) as $id ) {
			$meta = wp_cache_get( $id, 'post_meta' );
			foreach ( is_array( $meta ) ? $meta : array() as $key => $values ) {
				$value = $values[0] ?? null;
				if ( ! is_string( $value ) || '' === $value || ! isset( $meta[ '_' . $key ][0] ) || 0 !== strpos( (string) $meta[ '_' . $key ][0], 'field_' ) ) {
					continue;
				}
				if ( 0 === strpos( $value, 'a:' ) && strlen( $value ) <= self::MAX_AHEAD_VALUE && is_serialized( $value ) ) {
					$value = unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- the site's own meta, no classes.
				}
				foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
					if ( self::is_id( $item ) && count( $ids ) < self::MAX_AHEAD ) {
						$ids[ (int) $item ] = true;
					}
				}
			}
		}
		if ( array() !== $ids ) {
			Translations::post_rows( array_keys( $ids ) );
		}
	}

	/**
	 * Whether what adjusting a term needs is cached: its row and, for a term of another language,
	 * its translation group.
	 */
	private static function is_ready( string $type, int $tt, string $lang ): bool {
		if ( ! Translations::is_cached( $type, $tt ) ) {
			return false;
		}
		$row = Translations::row( $type, $tt );
		return null === $row || $row['lang'] === $lang || Translations::is_group_cached( (int) $row['group_id'] );
	}

	/**
	 * A term ($type, $tt) of a running term query is not ready (is_ready()): read what every term
	 * of that query needs (newest first) in batch, until the term is.
	 */
	private static function prime_term_queries( string $type, int $tt, string $lang ): void {
		global $wpdb;
		if ( array() !== self::$pending ) {
			$by_tax        = array_map( 'array_keys', self::$pending );
			self::$pending = array();
			self::prime_tts( $by_tax, $lang );
			if ( self::is_ready( $type, $tt, $lang ) ) {
				return;
			}
		}
		self::prune_term_queries();
		for ( $i = count( self::$term_queries ) - 1; $i >= 0; $i-- ) {
			if ( self::$term_queries[ $i ][1] ) {
				continue;
			}
			self::$term_queries[ $i ][1] = true;
			// A query by term IDs: its terms are those (cached by WordPress before it builds them).
			$include = self::$term_queries[ $i ][0]->query_vars['include'] ?? array();
			if ( ! empty( $include ) ) {
				$by_tax = array();
				foreach ( wp_parse_id_list( $include ) as $term_id ) {
					$raw = wp_cache_get( $term_id, 'terms' );
					if ( is_object( $raw ) && isset( $raw->taxonomy, $raw->term_taxonomy_id ) ) {
						$by_tax[ (string) $raw->taxonomy ][] = (int) $raw->term_taxonomy_id;
					}
				}
				self::prime_tts( $by_tax, $lang );
				if ( self::is_ready( $type, $tt, $lang ) ) {
					return;
				}
				continue;
			}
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
			if ( self::is_ready( $type, $tt, $lang ) ) {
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
		$by_type = array();
		foreach ( $by_tax as $taxonomy => $tts ) {
			if ( devorba_is_translatable_taxonomy( (string) $taxonomy ) ) {
				$by_type[ 'tax_' . $taxonomy ] = $tts;
			}
		}
		foreach ( $by_type as $type => $tts ) {
			self::read_all_terms_for( $type, $tts );
		}
		// term_taxonomy_ids are unique across taxonomies: one query for the rows of all.
		Translations::prime_rows_many( $by_type );
		$targets = array();
		$rows    = array();
		foreach ( $by_type as $type => $tts ) {
			$found = self::translated_tts( $type, $tts, $lang );
			if ( array() !== $found ) {
				$rows[ $type ] = array_values( $found );
				$targets       = array_merge( $targets, array_values( $found ) );
			}
		}
		if ( array() === $targets ) {
			return;
		}
		Translations::prime_rows_many( $rows );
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
		// Also before the main query is done (its posts' terms, primed by WP_Query): the first term
		// adjusted later reads the rows of all of them at once.
		if ( 0 === self::$raw && is_array( $terms ) && array() !== $terms && ! empty( Settings::get()['adjust_ids'] ) && Links::adjusts() ) {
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
	 * that stay as they are are left out. One query for a cold cache when all are in $lang, four
	 * at most.
	 *
	 * @param mixed[] $ids
	 * @return array<int,int>
	 */
	public static function post_map( array $ids, string $lang ): array {
		$ids = self::clean_ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		// Rows first, without loading the posts; the groups only of the posts of another language.
		$by_type = array();
		foreach ( Translations::post_rows( $ids ) as $id => $row ) {
			if ( $row['lang'] !== $lang ) {
				$by_type[ $row['element_type'] ][] = $id;
			}
		}
		$targets = array();
		$by_target_type = array();
		foreach ( $by_type as $type => $other ) {
			Translations::prime( $type, $other );
			foreach ( $other as $id ) {
				$target = Translations::translation( $type, $id, $lang );
				if ( null !== $target && $target !== $id ) {
					$targets[ $id ]              = $target;
					$by_target_type[ $type ][]   = $target;
				}
			}
		}
		if ( array() === $targets ) {
			return array();
		}
		_prime_post_caches( array_values( $targets ), false, false );
		// Their own links read their language.
		Translations::prime_rows_many( $by_target_type );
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
	public static function term_map( array $ids, string $lang, ?array &$lone = null ): array {
		$lone = array();
		$ids  = self::clean_ids( $ids );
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
			$untranslated = array();
			$found        = self::translated_tts( 'tax_' . $taxonomy, array_values( $tts ), $lang, $untranslated );
			$untranslated = array_flip( $untranslated );
			foreach ( $tts as $id => $tt ) {
				if ( isset( $found[ $tt ] ) ) {
					$targets[ $id ] = $found[ $tt ];
				} elseif ( isset( $untranslated[ $tt ] ) && ! in_array( (string) $taxonomy, Query::SKIP_TAXONOMIES, true ) ) {
					// Menus (nav_menu) are given per language by Menus: never NO_TERM.
					$lone[] = $id;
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
	public static function tt_map( array $tt_ids, string $lang, ?array &$lone = null ): array {
		global $wpdb;
		$lone   = array();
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
			$untranslated = array();
			$out += self::translated_tts( 'tax_' . $taxonomy, $list, $lang, $untranslated );
			if ( ! in_array( (string) $taxonomy, Query::SKIP_TAXONOMIES, true ) ) {
				$lone = array_merge( $lone, $untranslated );
			}
		}
		return $out;
	}

	/**
	 * Translations in $lang of the elements $ids of $type that are in another language.
	 *
	 * @param int[] $ids
	 * @return array<int,int>
	 */
	private static function translated_tts( string $type, array $ids, string $lang, ?array &$lone = null ): array {
		$lone = array();
		// The rows first: the groups are read only for the elements of another language (none on
		// a page whose terms are all in its language).
		self::read_all_terms_for( $type, $ids );
		Translations::prime_rows( $type, $ids );
		$other = array();
		foreach ( $ids as $id ) {
			$row = Translations::row( $type, (int) $id );
			if ( null !== $row && $row['lang'] !== $lang ) {
				$other[] = (int) $id;
			}
		}
		if ( array() === $other ) {
			return array();
		}
		Translations::prime( $type, $other );
		$out = array();
		foreach ( $other as $id ) {
			$row = Translations::row( $type, $id );
			if ( null === $row ) {
				continue;
			}
			$target = Translations::translation( $type, $id, $lang );
			if ( null !== $target && $target !== $id ) {
				$out[ $id ] = $target;
			} elseif ( null === $target ) {
				$lone[] = $id;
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
	 * A tax_query with its term_id and term_taxonomy_id clauses mapped: NOT IN clauses with
	 * $map / $tt_map, the others with $in / $tt_in (which also turn untranslated terms into
	 * NO_TERM).
	 *
	 * @param array<int,int> $map    Term IDs.
	 * @param array<int,int> $tt_map term_taxonomy_ids.
	 * @param array<int,int> $in     Term IDs, for inclusions.
	 * @param array<int,int> $tt_in  term_taxonomy_ids, for inclusions.
	 */
	private static function replace_tax_query( array $tax_query, array $map, array $tt_map, array $in, array $tt_in ): array {
		foreach ( $tax_query as $key => $clause ) {
			if ( 'relation' === $key || ! is_array( $clause ) ) {
				continue;
			}
			if ( ! isset( $clause['terms'] ) ) {
				$tax_query[ $key ] = self::replace_tax_query( $clause, $map, $tt_map, $in, $tt_in );
				continue;
			}
			$field    = isset( $clause['field'] ) ? (string) $clause['field'] : 'term_id';
			$excludes = isset( $clause['operator'] ) && 'NOT IN' === strtoupper( trim( (string) $clause['operator'] ) );
			$use      = ( 'term_id' === $field || 'id' === $field ) ? ( $excludes ? $map : $in ) : ( 'term_taxonomy_id' === $field ? ( $excludes ? $tt_map : $tt_in ) : array() );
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
	 * A `cat` value with its IDs mapped, signs (exclusions) and format kept: exclusions with
	 * $map, inclusions with $in.
	 *
	 * @param mixed          $cat
	 * @param array<int,int> $map
	 * @param array<int,int> $in
	 * @return mixed
	 */
	private static function replace_cat( $cat, array $map, array $in ) {
		$one = static function ( $id ) use ( $map, $in ) {
			$raw = trim( (string) $id );
			if ( ! preg_match( '/^-?\d+$/', $raw ) ) {
				return $id;
			}
			$n       = abs( (int) $raw );
			$exclude = 0 === strpos( $raw, '-' );
			$use     = $exclude ? $map : $in;
			if ( ! isset( $use[ $n ] ) ) {
				return $id;
			}
			return ( $exclude ? '-' : '' ) . $use[ $n ];
		};
		if ( is_array( $cat ) ) {
			return array_map( $one, $cat );
		}
		if ( is_int( $cat ) ) {
			if ( $cat < 0 ) {
				return isset( $map[ -$cat ] ) ? -$map[ -$cat ] : $cat;
			}
			return isset( $in[ $cat ] ) ? $in[ $cat ] : $cat;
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
