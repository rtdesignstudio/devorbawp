<?php
/**
 * Language filtering of posts (WP_Query), terms (get_terms) and pages (get_pages).
 *
 * An element is visible in language L when it has a translations row with lang = L,
 * or has no row at all and L is the default language. Non-translatable types always pass.
 * One LEFT JOIN on the unique (element_type, element_id) index is added per query.
 *
 * get_posts() is NOT filtered by default (WordPress sets suppress_filters=true for it, same as WPML);
 * pass suppress_filters => false to filter it.
 *
 * get_pages(): WordPress 6.3+ runs a WP_Query, marked through get_pages_query_args (devorba_lang is
 * forwarded) and filtered through posts_clauses; the get_pages result filter then does nothing.
 * Older cores run direct SQL, filtered by the result filter with the cached language rows.
 *
 * Explicit query argument `devorba_lang` ('all' or a language code) overrides the
 * current language for that query ('all' disables filtering). On a query that shows every
 * language, `devorba_lang_not` (array of codes) leaves those languages out.
 *
 * The previous/next post (get_adjacent_post(), which runs its own SQL) is in the current language.
 *
 * Comments (WP_Comment_Query, so get_comments() and the Recent Comments widget) are filtered on the
 * front end by the language of their post, unless the query names its post (post_id, post__in).
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class Query {

	const ARG   = 'devorba_lang';
	const ALIAS = 'devorba_t';

	/**
	 * Query argument listing languages to leave out of a query that shows every language (the
	 * sitemaps leave the hidden languages out). Only active codes other than the default language
	 * count; a query filtered by one language ignores it.
	 */
	const EXCLUDE_ARG = 'devorba_lang_not';

	/**
	 * Alias of the translations table joined to comment queries.
	 */
	const COMMENT_ALIAS = 'devorba_ct';

	/**
	 * Alias of the posts table joined to comment queries (the commented post).
	 */
	const COMMENT_POSTS_ALIAS = 'devorba_cp';

	/**
	 * Post types and taxonomies that are never filtered here: menus, and block templates, which
	 * Menus and Blocks resolve per language (the fallback to the default language needs every
	 * language's row to be visible to the template lookups).
	 */
	const SKIP_POST_TYPES = array( 'nav_menu_item', 'wp_template', 'wp_template_part' );
	const SKIP_TAXONOMIES = array( 'nav_menu' );

	/**
	 * Query vars that address one specific post by ID, path or attachment slug: these are
	 * not filtered. By ID, the language check belongs to Router (language 404); a path
	 * (pagename) is resolved per language by Slugs, which sets the ID the query uses.
	 * `name` is filtered: a slug may be shared by translations (Slugs).
	 */
	const SINGLE_VARS = array( 'p', 'page_id', 'pagename', 'attachment', 'attachment_id' );

	public static function init(): void {
		add_filter( 'posts_clauses', array( __CLASS__, 'filter_posts_clauses' ), 10, 2 );
		add_filter( 'terms_clauses', array( __CLASS__, 'filter_terms_clauses' ), 10, 3 );
		add_filter( 'get_pages_query_args', array( __CLASS__, 'filter_get_pages_query_args' ), 10, 2 );
		add_filter( 'get_pages', array( __CLASS__, 'filter_pages' ), 10, 2 );
		// Front end: load the language rows of every listed post in one query (main and secondary loops).
		add_filter( 'the_posts', array( __CLASS__, 'prime_listed_posts' ), 10, 1 );
		// Core sitemaps list every language (spec §8); each element carries its own localized URL.
		add_filter( 'getarchives_where', array( __CLASS__, 'filter_archives_where' ), 10, 2 );
		foreach ( array( 'previous', 'next' ) as $adjacent ) {
			add_filter( "get_{$adjacent}_post_where", array( __CLASS__, 'filter_adjacent_where' ), 10, 5 );
		}
		add_action( 'pre_get_comments', array( __CLASS__, 'mark_comment_query' ) );
		add_filter( 'comments_clauses', array( __CLASS__, 'filter_comments_clauses' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'all_languages' ) );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( __CLASS__, 'all_languages' ) );
	}

	/**
	 * the_posts: prime the language rows of the posts of a front-end query, so their links
	 * cost no further query.
	 *
	 * @param mixed $posts
	 * @return mixed
	 */
	public static function prime_listed_posts( $posts ) {
		if ( is_array( $posts ) && count( $posts ) > 1 && Front::is_front_request() ) {
			Translations::prime_posts( $posts );
			AdjustIds::note_listed( $posts );
		}
		return $posts;
	}

	/**
	 * Query arguments widened to every language.
	 *
	 * @param array $args
	 * @return array
	 */
	public static function all_languages( $args ) {
		if ( is_array( $args ) ) {
			$args[ self::ARG ] = Context::ALL;
		}
		return $args;
	}

	/**
	 * wp_get_archives() (the Archives widget and block) lists only the periods of the current
	 * language, as WPML does: otherwise /en/ links to /en/YYYY/MM/ archives with no en posts.
	 * A subquery, not a join: core's archive SQL uses unqualified column names (count(ID)).
	 *
	 * @param string $where
	 * @param array  $args Parsed wp_get_archives() arguments.
	 */
	public static function filter_archives_where( $where, $args = array() ) {
		global $wpdb;
		$lang = self::archives_language( $args );
		if ( null === $lang ) {
			return $where;
		}
		$table = Installer::table();
		$type  = 'post_' . ( is_array( $args ) && ! empty( $args['post_type'] ) ? (string) $args['post_type'] : 'post' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is ours.
		$sql = $wpdb->prepare( "{$wpdb->posts}.ID IN (SELECT element_id FROM {$table} WHERE element_type = %s AND lang = %s)", $type, $lang );
		if ( devorba_default_language() === $lang ) {
			$sql .= $wpdb->prepare( " OR {$wpdb->posts}.ID NOT IN (SELECT element_id FROM {$table} WHERE element_type = %s)", $type );
		}
		// phpcs:enable
		return $where . ' AND (' . $sql . ')';
	}

	/**
	 * get_previous_post_where / get_next_post_where: the neighbour of a post of a translatable type
	 * is in the current language, as with WPML (the_post_navigation(), previous_post_link(), the
	 * navigation link block). A subquery on the unique (element_type, element_id) index and no join,
	 * so the clause stands on its own; core caches the result by the SQL text, language included.
	 *
	 * @param mixed  $where
	 * @param mixed  $in_same_term
	 * @param mixed  $excluded_terms
	 * @param mixed  $taxonomy
	 * @param mixed  $post           The post whose neighbour is looked for.
	 * @return mixed
	 */
	public static function filter_adjacent_where( $where, $in_same_term = false, $excluded_terms = '', $taxonomy = 'category', $post = null ) {
		global $wpdb;
		$post = $post instanceof \WP_Post ? $post : get_post();
		if ( ! is_string( $where ) || ! $post instanceof \WP_Post || array() === self::translatable_post_types( $post->post_type ) ) {
			return $where;
		}
		$lang = self::target_language( null );
		if ( null === $lang ) {
			return $where;
		}
		$table = Installer::table();
		$type  = 'post_' . $post->post_type;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is ours.
		if ( devorba_default_language() === $lang ) {
			// Untagged posts belong to the default language: leave out only those of another one.
			return $where . $wpdb->prepare( " AND NOT EXISTS (SELECT 1 FROM {$table} devorba_a WHERE devorba_a.element_type = %s AND devorba_a.element_id = p.ID AND devorba_a.lang <> %s)", $type, $lang );
		}
		return $where . $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$table} devorba_a WHERE devorba_a.element_type = %s AND devorba_a.element_id = p.ID AND devorba_a.lang = %s)", $type, $lang );
		// phpcs:enable
	}

	/**
	 * pre_get_comments: decide the language a front-end comment query is filtered by and store it in
	 * the devorba_lang query var (also declared as a default var, so WordPress keys its query cache
	 * on it and never serves one language's comments in another). A query that names its post
	 * (post_id, post__in), or that devorba/filter_comments turns off, is left alone; an explicit
	 * devorba_lang argument ('all' or a language code) always wins.
	 *
	 * @param mixed $query WP_Comment_Query.
	 */
	public static function mark_comment_query( $query ): void {
		if ( ! $query instanceof \WP_Comment_Query ) {
			return;
		}
		$vars     = $query->query_vars;
		$explicit = isset( $vars[ self::ARG ] ) ? $vars[ self::ARG ] : null;
		$lang     = null;
		if ( is_string( $explicit ) && '' !== $explicit ) {
			// An explicit devorba_lang applies anywhere ('all' turns the filter off).
			$lang = self::target_language( $explicit );
		} elseif ( Front::is_front_request() && empty( $vars['post_id'] ) && empty( $vars['post__in'] ) ) {
			/**
			 * Whether a front-end comment query is filtered by the language of the commented posts.
			 *
			 * @param bool              $filter Default true.
			 * @param \WP_Comment_Query $query  The query.
			 */
			if ( apply_filters( 'devorba/filter_comments', true, $query ) ) {
				$lang = self::target_language( $explicit );
			}
		}
		$query->query_var_defaults[ self::ARG ] = '';
		$query->query_vars[ self::ARG ]         = null === $lang ? ( Context::ALL === $explicit ? Context::ALL : '' ) : $lang;
	}

	/**
	 * comments_clauses: keep the comments whose post is in the query's language (marked by
	 * mark_comment_query()). The commented post is joined (eq_ref on its ID), then its translations
	 * row (eq_ref on the unique element_type, element_id key); untagged posts count as the default
	 * language; comments on posts of non-translatable types pass in every language.
	 *
	 * @param array             $clauses
	 * @param \WP_Comment_Query $query
	 * @return array
	 */
	public static function filter_comments_clauses( $clauses, $query ) {
		global $wpdb;
		if ( ! is_array( $clauses ) || ! $query instanceof \WP_Comment_Query ) {
			return $clauses;
		}
		$lang = isset( $query->query_vars[ self::ARG ] ) ? (string) $query->query_vars[ self::ARG ] : '';
		if ( '' === $lang || Context::ALL === $lang || ! in_array( $lang, Settings::get()['languages'], true ) || false !== strpos( (string) $clauses['join'], self::COMMENT_ALIAS ) ) {
			return $clauses;
		}
		$types = self::translatable_post_types( 'any' );
		if ( array() === $types ) {
			return $clauses;
		}
		$a     = self::COMMENT_ALIAS;
		$p     = self::COMMENT_POSTS_ALIAS;
		$table = Installer::table();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table and aliases are ours, placeholders built above.
		// The commented post (its own alias: core may join the posts table too), then its row on the
		// (element_type, element_id) key, as the posts filter does.
		$clauses['join'] .= " LEFT JOIN {$wpdb->posts} AS {$p} ON {$p}.ID = {$wpdb->comments}.comment_post_ID"
			. " LEFT JOIN {$table} AS {$a} ON {$a}.element_type = CONCAT('post_', {$p}.post_type) AND {$a}.element_id = {$p}.ID";
		$where = $wpdb->prepare( "{$p}.post_type NOT IN ({$in}) OR {$a}.lang = %s", array_merge( $types, array( $lang ) ) );
		if ( devorba_default_language() === $lang ) {
			// Untagged posts of translatable types belong to the default language.
			$where .= " OR {$a}.element_id IS NULL";
		}
		// phpcs:enable
		$clauses['where'] = ( '' === trim( (string) $clauses['where'] ) ? '' : $clauses['where'] . ' AND ' ) . '( ' . $where . ' )';
		return $clauses;
	}

	/**
	 * Language the archives list is filtered by: null when its post type is not translatable
	 * or every language is shown.
	 *
	 * @param mixed $args
	 */
	private static function archives_language( $args ): ?string {
		$type = is_array( $args ) && ! empty( $args['post_type'] ) ? (string) $args['post_type'] : 'post';
		if ( ! devorba_is_translatable_post_type( $type ) || ! apply_filters( 'devorba/filter_archives', true, $args ) ) {
			return null;
		}
		return self::target_language( null );
	}

	/**
	 * Language to filter by for a query, or null for no filtering.
	 *
	 * @param mixed $explicit Value of the devorba_lang argument.
	 */
	public static function target_language( $explicit ): ?string {
		if ( is_string( $explicit ) && '' !== $explicit ) {
			if ( Context::ALL === $explicit ) {
				return null;
			}
			if ( in_array( $explicit, Settings::get()['languages'], true ) ) {
				return $explicit;
			}
		}
		$lang = Context::current();
		return Context::ALL === $lang ? null : $lang;
	}

	/**
	 * SQL condition: element passes for $lang, given the alias of the translations table.
	 */
	public static function lang_condition( string $lang ): string {
		global $wpdb;
		$sql = $wpdb->prepare( self::ALIAS . '.lang = %s', $lang );
		if ( devorba_default_language() === $lang ) {
			$sql .= ' OR ' . self::ALIAS . '.element_id IS NULL';
		}
		return $sql;
	}

	/**
	 * Valid codes of an EXCLUDE_ARG value: active languages other than the default one.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	private static function excluded_languages( $value ): array {
		if ( ! is_array( $value ) || array() === $value ) {
			return array();
		}
		$settings = Settings::get();
		$out      = array();
		foreach ( $value as $code ) {
			if ( is_string( $code ) && $code !== $settings['default_language'] && in_array( $code, $settings['languages'], true ) && ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * SQL condition: element is in none of $codes (untagged elements are the default language, never
	 * excluded), given the alias of the translations table.
	 *
	 * @param string[] $codes Non-empty, valid codes (excluded_languages()).
	 */
	private static function exclude_condition( array $codes ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built here.
		return $wpdb->prepare( self::ALIAS . '.lang NOT IN (' . implode( ',', array_fill( 0, count( $codes ), '%s' ) ) . ')', $codes ) . ' OR ' . self::ALIAS . '.element_id IS NULL';
	}

	/**
	 * Translatable post types among $types ('any' means every registered type).
	 *
	 * @param string[]|string $types
	 * @return string[]
	 */
	private static function translatable_post_types( $types ): array {
		$types = ( 'any' === $types || array( 'any' ) === $types ) ? get_post_types() : (array) $types;
		$out   = array();
		foreach ( $types as $type ) {
			if ( is_string( $type ) && ! in_array( $type, self::SKIP_POST_TYPES, true ) && devorba_is_translatable_post_type( $type ) ) {
				$out[] = $type;
			}
		}
		return $out;
	}

	/**
	 * @param array     $clauses
	 * @param \WP_Query $query
	 * @return array
	 */
	public static function filter_posts_clauses( $clauses, $query ) {
		global $wpdb;
		if ( ! is_array( $clauses ) || ! $query instanceof \WP_Query || ! apply_filters( 'devorba/filter_query', true, $query ) ) {
			return $clauses;
		}
		if ( $query->get( self::PAGES_VAR ) ) {
			// The language of this get_pages() call is decided here; its result filter is skipped.
			self::$pages_handled = true;
		}
		if ( false !== strpos( (string) $clauses['join'], self::ALIAS ) ) {
			return $clauses;
		}
		$lang    = self::target_language( $query->get( self::ARG ) );
		$exclude = null === $lang ? self::excluded_languages( $query->get( self::EXCLUDE_ARG ) ) : array();
		if ( null === $lang && array() === $exclude ) {
			return $clauses;
		}
		// The posts page (page_for_posts) carries pagename/page_id but is a listing: filter it.
		foreach ( $query->is_posts_page ? array() : self::SINGLE_VARS as $var ) {
			if ( '' !== $query->get( $var ) && 0 !== $query->get( $var ) && null !== $query->get( $var ) ) {
				return $clauses;
			}
		}

		$requested = $query->get( 'post_type' );
		if ( empty( $requested ) ) {
			$requested = $query->is_attachment ? 'attachment' : ( $query->is_page ? 'page' : 'post' );
			if ( $query->is_tax ) {
				$requested = 'any';
			}
		}
		$translatable = self::translatable_post_types( $requested );
		if ( array() === $translatable ) {
			return $clauses;
		}

		$table = Installer::table();
		// Only translatable types are matched against the store; the rest pass through.
		$clauses['join'] .= ' LEFT JOIN ' . $table . ' AS ' . self::ALIAS
			. ' ON ' . self::ALIAS . '.element_type = CONCAT(\'post_\', ' . $wpdb->posts . '.post_type)'
			. ' AND ' . self::ALIAS . '.element_id = ' . $wpdb->posts . '.ID';
		$not_translatable = $wpdb->posts . '.post_type NOT IN (' . implode( ',', array_fill( 0, count( $translatable ), '%s' ) ) . ')';
		$condition         = null === $lang ? self::exclude_condition( $exclude ) : self::lang_condition( $lang );
		$clauses['where'] .= ' AND (' . $wpdb->prepare( $not_translatable, $translatable ) . ' OR ' . $condition . ')'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $clauses;
	}

	/**
	 * Whether a term query is the one _get_term_hierarchy() runs (get all, fields id=>parent) to
	 * build the parent => children map WordPress stores in the {taxonomy}_children option. That map
	 * is shared by every language (term ids are distinct per language), so the query is never
	 * language-filtered: filtered, it kept the parents of the language that rebuilt it last, and in
	 * the other languages child_of and the child categories of a category archive found nothing.
	 *
	 * @param array $args Term query arguments.
	 */
	public static function is_term_hierarchy_query( array $args ): bool {
		return isset( $args['get'], $args['fields'] ) && 'all' === $args['get'] && 'id=>parent' === $args['fields'];
	}

	/**
	 * @param array    $pieces
	 * @param string[] $taxonomies
	 * @param array    $args
	 * @return array
	 */
	public static function filter_terms_clauses( $pieces, $taxonomies, $args ) {
		global $wpdb;
		if ( ! is_array( $pieces ) || ! is_array( $args ) || false !== strpos( (string) $pieces['join'], self::ALIAS ) ) {
			return $pieces;
		}
		// Terms looked up by explicit relation or id (e.g. the terms of a post) are not language-filtered.
		if ( ! empty( $args['object_ids'] ) || ! empty( $args['include'] ) || self::is_term_hierarchy_query( $args ) ) {
			return $pieces;
		}
		$translatable = array();
		foreach ( (array) $taxonomies as $tax ) {
			if ( is_string( $tax ) && ! in_array( $tax, self::SKIP_TAXONOMIES, true ) && devorba_is_translatable_taxonomy( $tax ) ) {
				$translatable[] = $tax;
			}
		}
		if ( array() === $translatable ) {
			return $pieces;
		}
		$lang    = self::target_language( $args[ self::ARG ] ?? null );
		$exclude = null === $lang ? self::excluded_languages( $args[ self::EXCLUDE_ARG ] ?? null ) : array();
		if ( null === $lang && array() === $exclude ) {
			return $pieces;
		}
		$pieces['join'] .= ' LEFT JOIN ' . Installer::table() . ' AS ' . self::ALIAS
			. ' ON ' . self::ALIAS . '.element_type = CONCAT(\'tax_\', tt.taxonomy)'
			. ' AND ' . self::ALIAS . '.element_id = tt.term_taxonomy_id';
		$not_translatable = 'tt.taxonomy NOT IN (' . implode( ',', array_fill( 0, count( $translatable ), '%s' ) ) . ')';
		$condition        = '(' . $wpdb->prepare( $not_translatable, $translatable ) . ' OR ' . ( null === $lang ? self::exclude_condition( $exclude ) : self::lang_condition( $lang ) ) . ')'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$pieces['where']  = ( '' === trim( (string) $pieces['where'] ) ) ? $condition : $pieces['where'] . ' AND ' . $condition;
		return $pieces;
	}

	/**
	 * Query var marking the WP_Query that get_pages() runs (WordPress 6.3+).
	 */
	const PAGES_VAR = 'devorba_get_pages';

	/**
	 * True once filter_posts_clauses() has handled the WP_Query of the running get_pages() call.
	 *
	 * @var bool
	 */
	private static $pages_handled = false;

	/**
	 * get_pages_query_args (WordPress 6.3+): mark the query and forward devorba_lang, so the
	 * language is filtered in SQL and the get_pages result filter has nothing left to do.
	 *
	 * @param array $query_args
	 * @param array $parsed_args
	 * @return array
	 */
	public static function filter_get_pages_query_args( $query_args, $parsed_args = array() ) {
		if ( ! is_array( $query_args ) ) {
			return $query_args;
		}
		self::$pages_handled          = false;
		$query_args[ self::PAGES_VAR ] = true;
		if ( is_array( $parsed_args ) && isset( $parsed_args[ self::ARG ] ) ) {
			$query_args[ self::ARG ] = $parsed_args[ self::ARG ];
		}
		return $query_args;
	}

	/**
	 * Keep only the pages of the language of the call. Skipped when the WP_Query of get_pages()
	 * was already filtered (WordPress 6.3+); older cores run direct SQL, filtered here with the
	 * cached language rows.
	 *
	 * @param array $pages
	 * @param array $args
	 * @return array
	 */
	public static function filter_pages( $pages, $args ) {
		if ( self::$pages_handled ) {
			self::$pages_handled = false;
			return $pages;
		}
		if ( ! is_array( $pages ) || array() === $pages || ! is_array( $args ) ) {
			return $pages;
		}
		$post_type = isset( $args['post_type'] ) ? $args['post_type'] : 'page';
		if ( ! is_string( $post_type ) || in_array( $post_type, self::SKIP_POST_TYPES, true ) || ! devorba_is_translatable_post_type( $post_type ) ) {
			return $pages;
		}
		$lang = self::target_language( $args[ self::ARG ] ?? null );
		if ( null === $lang ) {
			return $pages;
		}
		$ids = array();
		foreach ( $pages as $page ) {
			$ids[] = is_object( $page ) ? (int) $page->ID : (int) $page;
		}
		$type = 'post_' . $post_type;
		Translations::prime_rows( $type, $ids );
		$is_default = devorba_default_language() === $lang;
		$out        = array();
		foreach ( $pages as $page ) {
			$row = Translations::row( $type, is_object( $page ) ? (int) $page->ID : (int) $page );
			if ( $row ? $row['lang'] === $lang : $is_default ) {
				$out[] = $page;
			}
		}
		return $out;
	}
}
