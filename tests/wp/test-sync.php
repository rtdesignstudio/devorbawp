<?php
use DeVorba\Core\Translations;

function test_sync_template_and_order() {
	devorba_test_langs();
	$tpl = static function ( $templates ) {
		return array_merge( (array) $templates, array( 'tpl-wide.php' => 'Wide' ) );
	};
	add_filter( 'theme_page_templates', $tpl );
	$ro = devorba_test_post( array( 'post_type' => 'page' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	$ru = devorba_duplicate_post( $ro, 'ru' );
	update_post_meta( $ro, '_wp_page_template', 'tpl-wide.php' );
	wp_update_post( array( 'ID' => $ro, 'menu_order' => 5 ) );
	foreach ( array( 'en' => $en, 'ru' => $ru ) as $lang => $id ) {
		devorba_assert_eq( get_post_meta( $id, '_wp_page_template', true ), 'tpl-wide.php', "template synced to {$lang}" );
		devorba_assert_eq( get_post( $id )->menu_order, 5, "menu_order synced to {$lang}" );
	}
	// Sync is one-directional (R15): saving a translation changes neither the original nor the others.
	wp_update_post( array( 'ID' => $en, 'menu_order' => 9 ) );
	devorba_assert_eq( get_post( $ro )->menu_order, 5, 'a translation save does not sync back to the original' );
	devorba_assert_eq( get_post( $ru )->menu_order, 5, 'a translation save does not reach the other translations' );

	devorba_test_settings( array( 'sync' => array( 'menu_order' => 0 ) ) );
	wp_update_post( array( 'ID' => $ro, 'menu_order' => 1 ) );
	devorba_assert_eq( get_post( $en )->menu_order, 9, 'disabled flag is not synced' );
	remove_filter( 'theme_page_templates', $tpl );
}

function test_sync_post_fields_and_terms() {
	devorba_test_langs();
	$parent_ro = devorba_test_post( array( 'post_type' => 'page' ), 'ro' );
	$parent_en = devorba_duplicate_post( $parent_ro, 'en' );
	$page_ro   = devorba_test_post( array( 'post_type' => 'page' ), 'ro' );
	$page_en   = devorba_duplicate_post( $page_ro, 'en' );
	wp_update_post( array( 'ID' => $page_ro, 'post_parent' => $parent_ro ) );
	devorba_assert_eq( get_post( $page_en )->post_parent, $parent_en, 'parent synced as its translation' );

	$cat_ro  = wp_insert_term( 'Stiri', 'category' )['term_id'];
	$cat_en  = wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) )['term_id'];
	Translations::set( 'tax_category', devorba_test_tt( $cat_en, 'category' ), 'en', Translations::row( 'tax_category', devorba_test_tt( $cat_ro, 'category' ) )['group_id'] );
	$post_ro = devorba_test_post( array( 'comment_status' => 'open', 'ping_status' => 'open' ), 'ro' );
	$post_en = devorba_duplicate_post( $post_ro, 'en' );
	$tag     = wp_insert_term( 'neutru', 'post_tag' );
	devorba_test_settings( array( 'taxonomies' => array( 'post_tag' => 0 ) ) );

	stick_post( $post_ro );
	set_post_format( $post_ro, 'video' );
	wp_set_object_terms( $post_ro, array( $cat_ro ), 'category' );
	wp_set_object_terms( $post_ro, array( (int) $tag['term_id'] ), 'post_tag' );
	wp_update_post(
		array(
			'ID'             => $post_ro,
			'post_date'      => '2020-01-02 03:04:05',
			'post_date_gmt'  => '2020-01-02 01:04:05',
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		)
	);
	$en = get_post( $post_en );
	devorba_assert_eq( $en->post_date, '2020-01-02 03:04:05', 'post_date synced' );
	devorba_assert_eq( $en->post_date_gmt, '2020-01-02 01:04:05', 'post_date_gmt synced' );
	devorba_assert_eq( $en->comment_status, 'closed', 'comment_status synced' );
	devorba_assert_eq( $en->ping_status, 'closed', 'ping_status synced' );
	devorba_assert_eq( is_sticky( $post_en ), true, 'sticky synced' );
	devorba_assert_eq( get_post_format( $post_en ), 'video', 'format synced' );
	devorba_assert_eq( wp_get_object_terms( $post_en, 'category', array( 'fields' => 'ids' ) ), array( $cat_en ), 'translatable taxonomy synced as translated terms' );
	devorba_assert_eq( wp_get_object_terms( $post_en, 'post_tag', array( 'fields' => 'ids' ) ), array( (int) $tag['term_id'] ), 'untranslatable taxonomy copied identically' );
	devorba_assert_eq( get_post_status( $post_en ), 'draft', 'status is never synced' );

	unstick_post( $post_ro );
	wp_update_post( array( 'ID' => $post_ro ) );
	devorba_assert_eq( is_sticky( $post_en ), false, 'unsticky synced' );
}

function test_sync_copy_field_only() {
	devorba_test_langs();
	devorba_test_settings( array( 'fields' => array( 'a' => 'copy', 'b' => 'copy_once', 'c' => 'translate' ) ) );
	$ro = devorba_test_post( array(), 'ro' );
	update_post_meta( $ro, 'a', 'a1' );
	update_post_meta( $ro, 'b', 'b1' );
	update_post_meta( $ro, 'c', 'c1' );
	$en = devorba_duplicate_post( $ro, 'en' );
	update_post_meta( $ro, 'a', wp_slash( array( 'x' => 'a\\2' ) ) );
	update_post_meta( $ro, 'b', 'b2' );
	update_post_meta( $ro, 'c', 'c2' );
	wp_update_post( array( 'ID' => $ro ) );
	devorba_assert_eq( get_post_meta( $en, 'a', true ), array( 'x' => 'a\\2' ), 'copy field updated (array, slashes intact)' );
	devorba_assert_eq( get_post_meta( $en, 'b', true ), 'b1', 'copy_once field unchanged' );
	devorba_assert_eq( get_post_meta( $en, 'c', true ), 'c1', 'translate field unchanged' );

	add_post_meta( $ro, 'a', 'second' );
	wp_update_post( array( 'ID' => $ro ) );
	devorba_assert_eq( get_post_meta( $en, 'a' ), array( array( 'x' => 'a\\2' ), 'second' ), 'copy field values mirrored' );
	delete_post_meta( $ro, 'a' );
	wp_update_post( array( 'ID' => $ro ) );
	devorba_assert_eq( metadata_exists( 'post', $en, 'a' ), false, 'copy field deletion mirrored' );
}

function test_sync_ignored_field_change_not_recorded() {
	devorba_test_langs();
	devorba_test_settings( array( 'fields' => array( 'counter' => 'ignore', 'a' => 'copy' ) ) );
	$ro     = devorba_test_post( array(), 'ro' );
	$en     = devorba_duplicate_post( $ro, 'en' );
	$synced = 0;
	$cb     = static function () use ( &$synced ) {
		$synced++;
	};
	add_action( 'devorba/synced', $cb );
	update_post_meta( $ro, 'counter', 5 );
	update_post_meta( $ro, '_edit_lock', '1:1' );
	\DeVorba\Core\Sync::on_save( $ro );
	$ignored = $synced;
	update_post_meta( $ro, 'a', 'a1' );
	\DeVorba\Core\Sync::on_save( $ro );
	remove_action( 'devorba/synced', $cb );
	devorba_assert_eq( $ignored, 0, 'a change of ignore-mode fields only does not reach the translations' );
	devorba_assert_eq( $synced, 1, 'a copy field change still does' );
	devorba_assert_eq( get_post_meta( $en, 'counter', true ), '', 'the ignored field is not copied' );
	devorba_assert_eq( get_post_meta( $en, 'a', true ), 'a1', 'the copy field is copied' );
}

function test_sync_not_during_duplicate_and_no_recursion() {
	devorba_test_langs();
	$ro    = devorba_test_post( array( 'post_type' => 'page', 'menu_order' => 3 ), 'ro' );
	$saves = 0;
	$cb    = static function ( $id ) use ( &$saves ) {
		if ( ! wp_is_post_revision( $id ) ) {
			$saves++;
		}
	};
	add_action( 'save_post', $cb );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( $saves, 1, 'duplicate saves only the copy (no sync pass)' );
	$saves = 0;
	wp_update_post( array( 'ID' => $ro, 'menu_order' => 4 ) );
	remove_action( 'save_post', $cb );
	devorba_assert_eq( $saves, 2, 'one save for the source, one for the synced member' );
	devorba_assert_eq( get_post( $en )->menu_order, 4, 'member synced' );
}

function test_delete_sync() {
	devorba_test_langs();
	devorba_test_settings( array( 'sync' => array( 'delete' => 1 ) ) );
	$ro = devorba_test_post( array(), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	$ru = devorba_duplicate_post( $ro, 'ru' );
	wp_trash_post( $ro );
	devorba_assert_eq( get_post_status( $en ), 'trash', 'trash propagated' );
	devorba_assert_eq( get_post_status( $ru ), 'trash', 'trash propagated to every member' );
	wp_untrash_post( $en );
	devorba_assert( 'trash' !== get_post_status( $ro ) && 'trash' !== get_post_status( $ru ), 'untrash propagated' );
	wp_delete_post( $ro, true );
	devorba_assert_eq( get_post( $en ), null, 'permanent delete propagated' );
	devorba_assert_eq( get_post( $ru ), null, 'permanent delete propagated to every member' );
	devorba_assert_eq( Translations::row( 'post_post', $en ), null, 'member rows removed' );
	devorba_assert_eq( Translations::row( 'post_post', $ro ), null, 'source row removed' );

	devorba_test_settings( array( 'sync' => array( 'delete' => 0 ) ) );
	$ro = devorba_test_post( array(), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_trash_post( $ro );
	devorba_assert_eq( get_post_status( $en ), 'draft', 'delete sync off: trash not propagated' );
	wp_delete_post( $ro, true );
	devorba_assert( null !== get_post( $en ), 'delete sync off: en stays' );
	devorba_assert_eq( Translations::row( 'post_post', $ro ), null, 'row of ro removed' );
	devorba_assert_eq( devorba_get_translations( $en, 'post_post' ), array( 'en' => $en ), 'en keeps its row' );
}

function test_attachment_copies_share_file() {
	devorba_test_langs();
	$up   = wp_upload_dir();
	$name = 'devorba-test-' . wp_generate_password( 8, false ) . '.txt';
	$path = trailingslashit( $up['path'] ) . $name;
	$sub  = ltrim( trailingslashit( $up['subdir'] ) . $name, '/' );
	wp_mkdir_p( $up['path'] );
	file_put_contents( $path, 'x' );
	try {
		$id    = wp_insert_attachment( array( 'post_title' => 'f', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ), $path );
		$all   = devorba_get_translations( $id, 'post_attachment' );
		devorba_assert_eq( array_keys( $all ), array( 'ro', 'en', 'ru' ), 'upload -> one attachment per language' );
		foreach ( $all as $lang => $att ) {
			devorba_assert_eq( get_post_meta( $att, '_wp_attached_file', true ), $sub, "{$lang} copy shares _wp_attached_file" );
		}
		$size_name = str_replace( '.txt', '-150x150.txt', $name );
		file_put_contents( trailingslashit( $up['path'] ) . $size_name, 'y' );
		$meta = array( 'file' => $sub, 'sizes' => array( 'thumbnail' => array( 'file' => $size_name, 'width' => 150, 'height' => 150, 'mime-type' => 'text/plain' ) ) );
		wp_update_attachment_metadata( $id, $meta );
		devorba_assert_eq( wp_get_attachment_metadata( $all['ru'] ), $meta, 'metadata written after upload reaches the copies' );

		wp_delete_attachment( $all['en'], true );
		devorba_assert( file_exists( $path ), 'delete one copy -> file still exists' );
		devorba_assert( file_exists( trailingslashit( $up['path'] ) . $size_name ), 'delete one copy -> size file still exists' );
		devorba_assert_eq( get_post( $all['ro'] ) instanceof WP_Post, true, 'other copies kept (delete sync off)' );
		wp_delete_attachment( $all['ro'], true );
		devorba_assert( file_exists( $path ), 'delete another copy -> file still exists' );
		wp_delete_attachment( $all['ru'], true );
		devorba_assert( ! file_exists( $path ), 'delete the last copy -> file deleted' );
		devorba_assert( ! file_exists( trailingslashit( $up['path'] ) . $size_name ), 'delete the last copy -> size file deleted' );

		devorba_test_settings( array( 'media_duplicate' => 0 ) );
		$solo = wp_insert_attachment( array( 'post_title' => 'g', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ) );
		devorba_assert_eq( array_keys( devorba_get_translations( $solo, 'post_attachment' ) ), array( 'ro' ), 'media_duplicate off: no copies' );
	} finally {
		foreach ( glob( str_replace( '.txt', '*', $path ) ) as $left ) {
			unlink( $left );
		}
	}
}

function test_attachment_delete_sync_removes_file_once() {
	devorba_test_langs();
	devorba_test_settings( array( 'sync' => array( 'delete' => 1 ) ) );
	$up   = wp_upload_dir();
	$name = 'devorba-test-' . wp_generate_password( 8, false ) . '.txt';
	$path = trailingslashit( $up['path'] ) . $name;
	wp_mkdir_p( $up['path'] );
	file_put_contents( $path, 'x' );
	try {
		$id  = wp_insert_attachment( array( 'post_title' => 'f', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ), $path );
		$all = devorba_get_translations( $id, 'post_attachment' );
		wp_delete_attachment( $id, true );
		foreach ( $all as $lang => $att ) {
			devorba_assert_eq( get_post( $att ), null, "delete sync removes the {$lang} copy" );
		}
		devorba_assert( ! file_exists( $path ), 'file deleted with the whole group' );
	} finally {
		if ( file_exists( $path ) ) {
			unlink( $path );
		}
	}
}

function test_saving_translation_draft_keeps_source_date_parent_terms() {
	devorba_test_langs();
	$parent_ro = devorba_test_post( array( 'post_type' => 'page' ), 'ro' );
	$child_ro  = devorba_test_post( array( 'post_type' => 'page', 'post_parent' => $parent_ro, 'post_date' => '2020-05-06 07:08:09' ), 'ro' );
	$child_ru  = devorba_duplicate_post( $child_ro, 'ru' );
	devorba_assert_eq( get_post( $child_ru )->post_parent, 0, 'setup: ru copy has no parent (parent untranslated)' );
	wp_update_post( array( 'ID' => $child_ru, 'post_title' => 'Ребенок' ) );
	wp_update_post( array( 'ID' => $child_ru, 'post_content' => 'текст' ) );
	devorba_assert_eq( get_post( $child_ro )->post_parent, $parent_ro, 'saving the ru draft keeps the source parent' );
	devorba_assert_eq( get_post( $child_ro )->post_date, '2020-05-06 07:08:09', 'saving the ru draft keeps the source date' );
	devorba_assert_eq( get_post_status( $child_ro ), 'publish', 'source stays published' );

	$cat_ro  = wp_insert_term( 'Stiri', 'category' )['term_id'];
	$post_ro = devorba_test_post( array( 'post_category' => array( $cat_ro ), 'post_date' => '2020-05-06 07:08:09' ), 'ro' );
	$post_en = devorba_duplicate_post( $post_ro, 'en' );
	$other   = wp_insert_term( 'Doar-ro', 'category' )['term_id'];
	wp_set_object_terms( $post_ro, array( $cat_ro, $other ), 'category' );
	wp_update_post( array( 'ID' => $post_ro ) );
	devorba_assert_eq( devorba_get_translation( devorba_test_tt( $other, 'category' ), 'en', 'tax_category' ), null, 'sync does not create term translations' );
	wp_update_post( array( 'ID' => $post_en, 'post_title' => 'Draft' ) );
	$cats = wp_get_object_terms( $post_ro, 'category', array( 'fields' => 'ids' ) );
	sort( $cats );
	$want = array( $cat_ro, $other );
	sort( $want );
	devorba_assert_eq( array_map( 'intval', $cats ), $want, 'a term missing on the translation is not removed from the source' );
	devorba_assert_eq( get_post( $post_ro )->post_date, '2020-05-06 07:08:09', 'source date kept after the en draft save' );
}

function test_sync_parent_change_to_top_level() {
	devorba_test_langs();
	$parent_ro = devorba_test_post( array( 'post_type' => 'page' ), 'ro' );
	$parent_en = devorba_duplicate_post( $parent_ro, 'en' );
	$child_ro  = devorba_test_post( array( 'post_type' => 'page', 'post_parent' => $parent_ro ), 'ro' );
	$child_en  = devorba_duplicate_post( $child_ro, 'en' );
	devorba_assert_eq( get_post( $child_en )->post_parent, $parent_en, 'setup: en child under en parent' );
	wp_update_post( array( 'ID' => $child_ro, 'post_parent' => 0 ) );
	devorba_assert_eq( get_post( $child_en )->post_parent, 0, 'user moving the page to top level is synced' );
}

function test_sync_draft_date_never_propagates() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_date' => '2020-05-06 07:08:09' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_date' => '2021-01-01 00:00:00', 'edit_date' => true ) );
	devorba_assert_eq( get_post( $ro )->post_date, '2020-05-06 07:08:09', 'a date set on a draft is not synced' );
	wp_update_post( array( 'ID' => $ro, 'post_date' => '2019-02-03 04:05:06' ) );
	devorba_assert_eq( get_post( $en )->post_date, '2019-02-03 04:05:06', 'a date change on the published source is synced' );
}

function test_sync_copy_field_only_when_changed() {
	devorba_test_langs();
	devorba_test_settings( array( 'fields' => array( 'a' => 'copy' ) ) );
	$ro = devorba_test_post( array( 'meta_input' => array( 'a' => 'orig' ) ), 'ro' );
	$cb = static function ( $value, $key ) {
		return 'a' === $key ? 'mapped' : $value;
	};
	add_filter( 'devorba/duplicate/meta_value', $cb, 10, 2 );
	$en = devorba_duplicate_post( $ro, 'en' );
	remove_filter( 'devorba/duplicate/meta_value', $cb, 10 );
	update_post_meta( $en, 'a', 'own-en' );
	wp_update_post( array( 'ID' => $ro, 'post_title' => 'changed title only' ) );
	devorba_assert_eq( get_post_meta( $en, 'a', true ), 'own-en', 'unchanged copy field is not re-sent' );
	update_post_meta( $ro, 'a', 'new' );
	wp_update_post( array( 'ID' => $ro ) );
	devorba_assert_eq( get_post_meta( $en, 'a', true ), 'new', 'changed copy field is synced' );
}

function test_untrash_restores_each_member_status() {
	devorba_test_langs();
	devorba_test_settings( array( 'sync' => array( 'delete' => 1 ) ) );
	$ro = devorba_test_post( array(), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_trash_post( $en );
	devorba_assert_eq( get_post_status( $ro ), 'trash', 'setup: trash propagated to ro' );
	wp_untrash_post( $en );
	devorba_assert_eq( get_post_status( $ro ), 'publish', 'published ro restored as published' );
	devorba_assert_eq( get_post_status( $en ), 'draft', 'en draft restored as draft' );
	devorba_assert_eq( has_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status' ), false, 'temporary untrash filter removed' );
}

function test_publishing_translation_draft_keeps_source_date() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_date' => '2020-05-06 07:08:09' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post_status( $en ), 'publish', 'setup: en published' );
	devorba_assert_eq( get_post( $ro )->post_date, '2020-05-06 07:08:09', 'first publish of the en draft keeps the source date' );
}

function test_sticky_outside_save_is_synced() {
	devorba_test_langs();
	$ro = devorba_test_post( array(), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	// Classic edit_post(), Quick Edit and Bulk Edit stick after wp_update_post().
	wp_update_post( array( 'ID' => $ro, 'post_title' => 'x' ) );
	stick_post( $ro );
	devorba_assert_eq( is_sticky( $en ), true, 'stick after the save is synced' );
	wp_update_post( array( 'ID' => $ro, 'post_title' => 'y' ) );
	unstick_post( $ro );
	devorba_assert_eq( is_sticky( $en ), false, 'unstick after the save is synced' );
	devorba_test_settings( array( 'sync' => array( 'sticky' => 0 ) ) );
	stick_post( $ro );
	devorba_assert_eq( is_sticky( $en ), false, 'sticky flag off: not synced' );
}

function test_dirty_limit_eviction_keeps_post_ids() {
	devorba_test_langs();
	devorba_test_settings( array( 'fields' => array( 'a' => 'copy', 'b' => 'copy' ) ) );
	$ro = devorba_test_post( array( 'meta_input' => array( 'a' => 'ro-a', 'b' => 'ro-b' ) ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	update_post_meta( $en, 'a', 'en-a' );
	wp_update_post( array( 'ID' => $en ) );
	// Fill the in-memory change map to its limit with other posts' changes.
	$prop = new ReflectionProperty( '\\DeVorba\\Core\\Sync', 'dirty' );
	$prop->setAccessible( true );
	$fake = array();
	for ( $i = 0; $i < \DeVorba\Core\Sync::DIRTY_LIMIT; $i++ ) {
		$fake[ 900000000 + $i ] = array( 'meta' => array( 'a' => true ) );
	}
	$prop->setValue( null, $fake );
	update_post_meta( $ro, 'b', 'ro-b2' );
	$keys = array_keys( $prop->getValue() );
	devorba_assert_eq( count( $keys ), \DeVorba\Core\Sync::DIRTY_LIMIT, 'dirty map stays at the limit' );
	devorba_assert_eq( $keys[0], 900000001, 'oldest entry evicted, post-id keys preserved' );
	devorba_assert_eq( end( $keys ), $ro, 'new entry keyed by its post id' );
	devorba_assert( ! array_key_exists( 0, $prop->getValue() ), 'no renumbered keys' );
	update_post_meta( $en, 'a', 'en-own' );
	$prop->setValue( null, array_diff_key( $prop->getValue(), array( $en => 1 ) ) );
	wp_update_post( array( 'ID' => $ro ) );
	devorba_assert_eq( get_post_meta( $en, 'b', true ), 'ro-b2', 'post syncs its own change after an eviction' );
	devorba_assert_eq( get_post_meta( $en, 'a', true ), 'en-own', 'post syncs no other change' );
	$prop->setValue( null, array() );
}

/**
 * A pilot migration: an old post duplicated then published got today's date, so post order differed
 * between languages. With sync.date the translation keeps the original's date: at duplication and
 * at its first publish (classic wp_update_post and the REST/block editor path).
 */
function test_duplicate_keeps_original_date_through_first_publish() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_date' => '2020-05-06 07:08:09', 'post_date_gmt' => '2020-05-06 04:08:09' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( get_post( $en )->post_date, '2020-05-06 07:08:09', 'duplicate draft gets the original post_date' );
	devorba_assert_eq( get_post( $en )->post_date_gmt, '2020-05-06 04:08:09', 'duplicate draft gets the original post_date_gmt' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en )->post_date, '2020-05-06 07:08:09', 'classic publish keeps the original date' );
	devorba_assert_eq( get_post( $en )->post_date_gmt, '2020-05-06 04:08:09', 'classic publish keeps the original gmt date' );

	// REST (block editor): publishing sends only the status.
	wp_set_current_user( 1 );
	$ru      = devorba_duplicate_post( $ro, 'ru' );
	$request = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $ru );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( (string) wp_json_encode( array( 'status' => 'publish', 'title' => 'Новости' ) ) );
	$response = rest_do_request( $request );
	devorba_assert_eq( $response->get_status(), 200, 'REST publish ok' );
	devorba_assert_eq( get_post( $ru )->post_status, 'publish', 'REST: published' );
	devorba_assert_eq( get_post( $ru )->post_date_gmt, '2020-05-06 04:08:09', 'REST publish keeps the original date' );
}

/**
 * A translation still floating (duplicated while the original was a draft, or created by hand)
 * takes the original's date when it is first published; an explicit date set by the user wins.
 */
function test_first_publish_of_floating_translation_takes_original_date() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_status' => 'draft' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( get_post( $en )->post_date_gmt, '0000-00-00 00:00:00', 'setup: duplicate of a draft floats' );
	wp_update_post( array( 'ID' => $ro, 'post_status' => 'publish', 'post_date' => '2019-03-04 05:06:07', 'post_date_gmt' => '2019-03-04 03:06:07', 'edit_date' => true ) );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en )->post_date_gmt, '2019-03-04 03:06:07', 'floating translation takes the original date on first publish' );

	$ru = devorba_duplicate_post( $ro, 'ru' );
	wp_update_post( array( 'ID' => $ru, 'post_status' => 'publish', 'post_date' => '2018-01-01 10:00:00', 'edit_date' => true ) );
	devorba_assert_eq( get_post( $ru )->post_date, '2018-01-01 10:00:00', 'a date set by hand while publishing wins' );

	devorba_test_settings( array( 'sync' => array( 'date' => 0 ) ) );
	$ro2 = devorba_test_post( array( 'post_date' => '2020-05-06 07:08:09' ), 'ro' );
	$en2 = devorba_duplicate_post( $ro2, 'en' );
	wp_update_post( array( 'ID' => $en2, 'post_status' => 'publish' ) );
	devorba_assert( '2020-05-06 07:08:09' !== get_post( $en2 )->post_date, 'sync.date off: the translation gets its own date' );
}

/**
 * Review: a translation draft whose date was saved by hand keeps it when published or scheduled.
 */
function test_translation_draft_with_saved_date_keeps_it() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_status' => 'draft' ), 'ro' );
	wp_update_post( array( 'ID' => $ro, 'post_status' => 'publish', 'post_date' => '2019-03-04 05:06:07', 'edit_date' => true ) );
	$en = devorba_duplicate_post( $ro, 'en' );
	// The duplicate was dated like the original; the translator dates it by hand.
	wp_update_post( array( 'ID' => $en, 'post_date' => '2022-06-07 08:09:10', 'edit_date' => true ) );
	devorba_assert_eq( get_post( $en )->post_status, 'draft', 'setup: still a draft' );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_post( $en )->post_date, '2022-06-07 08:09:10', 'publishing keeps the date saved by hand' );

	$ru     = devorba_duplicate_post( $ro, 'ru' );
	$future = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS );
	wp_update_post( array( 'ID' => $ru, 'post_date' => $future, 'post_date_gmt' => $future, 'edit_date' => true ) );
	wp_update_post( array( 'ID' => $ru, 'post_status' => 'future' ) );
	devorba_assert_eq( get_post( $ru )->post_status, 'future', 'a scheduled translation stays scheduled' );
	devorba_assert_eq( get_post( $ru )->post_date_gmt, $future, 'on its own date' );
}
