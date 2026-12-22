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

/**
 * 0.9.3: more of what theme templates do, on top of the fixture: a "projects" type with two
 * taxonomies whose posts name team members, a lead and terms in ACF fields (stored in the
 * language of the holder), a front page with ACF fields, a menu with terms of several taxonomies.
 */
function devorba_bud_deep_fixture(): array {
	$f = devorba_bud_fixture();
	register_post_type( 'bud_project', array( 'public' => true, 'has_archive' => true ) );
	register_taxonomy( 'bud_area', array( 'bud_project' ), array( 'public' => true, 'hierarchical' => true ) );
	devorba_test_settings( array( 'post_types' => array( 'bud_project' => 1 ), 'taxonomies' => array( 'bud_area' => 1 ) ) );
	acf_add_local_field_group(
		array(
			'key'      => 'group_bud_deep',
			'title'    => 'Bud deep',
			'fields'   => array(
				array( 'key' => 'field_bud_members', 'label' => 'Members', 'name' => 'bud_members', 'type' => 'relationship', 'return_format' => 'object' ),
				array( 'key' => 'field_bud_lead', 'label' => 'Lead', 'name' => 'bud_lead', 'type' => 'post_object', 'return_format' => 'id' ),
				array( 'key' => 'field_bud_page', 'label' => 'Page', 'name' => 'bud_page', 'type' => 'page_link' ),
				array( 'key' => 'field_bud_areas', 'label' => 'Areas', 'name' => 'bud_areas', 'type' => 'taxonomy', 'taxonomy' => 'bud_area', 'field_type' => 'multi_select', 'return_format' => 'object' ),
				array( 'key' => 'field_bud_area', 'label' => 'Area', 'name' => 'bud_area_one', 'type' => 'taxonomy', 'taxonomy' => 'bud_area', 'field_type' => 'select', 'return_format' => 'id' ),
			),
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'bud_project' ) ) ),
		)
	);
	\DeVorba\Integrations\Acf\Fields::flush();
	for ( $i = 0; $i < 4; $i++ ) {
		foreach ( array( 'ro', 'en' ) as $lang ) {
			$term = wp_insert_term( "Bud area {$i} {$lang}", 'bud_area', array( 'slug' => "bud-area-{$i}-{$lang}" ) );
			$tt   = devorba_test_tt( (int) $term['term_id'], 'bud_area' );
			if ( 'ro' === $lang ) {
				Translations::set( 'tax_bud_area', $tt, 'ro' );
			} else {
				devorba_bud_link( 'tax_bud_area', devorba_test_tt( $f['bud_area']['ro'][ $i ], 'bud_area' ), $tt, 'en' );
			}
			$f['bud_area'][ $lang ][] = (int) $term['term_id'];
		}
	}
	for ( $i = 0; $i < 6; $i++ ) {
		foreach ( array( 'ro', 'en' ) as $lang ) {
			$id = devorba_test_post( array( 'post_type' => 'bud_project', 'post_title' => "Bud project {$i} {$lang}", 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-03-01 10:00:00' ) + $i * 60 ) ), $lang );
			$f['bud_project'][ $lang ][] = $id;
			if ( 'en' === $lang ) {
				devorba_bud_link( 'post_bud_project', $f['bud_project']['ro'][ $i ], $id, 'en' );
			}
			wp_set_object_terms( $id, array( $f['bud_area'][ $lang ][ $i % 4 ], $f['bud_area'][ $lang ][ ( $i + 1 ) % 4 ] ), 'bud_area' );
			foreach (
				array(
					'bud_members'  => array( (string) $f['bud_team'][ $lang ][ $i ], (string) $f['bud_team'][ $lang ][ ( $i + 1 ) % 6 ], (string) $f['bud_team'][ $lang ][ ( $i + 2 ) % 6 ] ),
					'bud_lead'     => (string) $f['bud_team'][ $lang ][ ( $i + 3 ) % 6 ],
					'bud_page'     => (string) $f['page'][ $lang ][ $i % 4 ],
					'bud_areas'    => array( (string) $f['bud_area'][ $lang ][ ( $i + 2 ) % 4 ], (string) $f['bud_area'][ $lang ][ ( $i + 3 ) % 4 ] ),
					'bud_area_one' => (string) $f['bud_area'][ $lang ][ $i % 4 ],
				) as $key => $value
			) {
				update_post_meta( $id, $key, $value );
				update_post_meta( $id, '_' . $key, array( 'bud_members' => 'field_bud_members', 'bud_lead' => 'field_bud_lead', 'bud_page' => 'field_bud_page', 'bud_areas' => 'field_bud_areas', 'bud_area_one' => 'field_bud_area' )[ $key ] );
			}
		}
	}
	foreach ( array( 'ro', 'en' ) as $lang ) {
		foreach ( array( 'bud_area' => 2, 'bud_dept' => 1, 'post_tag' => 1 ) as $tax => $n ) {
			for ( $i = 0; $i < $n; $i++ ) {
				wp_update_nav_menu_item( $f['menu'][ $lang ], 0, array( 'menu-item-type' => 'taxonomy', 'menu-item-object' => $tax, 'menu-item-object-id' => $f[ $tax ][ $lang ][ $i ], 'menu-item-status' => 'publish' ) );
			}
		}
	}
	return $f;
}

function devorba_bud_deep_cleanup(): void {
	acf_remove_local_field_group( 'group_bud_deep' );
	unregister_taxonomy( 'bud_area' );
	unregister_post_type( 'bud_project' );
	devorba_bud_cleanup();
}

/**
 * The pieces a template is made of, each rendered alone on the ro home page with a cold cache.
 *
 * @return array<string,callable>
 */
function devorba_bud_parts( array $f, string $lang = 'ro' ): array {
	return array(
		'relationship fields of a list'    => static function () use ( $f, $lang ) {
			foreach ( get_posts( array( 'post_type' => 'bud_project', 'numberposts' => 6, 'suppress_filters' => false ) ) as $post ) {
				foreach ( (array) get_field( 'bud_members', $post->ID ) as $member ) {
					get_permalink( $member );
					get_the_terms( $member, 'bud_dept' );
				}
				$lead = get_field( 'bud_lead', $post->ID );
				get_the_title( $lead );
				get_permalink( $lead );
				get_field( 'bud_page', $post->ID );
			}
		},
		'fields whose posts are not shown' => static function () use ( $f, $lang ) {
			foreach ( $f['bud_project'][ $lang ] as $id ) {
				get_field( 'bud_lead', $id );
			}
		},
		'taxonomy fields'                  => static function () use ( $f, $lang ) {
			foreach ( $f['bud_project'][ $lang ] as $id ) {
				foreach ( (array) get_field( 'bud_areas', $id ) as $term ) {
					get_term_link( $term );
				}
				$one = get_term( get_field( 'bud_area_one', $id ), 'bud_area' );
				get_term_link( $one );
			}
		},
		'get_term() by ID'                 => static function () use ( $f, $lang ) {
			foreach ( $f['bud_area'][ $lang ] as $id ) {
				get_term( $id )->name;
			}
			foreach ( $f['bud_dept'][ $lang ] as $id ) {
				get_term( $id, 'bud_dept' )->name;
			}
		},
		'get_term_link() by ID'            => static function () use ( $f, $lang ) {
			foreach ( $f['bud_area'][ $lang ] as $id ) {
				get_term_link( $id, 'bud_area' );
			}
		},
		'post__in queries'                 => static function () use ( $f, $lang ) {
			$q = new WP_Query( array( 'post_type' => 'bud_team', 'post__in' => array_slice( $f['bud_team'][ $lang ], 0, 4 ), 'orderby' => 'post__in' ) );
			foreach ( $q->posts as $post ) {
				get_permalink( $post );
				get_the_terms( $post, 'bud_dept' );
			}
			$q = new WP_Query( array( 'post_type' => 'bud_project', 'post__not_in' => array( $f['bud_project'][ $lang ][0] ), 'posts_per_page' => 3 ) );
			foreach ( $q->posts as $post ) {
				get_permalink( $post );
			}
		},
		'post__in, IDs only'               => static function () use ( $f, $lang ) {
			get_posts( array( 'post_type' => 'bud_team', 'post__in' => $f['bud_team'][ $lang ], 'fields' => 'ids' ) );
		},
		'tax_query by term ID'             => static function () use ( $f, $lang ) {
			foreach ( $f['bud_area'][ $lang ] as $id ) {
				$q = new WP_Query( array( 'post_type' => 'bud_project', 'tax_query' => array( array( 'taxonomy' => 'bud_area', 'terms' => array( $id ) ) ) ) );
				foreach ( $q->posts as $post ) {
					get_permalink( $post );
				}
			}
		},
		'terms, then a query for each'     => static function () use ( $f ) {
			foreach ( get_terms( array( 'taxonomy' => 'bud_area' ) ) as $term ) {
				get_posts( array( 'post_type' => 'bud_project', 'tax_query' => array( array( 'taxonomy' => 'bud_area', 'field' => 'term_id', 'terms' => $term->term_id ) ) ) );
				get_term_link( $term );
			}
		},
		'terms by parent'                  => static function () use ( $f ) {
			get_terms( array( 'taxonomy' => 'bud_area', 'parent' => 0, 'hide_empty' => false ) );
			get_categories();
			get_tags();
		},
		'terms by include'                 => static function () use ( $f, $lang ) {
			foreach ( get_terms( array( 'taxonomy' => 'bud_area', 'include' => $f['bud_area'][ $lang ] ) ) as $term ) {
				get_term_link( $term );
			}
		},
		'terms of several taxonomies'      => static function () use ( $f, $lang ) {
			foreach ( $f['post'][ $lang ] as $id ) {
				foreach ( wp_get_post_terms( $id, array( 'category', 'post_tag', 'bud_dept' ) ) as $term ) {
					get_term_link( $term );
				}
				get_the_term_list( $id, 'bud_dept' );
			}
		},
		'term names of a post'             => static function () use ( $f, $lang ) {
			foreach ( $f['bud_project'][ $lang ] as $id ) {
				wp_get_post_terms( $id, 'bud_area', array( 'fields' => 'names' ) );
				has_term( $f['bud_area'][ $lang ][0], 'bud_area', $id );
				foreach ( (array) get_the_terms( $id, 'bud_area' ) as $term ) {
					$term->name;
				}
			}
		},
		'menu with terms'                  => static function () {
			wp_nav_menu( array( 'theme_location' => 'bud', 'echo' => false, 'fallback_cb' => false ) );
		},
		'pages by include and parent'      => static function () use ( $f, $lang ) {
			get_pages( array( 'include' => $f['page'][ $lang ] ) );
			get_pages( array( 'child_of' => $f['page'][ $lang ][0], 'parent' => $f['page'][ $lang ][0] ) );
		},
		'previous and next post'           => static function () use ( $f, $lang ) {
			$GLOBALS['post'] = get_post( $f['post'][ $lang ][2] );
			get_adjacent_post( true, '', true );
			get_adjacent_post( true, '', false );
		},
	);
}

/**
 * Queries of $part on $path with the setting off and on.
 *
 * @return array{0:string[],1:string[]}
 */
function devorba_bud_part_compare( callable $part, string $path ): array {
	$out = array();
	foreach ( array( 0, 1 ) as $on ) {
		devorba_test_settings( array( 'adjust_ids' => $on ) );
		foreach ( array( 'warm', 'measured' ) as $run ) {
			wp_cache_flush();
			if ( function_exists( 'acf_get_store' ) ) {
				acf_get_store( 'values' )->reset();
			}
			devorba_test_go( home_url_raw( $path ) );
			do_action( 'wp' );
			$queries = array();
			$spy     = static function ( $sql ) use ( &$queries ) {
				$queries[] = preg_replace( array( '/\s+/', '#/\* devorba_adjust:\w+ \*/ ?#' ), array( ' ', '' ), (string) $sql );
				return $sql;
			};
			add_filter( 'query', $spy );
			ob_start();
			$part();
			ob_end_clean();
			remove_filter( 'query', $spy );
		}
		$out[] = $queries;
	}
	return $out;
}

function test_adjust_ids_budget_template_parts_default_language() {
	$f = devorba_bud_deep_fixture();
	// What an ID needs to be judged and nothing else on the page reads: one query for the language
	// of every term, one for the posts named by a query, one for each post whose fields are read
	// outside a list (its meta is not known before).
	$allowed = array(
		'fields whose posts are not shown' => 4,
		'get_term() by ID'                 => 1,
		'post__in queries'                 => 2,
		'post__in, IDs only'               => 1,
		'tax_query by term ID'             => 1,
		'term names of a post'             => 1,
	);
	$sum     = 0;
	try {
		foreach ( devorba_bud_parts( $f ) as $name => $part ) {
			list( $off, $on ) = devorba_bud_part_compare( $part, '/' );
			$more             = count( $on ) - count( $off );
			if ( $more > 0 && getenv( 'DEVORBA_BUD_DUMP' ) ) {
				fwrite( STDERR, "== {$name}: off " . count( $off ) . ', on ' . count( $on ) . "\n" );
				$left = $off;
				foreach ( $on as $q ) {
					$at = array_search( $q, $left, true );
					if ( false !== $at ) {
						unset( $left[ $at ] );
					} else {
						fwrite( STDERR, '+ ' . substr( $q, 0, 260 ) . "\n" );
					}
				}
				foreach ( $left as $q ) {
					fwrite( STDERR, '- ' . substr( $q, 0, 260 ) . "\n" );
				}
			}
			$sum             += $more;
			$most             = $allowed[ $name ] ?? 0;
			devorba_assert( $more <= $most, "default language, {$name}: at most {$most} more with adjust_ids on (off " . count( $off ) . ', on ' . count( $on ) . ')' );
		}
		devorba_assert( $sum <= 0, "all the parts together cost no more ({$sum})" );
		// The parts on one page.
		$page             = static function () use ( $f ) {
			foreach ( devorba_bud_parts( $f ) as $part ) {
				$part();
			}
		};
		list( $off, $on ) = devorba_bud_part_compare( $page, '/' );
		devorba_assert( count( $on ) <= count( $off ), 'one page made of all the parts: no query more (off ' . count( $off ) . ', on ' . count( $on ) . ')' );
	} finally {
		devorba_bud_deep_cleanup();
	}
}

function test_adjust_ids_reads_ahead_stay_correct() {
	global $wpdb;
	$f = devorba_bud_deep_fixture();
	try {
		devorba_test_settings( array( 'adjust_ids' => 1 ) );
		devorba_test_go( home_url_raw( '/en/' ) );
		do_action( 'wp' );
		$ro = $f['bud_team']['ro'];
		$en = $f['bud_team']['en'];
		$attachment = (int) wp_insert_post( array( 'post_type' => 'attachment', 'post_title' => 'File', 'post_status' => 'inherit' ) );
		$map = \DeVorba\Core\AdjustIds::post_map( array( $ro[0], $en[1], $attachment, 999999999 ), 'en' );
		devorba_assert_eq( $map, array( $ro[0] => $en[0] ), 'only the post of another language is mapped' );
		// A row written later in the request is seen.
		$new = devorba_test_post( array( 'post_type' => 'bud_team', 'post_title' => 'New ro' ), 'ro' );
		$wpdb->delete( \DeVorba\Installer::table(), array( 'element_type' => 'post_bud_team', 'element_id' => $new ) );
		Translations::forget( 'post_bud_team', array( $new ) );
		devorba_assert_eq( Translations::post_rows( array( $new ) ), array(), 'no row yet' );
		Translations::set( 'post_bud_team', $new, 'ro' );
		devorba_assert_eq( Translations::post_rows( array( $new ) )[ $new ]['lang'] ?? null, 'ro', 'a row written after the first look is seen' );
		Translations::remove( 'post_bud_team', $new );
		devorba_assert_eq( Translations::post_rows( array( $new ) ), array(), 'and one removed is not' );
		// Term fields and get_term() on a page of another language still give the translation.
		devorba_assert_eq( get_term( $f['bud_area']['ro'][0] )->term_id, $f['bud_area']['en'][0], 'get_term() gives the en term' );
		$late = wp_insert_term( 'Late ro', 'bud_area' );
		Translations::set( 'tax_bud_area', devorba_test_tt( (int) $late['term_id'], 'bud_area' ), 'ro' );
		devorba_assert_eq( get_term( (int) $late['term_id'] )->term_id, (int) $late['term_id'], 'a term added after the terms were read is found' );
		// More terms than are read at once: remembered, and the rows are read as needed.
		update_option( Translations::MANY_TERMS_OPTION, 1, true );
		wp_cache_flush();
		devorba_test_go( home_url_raw( '/en/' ) );
		do_action( 'wp' );
		devorba_assert_eq( get_term( $f['bud_area']['ro'][1] )->term_id, $f['bud_area']['en'][1], 'a site with many terms: the same result' );
		\DeVorba\Plugin::maybe_upgrade();
		devorba_assert_eq( get_option( Translations::MANY_TERMS_OPTION ), '1', 'kept while the version is the same' );
		update_option( 'devorba_version', '0.0.1' );
		\DeVorba\Plugin::maybe_upgrade();
		devorba_assert_eq( get_option( Translations::MANY_TERMS_OPTION ), false, 'dropped by an update' );
	} finally {
		devorba_bud_deep_cleanup();
	}
}

function test_adjust_ids_missing_row_does_not_outlive_the_post_types() {
	$f = devorba_bud_fixture();
	try {
		devorba_test_settings( array( 'adjust_ids' => 1 ) );
		$ro   = $f['bud_team']['ro'][0];
		$want = array( $ro => $f['bud_team']['en'][0] );
		$ask  = static function () use ( $ro ): array {
			// A new request; the object cache stays, as a persistent one does.
			devorba_test_go( home_url_raw( '/en/' ) );
			wp_cache_delete( $ro, 'posts' );
			return \DeVorba\Core\AdjustIds::post_map( array( $ro ), 'en' );
		};
		wp_cache_flush();
		unregister_post_type( 'bud_team' );
		devorba_assert_eq( $ask(), array(), 'its plugin is off: not adjusted' );
		register_post_type( 'bud_team', array( 'public' => true, 'has_archive' => true ) );
		devorba_assert_eq( $ask(), $want, 'the plugin is back: adjusted again, without a cache flush' );
		wp_cache_flush();
		devorba_test_settings( array( 'post_types' => array( 'bud_team' => 0 ) ) );
		devorba_assert_eq( $ask(), array(), 'not translatable: not adjusted' );
		devorba_test_settings( array( 'post_types' => array( 'bud_team' => 1 ) ) );
		devorba_assert_eq( $ask(), $want, 'translatable again: adjusted again' );
		// Read while translatable, then off: the cached type does not leak either.
		devorba_test_settings( array( 'post_types' => array( 'bud_team' => 0 ) ) );
		devorba_assert_eq( $ask(), array(), 'off after it was cached: not adjusted' );
		// A post without a row is still remembered while the types are the same.
		devorba_test_settings( array( 'post_types' => array( 'bud_team' => 1 ) ) );
		$ask();
		\DeVorba\Core\Translations::post_rows( array( 999999999 ) );
		$queries = $GLOBALS['wpdb']->num_queries;
		\DeVorba\Core\Translations::post_rows( array( 999999999 ) );
		devorba_assert_eq( $GLOBALS['wpdb']->num_queries, $queries, 'a missing row is not asked for twice' );
	} finally {
		devorba_bud_cleanup();
	}
}
