<?php
/**
 * WPML compat on migrated sites: theme code that asks for a term by a slug of the default language
 * gets the current language's term (TermSlugs).
 */

use DeVorba\Compat\Wpml\Module;
use DeVorba\Compat\Wpml\TermSlugs;
use DeVorba\Core\Translations;
use DeVorba\Import\Checks;

/**
 * Turn TermSlugs on (migration marker, hooks) and give the removal of its core hooks, which the
 * test runner does not restore (it restores only devorba/... hooks).
 */
function devorba_ts_on(): void {
	update_option( Checks::MIGRATED_OPTION, time() );
	TermSlugs::forget();
	TermSlugs::maybe_init();
}

function devorba_ts_off(): void {
	remove_action( 'parse_tax_query', array( TermSlugs::class, 'filter_tax_query' ) );
	remove_action( 'pre_get_terms', array( TermSlugs::class, 'filter_term_query' ) );
	TermSlugs::forget();
	if ( taxonomy_exists( 'projects_categories' ) ) {
		unregister_taxonomy( 'projects_categories' );
	}
}

/**
 * A ro term (and, with $en_slug, its en translation linked to it): [ ro term_id, en term_id or 0 ].
 */
function devorba_ts_term( string $taxonomy, string $slug, string $en_slug = '', string $lang = 'ro' ): array {
	devorba_switch_language( $lang );
	$ro = wp_insert_term( ucfirst( $slug ), $taxonomy, array( 'slug' => $slug ) );
	devorba_switch_language( null );
	if ( '' === $en_slug ) {
		return array( (int) $ro['term_id'], 0 );
	}
	devorba_switch_language( 'en' );
	$en = wp_insert_term( ucfirst( $en_slug ), $taxonomy, array( 'slug' => $en_slug ) );
	devorba_switch_language( null );
	$group = (int) Translations::row( 'tax_' . $taxonomy, (int) $ro['term_taxonomy_id'] )['group_id'];
	Translations::set( 'tax_' . $taxonomy, (int) $en['term_taxonomy_id'], 'en', $group, 'ro' );
	return array( (int) $ro['term_id'], (int) $en['term_id'] );
}

/**
 * Migrated site: category comunicare (ro) <-> comunicare-en (en), presa <-> presa-en, ro-only solo,
 * tag eveniment <-> event, custom taxonomy projects_categories anunturi <-> anunturi-en. One ro and
 * one en post in each pair; TermSlugs is on.
 */
function devorba_ts_fixture(): array {
	devorba_test_langs();
	register_taxonomy( 'projects_categories', 'post', array( 'public' => true, 'hierarchical' => true ) );
	devorba_test_settings( array( 'taxonomies' => array( 'projects_categories' => 1 ) ) );

	$f               = array();
	$f['comunicare'] = devorba_ts_term( 'category', 'comunicare', 'comunicare-en' );
	$f['presa']      = devorba_ts_term( 'category', 'presa', 'presa-en' );
	$f['solo']       = devorba_ts_term( 'category', 'solo' );
	$f['tag']        = devorba_ts_term( 'post_tag', 'eveniment', 'event' );
	$f['anunturi']   = devorba_ts_term( 'projects_categories', 'anunturi', 'anunturi-en' );

	$f['ro'] = devorba_test_post( array( 'post_title' => 'Ro', 'post_category' => array( $f['comunicare'][0] ), 'tags_input' => array( 'eveniment' ) ), 'ro' );
	$f['en'] = devorba_test_post( array( 'post_title' => 'En', 'post_category' => array( $f['comunicare'][1] ) ), 'en' );
	wp_set_object_terms( $f['en'], array( $f['tag'][1] ), 'post_tag' );
	$f['en_presa'] = devorba_test_post( array( 'post_title' => 'En presa', 'post_category' => array( $f['presa'][1] ) ), 'en' );
	$f['en_solo']  = devorba_test_post( array( 'post_title' => 'En solo', 'post_category' => array( $f['solo'][0] ) ), 'en' );
	$f['ro_proj']  = devorba_test_post( array( 'post_title' => 'Ro proiect' ), 'ro' );
	$f['en_proj']  = devorba_test_post( array( 'post_title' => 'En proiect' ), 'en' );
	wp_set_object_terms( $f['ro_proj'], array( $f['anunturi'][0] ), 'projects_categories' );
	wp_set_object_terms( $f['en_proj'], array( $f['anunturi'][1] ), 'projects_categories' );

	devorba_ts_on();
	return $f;
}

/**
 * Sorted post ids of a secondary query.
 */
function devorba_ts_ids( array $args ): array {
	$ids = wp_list_pluck( ( new WP_Query( $args + array( 'fields' => 'all', 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ) )->posts, 'ID' );
	return array_map( 'intval', $ids );
}

/**
 * Count the queries on the translations table (all of them, or those containing $needle) while $fn runs.
 */
function devorba_ts_queries( callable $fn, string $needle = '' ): int {
	$count = 0;
	$table = \DeVorba\Installer::table();
	$spy   = static function ( $sql ) use ( &$count, $table, $needle ) {
		if ( false !== strpos( (string) $sql, 'FROM ' . $table ) && ( '' === $needle || false !== strpos( (string) $sql, $needle ) ) ) {
			$count++;
		}
		return $sql;
	};
	add_filter( 'query', $spy );
	try {
		$fn();
	} finally {
		remove_filter( 'query', $spy );
	}
	return $count;
}

function test_category_name_translated_on_secondary_language() {
	$f = devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq( devorba_ts_ids( array( 'category_name' => 'comunicare' ) ), array( $f['en'] ), 'ro slug gives the en category posts' );
		devorba_assert_eq( devorba_ts_ids( array( 'category_name' => 'comunicare-en' ) ), array( $f['en'] ), 'en slug unchanged' );
		devorba_assert_eq( devorba_ts_ids( array( 'projects_categories' => 'anunturi' ) ), array( $f['en_proj'] ), 'custom taxonomy query var' );
		devorba_test_go( home_url_raw( '/' ) );
		devorba_assert_eq( devorba_ts_ids( array( 'category_name' => 'comunicare' ) ), array( $f['ro'] ), 'default language unchanged' );
	} finally {
		devorba_ts_off();
	}
}

function test_tag_translated() {
	$f = devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq( devorba_ts_ids( array( 'tag' => 'eveniment' ) ), array( $f['en'] ), 'tag' );
		devorba_assert_eq( devorba_ts_ids( array( 'tag_slug__in' => array( 'eveniment' ) ) ), array( $f['en'] ), 'tag_slug__in' );
	} finally {
		devorba_ts_off();
	}
}

function test_tax_query_slug_translated() {
	$f = devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		$clause = array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => 'comunicare' );
		devorba_assert_eq( devorba_ts_ids( array( 'tax_query' => array( $clause ) ) ), array( $f['en'] ), 'terms as a string' );
		$clause['terms'] = 'comunicare,presa';
		$q               = new WP_Query( array( 'tax_query' => array( $clause ) ) );
		devorba_assert_eq( $q->tax_query->queries[0]['terms'], array( 'comunicare-en,presa-en' ), 'terms as a comma-separated string: slug by slug' );
		$clause['terms'] = array( 'comunicare', 'presa' );
		devorba_assert_eq( devorba_ts_ids( array( 'tax_query' => array( $clause ) ) ), array( $f['en'], $f['en_presa'] ), 'terms as an array' );
		$nested = array(
			'relation' => 'OR',
			array( 'taxonomy' => 'projects_categories', 'field' => 'slug', 'terms' => array( 'anunturi' ) ),
			array(
				'relation' => 'AND',
				array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => array( 'comunicare' ) ),
				array( 'taxonomy' => 'post_tag', 'field' => 'slug', 'terms' => 'eveniment' ),
			),
		);
		devorba_assert_eq( devorba_ts_ids( array( 'tax_query' => $nested ) ), array( $f['en'], $f['en_proj'] ), 'nested relation, several taxonomies' );
		$q = new WP_Query( array( 'tax_query' => $nested ) );
		devorba_assert_eq( $q->tax_query->queries[1][0]['terms'], array( 'comunicare-en' ), 'nested clause rewritten' );
		devorba_assert_eq( $q->tax_query->queried_terms['projects_categories']['terms'], array( 'anunturi-en' ), 'queried terms follow' );
	} finally {
		devorba_ts_off();
	}
}

function test_tax_query_term_id_untouched() {
	$f = devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		$args = array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'term_id', 'terms' => array( $f['comunicare'][0] ) ) ) );
		$q    = new WP_Query( $args );
		devorba_assert_eq( $q->tax_query->queries[0]['terms'], array( $f['comunicare'][0] ), 'term ids are not rewritten' );
		devorba_assert_eq( devorba_ts_ids( $args ), array(), 'ro term id keeps its (ro) posts, filtered out on /en/' );
		devorba_assert_eq( devorba_ts_queries( static function () use ( $args ) { new WP_Query( $args ); }, 'AS dst' ), 0, 'no lookup for term ids' );
	} finally {
		devorba_ts_off();
	}
}

function test_mixed_slugs_each_mapped() {
	$f = devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq(
			TermSlugs::map( array( 'category', 'post_tag' ), array( 'comunicare', 'solo', 'presa-en', 'eveniment' ), 'en' ),
			array( 'category' => array( 'comunicare' => 'comunicare-en' ), 'post_tag' => array( 'eveniment' => 'event' ) ),
			'only translated default-language slugs are in the map'
		);
		devorba_assert_eq( TermSlugs::map( array( 'category' ), array( 'comunicare' ), 'ru' ), array(), 'no ru translation: nothing mapped' );
		$clause = array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => array( 'comunicare', 'solo', 'presa-en' ) );
		$q      = new WP_Query( array( 'tax_query' => array( $clause ) ) );
		devorba_assert_eq( $q->tax_query->queries[0]['terms'], array( 'comunicare-en', 'solo', 'presa-en' ), 'each slug on its own' );
		devorba_assert_eq( devorba_ts_ids( array( 'tax_query' => array( $clause ) ) ), array( $f['en'], $f['en_presa'], $f['en_solo'] ), 'untranslated term used as is' );
		$slugs = wp_list_pluck( get_terms( array( 'taxonomy' => 'category', 'slug' => array( 'comunicare', 'solo', 'presa-en' ), 'hide_empty' => false, 'orderby' => 'slug' ) ), 'slug' );
		devorba_assert_eq( $slugs, array( 'comunicare-en', 'presa-en', 'solo' ), 'get_terms: translated, kept and already en' );
	} finally {
		devorba_ts_off();
	}
}

function test_get_term_by_slug_returns_translation() {
	devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq( get_term_by( 'slug', 'comunicare', 'category' )->slug, 'comunicare-en', 'category' );
		devorba_assert_eq( get_term_by( 'slug', 'anunturi', 'projects_categories' )->slug, 'anunturi-en', 'custom taxonomy' );
		devorba_assert_eq( get_term_by( 'slug', 'comunicare-en', 'category' )->slug, 'comunicare-en', 'en slug' );
	} finally {
		devorba_ts_off();
	}
}

function test_get_term_by_slug_without_translation_returns_requested() {
	$f = devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		$term = get_term_by( 'slug', 'solo', 'category' );
		devorba_assert( $term instanceof WP_Term && $term->term_id === $f['solo'][0], 'ro term without a translation' );
		devorba_test_go( home_url_raw( '/ru/' ) );
		devorba_assert_eq( get_term_by( 'slug', 'comunicare', 'category' )->slug, 'comunicare', 'no ru translation: the requested term' );
	} finally {
		devorba_ts_off();
	}
}

function test_default_language_makes_no_lookup() {
	devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/' ) );
		$n = devorba_ts_queries(
			static function () {
				new WP_Query( array( 'category_name' => 'comunicare' ) );
				get_term_by( 'slug', 'presa', 'category' );
				get_terms( array( 'taxonomy' => 'category', 'slug' => 'solo', 'hide_empty' => false ) );
			}
		);
		devorba_assert_eq( $n, 0, 'no query on the translations table in the default language' );
	} finally {
		devorba_ts_off();
	}
}

function test_main_query_not_rewritten() {
	devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/category/comunicare/' ) );
		devorba_assert( is_404(), 'ro category slug under /en/ stays a 404' );
		devorba_test_go( home_url_raw( '/en/category/comunicare-en/' ) );
		devorba_assert( ! is_404() && is_category( 'comunicare-en' ), 'en category archive' );
		devorba_assert_eq( get_term_by( 'slug', 'comunicare', 'category' )->slug, 'comunicare-en', 'theme code after the main query is mapped' );
	} finally {
		devorba_ts_off();
	}
}

function test_pre_get_posts_lookup_on_blog_home_is_mapped() {
	$f   = devorba_ts_fixture();
	$got = array();
	$cb  = static function ( $query ) use ( &$got ) {
		if ( ! $query->is_main_query() || isset( $got['term'] ) ) {
			return;
		}
		$got['term']  = get_term_by( 'slug', 'comunicare', 'category' );
		$got['posts'] = devorba_ts_ids( array( 'category_name' => 'solo' ) );
	};
	add_action( 'pre_get_posts', $cb );
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert( $got['term'] instanceof WP_Term && 'comunicare-en' === $got['term']->slug, 'get_term_by from pre_get_posts gives the en term' );
		devorba_assert_eq( $got['posts'], array( $f['en_solo'] ), 'untranslated secondary query inside the main query flow keeps its fallback' );
		devorba_test_go( home_url_raw( '/en/category/comunicare-en/' ) );
		devorba_assert_eq( devorba_ts_ids( array( 'category_name' => 'solo' ) ), array( $f['en_solo'] ), 'fallback after a category archive' );
	} finally {
		remove_action( 'pre_get_posts', $cb );
		devorba_ts_off();
	}
}

function test_identical_slug_in_both_languages_stays_in_current_language() {
	global $wpdb;
	$f = devorba_ts_fixture();
	try {
		$pair = devorba_ts_term( 'category', 'shared', 'shared-tmp' );
		$wpdb->update( $wpdb->terms, array( 'slug' => 'shared' ), array( 'term_id' => $pair[1] ) );
		clean_term_cache( $pair[1], 'category' );
		$alone = devorba_ts_term( 'category', 'twin' );
		devorba_switch_language( 'en' );
		$twin_en = wp_insert_term( 'Twin EN', 'category', array( 'slug' => 'twin-tmp' ) );
		devorba_switch_language( null );
		$wpdb->update( $wpdb->terms, array( 'slug' => 'twin' ), array( 'term_id' => (int) $twin_en['term_id'] ) );
		clean_term_cache( (int) $twin_en['term_id'], 'category' );
		TermSlugs::forget();

		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq( TermSlugs::map( array( 'category' ), array( 'shared' ), 'en' ), array(), 'same slug: nothing to replace' );
		devorba_assert_eq( get_term_by( 'slug', 'shared', 'category' )->term_id, $pair[1], 'linked pair with one slug: the en term' );
		devorba_assert_eq( get_term_by( 'slug', 'twin', 'category' )->term_id, (int) $twin_en['term_id'], 'unlinked terms with one slug: the en term' );
		$ids = array_map( 'intval', wp_list_pluck( get_terms( array( 'taxonomy' => 'category', 'slug' => array( 'shared', 'comunicare' ), 'hide_empty' => false ) ), 'term_id' ) );
		sort( $ids );
		$want = array( $pair[1], $f['comunicare'][1] );
		sort( $want );
		devorba_assert_eq( $ids, $want, 'get_terms stays in en' );
		devorba_assert( $alone[0] > 0, 'fixture' );
	} finally {
		devorba_ts_off();
	}
}

function test_one_cached_lookup_per_slug_set() {
	devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		$run = static function () {
			new WP_Query( array( 'category_name' => 'comunicare', 'cache_results' => false ) );
		};
		devorba_assert_eq( devorba_ts_queries( $run, 'AS dst' ), 1, 'first query: one lookup (its term query reuses it)' );
		devorba_assert_eq( devorba_ts_queries( $run, 'AS dst' ), 0, 'same slugs: memo' );
		devorba_assert_eq( devorba_ts_queries( static function () { TermSlugs::map( array( 'category' ), array( 'comunicare', 'presa', 'solo' ), 'en' ); }, 'AS dst' ), 1, 'several slugs: one lookup' );
		TermSlugs::forget();
		devorba_assert_eq( devorba_ts_queries( $run, 'AS dst' ), 0, 'after forget(): object cache' );
	} finally {
		devorba_ts_off();
	}
}

function test_new_translation_link_invalidates() {
	$f = devorba_ts_fixture();
	try {
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq( get_term_by( 'slug', 'solo', 'category' )->slug, 'solo', 'no translation yet' );
		devorba_switch_language( 'en' );
		$en = wp_insert_term( 'Solo EN', 'category', array( 'slug' => 'solo-en' ) );
		devorba_switch_language( null );
		$group = (int) Translations::row( 'tax_category', devorba_test_tt( $f['solo'][0], 'category' ) )['group_id'];
		Translations::set( 'tax_category', (int) $en['term_taxonomy_id'], 'en', $group, 'ro' );
		devorba_assert_eq( TermSlugs::map( array( 'category' ), array( 'solo' ), 'en' ), array( 'category' => array( 'solo' => 'solo-en' ) ), 'new link seen' );
		devorba_assert_eq( get_term_by( 'slug', 'solo', 'category' )->slug, 'solo-en', 'get_term_by follows the new link' );
	} finally {
		devorba_ts_off();
	}
}

function test_inactive_without_migration_marker() {
	devorba_test_langs();
	delete_option( Checks::MIGRATED_OPTION );
	try {
		Module::init();
		devorba_assert( false === has_action( 'parse_tax_query', array( TermSlugs::class, 'filter_tax_query' ) ), 'not hooked without the marker' );
		devorba_assert( false === has_action( 'pre_get_terms', array( TermSlugs::class, 'filter_term_query' ) ), 'term queries not hooked' );
		devorba_assert( ! TermSlugs::active(), 'inactive' );
		update_option( Checks::MIGRATED_OPTION, time() );
		devorba_assert( TermSlugs::active(), 'active with the marker' );
		Module::init();
		devorba_assert( false !== has_action( 'parse_tax_query', array( TermSlugs::class, 'filter_tax_query' ) ), 'hooked with the marker' );
	} finally {
		devorba_ts_off();
	}
}

function test_inactive_with_compat_off() {
	devorba_test_langs();
	update_option( Checks::MIGRATED_OPTION, time() );
	devorba_test_settings( array( 'compat_wpml' => 0 ) );
	try {
		Module::maybe_init();
		devorba_assert( false === has_action( 'parse_tax_query', array( TermSlugs::class, 'filter_tax_query' ) ), 'compat off: not hooked' );
		devorba_assert( false === has_action( 'pre_get_terms', array( TermSlugs::class, 'filter_term_query' ) ), 'compat off: term queries not hooked' );
	} finally {
		devorba_ts_off();
	}
}
