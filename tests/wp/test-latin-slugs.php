<?php
/**
 * Latin letters in the addresses of Cyrillic content (Core\LatinSlugs), and the command that
 * converts the published ones (Core\SlugConverter).
 */

use DeVorba\Core\LatinSlugs;
use DeVorba\Core\SlugConverter;
use DeVorba\Core\Translations;

function devorba_ls_cyr( string $text ): string {
	return sanitize_title( $text );
}

function devorba_ls_insert( string $lang, array $args ): \WP_Post {
	devorba_switch_language( $lang );
	try {
		$id = wp_insert_post( array_merge( array( 'post_status' => 'publish', 'post_type' => 'post' ), $args ), true );
	} finally {
		devorba_switch_language( null );
	}
	return get_post( $id );
}

function test_latin_transliteration() {
	$cases = array(
		'продажа дома'          => 'prodaja-doma',
		'продажа-дома'          => 'prodaja-doma',
		'Категория'             => 'kategoria',
		'Русский язык'          => 'russki-iazyk',
		'Объявления о продаже'  => 'obiavlenia-o-prodaje',
		'Щётка, ёлка и чайник'  => 'schetka-elka-i-chainik',
		'Июнь 2026'             => 'iun-2026',
		'Новости ДОМ 24'        => 'novosti-dom-24',
		'Съезд, цех, хлеб'      => 'sezd-tseh-hleb',
		'Știri și anunțuri'     => 'stiri-si-anunturi',
		'About us'              => 'about-us',
	);
	foreach ( $cases as $text => $slug ) {
		devorba_assert_eq( LatinSlugs::from_title( $text, 'ru' ), $slug, $text );
	}
	devorba_assert_eq( LatinSlugs::from_title( 'Історія України', 'uk' ), 'istoria-ukrainy', 'Ukrainian letters' );
	devorba_assert_eq( LatinSlugs::from_title( 'Григорій', 'uk' ), 'hryhori', 'Ukrainian и and г' );
	devorba_assert_eq( LatinSlugs::from_title( 'Къща', 'bg' ), 'kashta', 'Bulgarian ъ and щ' );
	devorba_assert_eq( LatinSlugs::convert( devorba_ls_cyr( 'продажа дома' ), 'ru' ), 'prodaja-doma', 'a slug WordPress already encoded' );
	devorba_assert_eq( LatinSlugs::convert( 'about-us', 'ru' ), 'about-us', 'a Latin slug is returned as it is' );
	devorba_assert_eq( LatinSlugs::convert( '%e4%b8%ad', 'ru' ), '%e4%b8%ad', 'other scripts are left alone' );
	devorba_assert_eq( LatinSlugs::convert( 'ь', 'ru' ), 'ь', 'nothing left: the slug stays' );
}

function test_latin_slug_of_new_content() {
	devorba_test_langs();
	$post = devorba_ls_insert( 'ru', array( 'post_title' => 'Продажа дома' ) );
	devorba_assert_eq( $post->post_name, 'prodaja-doma', 'post: from the title' );
	devorba_assert_eq( devorba_ls_insert( 'ru', array( 'post_title' => 'Продажа дома' ) )->post_name, 'prodaja-doma-2', 'unique in its language' );
	devorba_assert_eq( devorba_ls_insert( 'ru', array( 'post_type' => 'page', 'post_title' => 'x', 'post_name' => 'наши услуги' ) )->post_name, 'nashi-uslugi', 'page: typed by hand' );
	$draft = devorba_ls_insert( 'ru', array( 'post_title' => 'Черновик', 'post_status' => 'draft' ) );
	devorba_assert_eq( get_sample_permalink( $draft->ID )[1], 'chernovik', 'the editor shows the Latin one' );
	wp_publish_post( $draft->ID );
	wp_update_post( array( 'ID' => $draft->ID, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $draft->ID )->post_name, 'chernovik', 'given when it is published' );
	$term = wp_insert_term( 'Категория', 'category' );
	devorba_assert_eq( get_term( $term['term_id'] )->slug, 'kategoria', 'term' );
	wp_update_term( $term['term_id'], 'category', array( 'slug' => 'новая категория' ) );
	devorba_assert_eq( get_term( $term['term_id'] )->slug, 'novaia-kategoria', 'term: slug typed by hand' );
	$menu = wp_insert_post( array( 'post_type' => 'nav_menu_item', 'post_title' => 'Меню', 'post_status' => 'publish' ) );
	devorba_assert( false !== strpos( get_post( $menu )->post_name, '%' ), 'types without an address are left alone' );
}

function test_latin_slug_of_a_translation_follows_its_title() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Vanzari', 'post_name' => 'vanzari' ), 'ro' );
	$ru = (int) \DeVorba\Core\Duplicator::duplicate( $ro, 'ru' );
	wp_update_post( array( 'ID' => $ru, 'post_title' => 'Продажа дома', 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $ru )->post_name, 'prodaja-doma', 'the automatic slug of the translation' );
}

function test_latin_slugs_keep_published_addresses() {
	devorba_test_langs();
	devorba_test_settings( array( 'latin_slugs' => 0 ) );
	$old  = devorba_ls_insert( 'ru', array( 'post_title' => 'Старая запись' ) );
	$term = wp_insert_term( 'Старая', 'category' );
	$slug = get_term( $term['term_id'] )->slug;
	devorba_assert( false !== strpos( $old->post_name, '%' ) && false !== strpos( $slug, '%' ), 'off: as WordPress makes them' );
	devorba_test_settings( array( 'latin_slugs' => 1 ) );
	wp_update_post( array( 'ID' => $old->ID, 'post_content' => 'changed' ) );
	wp_update_term( $term['term_id'], 'category', array( 'description' => 'changed' ) );
	devorba_assert_eq( get_post( $old->ID )->post_name, $old->post_name, 'a published post keeps its address' );
	devorba_assert_eq( get_term( $term['term_id'] )->slug, $slug, 'and a term' );
	wp_trash_post( $old->ID );
	wp_untrash_post( $old->ID );
	wp_update_post( array( 'ID' => $old->ID, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $old->ID )->post_name, $old->post_name, 'also after the trash' );
	devorba_switch_language( 'ru' );
	$found = get_posts( array( 'name' => 'старая-запись', 'suppress_filters' => false ) );
	devorba_switch_language( null );
	devorba_assert_eq( array_map( 'intval', wp_list_pluck( $found, 'ID' ) ), array( $old->ID ), 'and is found by it' );
	devorba_assert_eq( sanitize_title( 'Цвет' ), '%d1%86%d0%b2%d0%b5%d1%82', 'sanitize_title() itself is not changed (WooCommerce keys)' );
}

function test_converter_changes_published_addresses_and_redirects() {
	devorba_test_langs();
	devorba_test_settings( array( 'latin_slugs' => 0 ) );
	$parent = devorba_ls_insert( 'ru', array( 'post_type' => 'page', 'post_title' => 'Услуги' ) );
	$child  = devorba_ls_insert( 'ru', array( 'post_type' => 'page', 'post_title' => 'Prices', 'post_name' => 'prices', 'post_parent' => $parent->ID ) );
	$latin  = devorba_ls_insert( 'ru', array( 'post_type' => 'page', 'post_title' => 'Uslugi', 'post_name' => 'uslugi' ) );
	devorba_switch_language( 'ru' );
	$term = wp_insert_term( 'Категория', 'category' );
	devorba_switch_language( null );
	$old = array( get_permalink( $parent->ID ), get_permalink( $child->ID ), get_term_link( $term['term_id'] ) );

	$plan = SlugConverter::plan();
	$rows = array();
	foreach ( $plan['items'] as $item ) {
		$rows[ $item['kind'] . $item['id'] ] = $item['to'];
	}
	devorba_assert_eq( $rows, array( 'post' . $parent->ID => 'uslugi-2', 'term' . $term['term_id'] => 'kategoria' ), 'the plan lists what changes, unique' );
	devorba_assert( false !== strpos( get_post( $parent->ID )->post_name, '%' ), 'the plan writes nothing' );

	$modified = get_post( $parent->ID )->post_modified;
	$done     = SlugConverter::run();
	devorba_assert_eq( array( $done['posts'], $done['terms'], $done['redirects'] ), array( 1, 1, 3 ), 'posts, terms, and one redirect for every address that changed' );
	clean_post_cache( $parent->ID );
	devorba_assert_eq( array( get_post( $parent->ID )->post_name, get_term( $term['term_id'] )->slug, get_post( $parent->ID )->post_modified ), array( 'uslugi-2', 'kategoria', $modified ), 'converted; the date of the last change stays' );
	$new = array( get_permalink( $parent->ID ), get_permalink( $child->ID ), get_term_link( $term['term_id'] ) );
	foreach ( $old as $i => $url ) {
		devorba_assert_eq( SlugConverter::target( $url ), $new[ $i ], "old address {$i} leads to the new one" );
		devorba_assert_eq( SlugConverter::target( rawurldecode( $url ) ), $new[ $i ], "also written with its letters {$i}" );
	}
	devorba_assert_eq( SlugConverter::target( $old[2] . 'page/2/?a=1' ), $new[2] . 'page/2/?a=1', 'paging and query arguments are kept' );
	devorba_assert_eq( SlugConverter::target( home_url( '/ru/нет-такой/' ) ), '', 'an unknown address stays a 404' );
	wp_update_post( array( 'ID' => $parent->ID, 'post_status' => 'draft' ) );
	devorba_assert_eq( SlugConverter::target( $old[0] ), '', 'nothing leads to an unpublished page' );
	devorba_assert_eq( SlugConverter::plan()['items'], array(), 'nothing left to convert' );
	delete_option( SlugConverter::OPTION );
}

function test_converter_leaves_attribute_terms_and_converts_type_slugs() {
	devorba_test_langs();
	devorba_test_settings( array( 'latin_slugs' => 0, 'slugs' => array( 'post_type' => array( 'ls_tour' => array( 'ru' => devorba_ls_cyr( 'туры' ), 'en' => 'tours' ) ), 'taxonomy' => array() ) ) );
	register_post_type( 'ls_tour', array( 'public' => true, 'has_archive' => true, 'rewrite' => array( 'slug' => 'tur' ) ) );
	devorba_test_settings( array( 'post_types' => array( 'ls_tour' => 1 ) ) );
	flush_rewrite_rules( false );
	$tour = devorba_ls_insert( 'ru', array( 'post_type' => 'ls_tour', 'post_title' => 'T', 'post_name' => 'ls-one' ) );
	$old  = array( get_permalink( $tour->ID ), devorba_translate_url( (string) get_post_type_archive_link( 'ls_tour' ), 'ru' ) );
	register_taxonomy( 'pa_ls', 'post', array( 'public' => true ) );
	wp_insert_term( 'Красный', 'pa_ls' );
	$plan = SlugConverter::plan();
	$kept = $plan['skipped'];
	SlugConverter::run();
	$slugs = \DeVorba\Core\Settings::get()['slugs']['post_type'];
	devorba_assert_eq( SlugConverter::target( $old[0] ), home_url_raw( '/ru/tury/ls-one/' ), 'content under the old address of its type redirects' );
	devorba_assert_eq( SlugConverter::target( $old[1] ), home_url_raw( '/ru/tury/' ), 'and the archive' );
	unregister_taxonomy( 'pa_ls' );
	unregister_post_type( 'ls_tour' );
	devorba_assert_eq( $slugs['ls_tour'], array( 'ru' => 'tury', 'en' => 'tours' ), 'the translated address of a post type' );
	devorba_assert_eq( $kept, array( 'pa_ls' => 1 ), 'product attributes are listed, not changed: variations store them' );
	delete_option( SlugConverter::OPTION );
}
