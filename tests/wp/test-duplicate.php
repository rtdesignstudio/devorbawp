<?php
use DeVorba\Core\Duplicator;
use DeVorba\Core\Translations;

/**
 * Link $id into the translation group of $source as $lang.
 */
function devorba_dup_link( string $type, int $source, int $id, string $lang ): void {
	Translations::set( $type, $id, $lang, Translations::row( $type, $source )['group_id'] );
}

function test_duplicate_creates_draft_translation() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Despre', 'post_content' => "<!-- wp:paragraph -->\n<p>Salut \\ \"lume\"</p>\n<!-- /wp:paragraph -->", 'post_excerpt' => 'rezumat' ), 'ro' );
	$n  = devorba_duplicate_post( $ro, 'en' );
	devorba_assert( is_int( $n ) && $n > 0, 'duplicate returns the new id' );
	devorba_assert_eq( get_post_status( $n ), 'draft', 'draft' );
	devorba_assert_eq( devorba_get_translation( $ro, 'en', 'post_page' ), $n, 'linked' );
	devorba_assert_eq( devorba_get_element_language( $n, 'post_page' ), 'en', 'copy is in the target language' );
	devorba_assert_eq( Translations::row( 'post_page', $n )['source_lang'], 'ro', 'source language recorded' );
	devorba_assert_eq( get_post( $n )->post_content, get_post( $ro )->post_content, 'content copied' );
	devorba_assert_eq( get_post( $n )->post_title, 'Despre', 'title copied' );
	devorba_assert_eq( get_post( $n )->post_excerpt, 'rezumat', 'excerpt copied' );
	devorba_assert_eq( get_post( $n )->post_type, 'page', 'post type kept' );
	devorba_assert_eq( devorba_get_element_language( $ro, 'post_page' ), 'ro', 'source keeps its language' );
}

function test_duplicate_twice_errors() {
	devorba_test_langs();
	$ro = devorba_test_post( array(), 'ro' );
	devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( devorba_duplicate_post( $ro, 'en' )->get_error_code(), 'devorba_exists', 'no second en' );
	devorba_assert_eq( devorba_duplicate_post( $ro, 'ro' )->get_error_code(), 'devorba_exists', 'own language exists' );
	devorba_assert_eq( devorba_duplicate_post( $ro, 'de' )->get_error_code(), 'devorba_bad_lang', 'inactive language rejected' );
	devorba_assert_eq( devorba_duplicate_post( $ro, 'zz' )->get_error_code(), 'devorba_bad_lang', 'unknown language rejected' );
	devorba_assert_eq( devorba_duplicate_post( 999999, 'en' )->get_error_code(), 'devorba_not_translatable', 'missing post rejected' );
	register_post_type( 'devorba_plain', array( 'public' => true ) );
	$plain = wp_insert_post( array( 'post_type' => 'devorba_plain', 'post_title' => 'x', 'post_status' => 'publish' ) );
	devorba_assert_eq( devorba_duplicate_post( $plain, 'en' )->get_error_code(), 'devorba_not_translatable', 'untranslatable type rejected' );
	unregister_post_type( 'devorba_plain' );
	devorba_assert_eq( count( devorba_get_translations( $ro, 'post_post' ) ), 2, 'still one en copy' );
}

function test_duplicate_maps_parent_terms_thumbnail() {
	devorba_test_langs();
	// Parent: the parent's en translation becomes the parent.
	$parent_ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Parinte' ), 'ro' );
	$parent_en = devorba_duplicate_post( $parent_ro, 'en' );
	$child_ro  = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Copil', 'post_parent' => $parent_ro, 'menu_order' => 7 ), 'ro' );
	$child_en  = devorba_duplicate_post( $child_ro, 'en' );
	devorba_assert_eq( get_post( $child_en )->post_parent, $parent_en, 'parent mapped to its en translation' );
	devorba_assert_eq( get_post( $child_en )->menu_order, 7, 'menu order copied' );
	$child_ru = devorba_duplicate_post( $child_ro, 'ru' );
	devorba_assert_eq( get_post( $child_ru )->post_parent, 0, 'untranslated parent is not carried into another language' );

	// Terms: a translatable category goes to its en translation (created when missing).
	$cat_ro    = wp_insert_term( 'Stiri', 'category' )['term_id'];
	$cat2_ro   = wp_insert_term( 'Sport', 'category' )['term_id'];
	$cat2_en   = wp_insert_term( 'Sports', 'category', array( 'slug' => 'sports' ) )['term_id'];
	devorba_dup_link( 'tax_category', devorba_test_tt( $cat2_ro, 'category' ), devorba_test_tt( $cat2_en, 'category' ), 'en' );
	$post_ro = devorba_test_post( array( 'post_title' => 'Articol', 'post_category' => array( $cat_ro, $cat2_ro ) ), 'ro' );
	set_post_format( $post_ro, 'aside' );

	// Thumbnail: the attachment has per-language copies (media_duplicate is on by default).
	$att_ro = wp_insert_attachment( array( 'post_title' => 'Poza', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );
	$att_en = devorba_get_translation( $att_ro, 'en', 'post_attachment' );
	devorba_assert( $att_en && $att_en !== $att_ro, 'attachment has an en copy' );
	update_post_meta( $post_ro, '_thumbnail_id', $att_ro );

	$post_en = devorba_duplicate_post( $post_ro, 'en' );
	$cats    = wp_get_object_terms( $post_en, 'category', array( 'fields' => 'ids' ) );
	sort( $cats );
	$cat_en = devorba_get_translation( devorba_test_tt( $cat_ro, 'category' ), 'en', 'tax_category' );
	devorba_assert( null !== $cat_en, 'missing category translation was created' );
	$cat_en_term = devorba_test_term_by_tt( $cat_en );
	devorba_assert_eq( $cat_en_term->name, 'Stiri', 'created category keeps the name' );
	devorba_assert_eq( $cat_en_term->slug, 'stiri-en', 'created category slug is {slug}-{lang}' );
	$expected = array( (int) $cat_en_term->term_id, $cat2_en );
	sort( $expected );
	devorba_assert_eq( array_map( 'intval', $cats ), $expected, 'categories mapped to en terms' );
	devorba_assert_eq( get_post_format( $post_en ), 'aside', 'non-translatable taxonomy (post_format) copied identically' );
	devorba_assert_eq( (int) get_post_thumbnail_id( $post_en ), $att_en, '_thumbnail_id mapped to the en attachment copy' );
	devorba_assert_eq( (int) get_post_thumbnail_id( $post_ro ), $att_ro, 'source thumbnail untouched' );
}

function test_duplicate_thumbnail_without_copy() {
	devorba_test_langs();
	devorba_test_settings( array( 'media_duplicate' => 0 ) );
	$att = wp_insert_attachment( array( 'post_title' => 'Poza', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );
	devorba_assert_eq( count( devorba_get_translations( $att, 'post_attachment' ) ), 1, 'no copies when media_duplicate is off' );
	$ro = devorba_test_post( array(), 'ro' );
	update_post_meta( $ro, '_thumbnail_id', $att );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( (int) get_post_thumbnail_id( $en ), $att, 'media_duplicate off: original thumbnail id kept' );

	devorba_test_settings( array( 'media_duplicate' => 1 ) );
	$ru     = devorba_duplicate_post( $ro, 'ru' );
	$att_ru = devorba_get_translation( $att, 'ru', 'post_attachment' );
	devorba_assert( $att_ru && $att_ru !== $att, 'media_duplicate on: missing attachment copy created on duplicate' );
	devorba_assert_eq( (int) get_post_thumbnail_id( $ru ), $att_ru, 'thumbnail points at the new copy' );
	devorba_assert_eq( get_post( $att_ru )->post_status, 'inherit', 'attachment copy keeps the inherit status' );
}

function test_duplicate_field_modes() {
	devorba_test_langs();
	devorba_test_settings( array( 'fields' => array( 'a' => 'copy', 'b' => 'copy_once', 'c' => 'translate', 'd' => 'ignore' ) ) );
	$ro = devorba_test_post( array(), 'ro' );
	add_post_meta( $ro, 'a', wp_slash( 'x\\y "q"' ) );
	add_post_meta( $ro, 'b', 'one' );
	add_post_meta( $ro, 'b', 'two' );
	add_post_meta( $ro, 'c', array( 'k' => array( 1, 'v' ) ) );
	add_post_meta( $ro, 'd', 'nope' );
	add_post_meta( $ro, '_edit_lock', '123:1' );
	add_post_meta( $ro, 'e', 'f' );

	$seen = array();
	$cb   = static function ( $value, $key, $source, $target, $lang ) use ( &$seen ) {
		$seen[] = array( $key, $source, $target, $lang );
		return 'e' === $key ? 'filtered' : $value;
	};
	add_filter( 'devorba/duplicate/meta_value', $cb, 10, 5 );
	$done = array();
	$act  = static function ( $new_id, $source_id, $lang ) use ( &$done ) {
		$done[] = array( $new_id, $source_id, $lang, get_post_meta( $new_id, 'a', true ) );
	};
	add_action( 'devorba/duplicated', $act, 10, 3 );
	$en = devorba_duplicate_post( $ro, 'en' );
	remove_filter( 'devorba/duplicate/meta_value', $cb, 10 );
	remove_action( 'devorba/duplicated', $act, 10 );

	devorba_assert_eq( get_post_meta( $en, 'a', true ), 'x\\y "q"', 'copy field copied (slashes intact)' );
	devorba_assert_eq( get_post_meta( $en, 'b' ), array( 'one', 'two' ), 'copy_once field copied, multiple values kept' );
	devorba_assert_eq( get_post_meta( $en, 'c', true ), array( 'k' => array( 1, 'v' ) ), 'translate field copied, array kept' );
	devorba_assert_eq( metadata_exists( 'post', $en, 'd' ), false, 'ignore field absent' );
	devorba_assert_eq( metadata_exists( 'post', $en, '_edit_lock' ), false, '_edit_lock absent' );
	devorba_assert_eq( get_post_meta( $en, 'e', true ), 'filtered', 'meta_value filter applied' );
	devorba_assert( in_array( array( 'a', $ro, $en, 'en' ), $seen, true ), 'meta_value filter receives key, source, target, lang' );
	devorba_assert_eq( $done, array( array( $en, $ro, 'en', 'x\\y "q"' ) ), 'devorba/duplicated fired once, after the meta copy' );
}

function test_duplicate_term() {
	devorba_test_langs();
	$parent = wp_insert_term( 'Masini', 'category' )['term_id'];
	$child  = wp_insert_term( 'Electrice', 'category', array( 'parent' => $parent, 'description' => 'desc' ) )['term_id'];
	$p_tt   = devorba_test_tt( $parent, 'category' );
	$c_tt   = devorba_test_tt( $child, 'category' );
	$p_en   = Duplicator::duplicate_term( $p_tt, 'en' );
	devorba_assert( is_int( $p_en ) && $p_en > 0, 'duplicate_term returns the new term_taxonomy_id' );
	$c_en = Duplicator::duplicate_term( $c_tt, 'en' );
	$term = devorba_test_term_by_tt( $c_en );
	devorba_assert_eq( $term->name, 'Electrice', 'same name' );
	devorba_assert_eq( $term->slug, 'electrice-en', 'slug {slug}-{lang}' );
	devorba_assert_eq( $term->description, 'desc', 'description copied' );
	devorba_assert_eq( devorba_test_tt( (int) $term->parent, 'category' ), $p_en, 'parent mapped to its translation' );
	devorba_assert_eq( devorba_get_translation( $c_tt, 'en', 'tax_category' ), $c_en, 'term linked' );
	devorba_assert_eq( devorba_get_element_language( $c_en, 'tax_category' ), 'en', 'term in target language' );
	devorba_assert_eq( Duplicator::duplicate_term( $c_tt, 'en' )->get_error_code(), 'devorba_exists', 'second en term rejected' );
	devorba_assert_eq( Duplicator::duplicate_term( $c_tt, 'de' )->get_error_code(), 'devorba_bad_lang', 'bad lang rejected' );
	$fmt = wp_insert_term( 'post-format-aside', 'post_format' );
	devorba_assert_eq( Duplicator::duplicate_term( (int) $fmt['term_taxonomy_id'], 'en' )->get_error_code(), 'devorba_not_translatable', 'untranslatable taxonomy rejected' );
}

function test_map_blocks_refs() {
	devorba_test_langs();
	$nav_ro   = devorba_test_post( array( 'post_type' => 'wp_navigation' ), 'ro' );
	$nav_en   = devorba_test_post( array( 'post_type' => 'wp_navigation' ), 'en' );
	$block_ro = devorba_test_post( array( 'post_type' => 'wp_block' ), 'ro' );
	$block_en = devorba_test_post( array( 'post_type' => 'wp_block' ), 'en' );
	devorba_dup_link( 'post_wp_navigation', $nav_ro, $nav_en, 'en' );
	devorba_dup_link( 'post_wp_block', $block_ro, $block_en, 'en' );

	$c = '<!-- wp:navigation {"ref":' . $nav_ro . '} /--><!-- wp:block {"ref":' . $block_ro . '} /-->';
	devorba_assert_eq( Duplicator::map_blocks( $c, 'en' ), '<!-- wp:navigation {"ref":' . $nav_en . '} /--><!-- wp:block {"ref":' . $block_en . '} /-->', 'refs mapped' );
	devorba_assert_eq( Duplicator::map_blocks( $c, 'ru' ), $c, 'nothing to map: content untouched' );

	devorba_test_settings( array( 'media_duplicate' => 0 ) );
	$img_ro = wp_insert_attachment( array( 'post_title' => 'i', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );
	$img_en = wp_insert_attachment( array( 'post_title' => 'i', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );
	Translations::set( 'post_attachment', $img_en, 'en', Translations::row( 'post_attachment', $img_ro )['group_id'] );
	$img = function ( $id ) {
		return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large"} -->' . "\n"
			. '<figure class="wp-block-image size-large"><img src="x.jpg" alt="" class="wp-image-' . $id . '"/></figure>' . "\n"
			. '<!-- /wp:image -->';
	};
	$group = function ( $inner ) {
		return '<!-- wp:group {"layout":{"type":"constrained"}} -->' . "\n" . '<div class="wp-block-group">' . $inner . '</div>' . "\n" . '<!-- /wp:group -->';
	};
	$src = $group( $img( $img_ro ) );
	devorba_assert_eq( Duplicator::map_blocks( $src, 'en' ), $group( $img( $img_en ) ), 'nested core/image id and wp-image class mapped' );

	$other = '<!-- wp:image {"id":' . $img_ro . '1} --><figure class="wp-block-image"><img class="wp-image-' . $img_ro . '1"/></figure><!-- /wp:image -->';
	devorba_assert_eq( Duplicator::map_blocks( $other, 'en' ), $other, 'ids sharing a prefix are not touched' );

	$odd = "<p>classic</p>\n<!-- wp:paragraph  -->\n<p>a</p>\n<!-- /wp:paragraph -->";
	devorba_assert_eq( Duplicator::map_blocks( $odd, 'en' ), $odd, 'unmapped content is not re-serialized' );

	$ro = devorba_test_post( array( 'post_content' => $c ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( get_post( $en )->post_content, '<!-- wp:navigation {"ref":' . $nav_en . '} /--><!-- wp:block {"ref":' . $block_en . '} /-->', 'duplicate maps block refs' );
}
