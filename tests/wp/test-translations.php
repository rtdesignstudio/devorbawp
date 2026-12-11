<?php
use DeVorba\Core\Translations;

function test_set_and_group() {
	devorba_test_langs();
	$a = devorba_test_post( array(), 'ro' );
	$b = devorba_test_post( array(), 'en' );
	$g = Translations::row( 'post_post', $a )['group_id'];
	Translations::set( 'post_post', $b, 'en', $g, 'ro' );
	devorba_assert_eq( devorba_get_translations( $a, 'post_post' ), array( 'ro' => $a, 'en' => $b ), 'group lists both' );
	devorba_assert_eq( devorba_get_translation( $b, 'ro', 'post_post' ), $a, 'reverse lookup' );
	devorba_assert_eq( Translations::group( $g )['en'], array( 'type' => 'post_post', 'id' => $b, 'source' => 'ro' ), 'group member shape' );
	devorba_assert_eq( devorba_get_element_language( $b, 'post_post' ), 'en', 'element language' );
}

function test_test_post_stores_given_language() {
	devorba_test_langs();
	$id = devorba_test_post( array(), 'ru' );
	devorba_assert_eq( devorba_get_element_language( $id, 'post_post' ), 'ru', 'devorba_test_post stores the requested language' );
	devorba_assert_eq( devorba_post_element_type( $id ), 'post_post', 'post element type' );
}

function test_new_group_id_is_first_row_id() {
	devorba_test_langs();
	$id  = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'x' ) );
	$row = Translations::row( 'post_post', $id );
	devorba_assert_eq( $row['group_id'], $row['id'], 'new group id equals id of its first row' );
}

function test_set_upsert_keeps_group_and_updates_lang() {
	devorba_test_langs();
	$a   = devorba_test_post( array(), 'ro' );
	$g   = Translations::row( 'post_post', $a )['group_id'];
	$ret = Translations::set( 'post_post', $a, 'en', null, 'ro' );
	devorba_assert_eq( $ret, $g, 'group kept when $group is null' );
	devorba_assert_eq( Translations::row( 'post_post', $a )['lang'], 'en', 'lang updated' );
	devorba_assert_eq( Translations::row( 'post_post', $a )['source_lang'], 'ro', 'source updated' );
}

function test_set_explicit_group_moves_element() {
	devorba_test_langs();
	$a  = devorba_test_post( array(), 'ro' );
	$b  = devorba_test_post( array(), 'en' );
	$ga = Translations::row( 'post_post', $a )['group_id'];
	$gb = Translations::row( 'post_post', $b )['group_id'];
	devorba_assert_eq( devorba_get_translations( $a, 'post_post' ), array( 'ro' => $a ), 'a alone before move' );
	devorba_assert_eq( Translations::set( 'post_post', $b, 'en', $ga ), $ga, 'move returns target group' );
	devorba_assert_eq( devorba_get_translations( $a, 'post_post' ), array( 'ro' => $a, 'en' => $b ), 'target group lists mover (cache invalidated)' );
	devorba_assert_eq( Translations::group( $gb ), array(), 'old group emptied (cache invalidated)' );
}

function test_set_rejects_second_element_of_same_lang_in_group() {
	devorba_test_langs();
	$a = devorba_test_post( array(), 'ro' );
	$b = devorba_test_post( array(), 'en' );
	$g = Translations::row( 'post_post', $a )['group_id'];
	devorba_assert_eq( Translations::set( 'post_post', $b, 'ro', $g ), 0, 'rejects a second ro element in the group' );
	devorba_assert_eq( devorba_get_translations( $a, 'post_post' ), array( 'ro' => $a ), 'group unchanged' );
	devorba_assert_eq( devorba_get_element_language( $b, 'post_post' ), 'en', 'rejected element unchanged' );
	devorba_assert_eq( Translations::set( 'post_post', $a, 'ro', $g ), $g, 'idempotent re-set of the same element is fine' );
	devorba_assert_eq( Translations::set( 'post_post', $b, 'zz' ), 0, 'rejects unknown language code' );
}

function test_translation_lookup_and_remove() {
	devorba_test_langs();
	$a = devorba_test_post( array(), 'ro' );
	$b = devorba_test_post( array(), 'en' );
	Translations::set( 'post_post', $b, 'en', Translations::row( 'post_post', $a )['group_id'] );
	devorba_assert_eq( Translations::translation( 'post_post', $a, 'en' ), $b, 'translation()' );
	devorba_assert_eq( Translations::translation( 'post_post', $a, 'ru' ), null, 'missing language is null' );
	Translations::remove( 'post_post', $b );
	devorba_assert_eq( Translations::row( 'post_post', $b ), null, 'row removed' );
	devorba_assert_eq( devorba_get_translations( $a, 'post_post' ), array( 'ro' => $a ), 'group updated after remove' );
	devorba_assert_eq( Translations::translation( 'post_post', $a, 'en' ), null, 'lookup updated after remove' );
}

function test_new_post_gets_default_language_and_own_group() {
	devorba_test_langs( array( 'en', 'ro' ) );
	$id  = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'x' ) );
	$row = Translations::row( 'post_post', $id );
	devorba_assert_eq( $row['lang'], 'en', 'default language when no filter' );
	devorba_assert_eq( devorba_get_translations( $id, 'post_post' ), array( 'en' => $id ), 'own group' );
}

function test_new_element_language_filter() {
	devorba_test_langs();
	$cb = function () {
		return 'ru';
	};
	add_filter( 'devorba/new_element_language', $cb );
	$id   = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'x' ) );
	$term = wp_insert_term( 'Filtered', 'category' );
	remove_filter( 'devorba/new_element_language', $cb );
	devorba_assert_eq( devorba_get_element_language( $id, 'post_post' ), 'ru', 'post takes language from filter' );
	devorba_assert_eq( devorba_get_element_language( $term['term_taxonomy_id'], 'tax_category' ), 'ru', 'term takes language from filter' );
}

function test_untranslatable_type_gets_no_row() {
	devorba_test_langs();
	register_post_type( 'act_local', array( 'public' => true ) );
	$id = wp_insert_post( array( 'post_type' => 'act_local', 'post_status' => 'publish', 'post_title' => 'x' ) );
	devorba_assert_eq( Translations::row( 'post_act_local', $id ), null, 'unlisted post type has no row' );
	devorba_assert_eq( devorba_is_translatable_post_type( 'act_local' ), false, 'unlisted type not translatable' );
	devorba_assert_eq( devorba_is_translatable_post_type( 'page' ), true, 'page translatable' );
	devorba_assert_eq( devorba_is_translatable_taxonomy( 'category' ), true, 'category translatable' );
	devorba_assert_eq( devorba_is_translatable_taxonomy( 'unknown_tax' ), false, 'unlisted taxonomy not translatable' );
	unregister_post_type( 'act_local' );
}

function test_delete_removes_row() {
	devorba_test_langs();
	$id = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'x' ) );
	devorba_assert( null !== Translations::row( 'post_post', $id ), 'row exists before delete' );
	wp_delete_post( $id, true );
	devorba_assert_eq( Translations::row( 'post_post', $id ), null, 'row gone after permanent delete' );

	$t  = wp_insert_term( 'Gone', 'category' );
	$tt = $t['term_taxonomy_id'];
	devorba_assert( null !== Translations::row( 'tax_category', $tt ), 'term row exists' );
	wp_delete_term( $t['term_id'], 'category' );
	devorba_assert_eq( Translations::row( 'tax_category', $tt ), null, 'term row gone after delete' );
}

function test_trash_keeps_row() {
	devorba_test_langs();
	$id = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'x' ) );
	wp_trash_post( $id );
	devorba_assert( null !== Translations::row( 'post_post', $id ), 'trashing keeps the row' );
}

function test_term_gets_row() {
	devorba_test_langs();
	$t   = wp_insert_term( 'Hello', 'category' );
	$row = Translations::row( 'tax_category', $t['term_taxonomy_id'] );
	devorba_assert( null !== $row, 'term has a row keyed by term_taxonomy_id' );
	devorba_assert_eq( $row['lang'], 'ro', 'term gets default language' );
}

function test_settings_roundtrip() {
	devorba_test_langs( array( 'ru', 'en' ) );
	devorba_assert_eq( array_keys( devorba_active_languages() ), array( 'ru', 'en' ), 'active languages in settings order' );
	devorba_assert_eq( devorba_default_language(), 'ru', 'first code is default' );
	devorba_assert_eq( \DeVorba\Core\Settings::get()['languages'], array( 'ru', 'en' ), 'Settings::get reads stored option' );
	devorba_assert_eq( devorba_active_languages()['ru']['native'], 'Русский', 'active language array' );
}

function test_new_attachment_gets_language() {
	devorba_test_langs();
	devorba_test_settings( array( 'media_duplicate' => 0 ) );
	$id = wp_insert_attachment( array( 'post_title' => 'a', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );
	devorba_assert_eq( devorba_get_element_language( $id, 'post_attachment' ), 'ro', 'attachment tagged (no wp_insert_post action for attachments)' );
}
