<?php
/**
 * Term slugs of the default language in queries, on sites migrated from WPML.
 *
 * WPML adjusted a query by term slug to the current language: theme code written for it asks for
 * category_name=comunicare, a tax_query by slug or get_term_by( 'slug', 'comunicare' ) on /en/ and
 * expects the en term (comunicare-en). Here a default-language slug with a translation in the
 * current language is replaced by the translation's slug; a slug without one, or already of the
 * current language, is kept (the requested term is the fallback).
 *
 * Loaded only by the WPML compatibility module, only on migrated sites (Checks::MIGRATED_OPTION).
 * The main query's own term lookups are left as they are, so the URLs keep their 404 rules; nothing happens in the default
 * language or on admin screens. The slugs are looked up in one query per slug set, kept in the object
 * cache until a term or a term translation link changes.
 *
 * @package DeVorba
 */

namespace DeVorba\Compat\Wpml;

use DeVorba\Core\Context;
use DeVorba\Core\Query;
use DeVorba\Core\Translations;
use DeVorba\Import\Checks;
use DeVorba\Installer;
use DeVorba\Integrations\Woocommerce\Types;

defined( 'ABSPATH' ) || exit;

class TermSlugs {

	/**
	 * last_changed key bumped when a term translation link changes.
	 */
	const LAST_CHANGED = 'devorba_term_slugs';

	/**
	 * Lookups made in this request: cache key => [ 'map' => [ taxonomy => [ slug => translated
	 * slug ] ], 'present' => [ taxonomy => [ slug => true ] ] ] ('present': a term of the current
	 * language has the slug).
	 *
	 * @var array
	 */
	private static $memo = array();

	/**
	 * Slugs of the main query's tax query: taxonomy => [ slug => true ]. The term lookups the main
	 * query makes for them (slugs to ids, the category_name back-fill, the queried object of an
	 * archive in handle_404 and redirect_canonical) are left alone, so URLs keep their 404 rules.
	 *
	 * @var array
	 */
	private static $main_slugs = array();

	/**
	 * Whether the slugs are adjusted: on migrated sites, unless devorba/compat/term_slugs says otherwise.
	 * The marker option is autoloaded (the import writes it with update_option()), so it is read
	 * from the autoloaded options: no query, also on the sites that were never migrated, where
	 * get_option() would ask the database for the missing option once per request.
	 */
	public static function active(): bool {
		$all = wp_load_alloptions();
		/**
		 * Whether default-language term slugs in queries are replaced by the current language's.
		 *
		 * Read when the WPML compatibility module loads (plugins_loaded), before the theme: hook it from
		 * a plugin or an mu-plugin.
		 *
		 * @param bool $active Default: the site was migrated from WPML.
		 */
		return (bool) apply_filters( 'devorba/compat/term_slugs', isset( $all[ Checks::MIGRATED_OPTION ] ) );
	}

	public static function maybe_init(): void {
		if ( ! self::active() ) {
			return;
		}
		add_action( 'parse_tax_query', array( __CLASS__, 'filter_tax_query' ), 10, 1 );
		add_action( 'pre_get_terms', array( __CLASS__, 'filter_term_query' ), 10, 1 );
		add_action( 'devorba/translations/changed', array( __CLASS__, 'bump' ), 10, 1 );
	}

	/**
	 * The language slugs are adjusted to: the current one when it is not the default language, not
	 * "all", and the request is not an admin screen (admin-ajax counts as front end). Otherwise null.
	 */
	public static function language(): ?string {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return null;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang || devorba_default_language() === $lang ) {
			return null;
		}
		return $lang;
	}

	/**
	 * Forget the maps of this request and the main query state (tests).
	 */
	public static function forget(): void {
		self::$memo       = array();
		self::$main_slugs = array();
	}

	/**
	 * devorba/translations/changed: a term translation link changed, the cached maps are stale.
	 *
	 * @param mixed $type Element type.
	 */
	public static function bump( $type ): void {
		if ( is_string( $type ) && 0 === strpos( $type, 'tax_' ) ) {
			wp_cache_set_last_changed( self::LAST_CHANGED );
		}
	}

	/**
	 * Default-language slugs of $taxonomies among $slugs that have a translation in $lang:
	 * [ taxonomy => [ slug => translated slug ] ]. Slugs without a translation, or not of the default
	 * language, are left out. One query per slug set, memoised and kept in the object cache.
	 *
	 * @param string[] $taxonomies
	 * @param string[] $slugs
	 */
	public static function map( array $taxonomies, array $slugs, string $lang ): array {
		return self::lookup( $taxonomies, $slugs, $lang )['map'];
	}

	/**
	 * map() and the slugs among $slugs that a term of $lang has: [ 'map' => …, 'present' =>
	 * [ taxonomy => [ slug => true ] ] ]. One query per slug set, memoised and kept in the object cache.
	 *
	 * @param string[] $taxonomies
	 * @param string[] $slugs
	 */
	private static function lookup( array $taxonomies, array $slugs, string $lang ): array {
		global $wpdb;
		$empty = array(
			'map'     => array(),
			'present' => array(),
		);
		$key   = self::key( $taxonomies, $slugs, $lang );
		if ( null === $key ) {
			return $empty;
		}
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$found  = false;
		$cached = wp_cache_get( $key, Translations::CACHE_GROUP, false, $found );
		if ( $found && is_array( $cached ) && isset( $cached['map'], $cached['present'] ) ) {
			self::$memo[ $key ] = $cached;
			return $cached;
		}
		$taxonomies = self::clean( $taxonomies );
		$slugs      = self::clean( $slugs );
		$table      = Installer::table();
		$tax_in     = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );
		$slug_in    = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery -- table names are core's and ours, placeholders built above; cached below.
		$sql  = $wpdb->prepare(
			"SELECT tt.taxonomy, t.slug AS src, a.lang, t2.slug AS dst
			FROM {$table} a
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = a.element_id AND a.element_type = CONCAT('tax_', tt.taxonomy)
			JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			LEFT JOIN {$table} b ON b.group_id = a.group_id AND b.element_type = a.element_type AND b.lang = %s AND a.lang <> b.lang
			LEFT JOIN {$wpdb->term_taxonomy} tt2 ON tt2.term_taxonomy_id = b.element_id
			LEFT JOIN {$wpdb->terms} t2 ON t2.term_id = tt2.term_id
			WHERE a.lang IN (%s, %s) AND t.slug IN ({$slug_in}) AND tt.taxonomy IN ({$tax_in})",
			array_merge( array( $lang, devorba_default_language(), $lang ), $slugs, $taxonomies )
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		// phpcs:enable
		$out = $empty;
		foreach ( (array) $rows as $row ) {
			$taxonomy = (string) $row['taxonomy'];
			$src      = (string) $row['src'];
			if ( $lang === (string) $row['lang'] ) {
				// A term of the current language has the slug: it is found as it is.
				$out['present'][ $taxonomy ][ $src ] = true;
			} elseif ( null !== $row['dst'] && '' !== (string) $row['dst'] ) {
				$out['map'][ $taxonomy ][ $src ] = (string) $row['dst'];
			}
		}
		// A slug of the current language wins over a translation (slugs shared by two languages).
		foreach ( $out['present'] as $taxonomy => $present ) {
			if ( isset( $out['map'][ $taxonomy ] ) ) {
				$out['map'][ $taxonomy ] = array_diff_key( $out['map'][ $taxonomy ], $present );
				if ( array() === $out['map'][ $taxonomy ] ) {
					unset( $out['map'][ $taxonomy ] );
				}
			}
		}
		wp_cache_set( $key, $out, Translations::CACHE_GROUP );
		self::$memo[ $key ] = $out;
		return $out;
	}

	/**
	 * parse_tax_query: replace the default-language slugs of a secondary query's tax query
	 * (category_name, tag, taxonomy query vars and tax_query, nested relations included).
	 *
	 * @param mixed $query WP_Query.
	 */
	public static function filter_tax_query( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->tax_query instanceof \WP_Tax_Query ) {
			return;
		}
		if ( $query->is_main_query() ) {
			self::$main_slugs = array();
			self::record_main( $query->tax_query->queries );
			return;
		}
		$explicit = $query->get( Query::ARG );
		if ( is_string( $explicit ) && '' !== $explicit ) {
			return;
		}
		$lang = self::language();
		if ( null === $lang ) {
			return;
		}
		$wanted = array();
		self::collect( $query->tax_query->queries, $wanted );
		if ( array() === $wanted ) {
			return;
		}
		$found = self::lookup( array_keys( $wanted ), array_merge( ...array_values( $wanted ) ), $lang );
		$map   = $found['map'];
		self::rewrite( $query->tax_query->queries, $found, $lang );
		foreach ( $query->tax_query->queried_terms as $taxonomy => $item ) {
			if ( isset( $item['field'], $item['terms'], $map[ $taxonomy ] ) && 'slug' === $item['field'] && is_array( $item['terms'] ) ) {
				$query->tax_query->queried_terms[ $taxonomy ]['terms'] = self::replace( $item['terms'], $map[ $taxonomy ] );
			}
		}
	}

	/**
	 * pre_get_terms: replace the default-language slugs of a term query (get_terms, get_term_by).
	 * When a requested slug stays as it is, the query shows every language, so the requested term is
	 * found (slugs are unique in a taxonomy).
	 *
	 * @param mixed $query WP_Term_Query.
	 */
	public static function filter_term_query( $query ): void {
		if ( ! $query instanceof \WP_Term_Query || empty( $query->query_vars['slug'] ) ) {
			return;
		}
		$vars     = $query->query_vars;
		$explicit = $vars[ Query::ARG ] ?? null;
		if ( is_string( $explicit ) && '' !== $explicit ) {
			return;
		}
		$all          = array_values( array_filter( array_map( 'strval', (array) ( $vars['taxonomy'] ?? array() ) ) ) );
		$translatable = array_values( array_filter( $all, array( __CLASS__, 'adjusts' ) ) );
		if ( array() === $translatable ) {
			return;
		}
		$lang = self::language();
		if ( null === $lang ) {
			return;
		}
		$slugs = array_values( array_filter( array_map( 'strval', (array) $vars['slug'] ), 'strlen' ) );
		if ( self::main_lookup( $all, $slugs ) ) {
			return;
		}
		$found = self::lookup( $translatable, $slugs, $lang );
		$map   = $found['map'];
		$out   = array();
		$kept  = false;
		foreach ( $slugs as $slug ) {
			$everywhere = true;
			foreach ( $all as $taxonomy ) {
				if ( isset( $map[ $taxonomy ][ $slug ] ) ) {
					$out[] = $map[ $taxonomy ][ $slug ];
					continue;
				}
				$everywhere = false;
				// Widen to every language only for a slug no term of the current language has.
				if ( in_array( $taxonomy, $translatable, true ) && ! isset( $found['present'][ $taxonomy ][ $slug ] ) ) {
					$kept = true;
				}
			}
			if ( ! $everywhere ) {
				$out[] = $slug;
			}
		}
		$out = array_values( array_unique( $out ) );
		if ( $out !== $slugs ) {
			$query->query_vars['slug'] = ( ! is_array( $vars['slug'] ) && 1 === count( $out ) ) ? $out[0] : $out;
		}
		if ( $kept ) {
			$query->query_vars[ Query::ARG ] = Context::ALL;
		}
	}

	/**
	 * Record the slug clauses of the main query (nested relations included).
	 *
	 * @param array $queries
	 */
	private static function record_main( array $queries ): void {
		foreach ( $queries as $key => $clause ) {
			if ( 'relation' === $key || ! is_array( $clause ) ) {
				continue;
			}
			if ( ! self::is_clause( $clause ) ) {
				self::record_main( $clause );
				continue;
			}
			if ( isset( $clause['field'], $clause['taxonomy'] ) && 'slug' === $clause['field'] && is_string( $clause['taxonomy'] ) ) {
				foreach ( (array) $clause['terms'] as $term ) {
					if ( is_string( $term ) ) {
						self::$main_slugs[ $clause['taxonomy'] ][ $term ] = true;
					}
				}
				foreach ( self::split( (array) $clause['terms'] ) as $slug ) {
					self::$main_slugs[ $clause['taxonomy'] ][ $slug ] = true;
				}
			}
		}
	}

	/**
	 * Whether a term query asks only for slugs of the main query's own tax query, in its taxonomies.
	 *
	 * @param string[] $taxonomies
	 * @param string[] $slugs
	 */
	private static function main_lookup( array $taxonomies, array $slugs ): bool {
		if ( array() === self::$main_slugs || array() === $slugs ) {
			return false;
		}
		foreach ( $taxonomies as $taxonomy ) {
			if ( ! isset( self::$main_slugs[ $taxonomy ] ) ) {
				return false;
			}
			foreach ( $slugs as $slug ) {
				if ( ! isset( self::$main_slugs[ $taxonomy ][ $slug ] ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Whether the slugs of a taxonomy are adjusted: translatable, not menus, not WooCommerce
	 * attributes (their slugs are matched by the WooCommerce integration).
	 */
	private static function adjusts( string $taxonomy ): bool {
		if ( in_array( $taxonomy, Query::SKIP_TAXONOMIES, true ) || ! devorba_is_translatable_taxonomy( $taxonomy ) ) {
			return false;
		}
		return ! ( 0 === strpos( $taxonomy, 'pa_' ) && Types::is_attribute_taxonomy( $taxonomy ) );
	}

	/**
	 * Slug clauses of adjusted taxonomies in a (nested) tax query: taxonomy => slugs.
	 *
	 * @param array $queries
	 * @param array $wanted
	 */
	private static function collect( array $queries, array &$wanted ): void {
		foreach ( $queries as $key => $clause ) {
			if ( 'relation' === $key || ! is_array( $clause ) ) {
				continue;
			}
			if ( ! self::is_clause( $clause ) ) {
				self::collect( $clause, $wanted );
				continue;
			}
			if ( self::slug_clause( $clause ) ) {
				$wanted[ $clause['taxonomy'] ] = array_merge( $wanted[ $clause['taxonomy'] ] ?? array(), self::split( (array) $clause['terms'] ) );
			}
		}
	}

	/**
	 * Replace the slugs of the slug clauses in a (nested) tax query, and remember that the new slug
	 * sets map to nothing (the term queries that resolve them make no new lookup).
	 *
	 * @param array $queries
	 * @param array $map
	 */
	private static function rewrite( array &$queries, array $found, string $lang ): void {
		$map = $found['map'];
		foreach ( $queries as $key => &$clause ) {
			if ( 'relation' === $key || ! is_array( $clause ) ) {
				continue;
			}
			if ( ! self::is_clause( $clause ) ) {
				self::rewrite( $clause, $found, $lang );
				continue;
			}
			if ( ! self::slug_clause( $clause ) ) {
				continue;
			}
			if ( isset( $map[ $clause['taxonomy'] ] ) ) {
				$clause['terms'] = is_array( $clause['terms'] )
					? self::replace( $clause['terms'], $map[ $clause['taxonomy'] ] )
					: self::replace( array( $clause['terms'] ), $map[ $clause['taxonomy'] ] )[0];
			}
			// Every slug left is of the current language (a translation put here, or present before)
			// or has no translation in it: nothing more to replace.
			$taxonomy = $clause['taxonomy'];
			$present  = $found['present'][ $taxonomy ] ?? array();
			foreach ( $map[ $taxonomy ] ?? array() as $dst ) {
				$present[ $dst ] = true;
			}
			$left     = self::split( (array) $clause['terms'] );
			$key_done = self::key( array( $taxonomy ), $left, $lang );
			if ( null !== $key_done && ! isset( self::$memo[ $key_done ] ) ) {
				$present                 = array_intersect_key( $present, array_flip( $left ) );
				self::$memo[ $key_done ] = array(
					'map'     => array(),
					'present' => array() === $present ? array() : array( $taxonomy => $present ),
				);
			}
		}
		unset( $clause );
	}

	/**
	 * Replace each slug (a comma-separated entry slug by slug) by its translation, if any.
	 *
	 * @param array $terms
	 * @param array $map Slug => translated slug.
	 */
	private static function replace( array $terms, array $map ): array {
		foreach ( $terms as $i => $term ) {
			if ( ! is_string( $term ) ) {
				continue;
			}
			$parts = array_map( 'trim', explode( ',', $term ) );
			foreach ( $parts as $j => $part ) {
				if ( isset( $map[ $part ] ) ) {
					$parts[ $j ] = $map[ $part ];
				}
			}
			$terms[ $i ] = implode( ',', $parts );
		}
		return $terms;
	}

	/**
	 * Slugs of a clause's terms, comma-separated entries split.
	 *
	 * @param array $terms
	 * @return string[]
	 */
	private static function split( array $terms ): array {
		$out = array();
		foreach ( $terms as $term ) {
			if ( is_string( $term ) ) {
				foreach ( explode( ',', $term ) as $part ) {
					$out[] = trim( $part );
				}
			}
		}
		return $out;
	}

	private static function is_clause( array $clause ): bool {
		return isset( $clause['taxonomy'] ) || array_key_exists( 'terms', $clause );
	}

	private static function slug_clause( array $clause ): bool {
		return isset( $clause['field'], $clause['taxonomy'] ) && 'slug' === $clause['field'] && is_string( $clause['taxonomy'] )
			&& ! empty( $clause['terms'] ) && self::adjusts( $clause['taxonomy'] );
	}

	/**
	 * Sorted unique non-empty strings.
	 *
	 * @param array $values
	 * @return string[]
	 */
	private static function clean( array $values ): array {
		$values = array_values( array_unique( array_filter( array_map( 'strval', $values ), 'strlen' ) ) );
		sort( $values );
		return $values;
	}

	/**
	 * Cache key of a slug set, or null when there is nothing to look up.
	 *
	 * @param array $taxonomies
	 * @param array $slugs
	 */
	private static function key( array $taxonomies, array $slugs, string $lang ): ?string {
		$taxonomies = self::clean( $taxonomies );
		$slugs      = self::clean( $slugs );
		if ( array() === $taxonomies || array() === $slugs ) {
			return null;
		}
		return 'term_slugs:v2:' . md5( $lang . '|' . implode( ',', $taxonomies ) . '|' . implode( ',', $slugs ) )
			. ':' . wp_cache_get_last_changed( 'terms' ) . ':' . wp_cache_get_last_changed( self::LAST_CHANGED );
	}
}
