<?php
/**
 * 0.9.2 re-pilot: the queries adjust_ids adds to a page. On a fixture resembling a migrated site
 * (posts with several translated taxonomies, a custom post type, menus, ACF relationship fields,
 * get_the_terms in a loop, a switcher, theme code that names default-language IDs), a
 * default-language page costs no query more with the setting on than off, and a page in another
 * language a bounded number.
 */
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;

/**
 * Link $id ($lang) into the group of $original (default language).
 */
function devorba_bud_link( string $type, int $original, int $id, string $lang ): void {
	Translations::set( $type, $id, $lang, (int) Translations::row( $type, $original )['group_id'], 'ro' );
}

/**
 * The fixture: ids by kind and language.
 */
function devorba_bud_fixture(): array {
	devorba_test_langs();
	register_post_type( 'bud_team', array( 'public' => true, 'has_archive' => true ) );
	register_taxonomy( 'bud_dept', array( 'post', 'bud_team' ), array( 'public' => true, 'hierarchical' => true ) );
	devorba_test_settings( array( 'post_types' => array( 'bud_team' => 1 ), 'taxonomies' => array( 'bud_dept' => 1 ) ) );
	$f = array();
	foreach ( array( 'category' => 3, 'post_tag' => 4, 'bud_dept' => 2 ) as $tax => $n ) {
		for ( $i = 0; $i < $n; $i++ ) {
			$ro    = wp_insert_term( "Bud {$tax} {$i} ro", $tax, array( 'slug' => "bud-{$tax}-{$i}-ro" ) );
			$en    = wp_insert_term( "Bud {$tax} {$i} en", $tax, array( 'slug' => "bud-{$tax}-{$i}-en" ) );
			$ro_tt = devorba_test_tt( (int) $ro['term_id'], $tax );
			Translations::set( 'tax_' . $tax, $ro_tt, 'ro' );
			devorba_bud_link( 'tax_' . $tax, $ro_tt, devorba_test_tt( (int) $en['term_id'], $tax ), 'en' );
			$f[ $tax ]['ro'][] = (int) $ro['term_id'];
			$f[ $tax ]['en'][] = (int) $en['term_id'];
		}
	}
	acf_add_local_field_group(
		array(
			'key'      => 'group_bud',
			'title'    => 'Bud',
			'fields'   => array(
				array( 'key' => 'field_bud_rel', 'label' => 'Related', 'name' => 'bud_rel', 'type' => 'relationship', 'return_format' => 'id' ),
				array( 'key' => 'field_bud_obj', 'label' => 'Lead', 'name' => 'bud_obj', 'type' => 'post_object', 'return_format' => 'object' ),
			),
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	\DeVorba\Integrations\Acf\Fields::flush();
	$date = strtotime( '2026-02-01 10:00:00' );
	foreach ( array( 'post', 'bud_team' ) as $type ) {
		for ( $i = 0; $i < 6; $i++ ) {
			foreach ( array( 'ro', 'en' ) as $lang ) {
				$id = devorba_test_post( array( 'post_type' => $type, 'post_title' => "Bud {$type} {$i} {$lang}", 'post_date' => gmdate( 'Y-m-d H:i:s', $date + $i * 60 ) ), $lang );
				wp_set_object_terms( $id, array( $f['category'][ $lang ][ $i % 3 ], $f['category'][ $lang ][ ( $i + 1 ) % 3 ] ), 'category' );
				wp_set_object_terms( $id, array( $f['post_tag'][ $lang ][ $i % 4 ], $f['post_tag'][ $lang ][ ( $i + 2 ) % 4 ] ), 'post_tag' );
				wp_set_object_terms( $id, array( $f['bud_dept'][ $lang ][ $i % 2 ] ), 'bud_dept' );
				$f[ $type ][ $lang ][] = $id;
				if ( 'en' === $lang ) {
					devorba_bud_link( 'post_' . $type, $f[ $type ]['ro'][ $i ], $id, 'en' );
				}
			}
		}
	}
	// ACF values stored as in WPML's database: the ro IDs on both languages (Copy).
	foreach ( array( 'ro', 'en' ) as $lang ) {
		foreach ( $f['post'][ $lang ] as $i => $id ) {
			update_post_meta( $id, 'bud_rel', array( (string) $f['bud_team']['ro'][ $i ], (string) $f['bud_team']['ro'][ ( $i + 1 ) % 6 ] ) );
			update_post_meta( $id, '_bud_rel', 'field_bud_rel' );
			update_post_meta( $id, 'bud_obj', (string) $f['bud_team']['ro'][ ( $i + 2 ) % 6 ] );
			update_post_meta( $id, '_bud_obj', 'field_bud_obj' );
		}
	}
	register_nav_menu( 'bud', 'Bud' );
	$locations = array();
	foreach ( array( 'ro', 'en' ) as $lang ) {
		devorba_switch_language( $lang );
		$menu = wp_create_nav_menu( 'Bud menu ' . $lang );
		devorba_switch_language( null );
		for ( $i = 0; $i < 4; $i++ ) {
			$page = devorba_test_post( array( 'post_type' => 'page', 'post_title' => "Bud page {$i} {$lang}" ), $lang );
			$f['page'][ $lang ][] = $page;
			if ( 'en' === $lang ) {
				devorba_bud_link( 'post_page', $f['page']['ro'][ $i ], $page, 'en' );
			}
			wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $page, 'menu-item-status' => 'publish' ) );
		}
		wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'taxonomy', 'menu-item-object' => 'category', 'menu-item-object-id' => $f['category'][ $lang ][0], 'menu-item-status' => 'publish' ) );
		$f['menu'][ $lang ] = $menu;
	}
	// The ro menu at the location, without a translation: on /en/ its items are translated.
	set_theme_mod( 'nav_menu_locations', array( 'bud' => $f['menu']['ro'] ) );
	return $f;
}

function devorba_bud_cleanup(): void {
	set_theme_mod( 'nav_menu_locations', array() );
	unregister_nav_menu( 'bud' );
	acf_remove_local_field_group( 'group_bud' );
	unregister_taxonomy( 'bud_dept' );
	unregister_post_type( 'bud_team' );
}

/**
 * Render a page as a theme would, cold cache; returns the queries it made.
 *
 * @return string[]
 */
function devorba_bud_render( array $f, string $path ): array {
	wp_cache_flush();
	$queries = array();
	$spy     = static function ( $sql ) use ( &$queries ) {
		$queries[] = (string) $sql;
		return $sql;
	};
	add_filter( 'query', $spy );
	try {
		devorba_test_go( home_url_raw( $path ) );
		do_action( 'wp' );
		ob_start();
		foreach ( $GLOBALS['wp_query']->posts as $post ) {
			get_permalink( $post );
			get_the_category( $post->ID );
			get_the_tags( $post->ID );
			get_the_terms( $post, 'bud_dept' );
			get_field( 'bud_rel', $post->ID );
			get_field( 'bud_obj', $post->ID );
		}
		// Theme code that names default-language IDs (as stored on the WPML site).
		foreach ( wp_get_recent_posts( array( 'category' => $f['category']['ro'][0], 'numberposts' => 4 ), OBJECT ) as $post ) {
			get_permalink( $post );
			get_the_terms( $post, 'category' );
		}
		$team = new WP_Query( array( 'post_type' => 'bud_team', 'posts_per_page' => 6, 'tax_query' => array( array( 'taxonomy' => 'bud_dept', 'terms' => array( $f['bud_dept']['ro'][0] ) ) ) ) );
		foreach ( $team->posts as $post ) {
			get_permalink( $post );
			get_the_terms( $post, 'bud_dept' );
		}
		get_term_link( $f['category']['ro'][1], 'category' );
		get_permalink( $f['page']['ro'][1] );
		get_terms( array( 'taxonomy' => 'bud_dept', 'hide_empty' => false ) );
		wp_nav_menu( array( 'theme_location' => 'bud', 'echo' => false, 'fallback_cb' => false ) );
		devorba_language_switcher();
		ob_end_clean();
	} finally {
		remove_filter( 'query', $spy );
	}
	return $queries;
}

/**
 * Queries of a page with the setting off and on: [ off, on ].
 *
 * @return array{0:string[],1:string[]}
 */
function devorba_bud_compare( array $f, string $path ): array {
	devorba_test_settings( array( 'adjust_ids' => 0 ) );
	devorba_bud_render( $f, $path );
	$off = devorba_bud_render( $f, $path );
	devorba_test_settings( array( 'adjust_ids' => 1 ) );
	devorba_bud_render( $f, $path );
	$on = devorba_bud_render( $f, $path );
	if ( getenv( 'DEVORBA_BUD_DUMP' ) ) {
		$strip = static function ( array $list ): array {
			return array_map(
				static function ( $q ) {
					return preg_replace( '/\s+/', ' ', $q );
				},
				$list
			);
		};
		fwrite( STDERR, "== {$path}: off " . count( $off ) . ', on ' . count( $on ) . "\n" );
		foreach ( array_diff( $strip( $on ), $strip( $off ) ) as $q ) {
			fwrite( STDERR, '+ ' . substr( $q, 0, 400 ) . "\n" );
		}
	}
	return array( $off, $on );
}

function test_adjust_ids_budget_default_language_page() {
	$f = devorba_bud_fixture();
	try {
		list( $off, $on ) = devorba_bud_compare( $f, '/' );
		devorba_assert( count( $off ) > 20, 'setup: the page makes queries (' . count( $off ) . ')' );
		// 0.9.2 beta: 34 off, 51 on (+17): the language of every term of the loop read one by one.
		devorba_assert( count( $on ) <= count( $off ), 'default language: no query more with adjust_ids on (off ' . count( $off ) . ', on ' . count( $on ) . ')' );
	} finally {
		devorba_bud_cleanup();
	}
}

function test_adjust_ids_budget_other_language_page() {
	$f = devorba_bud_fixture();
	try {
		list( $off, $on ) = devorba_bud_compare( $f, '/en/' );
		// 0.9.2 beta: 41 off, 71 on (+30). What remains reads what the page shows differently: the
		// en posts and terms the ro IDs of the theme name, and their translation groups.
		devorba_assert( count( $on ) - count( $off ) <= 8, 'en: bounded queries more with adjust_ids on (off ' . count( $off ) . ', on ' . count( $on ) . ')' );
		$menu = wp_nav_menu( array( 'theme_location' => 'bud', 'echo' => false, 'fallback_cb' => false ) );
		devorba_assert( false !== strpos( (string) $menu, 'Bud page 0 en' ) && false === strpos( (string) $menu, 'Bud page 0 ro' ), 'the ro menu shows the en pages on /en/' );
	} finally {
		devorba_bud_cleanup();
	}
}
