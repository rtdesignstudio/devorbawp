<?php
/**
 * Setting adjust_ids beyond links (0.9.2, WPML's auto_adjust_ids): query arguments, get_term,
 * get_terms arguments and ACF ID values of another language give the current language's
 * translation; the import reads every storage form of WPML's value. Found by a pilot migration:
 * a theme's wp_get_recent_posts( [ 'category' => <ro ID> ] ) and get_term( <ro ID> ) showed
 * Romanian content on /en/.
 */
use DeVorba\Core\AdjustIds;
use DeVorba\Core\Links;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Import\Engine;
use DeVorba\Import\Steps\SettingsStep;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

/**
 * Link $id ($lang) into the group of $original (default language).
 */
function devorba_adj_link( string $type, int $original, int $id, string $lang ): void {
	Translations::set( $type, $id, $lang, (int) Translations::row( $type, $original )['group_id'], 'ro' );
}

/**
 * A ro category with an en translation, ro posts in it (two translated, one not), en posts in
 * the en category, a ro tag with an en translation, a ro tag without, a ro page with an en draft.
 *
 * @return array<string,int>
 */
function devorba_adj_fixture(): array {
	devorba_test_langs();
	$f = array();
	foreach ( array( 'cat' => 'category', 'tag' => 'post_tag' ) as $key => $tax ) {
		$ro = wp_insert_term( 'RO ' . $key, $tax, array( 'slug' => 'ro-' . $key ) );
		$en = wp_insert_term( 'EN ' . $key, $tax, array( 'slug' => 'en-' . $key ) );
		$f[ $key . '_ro' ]    = (int) $ro['term_id'];
		$f[ $key . '_en' ]    = (int) $en['term_id'];
		$f[ $key . '_ro_tt' ] = devorba_test_tt( $f[ $key . '_ro' ], $tax );
		$f[ $key . '_en_tt' ] = devorba_test_tt( $f[ $key . '_en' ], $tax );
		Translations::set( 'tax_' . $tax, $f[ $key . '_ro_tt' ], 'ro' );
		devorba_adj_link( 'tax_' . $tax, $f[ $key . '_ro_tt' ], $f[ $key . '_en_tt' ], 'en' );
	}
	$lone           = wp_insert_term( 'Doar RO', 'post_tag', array( 'slug' => 'doar-ro' ) );
	$f['tag_lone']  = (int) $lone['term_id'];
	Translations::set( 'tax_post_tag', devorba_test_tt( $f['tag_lone'], 'post_tag' ), 'ro' );
	$date = strtotime( '2026-01-01 10:00:00' );
	foreach ( array( 'a', 'b', 'c' ) as $i => $key ) {
		$f[ $key . '_ro' ] = devorba_test_post( array( 'post_title' => strtoupper( $key ) . ' RO', 'post_date' => gmdate( 'Y-m-d H:i:s', $date + $i * 60 ), 'post_category' => array( $f['cat_ro'] ), 'tags_input' => array( $f['tag_ro'] ) ), 'ro' );
		if ( 'c' === $key ) {
			continue;
		}
		$f[ $key . '_en' ] = devorba_test_post( array( 'post_title' => strtoupper( $key ) . ' EN', 'post_date' => gmdate( 'Y-m-d H:i:s', $date + $i * 60 ), 'post_category' => array( $f['cat_en'] ), 'tags_input' => array( $f['tag_en'] ) ), 'en' );
		devorba_adj_link( 'post_post', $f[ $key . '_ro' ], $f[ $key . '_en' ], 'en' );
	}
	$f['page_ro']  = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Pagina' ), 'ro' );
	$f['page_en']  = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Page', 'post_status' => 'draft' ), 'en' );
	devorba_adj_link( 'post_page', $f['page_ro'], $f['page_en'], 'en' );
	$f['kid_ro'] = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Copil', 'post_parent' => $f['page_ro'] ), 'ro' );
	return $f;
}

/**
 * Queries on the translations table while $fn runs.
 */
function devorba_adj_count_queries( callable $fn ): int {
	$count = 0;
	$table = \DeVorba\Installer::table();
	$spy   = static function ( $sql ) use ( &$count, $table ) {
		if ( false !== strpos( (string) $sql, 'FROM ' . $table ) ) {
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

/**
 * A local ACF field group on posts.
 */
function devorba_adj_acf_group( string $key, array $fields ): void {
	acf_add_local_field_group(
		array(
			'key'      => $key,
			'title'    => $key,
			'fields'   => $fields,
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	\DeVorba\Integrations\Acf\Fields::flush();
}

function devorba_adj_on( bool $on = true ): void {
	Settings::update( array_merge( Settings::get(), array( 'adjust_ids' => $on ? 1 : 0 ) ) );
}

/**
 * IDs of a list of posts, sorted.
 *
 * @param array $posts WP_Post objects or arrays with ID.
 */
function devorba_adj_ids( array $posts ): array {
	$ids = array();
	foreach ( $posts as $p ) {
		$ids[] = (int) ( is_array( $p ) ? $p['ID'] : ( is_object( $p ) ? $p->ID : $p ) );
	}
	sort( $ids );
	return $ids;
}

function test_adjust_ids_recent_posts_by_category() {
	$f = devorba_adj_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	$args = array( 'category' => $f['cat_ro'], 'numberposts' => 10 );
	devorba_assert_eq( devorba_adj_ids( wp_get_recent_posts( $args ) ), devorba_adj_ids( array( $f['a_ro'], $f['b_ro'], $f['c_ro'] ) ), 'off: the ro posts of the ro category (as before)' );
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_adj_ids( wp_get_recent_posts( $args ) ), devorba_adj_ids( array( $f['a_en'], $f['b_en'] ) ), 'on: the en posts of its en translation, as WPML gives them' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'cat' => (string) $f['cat_ro'] ) ) ), devorba_adj_ids( array( $f['a_en'], $f['b_en'] ) ), 'get_posts cat as a string' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'category__in' => array( $f['cat_ro'] ) ) ) ), devorba_adj_ids( array( $f['a_en'], $f['b_en'] ) ), 'category__in' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'tag_id' => $f['tag_ro'] ) ) ), devorba_adj_ids( array( $f['a_en'], $f['b_en'] ) ), 'tag_id' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'tag__in' => array( (string) $f['tag_ro'] ) ) ) ), devorba_adj_ids( array( $f['a_en'], $f['b_en'] ) ), 'tag__in with string IDs' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'cat' => '-' . $f['cat_ro'], 'post__in' => array( $f['a_en'], $f['b_en'] ) ) ) ), array(), 'an excluded category (-ID) is adjusted too' );
	$q = new WP_Query( array( 'cat' => $f['cat_ro'] ) );
	devorba_assert_eq( devorba_adj_ids( $q->posts ), devorba_adj_ids( array( $f['a_en'], $f['b_en'] ) ), 'a language-filtered WP_Query finds the en posts (it found none before)' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'cat' => $f['cat_en'] ) ) ), devorba_adj_ids( array( $f['a_ro'], $f['b_ro'], $f['c_ro'] ) ), 'en category on a ro page: the ro category' );
}

function test_adjust_ids_tax_query() {
	$f = devorba_adj_fixture();
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	$en = devorba_adj_ids( array( $f['a_en'], $f['b_en'] ) );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( $f['cat_ro'] ) ) ) ) ) ), $en, 'tax_query, default field term_id' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'term_taxonomy_id', 'terms' => $f['cat_ro_tt'] ) ) ) ) ), $en, 'tax_query by term_taxonomy_id' );
	devorba_assert_eq(
		devorba_adj_ids(
			get_posts(
				array(
					'tax_query' => array(
						'relation' => 'AND',
						array( 'taxonomy' => 'category', 'field' => 'term_id', 'terms' => array( $f['cat_ro'] ) ),
						array(
							'relation' => 'OR',
							array( 'taxonomy' => 'post_tag', 'field' => 'term_id', 'terms' => (string) $f['tag_ro'] ),
						),
					),
				)
			)
		),
		$en,
		'nested tax_query clauses'
	);
	$by_slug = array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => 'ro-cat' ) ) );
	$on      = devorba_adj_ids( get_posts( $by_slug ) );
	devorba_adj_on( false );
	devorba_assert_eq( $on, devorba_adj_ids( get_posts( $by_slug ) ), 'a clause by slug is left alone (as with the setting off)' );
}

function test_adjust_ids_post_id_arguments() {
	$f = devorba_adj_fixture();
	devorba_adj_on();
	wp_set_current_user( 0 );
	devorba_test_go( home_url_raw( '/en/' ) );
	$got = get_posts( array( 'post__in' => array( $f['c_ro'], $f['a_ro'] ), 'orderby' => 'post__in' ) );
	devorba_assert_eq( wp_list_pluck( $got, 'ID' ), array( $f['c_ro'], $f['a_en'] ), 'post__in: en translation, the ID without one kept, order kept' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'post__not_in' => array( $f['a_ro'] ), 'category__in' => array( $f['cat_en'] ) ) ) ), array( $f['b_en'] ), 'post__not_in' );
	$q = new WP_Query( array( 'p' => $f['a_ro'] ) );
	devorba_assert_eq( devorba_adj_ids( $q->posts ), array( $f['a_en'] ), 'p' );
	$q = new WP_Query( array( 'page_id' => $f['page_ro'] ) );
	devorba_assert_eq( devorba_adj_ids( $q->posts ), array( $f['page_ro'] ), 'page_id whose translation is a draft: kept for visitors' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'post_type' => 'page', 'post_parent' => $f['page_ro'] ) ) ), array( $f['kid_ro'] ), 'post_parent without a viewable translation: kept' );
	devorba_assert_eq( get_the_title( $f['a_ro'] ), 'A RO', 'get_the_title( <ID> ) is not adjusted (WPML neither)' );
}

function test_adjust_ids_get_term_and_post_terms() {
	$f = devorba_adj_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_term( $f['cat_ro'] )->term_id, $f['cat_ro'], 'off: get_term as stored' );
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_term( $f['cat_ro'] )->term_id, $f['cat_en'], 'get_term: the en translation, as WPML\'s get_term_adjust_id' );
	devorba_assert_eq( get_term( $f['cat_ro'], 'category' )->name, 'EN cat', 'with the taxonomy' );
	devorba_assert_eq( get_category( $f['cat_ro'] )->term_id, $f['cat_en'], 'get_category' );
	devorba_assert_eq( get_term_by( 'id', $f['cat_ro'], 'category' )->term_id, $f['cat_en'], 'get_term_by id' );
	devorba_assert_eq( get_term( $f['tag_lone'] )->term_id, $f['tag_lone'], 'a term without translation is kept' );
	devorba_assert_eq( get_term( $f['cat_en'] )->term_id, $f['cat_en'], 'a term in the current language is unchanged' );
	devorba_assert_eq( wp_list_pluck( wp_get_post_terms( $f['c_ro'], 'category' ), 'term_id' ), array( $f['cat_ro'] ), 'wp_get_post_terms of a ro post on /en/: as stored (the one difference from WPML: WordPress caches object terms per object)' );
	$terms = get_the_terms( $f['c_ro'], 'post_tag' );
	devorba_assert_eq( wp_list_pluck( (array) $terms, 'term_id' ), array( $f['tag_en'] ), 'get_the_terms' );
	devorba_assert_eq( wp_list_pluck( get_terms( array( 'taxonomy' => 'category', 'include' => array( $f['cat_ro'] ), 'hide_empty' => false ) ), 'term_id' ), array( $f['cat_en'] ), 'get_terms include' );
	devorba_assert_eq( wp_list_pluck( get_terms( array( 'taxonomy' => 'post_tag', 'exclude' => (string) $f['tag_ro'], 'hide_empty' => false ) ), 'term_id' ), array(), 'get_terms exclude (a string list): the en tag is left out' );
	devorba_assert_eq( Links::without_adjust( static function () use ( $f ) { return get_term( $f['cat_ro'] )->term_id; } ), $f['cat_ro'], 'without_adjust: as stored' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['cat_ro'], 'category', false, 'ro' ), $f['cat_ro'], 'wpml_object_id names the element exactly' );
	devorba_assert_eq( apply_filters( 'wpml_object_id', $f['cat_ro'], 'category', true, 'en' ), $f['cat_en'], 'wpml_object_id to en' );
	devorba_assert_eq( \DeVorba\Compat\Wpml\Module::term_taxonomy_id( $f['cat_ro'], 'category' ), $f['cat_ro_tt'], 'the WPML API reads the term itself' );
}

function test_adjust_ids_main_query_and_its_term_untouched() {
	$f = devorba_adj_fixture();
	devorba_adj_on();
	// No prefix: no language 404 check, the queried object is read after the `wp` action.
	devorba_test_go( home_url_raw( '/?cat=' . $f['cat_en'] ) );
	global $wp_query;
	devorba_assert_eq( (int) $wp_query->get( 'cat' ), $f['cat_en'], 'the main query keeps the ID the URL asked for' );
	devorba_assert_eq( get_queried_object_id(), $f['cat_en'], 'and its queried object' );
	devorba_test_go( home_url_raw( '/en/category/en-cat/' ) );
	devorba_assert_eq( get_queried_object_id(), $f['cat_en'], 'the en category archive' );
	$urls = \DeVorba\Core\Front::element_urls( get_queried_object() );
	devorba_assert( false === strpos( (string) ( $urls['ro'] ?? '' ), '/en/' ) && false !== strpos( (string) ( $urls['ro'] ?? '' ), 'ro-cat' ), 'hreflang of the term: the ro term at its own URL' );
}

function test_adjust_ids_not_in_admin_rest_or_all_languages() {
	$f = devorba_adj_fixture();
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	set_current_screen( 'edit-post' );
	devorba_assert_eq( get_term( $f['cat_ro'] )->term_id, $f['cat_ro'], 'admin: get_term as stored' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'cat' => $f['cat_ro'] ) ) ), devorba_adj_ids( array( $f['a_ro'], $f['b_ro'], $f['c_ro'] ) ), 'admin: query as asked' );
	unset( $GLOBALS['current_screen'] );
	devorba_test_request( home_url_raw( '/en/?rest_route=/wp/v2/posts' ) );
	devorba_assert_eq( get_term( $f['cat_ro'] )->term_id, $f['cat_ro'], 'REST: get_term as stored' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'post__in' => array( $f['a_ro'] ) ) ) ), array( $f['a_ro'] ), 'REST: post__in as asked' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'post__in' => array( $f['a_ro'] ), 'devorba_lang' => 'all' ) ) ), array( $f['a_ro'] ), 'a query for every language: as asked' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'post__in' => array( $f['a_en'] ), 'devorba_lang' => 'ro', 'suppress_filters' => false ) ) ), array( $f['a_ro'] ), 'a query in another language: that language' );
	add_filter( 'wp_doing_cron', '__return_true' );
	devorba_assert_eq( get_term( $f['cat_ro'] )->term_id, $f['cat_ro'], 'cron: as stored' );
	remove_filter( 'wp_doing_cron', '__return_true' );
	add_filter( 'wp_doing_ajax', '__return_true' );
	devorba_assert_eq( get_term( $f['cat_ro'] )->term_id, $f['cat_en'], 'AJAX: adjusted, as WPML does' );
	remove_filter( 'wp_doing_ajax', '__return_true' );
}

/**
 * ACF fields holding IDs on an en post.
 */
function test_adjust_ids_acf_id_fields() {
	$f = devorba_adj_fixture();
	devorba_adj_acf_group(
		'group_devorba_adj_ids',
		array(
			array( 'key' => 'field_adji_rel', 'label' => 'r', 'name' => 'adji_rel', 'type' => 'relationship', 'return_format' => 'id' ),
			array( 'key' => 'field_adji_obj', 'label' => 'o', 'name' => 'adji_obj', 'type' => 'post_object', 'return_format' => 'object' ),
			array( 'key' => 'field_adji_tax', 'label' => 't', 'name' => 'adji_tax', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'multi_select', 'return_format' => 'id', 'load_terms' => 0, 'save_terms' => 0 ),
		)
	);
	$host = devorba_test_post( array( 'post_title' => 'Host EN' ), 'en' );
	foreach ( array( 'adji_rel' => array( (string) $f['b_ro'], (string) $f['c_ro'], (string) $f['a_ro'] ), 'adji_obj' => (string) $f['a_ro'], 'adji_tax' => array( (string) $f['cat_ro'] ) ) as $key => $value ) {
		update_post_meta( $host, $key, $value );
		update_post_meta( $host, '_' . $key, 'field_' . $key );
	}
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( array_map( 'intval', (array) get_field( 'adji_rel', $host ) ), array( $f['b_ro'], $f['c_ro'], $f['a_ro'] ), 'off: relationship as stored' );
	devorba_adj_on();
	acf_get_store( 'values' )->reset();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( array_map( 'intval', (array) get_field( 'adji_rel', $host ) ), array( $f['b_en'], $f['c_ro'], $f['a_en'] ), 'relationship: en IDs, order kept, the ID without translation kept' );
	$obj = get_field( 'adji_obj', $host );
	devorba_assert_eq( $obj instanceof WP_Post ? $obj->ID : null, $f['a_en'], 'post_object: the en post' );
	devorba_assert_eq( array_map( 'intval', (array) get_field( 'adji_tax', $host ) ), array( $f['cat_en'] ), 'taxonomy: the en term' );
	devorba_assert_eq( get_post_meta( $host, 'adji_rel', true ), array( (string) $f['b_ro'], (string) $f['c_ro'], (string) $f['a_ro'] ), 'the stored value is unchanged' );
	acf_get_store( 'values' )->reset();
	set_current_screen( 'post' );
	devorba_assert_eq( array_map( 'intval', (array) get_field( 'adji_rel', $host ) ), array( $f['b_ro'], $f['c_ro'], $f['a_ro'] ), 'admin: as stored' );
	unset( $GLOBALS['current_screen'] );
	acf_get_store( 'values' )->reset();
	$shown = null;
	$spy   = static function ( $value, $post_id, $field ) use ( &$shown ) {
		if ( 'adji_rel' === ( $field['name'] ?? '' ) ) {
			$shown = $value;
		}
		return $value;
	};
	add_filter( 'acf/load_value', $spy, 99, 3 );
	ob_start();
	acf_render_fields( array( acf_get_field( 'adji_rel' ) ), $host );
	ob_end_clean();
	remove_filter( 'acf/load_value', $spy, 99 );
	devorba_assert_eq( array_map( 'intval', (array) $shown ), array( $f['b_ro'], $f['c_ro'], $f['a_ro'] ), 'a form (acf_form() on the front end): as stored, it is saved back' );
}

/**
 * A template reads a field with get_field(), then shows acf_form() for the same post: ACF keeps
 * the loaded value in its per-request store, so the form must not get the adjusted value from
 * there (it would be saved back). No manual reset of ACF's store here.
 */
function test_adjust_ids_acf_form_after_get_field_shows_stored_values() {
	$f = devorba_adj_fixture();
	devorba_adj_acf_group(
		'group_devorba_adj_form',
		array(
			array( 'key' => 'field_adjf_rel', 'label' => 'r', 'name' => 'adjf_rel', 'type' => 'relationship', 'return_format' => 'id' ),
			array( 'key' => 'field_adjf_url', 'label' => 'u', 'name' => 'adjf_url', 'type' => 'url' ),
			array(
				'key'        => 'field_adjf_rep',
				'label'      => 'rp',
				'name'       => 'adjf_rep',
				'type'       => 'repeater',
				'sub_fields' => array( array( 'key' => 'field_adjf_sub', 'label' => 's', 'name' => 'sub', 'type' => 'post_object', 'return_format' => 'id' ) ),
			),
		)
	);
	$host   = devorba_test_post( array( 'post_title' => 'Form host EN' ), 'en' );
	$ro_url = get_permalink( $f['a_ro'] );
	$stored = array(
		'adjf_rel'       => array( (string) $f['b_ro'], (string) $f['a_ro'] ),
		'adjf_url'       => $ro_url,
		'adjf_rep'       => 1,
		'adjf_rep_0_sub' => (string) $f['a_ro'],
	);
	$keys   = array( 'adjf_rel' => 'field_adjf_rel', 'adjf_url' => 'field_adjf_url', 'adjf_rep' => 'field_adjf_rep', 'adjf_rep_0_sub' => 'field_adjf_sub' );
	foreach ( $stored as $key => $value ) {
		update_post_meta( $host, $key, $value );
		update_post_meta( $host, '_' . $key, $keys[ $key ] );
	}
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	acf_get_store( 'values' )->reset();
	$en_url = Links::without_adjust( static function () use ( $f ) { return get_permalink( $f['a_en'] ); } );
	devorba_assert_eq( array_map( 'intval', (array) get_field( 'adjf_rel', $host ) ), array( $f['b_en'], $f['a_en'] ), 'get_field: adjusted' );
	devorba_assert_eq( get_field( 'adjf_url', $host ), $en_url, 'get_field: url converted' );
	$rows = get_field( 'adjf_rep', $host );
	devorba_assert_eq( (int) ( $rows[0]['sub'] ?? 0 ), $f['a_en'], 'get_field: repeater sub field adjusted' );
	devorba_assert_eq( array_map( 'intval', (array) get_field( 'adjf_rel', $host, false ) ), array( $f['b_en'], $f['a_en'] ), 'raw get_field: adjusted too' );

	$shown = array();
	$spy   = static function ( $field ) use ( &$shown ) {
		$name = (string) ( $field['_name'] ?? '' );
		if ( ! array_key_exists( $name, $shown ) ) {
			$shown[ $name ] = $field['value'] ?? null;
		}
		return $field;
	};
	add_filter( 'acf/prepare_field', $spy, 99 );
	ob_start();
	acf_render_fields( array( acf_get_field( 'adjf_rel' ), acf_get_field( 'adjf_url' ), acf_get_field( 'adjf_rep' ) ), $host );
	ob_end_clean();
	remove_filter( 'acf/prepare_field', $spy, 99 );
	devorba_assert_eq( array_map( 'intval', (array) ( $shown['adjf_rel'] ?? array() ) ), array( $f['b_ro'], $f['a_ro'] ), 'form after get_field: relationship as stored' );
	devorba_assert_eq( $shown['adjf_url'] ?? null, $ro_url, 'form after get_field: url as stored' );
	$sub = is_array( $shown['adjf_rep'] ?? null ) ? reset( $shown['adjf_rep'] ) : array();
	devorba_assert_eq( is_array( $sub ) ? (int) reset( $sub ) : 0, $f['a_ro'], 'form after get_field: repeater sub field as stored' );

	devorba_assert_eq( array_map( 'intval', (array) get_field( 'adjf_rel', $host ) ), array( $f['b_en'], $f['a_en'] ), 'get_field after the form: adjusted again' );
	devorba_assert_eq( get_field( 'adjf_url', $host ), $en_url, 'get_field after the form: url converted again' );
}

/**
 * Bounded queries on an adjusted page; none added while the setting is off.
 */
function test_adjust_ids_query_budget() {
	$f = devorba_adj_fixture();
	$run = static function () use ( $f ) {
		foreach ( wp_get_recent_posts( array( 'category' => $f['cat_ro'], 'numberposts' => 10 ), OBJECT ) as $post ) {
			get_the_terms( $post, 'category' );
			get_the_terms( $post, 'post_tag' );
		}
		get_term( $f['cat_ro'] );
		get_posts( array( 'post__in' => array( $f['a_ro'], $f['b_ro'], $f['c_ro'] ) ) );
	};
	devorba_test_go( home_url_raw( '/en/' ) );
	wp_cache_flush();
	$off = devorba_adj_count_queries( $run );
	devorba_assert_eq( $off, 0, 'setting off: no query on the translations table' );
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	wp_cache_flush();
	$on = devorba_adj_count_queries( $run );
	devorba_assert( $on <= 12, 'setting on, cold cache: bounded translations queries (' . $on . ')' );
	$again = devorba_adj_count_queries( $run );
	devorba_assert_eq( $again, 0, 'warm cache: none' );
}

/**
 * $n ro tags, each with an en translation, all on one ro post.
 *
 * @return array{ro:int[],en:int[],post:int,n:int}
 */
function devorba_adj_tag_list( int $n ): array {
	devorba_test_langs();
	$ro = array();
	$en = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$a     = wp_insert_term( "Eticheta {$n}-{$i}", 'post_tag', array( 'slug' => "eticheta-{$n}-{$i}" ) );
		$b     = wp_insert_term( "Label {$n}-{$i}", 'post_tag', array( 'slug' => "label-{$n}-{$i}" ) );
		$ro_tt = devorba_test_tt( (int) $a['term_id'], 'post_tag' );
		Translations::set( 'tax_post_tag', $ro_tt, 'ro' );
		devorba_adj_link( 'tax_post_tag', $ro_tt, devorba_test_tt( (int) $b['term_id'], 'post_tag' ), 'en' );
		$ro[] = (int) $a['term_id'];
		$en[] = (int) $b['term_id'];
	}
	$post = devorba_test_post( array( 'post_title' => "Lista {$n}", 'tags_input' => $ro ), 'ro' );
	sort( $en );
	return array( 'ro' => $ro, 'en' => $en, 'post' => $post, 'n' => $n );
}

/**
 * Queries while $fn runs: [ on the translations table, on the term tables, all ].
 *
 * @return int[]
 */
function devorba_adj_count_term_queries( callable $fn ): array {
	global $wpdb;
	$count = array( 0, 0, 0 );
	$table = \DeVorba\Installer::table();
	$spy   = static function ( $sql ) use ( &$count, $table, $wpdb ) {
		$sql = (string) $sql;
		$count[2]++;
		if ( false !== strpos( $sql, 'FROM ' . $table ) || false !== strpos( $sql, 'JOIN ' . $table ) ) {
			$count[0]++;
		} elseif ( false !== strpos( $sql, $wpdb->term_taxonomy ) || false !== strpos( $sql, $wpdb->terms ) ) {
			$count[1]++;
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

/**
 * Term IDs of a list of WP_Term, sorted.
 *
 * @param mixed $terms
 */
function devorba_adj_term_ids( $terms ): array {
	$ids = is_array( $terms ) ? array_map( static function ( $t ) { return (int) $t->term_id; }, $terms ) : array();
	sort( $ids );
	return $ids;
}

/**
 * Lists of terms of another language (a post's tags, a loop's tags, a tag list) cost a bounded
 * number of queries whatever their length, and none once cached.
 */
function test_adjust_ids_term_lists_batched() {
	$lists = array( 5 => devorba_adj_tag_list( 5 ), 20 => devorba_adj_tag_list( 20 ) );
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	$scenarios = array(
		'get_the_terms'     => static function ( array $l ) {
			return get_the_terms( $l['post'], 'post_tag' );
		},
		'a loop, then get_the_terms' => static function ( array $l ) {
			$out = array();
			foreach ( get_posts( array( 'p' => $l['post'], 'devorba_lang' => 'ro' ) ) as $p ) {
				$out = get_the_terms( $p, 'post_tag' );
			}
			return $out;
		},
		'get_terms'         => static function ( array $l ) {
			return get_terms( array( 'taxonomy' => 'post_tag', 'devorba_lang' => 'ro', 'search' => 'Eticheta ' . $l['n'] . '-', 'hide_empty' => false ) );
		},
	);
	foreach ( $scenarios as $name => $fn ) {
		$counts = array();
		foreach ( $lists as $n => $l ) {
			wp_cache_flush();
			\DeVorba\Core\AdjustIds::reset(); // A new request.
			$got          = null;
			$counts[ $n ] = devorba_adj_count_term_queries(
				static function () use ( $fn, $l, &$got ) {
					$got = $fn( $l );
				}
			);
			devorba_assert_eq( devorba_adj_term_ids( $got ), $l['en'], "$name ($n terms): the en terms" );
			$warm = devorba_adj_count_term_queries(
				static function () use ( $fn, $l ) {
					$fn( $l );
				}
			);
			devorba_assert_eq( $warm[0], 0, "$name ($n terms), warm cache: no translations query" );
		}
		// The list's own query when language-filtered, the post's row and group for the loop, then
		// per taxonomy: rows, groups, the translations' rows.
		devorba_assert( $counts[20][0] <= 6, "$name: translations queries bounded (" . $counts[20][0] . ')' );
		devorba_assert_eq( $counts[20], $counts[5], "$name: 20 terms cost the queries of 5 (translations, term tables, all)" );
	}
}

/**
 * The term relationships WordPress caches for a loop's posts keep the stored terms: the cache is
 * not per language (a persistent object cache serves it to the admin too).
 */
function test_adjust_ids_term_relationship_cache_as_stored() {
	$l = devorba_adj_tag_list( 3 );
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	wp_cache_flush();
	$posts = get_posts( array( 'p' => $l['post'], 'devorba_lang' => 'ro' ) );
	devorba_assert_eq( count( $posts ), 1, 'setup: the ro post' );
	$cached = array_map( 'intval', (array) wp_cache_get( $l['post'], 'post_tag_relationships' ) );
	sort( $cached );
	$ro = $l['ro'];
	sort( $ro );
	devorba_assert_eq( $cached, $ro, 'relationships cache: the stored ro terms' );
	devorba_assert_eq( devorba_adj_term_ids( get_the_terms( $posts[0], 'post_tag' ) ), $l['en'], 'get_the_terms: adjusted' );
	devorba_assert_eq( devorba_adj_term_ids( Links::without_adjust( static function () use ( $l ) { return get_the_terms( $l['post'], 'post_tag' ); } ) ), $ro, 'get_the_terms without adjusting: as stored' );
	// WordPress caches term query results by their SQL: the admin must not get the adjusted ones.
	devorba_assert_eq( devorba_adj_term_ids( wp_get_post_terms( $l['post'], 'post_tag' ) ), $ro, 'wp_get_post_terms: as stored' );
	set_current_screen( 'post' );
	devorba_assert_eq( devorba_adj_term_ids( wp_get_post_terms( $l['post'], 'post_tag' ) ), $ro, 'admin, same request: wp_get_post_terms as stored' );
	unset( $GLOBALS['current_screen'] );
}

/**
 * has_term() / in_category() (is_object_in_term()) fill the relationships cache on a cold cache:
 * it keeps the stored terms; the admin then reads them as stored, the front end adjusted.
 */
function test_adjust_ids_is_object_in_term_caches_stored_terms() {
	$f = devorba_adj_fixture();
	devorba_adj_on();
	foreach ( array( 'has_term' => static function () use ( $f ) { return has_term( $f['tag_ro'], 'post_tag', $f['a_ro'] ); }, 'in_category' => static function () use ( $f ) { return in_category( $f['cat_ro'], $f['a_ro'] ); } ) as $name => $check ) {
		devorba_test_go( home_url_raw( '/en/' ) );
		wp_cache_flush();
		devorba_assert( $check(), "$name: the ro post has its ro term" );
		$tax = 'has_term' === $name ? 'post_tag' : 'category';
		$ro  = 'has_term' === $name ? $f['tag_ro'] : $f['cat_ro'];
		$en  = 'has_term' === $name ? $f['tag_en'] : $f['cat_en'];
		devorba_assert_eq( array_map( 'intval', (array) wp_cache_get( $f['a_ro'], $tax . '_relationships' ) ), array( $ro ), "$name: the relationships cache holds the stored term" );
		devorba_assert_eq( wp_list_pluck( (array) get_the_terms( $f['a_ro'], $tax ), 'term_id' ), array( $en ), "$name, then get_the_terms on the front: adjusted" );
		set_current_screen( 'post' );
		devorba_assert_eq( wp_list_pluck( (array) get_the_terms( $f['a_ro'], $tax ), 'term_id' ), array( $ro ), "$name, then get_the_terms in the admin: as stored" );
		devorba_assert_eq( array_map( 'intval', wp_get_object_terms( $f['a_ro'], $tax, array( 'fields' => 'ids' ) ) ), array( $ro ), "$name, then wp_get_object_terms in the admin: as stored" );
		unset( $GLOBALS['current_screen'] );
	}
}

/**
 * ACF link conversion: a URL that reaches its element by another path than the element's own
 * permalink (a child term by its short path) still gives the translation (wpml_permalink keeps
 * such a URL to a prefix change).
 */
function test_adjust_ids_acf_links_by_a_non_canonical_path() {
	devorba_test_langs();
	$ids = array();
	foreach ( array( 'ro' => array( 'parinte', 'copil' ), 'en' => array( 'parent', 'child' ) ) as $lang => $slugs ) {
		devorba_switch_language( $lang );
		$parent = wp_insert_term( ucfirst( $slugs[0] ), 'category', array( 'slug' => $slugs[0] ) );
		$child  = wp_insert_term( ucfirst( $slugs[1] ), 'category', array( 'slug' => $slugs[1], 'parent' => (int) $parent['term_id'] ) );
		devorba_switch_language( null );
		$ids[ $lang ] = array( (int) $parent['term_taxonomy_id'], (int) $child['term_taxonomy_id'], (int) $child['term_id'] );
	}
	foreach ( array( 0, 1 ) as $i ) {
		Translations::set( 'tax_category', $ids['ro'][ $i ], 'ro' );
		devorba_adj_link( 'tax_category', $ids['ro'][ $i ], $ids['en'][ $i ], 'en' );
	}
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	\DeVorba\Integrations\Acf\LoadLinks::flush();
	$en_link = Links::without_adjust( static function () use ( $ids ) { return get_term_link( $ids['en'][2], 'category' ); } );
	$short   = home_url_raw( '/category/copil/' );
	devorba_assert( false !== strpos( $en_link, '/parent/child/' ), 'setup: the en child link holds its parent' );
	devorba_assert_eq( \DeVorba\Integrations\Acf\LoadLinks::convert_text( '<a href="' . esc_url( $short ) . '">x</a>', 'en' ), '<a href="' . esc_attr( $en_link ) . '">x</a>', 'a child term by its short path: the en translation' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', $short, 'en' ), home_url_raw( '/en/category/copil/' ), 'wpml_permalink: only the prefix for that URL' );
}

/* ---------------------------------------------------------------- import */

function test_adjust_ids_import_reads_every_storage_form() {
	$forms = array(
		array( 1, 1 ),
		array( '1', 1 ),
		array( true, 1 ),
		array( 'on', 1 ),
		array( 'true', 1 ),
		array( 0, 0 ),
		array( '0', 0 ),
		array( false, 0 ),
		array( '', 0 ),
		array( 'off', 0 ),
	);
	Seed::site( array( 'ro', 'en' ) );
	foreach ( $forms as $form ) {
		devorba_test_settings( array( 'adjust_ids' => $form[1] ? 0 : 1 ) );
		Seed::options( array( 'auto_adjust_ids' => $form[0] ) );
		$state = SettingsStep::run( Engine::defaults(), 200 );
		devorba_assert_eq( Settings::get()['adjust_ids'], $form[1], 'auto_adjust_ids ' . var_export( $form[0], true ) . ' -> ' . $form[1] );
		devorba_assert_eq( $state['report']['settings']['adjust_ids'] ?? null, $form[1], 'reported: ' . var_export( $form[0], true ) );
	}
	devorba_test_settings( array( 'adjust_ids' => 1 ) );
	Seed::options();
	$state = SettingsStep::run( Engine::defaults(), 200 );
	devorba_assert_eq( Settings::get()['adjust_ids'], 1, 'WPML without the key: the current value is kept' );
	devorba_assert( ! isset( $state['report']['settings']['adjust_ids'] ), 'and nothing is reported' );
}

function test_adjust_ids_listed_in_dry_run_and_report() {
	Seed::site( array( 'ro', 'en' ), array( 'auto_adjust_ids' => 1 ) );
	$a = \DeVorba\Import\Analysis::run();
	devorba_assert_eq( $a['settings']['adjust_ids'] ?? null, 1, 'the dry run knows it' );
	$rows = array();
	foreach ( \DeVorba\Cli\ImportCommand::analysis_rows( $a ) as $r ) {
		if ( 'Settings the import sets' === $r['section'] ) {
			$rows[ $r['item'] ] = $r['value'];
		}
	}
	devorba_assert( 0 === strpos( $rows['Adjust IDs'] ?? '', 'on, as with WPML' ), 'dry run row: ' . ( $rows['Adjust IDs'] ?? '(none)' ) );
	$state = SettingsStep::run( Engine::defaults(), 200 );
	$text  = implode( "\n", \DeVorba\Import\ReportNotes::lines( $state['report'] ) );
	devorba_assert( false !== strpos( $text, 'Adjust IDs: on, as with WPML' ), 'report line: ' . $text );
	Seed::options( array( 'auto_adjust_ids' => 0 ) );
	$state = SettingsStep::run( Engine::defaults(), 200 );
	$text  = implode( "\n", \DeVorba\Import\ReportNotes::lines( $state['report'] ) );
	devorba_assert( false !== strpos( $text, 'Adjust IDs: off' ), 'report line when off: ' . $text );
}

/**
 * Settings stored before adjust_ids existed (an import done by 0.5 or older, then updated) never
 * got WPML's value: the update takes it from WPML's settings left in the database.
 */
function test_adjust_ids_backfilled_on_update_for_old_imports() {
	Seed::site( array( 'ro', 'en' ), array( 'auto_adjust_ids' => 1 ) );
	$stored = Settings::get();
	unset( $stored['adjust_ids'] );
	update_option( Settings::OPTION, $stored );
	Settings::flush_cache();
	\DeVorba\Plugin::keep_previous_defaults();
	devorba_assert_eq( Settings::get()['adjust_ids'], 0, 'not migrated from WPML: the default' );
	devorba_assert( ! array_key_exists( 'adjust_ids', (array) get_option( Settings::OPTION ) ), 'and left undecided' );

	update_option( \DeVorba\Import\Checks::MIGRATED_OPTION, time() );
	\DeVorba\Plugin::keep_previous_defaults();
	devorba_assert_eq( Settings::get()['adjust_ids'], 1, 'migrated from WPML with auto_adjust_ids 1: on' );

	devorba_test_settings( array( 'adjust_ids' => 0 ) );
	\DeVorba\Plugin::keep_previous_defaults();
	devorba_assert_eq( Settings::get()['adjust_ids'], 0, 'a stored choice is never changed' );
}

/**
 * WPML settings whose keys hold letters outside latin1 (a custom field "ediții_anterioare", as on a
 * pilot site) read over a connection that is not utf8mb4: each "ț" comes back as "?", the string
 * lengths no longer match and unserialize() fails, so the import used to take nothing from WPML's
 * settings (adjust_ids, sync, field modes...) without a word.
 */
function test_adjust_ids_import_reads_settings_over_a_latin1_connection() {
	global $wpdb;
	Seed::site( array( 'ro', 'en' ), array( 'auto_adjust_ids' => 1, 'translation-management' => array( 'custom_fields_translation' => array( 'ediții_anterioare' => 2 ) ) ) );
	devorba_test_settings( array( 'adjust_ids' => 0 ) );
	$charset = $wpdb->charset;
	$collate = $wpdb->collate;
	$wpdb->set_charset( $wpdb->dbh, 'latin1' );
	$wpdb->charset = 'latin1';
	try {
		$read = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'icl_sitepress_settings'" );
		devorba_assert( false === @unserialize( (string) $read ), 'setup: over latin1 the stored value does not unserialize' ); // phpcs:ignore
		$source = new \DeVorba\Import\Source();
		devorba_assert_eq( $source->auto_adjust_ids(), 1, 'Source reads the stored bytes whatever the connection charset' );
		devorba_assert_eq( $source->settings()['translation-management']['custom_fields_translation']['ediții_anterioare'] ?? null, 2, 'keys with diacritics intact' );
		SettingsStep::run( Engine::defaults(), 200 );
	} finally {
		$wpdb->set_charset( $wpdb->dbh, $charset, $collate );
		$wpdb->charset = $charset;
	}
	devorba_assert_eq( Settings::get()['adjust_ids'], 1, 'the import sets adjust_ids from WPML' );
}

/**
 * A copy whose serialized string lengths were broken (a dump or search-replace in the wrong
 * charset): the lengths are recounted, so WPML's settings are still read.
 */
function test_adjust_ids_import_repairs_broken_string_lengths() {
	global $wpdb;
	Seed::site( array( 'ro', 'en' ), array( 'auto_adjust_ids' => 1, 'translation-management' => array( 'custom_fields_translation' => array( 'ediții_anterioare' => 2 ) ) ) );
	$raw    = (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'icl_sitepress_settings'" );
	$broken = str_replace( 'ediții_anterioare', 'edi?ii_anterioare', $raw );
	$wpdb->update( $wpdb->options, array( 'option_value' => $broken ), array( 'option_name' => 'icl_sitepress_settings' ) );
	devorba_assert( false === @unserialize( $broken ), 'setup: the value is broken' ); // phpcs:ignore
	devorba_assert_eq( ( new \DeVorba\Import\Source() )->auto_adjust_ids(), 1, 'read after recounting the string lengths' );
	$state = SettingsStep::run( Engine::defaults(), 200 );
	devorba_assert( false !== strpos( implode( "\n", (array) $state['log'] ), 'repairing their string lengths' ), 'a value read only after recounting is logged: ' . implode( ' | ', (array) $state['log'] ) );
	$wpdb->update( $wpdb->options, array( 'option_value' => $raw ), array( 'option_name' => 'icl_sitepress_settings' ) );
	$state = SettingsStep::run( Engine::defaults(), 200 );
	devorba_assert( false === strpos( implode( "\n", (array) $state['log'] ), 'repairing their string lengths' ), 'not for a value read as stored' );
	$wpdb->update( $wpdb->options, array( 'option_value' => 'a:1:{s:3:"x' ), array( 'option_name' => 'icl_sitepress_settings' ) );
	$state = SettingsStep::run( Engine::defaults(), 200 );
	devorba_assert( false !== strpos( implode( "\n", (array) $state['log'] ), 'could not be read' ), 'unreadable WPML settings are logged, not ignored: ' . implode( ' | ', (array) $state['log'] ) );
}

/**
 * 0.9.2 re-pilot: a term of another language without a translation in the current one, named by
 * ID in a query (wp_get_recent_posts( [ 'category' => <ro ID> ] ) on /en/, which suppresses the
 * language filter). WPML language-filters the query and the ro term has no en posts: the result
 * is empty. With adjust_ids on, such a term matches nothing in an inclusion; exclusions keep it;
 * a term with a translation, or in the current language, is unchanged.
 */
function test_adjust_ids_untranslated_term_matches_nothing() {
	$f    = devorba_adj_fixture();
	$lone = wp_insert_term( 'Doar RO cat', 'category', array( 'slug' => 'doar-ro-cat' ) );
	$id   = (int) $lone['term_id'];
	Translations::set( 'tax_category', devorba_test_tt( $id, 'category' ), 'ro' );
	$lone_posts = array();
	foreach ( array( 'x', 'y' ) as $key ) {
		$lone_posts[] = devorba_test_post( array( 'post_title' => 'Lone ' . $key, 'post_category' => array( $id ) ), 'ro' );
	}
	$lone_ids = devorba_adj_ids( $lone_posts );
	$args     = array( 'category' => $id, 'numberposts' => 10 );

	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_adj_ids( wp_get_recent_posts( $args ) ), $lone_ids, 'off: the ro posts (unchanged)' );

	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( wp_get_recent_posts( $args ), array(), 'on: nothing, as with WPML' );
	devorba_assert_eq( get_posts( array( 'cat' => (string) $id, 'suppress_filters' => true ) ), array(), 'cat as a string' );
	devorba_assert_eq( get_posts( array( 'category__in' => array( $id ), 'suppress_filters' => true ) ), array(), 'category__in' );
	devorba_assert_eq( get_posts( array( 'category__and' => array( $id ), 'suppress_filters' => true ) ), array(), 'category__and' );
	devorba_assert_eq( get_posts( array( 'tag_id' => $f['tag_lone'], 'suppress_filters' => true ) ), array(), 'tag_id' );
	devorba_assert_eq(
		devorba_adj_ids( get_posts( array( 'cat' => $id . ',' . $f['cat_ro'], 'suppress_filters' => true ) ) ),
		devorba_adj_ids( array( $f['a_en'], $f['b_en'] ) ),
		'a list: the untranslated term matches nothing, the translated one gives its translation'
	);
	devorba_assert_eq( get_posts( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( $id ) ) ), 'suppress_filters' => true ) ), array(), 'tax_query by term_id' );
	devorba_assert_eq( get_posts( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'term_taxonomy_id', 'terms' => devorba_test_tt( $id, 'category' ), 'include_children' => false ) ), 'suppress_filters' => true ) ), array(), 'tax_query by term_taxonomy_id' );
	$all = devorba_adj_ids( get_posts( array( 'numberposts' => -1, 'suppress_filters' => true ) ) );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'numberposts' => -1, 'cat' => '-' . $id, 'suppress_filters' => true ) ) ), array_values( array_diff( $all, $lone_ids ) ), 'an exclusion (-ID) keeps the term' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'numberposts' => -1, 'category__not_in' => array( $id ), 'suppress_filters' => true ) ) ), array_values( array_diff( $all, $lone_ids ) ), 'category__not_in keeps the term' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'numberposts' => -1, 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( $id ), 'operator' => 'NOT IN' ) ), 'suppress_filters' => true ) ) ), array_values( array_diff( $all, $lone_ids ) ), 'tax_query NOT IN keeps the term' );

	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_adj_ids( wp_get_recent_posts( $args ) ), $lone_ids, 'on, ro page: the term is in the current language, unchanged' );
	devorba_adj_on( false );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( $id ) ) ), 'suppress_filters' => true ) ) ), $lone_ids, 'off: tax_query unchanged' );
	devorba_assert_eq( devorba_adj_ids( get_posts( array( 'tax_query' => array( array( 'taxonomy' => 'category', 'field' => 'term_taxonomy_id', 'terms' => devorba_test_tt( $id, 'category' ), 'include_children' => false ) ), 'suppress_filters' => true ) ) ), $lone_ids, 'off: tax_query by term_taxonomy_id unchanged' );
}

/**
 * Round 1 of the 0.9.2 re-pilot review: a term count query (get_terms fields=count,
 * wp_count_terms()) builds no term and never reaches the get_terms filter; it must not stay on the
 * stack of running term queries, where its language filter made get_term() skip later terms.
 */
function test_adjust_ids_count_term_query_leaves_get_term_adjusted() {
	$f = devorba_adj_fixture();
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	wp_cache_flush();
	get_terms( array( 'taxonomy' => 'category', 'fields' => 'count', 'hide_empty' => false ) );
	devorba_assert_eq( get_term( $f['cat_ro'] )->term_id, $f['cat_en'], 'after a count query, get_term gives the en translation' );
	wp_cache_flush();
	wp_count_terms( array( 'taxonomy' => 'post_tag', 'hide_empty' => false ) );
	devorba_assert_eq( get_term( $f['tag_ro'] )->term_id, $f['tag_en'], 'after wp_count_terms(), too' );
	wp_cache_flush();
	get_terms( array( 'taxonomy' => 'category', 'fields' => 'ids', 'hide_empty' => false ) );
	devorba_assert_eq( get_term( $f['cat_ro'] )->term_id, $f['cat_en'], 'after an ids query, too' );
}

/**
 * Round 1: a menu term never becomes NO_TERM, whatever the post type form of the query (a list).
 */
function test_adjust_ids_menu_terms_never_match_nothing() {
	devorba_adj_fixture();
	devorba_switch_language( 'ro' );
	$menu = wp_create_nav_menu( 'Meniu doar RO' );
	devorba_switch_language( null );
	$item = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'custom', 'menu-item-url' => 'https://example.org/', 'menu-item-title' => 'X', 'menu-item-status' => 'publish' ) );
	devorba_adj_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	$tt = devorba_test_tt( (int) $menu, 'nav_menu' );
	foreach ( array( 'array' => array( 'nav_menu_item' ), 'mixed' => array( 'post', 'nav_menu_item' ) ) as $name => $type ) {
		$got = get_posts( array( 'post_type' => $type, 'post_status' => 'any', 'suppress_filters' => true, 'tax_query' => array( array( 'taxonomy' => 'nav_menu', 'field' => 'term_taxonomy_id', 'terms' => $tt, 'include_children' => false ) ) ) );
		devorba_assert_eq( wp_list_pluck( $got, 'ID' ), array( $item ), "post_type {$name}: the menu's items" );
		$got = get_posts( array( 'post_type' => $type, 'post_status' => 'any', 'suppress_filters' => true, 'tax_query' => array( array( 'taxonomy' => 'nav_menu', 'terms' => array( (int) $menu ) ) ) ) );
		devorba_assert_eq( wp_list_pluck( $got, 'ID' ), array( $item ), "post_type {$name}, by term_id: the menu's items" );
	}
}
