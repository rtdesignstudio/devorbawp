<?php
/**
 * Post and term list screens: the language column and the per-language links above the list.
 *
 * Post lists also take `devorba_missing=<lang>` (MISSING_VAR, linked from the Overview): the main
 * list query then shows only the originals (default language or untagged) that have no live
 * translation in <lang>, the way Stats counts them, under a notice with the number and a link
 * that clears the filter. <lang> must be an active language other than the default one, the post
 * type translatable and editable by the user; otherwise the variable is ignored.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Core\Context;
use DeVorba\Core\Query;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class ListScreens {

	const COLUMN = 'devorba_langs';

	/**
	 * Query variable of the post lists (and query argument): only the originals without a
	 * translation in this language.
	 */
	const MISSING_VAR = 'devorba_missing';

	public static function init(): void {
		add_action( 'current_screen', array( __CLASS__, 'on_screen' ) );
		add_filter( 'posts_clauses', array( __CLASS__, 'filter_missing_clauses' ), 20, 2 );
		add_filter( 'terms_clauses', array( __CLASS__, 'filter_missing_terms_clauses' ), 20, 3 );
		// admin_init also runs for AJAX, where list tables are built without a current_screen
		// (quick edit, term inline-save and add-tag replacement rows).
		add_action( 'admin_init', array( __CLASS__, 'register_columns' ) );
	}

	/**
	 * Register the column and its renderers for every translatable post type and taxonomy.
	 */
	public static function register_columns(): void {
		foreach ( get_post_types() as $pt ) {
			if ( devorba_is_translatable_post_type( (string) $pt ) ) {
				add_filter( 'manage_' . $pt . '_posts_columns', array( __CLASS__, 'add_column' ) );
				add_action( 'manage_' . $pt . '_posts_custom_column', array( __CLASS__, 'post_column' ), 10, 2 );
			}
		}
		foreach ( get_taxonomies() as $tax ) {
			if ( devorba_is_translatable_taxonomy( (string) $tax ) ) {
				add_filter( 'manage_edit-' . $tax . '_columns', array( __CLASS__, 'add_column' ) );
				add_filter( 'manage_' . $tax . '_custom_column', array( __CLASS__, 'term_column' ), 10, 3 );
			}
		}
	}

	/**
	 * Warm the caches for the posts of a list page (main admin list query): language rows,
	 * groups and the translated posts, in a constant number of queries.
	 *
	 * @param array $posts
	 * @return array
	 */
	public static function prime_posts( $posts ) {
		Translations::prime_posts( $posts, true );
		return $posts;
	}

	/**
	 * Terms resolved by term_taxonomy_id for the page being rendered.
	 *
	 * @var array
	 */
	private static $term_map = array();
	private static $priming  = false;

	/**
	 * Warm the caches for the terms of a list page, and resolve their translations in one query.
	 *
	 * @param array $terms
	 * @return array
	 */
	public static function prime_terms( $terms ) {
		if ( self::$priming || ! is_array( $terms ) || array() === $terms ) {
			return $terms;
		}
		$by_tax = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term && devorba_is_translatable_taxonomy( $term->taxonomy ) ) {
				$by_tax[ $term->taxonomy ][] = (int) $term->term_taxonomy_id;
			}
		}
		foreach ( $by_tax as $tax => $tts ) {
			Translations::prime( 'tax_' . $tax, $tts );
			$related = array();
			foreach ( $tts as $tt ) {
				$related = array_merge( $related, array_values( devorba_get_translations( $tt, 'tax_' . $tax ) ) );
			}
			$related = array_values( array_diff( array_unique( $related ), $tts ) );
			if ( array() === $related ) {
				continue;
			}
			self::$priming = true;
			try {
				$found = get_terms(
					array(
						'taxonomy'         => $tax,
						'term_taxonomy_id' => $related,
						'hide_empty'       => false,
						'devorba_lang'     => Context::ALL,
					)
				);
			} finally {
				self::$priming = false;
			}
			foreach ( is_array( $found ) ? $found : array() as $term ) {
				self::$term_map[ (int) $term->term_taxonomy_id ] = $term;
			}
		}
		return $terms;
	}

	/**
	 * Hook the column and the links for the list screen being shown.
	 *
	 * @param \WP_Screen $screen
	 */
	public static function on_screen( $screen ): void {
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}
		if ( 'edit' === $screen->base && $screen->post_type && devorba_is_translatable_post_type( $screen->post_type ) ) {
			$pt = $screen->post_type;
			add_filter( 'the_posts', array( __CLASS__, 'prime_main_posts' ), 10, 2 );
			add_filter(
				'views_' . $screen->id,
				static function ( $views ) use ( $pt ) {
					return self::add_views( (array) $views, $pt );
				}
			);
			if ( null !== self::missing_language( $pt ) ) {
				add_action( 'pre_get_posts', array( __CLASS__, 'missing_main_query' ) );
				add_action( 'admin_notices', array( __CLASS__, 'missing_notice' ) );
			}
		} elseif ( 'edit-tags' === $screen->base && $screen->taxonomy && devorba_is_translatable_taxonomy( $screen->taxonomy ) ) {
			$tax = $screen->taxonomy;
			add_filter( 'get_terms', array( __CLASS__, 'prime_terms' ) );
			if ( null !== self::missing_term_language( $tax ) ) {
				add_filter( 'get_terms_args', array( __CLASS__, 'missing_term_list_args' ), 10, 2 );
				add_action( 'admin_notices', array( __CLASS__, 'missing_terms_notice' ) );
			}
			add_action(
				'admin_notices',
				static function () use ( $tax ): void {
					self::term_views( $tax );
				}
			);
		}
	}

	/**
	 * The language of the request's MISSING_VAR for a list of $post_type, or null when it is not
	 * an active language other than the default one, the type is not translatable or the user
	 * cannot edit posts of that type.
	 */
	public static function missing_language( string $post_type ): ?string {
		// A read-only list filter; only an exact active language code passes valid_missing().
		$lang = isset( $_GET[ self::MISSING_VAR ] ) ? $_GET[ self::MISSING_VAR ] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		if ( ! self::valid_missing( $lang ) || ! devorba_is_translatable_post_type( $post_type ) ) {
			return null;
		}
		$object = get_post_type_object( $post_type );
		return null !== $object && current_user_can( $object->cap->edit_posts ) ? $lang : null;
	}

	/**
	 * Same as missing_language() for a term list (edit-tags.php) of $taxonomy.
	 */
	public static function missing_term_language( string $taxonomy ): ?string {
		$lang = isset( $_GET[ self::MISSING_VAR ] ) ? $_GET[ self::MISSING_VAR ] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		if ( ! self::valid_missing( $lang ) || ! devorba_is_translatable_taxonomy( $taxonomy ) ) {
			return null;
		}
		$object = get_taxonomy( $taxonomy );
		return false !== $object && current_user_can( $object->cap->manage_terms ) ? $lang : null;
	}

	/**
	 * get_terms_args on a term list with MISSING_VAR: the list table's own query (the only one
	 * passing "page") keeps the default-language terms and passes the language on to
	 * filter_missing_terms_clauses().
	 *
	 * @param array    $args
	 * @param string[] $taxonomies
	 * @return array
	 */
	public static function missing_term_list_args( $args, $taxonomies ) {
		if ( ! is_array( $args ) || ! isset( $args['page'] ) || 1 !== count( (array) $taxonomies ) ) {
			return $args;
		}
		$taxonomy = (string) array_values( (array) $taxonomies )[0];
		$lang     = self::missing_term_language( $taxonomy );
		if ( null !== $lang ) {
			$args[ Query::ARG ]       = devorba_default_language();
			$args[ self::MISSING_VAR ] = $lang;
		}
		return $args;
	}

	/**
	 * terms_clauses: a term query with the MISSING_VAR argument keeps the terms whose group has no
	 * term in that language (as Stats counts them).
	 *
	 * @param array    $pieces
	 * @param string[] $taxonomies
	 * @param array    $args
	 * @return array
	 */
	public static function filter_missing_terms_clauses( $pieces, $taxonomies, $args ) {
		global $wpdb;
		if ( ! is_array( $pieces ) || ! is_array( $args ) || ! isset( $args[ self::MISSING_VAR ] ) || ! self::valid_missing( $args[ self::MISSING_VAR ] ) ) {
			return $pieces;
		}
		$table = Installer::table();
		$sql   = ' AND NOT EXISTS (SELECT 1 FROM ' . $table . ' dmo INNER JOIN ' . $table . ' dmt ON dmt.group_id = dmo.group_id AND dmt.element_type = dmo.element_type AND dmt.lang = %s'
			. ' INNER JOIN ' . $wpdb->term_taxonomy . ' dmtt ON dmtt.term_taxonomy_id = dmt.element_id'
			. ' WHERE dmo.element_type = CONCAT(\'tax_\', tt.taxonomy) AND dmo.element_id = tt.term_taxonomy_id)';
		$pieces['where'] .= $wpdb->prepare( $sql, $args[ self::MISSING_VAR ] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $pieces;
	}

	/**
	 * admin_notices of a term list filtered by MISSING_VAR: what the list shows, and a link to the
	 * list without the filter.
	 */
	public static function missing_terms_notice(): void {
		$screen = get_current_screen();
		$lang   = $screen && $screen->taxonomy ? self::missing_term_language( (string) $screen->taxonomy ) : null;
		if ( null === $lang ) {
			return;
		}
		$count = get_terms(
			array(
				'taxonomy'         => $screen->taxonomy,
				'hide_empty'       => false,
				'fields'           => 'count',
				Query::ARG         => devorba_default_language(),
				self::MISSING_VAR  => $lang,
			)
		);
		$count = is_numeric( $count ) ? (int) $count : 0;
		/* translators: 1: number of items, 2: language name. */
		$label = sprintf( _n( '%1$d item has no translation in %2$s.', '%1$d items have no translation in %2$s.', $count, 'devorba' ), $count, Admin::language_label( $lang ) );
		echo '<div class="notice notice-info devorba-missing"><p><strong>' . esc_html( $label ) . '</strong> <a href="' . esc_url( remove_query_arg( array( self::MISSING_VAR, 'orderby' ) ) ) . '">' . esc_html__( 'Show all items', 'devorba' ) . '</a></p></div>';
	}

	/**
	 * Whether $lang is an active language other than the default one.
	 *
	 * @param mixed $lang
	 */
	private static function valid_missing( $lang ): bool {
		$settings = Settings::get();
		return is_string( $lang ) && '' !== $lang && $lang !== $settings['default_language'] && in_array( $lang, $settings['languages'], true );
	}

	/**
	 * pre_get_posts on a post list with MISSING_VAR: the main list query keeps the originals (the
	 * default language, untagged included) and passes the language on to filter_missing_clauses().
	 *
	 * @param \WP_Query $query
	 */
	public static function missing_main_query( $query ): void {
		global $pagenow;
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || ! is_admin() || 'edit.php' !== $pagenow ) {
			return;
		}
		$type = $query->get( 'post_type' );
		$lang = self::missing_language( is_string( $type ) && '' !== $type ? $type : 'post' );
		if ( null === $lang ) {
			return;
		}
		$query->set( Query::ARG, devorba_default_language() );
		$query->set( self::MISSING_VAR, $lang );
	}

	/**
	 * posts_clauses (after Query's language filter): a query with the MISSING_VAR argument keeps
	 * the posts whose translation group has no live element (a status Stats counts) in that
	 * language. One prepared NOT EXISTS.
	 *
	 * @param array     $clauses
	 * @param \WP_Query $query
	 * @return array
	 */
	public static function filter_missing_clauses( $clauses, $query ) {
		global $wpdb;
		if ( ! is_array( $clauses ) || ! $query instanceof \WP_Query ) {
			return $clauses;
		}
		$lang = $query->get( self::MISSING_VAR );
		if ( ! self::valid_missing( $lang ) ) {
			return $clauses;
		}
		$table    = Installer::table();
		$statuses = Stats::POST_STATUSES;
		$sql      = ' AND NOT EXISTS (SELECT 1 FROM ' . $table . ' dmo INNER JOIN ' . $table . ' dmt ON dmt.group_id = dmo.group_id AND dmt.element_type = dmo.element_type AND dmt.lang = %s'
			. ' INNER JOIN ' . $wpdb->posts . ' dmp ON dmp.ID = dmt.element_id AND dmp.post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')'
			. ' WHERE dmo.element_type = CONCAT(\'post_\', ' . $wpdb->posts . '.post_type) AND dmo.element_id = ' . $wpdb->posts . '.ID)';
		$clauses['where'] .= $wpdb->prepare( $sql, array_merge( array( $lang ), $statuses ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $clauses;
	}

	/**
	 * admin_notices of a post list filtered by MISSING_VAR: how many items have no translation in
	 * the language, and a link to the list without the filter.
	 */
	public static function missing_notice(): void {
		global $wp_query, $typenow;
		$lang = self::missing_language( is_string( $typenow ) && '' !== $typenow ? $typenow : 'post' );
		if ( null === $lang ) {
			return;
		}
		$count = $wp_query instanceof \WP_Query ? (int) $wp_query->found_posts : 0;
		/* translators: 1: number of items, 2: language name. */
		$label = sprintf( _n( '%1$d item has no translation in %2$s.', '%1$d items have no translation in %2$s.', $count, 'devorba' ), $count, Admin::language_label( $lang ) );
		echo '<div class="notice notice-info devorba-missing"><p><strong>' . esc_html( $label ) . '</strong> <a href="' . esc_url( remove_query_arg( self::MISSING_VAR ) ) . '">' . esc_html__( 'Show all items', 'devorba' ) . '</a></p></div>';
	}

	/**
	 * the_posts callback: prime only for the main query of the list screen.
	 *
	 * @param array     $posts
	 * @param \WP_Query $query
	 * @return array
	 */
	public static function prime_main_posts( $posts, $query = null ) {
		return $query instanceof \WP_Query && $query->is_main_query() ? self::prime_posts( $posts ) : $posts;
	}

	public static function add_column( $columns ) {
		$columns = (array) $columns;
		$columns[ self::COLUMN ] = '<span class="devorba-col-title">' . esc_html__( 'Languages', 'devorba' ) . '</span>';
		return $columns;
	}

	/**
	 * @param string $column
	 * @param int    $post_id
	 */
	public static function post_column( $column, $post_id ): void {
		if ( self::COLUMN === $column ) {
			echo self::post_column_html( (int) $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builder.
		}
	}

	/**
	 * @param string $content
	 * @param string $column
	 * @param int    $term_id
	 */
	public static function term_column( $content, $column, $term_id ) {
		if ( self::COLUMN !== $column ) {
			return $content;
		}
		$term = get_term( (int) $term_id );
		return $term instanceof \WP_Term ? $content . self::term_column_html( $term ) : $content;
	}

	/**
	 * Own language marker plus one flag per other active language: edit link or "+".
	 */
	public static function post_column_html( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		$type  = 'post_' . $post->post_type;
		$own   = devorba_get_element_language( $post->ID, $type );
		$own   = null !== $own ? $own : devorba_default_language();
		$known = devorba_get_translations( $post->ID, $type );
		$can   = Admin::can_duplicate( $post->ID );
		$out   = self::own_marker( $own );
		foreach ( devorba_active_languages() as $code => $language ) {
			if ( $code === $own ) {
				continue;
			}
			$title = $language['native'];
			if ( isset( $known[ $code ] ) ) {
				$link = get_edit_post_link( (int) $known[ $code ] );
				if ( $link && current_user_can( 'edit_post', (int) $known[ $code ] ) ) {
					$out .= self::edit_link( $link, $code, $title );
				} else {
					$out .= self::flag_only( $code, $title );
				}
			} elseif ( $can ) {
				/* translators: %s: language name */
				$out .= self::add_link( Admin::duplicate_url( $post->ID, $code ), $code, sprintf( __( 'Duplicate to %s', 'devorba' ), $title ) );
			}
		}
		return '<span class="devorba-langs">' . $out . '</span>';
	}

	/**
	 * Same as post_column_html() for a term.
	 */
	public static function term_column_html( \WP_Term $term ): string {
		$type  = 'tax_' . $term->taxonomy;
		$tt    = (int) $term->term_taxonomy_id;
		$own   = devorba_get_element_language( $tt, $type );
		$own   = null !== $own ? $own : devorba_default_language();
		$known = devorba_get_translations( $tt, $type );
		$can   = TermForm::can_duplicate( $term->taxonomy, (int) $term->term_id );
		$out   = self::own_marker( $own );
		foreach ( devorba_active_languages() as $code => $language ) {
			if ( $code === $own ) {
				continue;
			}
			$title = $language['native'];
			if ( isset( $known[ $code ] ) ) {
				$target = self::$term_map[ (int) $known[ $code ] ] ?? \DeVorba\Core\Duplicator::term_by_tt( (int) $known[ $code ] );
				$link   = $target ? get_edit_term_link( $target->term_id, $target->taxonomy ) : '';
				$out   .= $link ? self::edit_link( $link, $code, $title ) : self::flag_only( $code, $title );
			} elseif ( $can ) {
				/* translators: %s: language name */
				$out .= self::add_link( TermForm::duplicate_url( $tt, $code ), $code, sprintf( __( 'Add translation: %s', 'devorba' ), $title ) );
			}
		}
		return '<span class="devorba-langs">' . $out . '</span>';
	}

	private static function own_marker( string $code ): string {
		return '<span class="devorba-own" title="' . esc_attr( Admin::language_label( $code ) ) . '">' . Admin::flag_html( $code ) . '</span>';
	}

	private static function flag_only( string $code, string $title ): string {
		return '<span class="devorba-flag" title="' . esc_attr( $title ) . '">' . Admin::flag_html( $code ) . '</span>';
	}

	private static function edit_link( string $url, string $code, string $title ): string {
		return '<a class="devorba-flag" href="' . esc_url( $url ) . '" title="' . esc_attr( $title ) . '">' . Admin::flag_html( $code ) . '</a>';
	}

	private static function add_link( string $url, string $code, string $title ): string {
		return '<a class="devorba-add" href="' . esc_url( $url ) . '" title="' . esc_attr( $title ) . '">+<span class="screen-reader-text">' . esc_html( $title ) . '</span></a>';
	}

	/**
	 * Items per language of a post type, one grouped query. Untagged items count as the default
	 * language; statuses hidden from the "All" view (trash, auto-draft) are left out like core does.
	 *
	 * @return array code => count, in settings order.
	 */
	public static function post_language_counts( string $post_type ): array {
		global $wpdb;
		$statuses = array_values( get_post_stati( array( 'show_in_admin_all_list' => true ) ) );
		if ( array() === $statuses ) {
			return self::zero_counts();
		}
		$sql = 'SELECT COALESCE(t.lang, %s) AS lang, COUNT(*) AS n FROM ' . $wpdb->posts . ' p LEFT JOIN ' . Installer::table() . ' t'
			. ' ON t.element_type = CONCAT(\'post_\', p.post_type) AND t.element_id = p.ID'
			. ' WHERE p.post_type = %s AND p.post_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') GROUP BY 1';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( devorba_default_language(), $post_type ), $statuses ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return self::fill_counts( (array) $rows );
	}

	/**
	 * Terms per language of a taxonomy, one grouped query.
	 *
	 * @return array code => count.
	 */
	public static function term_language_counts( string $taxonomy ): array {
		global $wpdb;
		$sql  = 'SELECT COALESCE(t.lang, %s) AS lang, COUNT(*) AS n FROM ' . $wpdb->term_taxonomy . ' tt LEFT JOIN ' . Installer::table() . ' t'
			. ' ON t.element_type = CONCAT(\'tax_\', tt.taxonomy) AND t.element_id = tt.term_taxonomy_id'
			. ' WHERE tt.taxonomy = %s GROUP BY 1';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, devorba_default_language(), $taxonomy ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return self::fill_counts( (array) $rows );
	}

	private static function zero_counts(): array {
		return array_fill_keys( array_keys( devorba_active_languages() ), 0 );
	}

	private static function fill_counts( array $rows ): array {
		$counts = self::zero_counts();
		foreach ( $rows as $row ) {
			if ( isset( $counts[ $row['lang'] ] ) ) {
				$counts[ $row['lang'] ] = (int) $row['n'];
			}
		}
		return $counts;
	}

	/**
	 * "All (N) | Romana (n) | English (n)": links that switch the admin working language.
	 *
	 * @param array $counts code => count.
	 */
	private static function language_links( array $counts ): array {
		$current = Context::current();
		$links   = array();
		$links['devorba_all'] = self::view_link( Context::ALL, __( 'All languages', 'devorba' ), array_sum( $counts ), Context::ALL === $current );
		foreach ( devorba_active_languages() as $code => $language ) {
			$links[ 'devorba_' . $code ] = self::view_link( $code, $language['native'], $counts[ $code ] ?? 0, $code === $current );
		}
		return $links;
	}

	private static function view_link( string $lang, string $label, int $count, bool $current ): string {
		return '<a href="' . esc_url( Admin::lang_url( $lang ) ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>'
			. esc_html( $label ) . ' <span class="count">(' . (int) $count . ')</span></a>';
	}

	/**
	 * @param array  $views
	 * @param string $post_type
	 * @return array
	 */
	public static function add_views( array $views, string $post_type ): array {
		return array_merge( $views, self::language_links( self::post_language_counts( $post_type ) ) );
	}

	private static function term_views( string $taxonomy ): void {
		echo '<ul class="subsubsub devorba-views"><li>' . implode( ' | </li><li>', self::language_links( self::term_language_counts( $taxonomy ) ) ) . '</li></ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builder.
	}
}
