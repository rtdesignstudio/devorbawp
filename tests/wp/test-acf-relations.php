<?php
/**
 * ACF/SCF relational fields: IDs and internal URLs follow the translations on duplicate and sync.
 */

use DeVorba\Integrations\Acf\Fields;

/**
 * Register a field group (post type "post") with one field per $types entry: name devorba_r_{type}.
 *
 * @param array $extra Extra field settings by type.
 */
function devorba_rel_group( string $group, array $types, array $extra = array() ): void {
	$fields = array();
	foreach ( $types as $type ) {
		$field = array(
			'key'   => "field_{$group}_{$type}",
			'label' => $type,
			'name'  => "devorba_r_{$type}",
			'type'  => $type,
		);
		if ( isset( $extra[ $type ] ) ) {
			$field = array_merge( $field, $extra[ $type ] );
		}
		$fields[] = $field;
	}
	devorba_acf_test_group( $group, $fields );
}

/**
 * A ro post with an en translation. @return int[] [ ro, en ]
 */
function devorba_rel_pair( string $title = 'Target' ): array {
	$ro = devorba_test_post( array( 'post_title' => $title ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	return array( $ro, $en );
}

function devorba_rel_attachment(): array {
	$ro = wp_insert_attachment( array( 'post_title' => 'Img', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );
	return array( (int) $ro, (int) devorba_get_translation( $ro, 'en', 'post_attachment' ) );
}

function test_post_object_and_relationship_mapped() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r1', array( 'post_object', 'relationship', 'page_link' ), array( 'post_object' => array( 'multiple' => 1 ) ) );
	list( $a_ro, $a_en ) = devorba_rel_pair( 'A' );
	list( $b_ro, $b_en ) = devorba_rel_pair( 'B' );
	$src = devorba_test_post( array(), 'ro' );
	update_post_meta( $src, 'devorba_r_post_object', array( (string) $b_ro, (string) $a_ro ) );
	update_post_meta( $src, '_devorba_r_post_object', 'field_group_devorba_r1_post_object' );
	update_post_meta( $src, 'devorba_r_relationship', array( (string) $a_ro, (string) $b_ro ) );
	update_post_meta( $src, '_devorba_r_relationship', 'field_group_devorba_r1_relationship' );
	update_post_meta( $src, 'devorba_r_page_link', (string) $a_ro );
	update_post_meta( $src, '_devorba_r_page_link', 'field_group_devorba_r1_page_link' );
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_post_object', true ), array( (string) $b_en, (string) $a_en ), 'multiple post_object mapped, order and string type kept' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_relationship', true ), array( (string) $a_en, (string) $b_en ), 'relationship mapped' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_page_link', true ), (string) $a_en, 'single page_link mapped, stays a string' );
	devorba_assert_eq( get_post_meta( $en, '_devorba_r_page_link', true ), 'field_group_devorba_r1_page_link', 'reference meta untouched' );

	update_post_meta( $src, 'devorba_r_page_link', 'https://example.org/x/' );
	$ru = devorba_duplicate_post( $src, 'ru' );
	devorba_assert_eq( get_post_meta( $ru, 'devorba_r_page_link', true ), 'https://example.org/x/', 'non-numeric page_link left alone' );
	acf_remove_local_field_group( 'group_devorba_r1' );
}

function test_image_gallery_file_mapped_to_attachment_copies() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r2', array( 'image', 'file', 'gallery' ) );
	list( $i_ro, $i_en ) = devorba_rel_attachment();
	list( $f_ro, $f_en ) = devorba_rel_attachment();
	$src = devorba_test_post( array(), 'ro' );
	foreach ( array( 'image' => (string) $i_ro, 'file' => (int) $f_ro, 'gallery' => array( (string) $f_ro, (string) $i_ro ) ) as $type => $value ) {
		update_post_meta( $src, "devorba_r_{$type}", $value );
		update_post_meta( $src, "_devorba_r_{$type}", "field_group_devorba_r2_{$type}" );
	}
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_image', true ), (string) $i_en, 'image mapped to the attachment copy' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_file', true ), (string) $f_en, 'file mapped (int stored as string by WP, shape kept)' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_gallery', true ), array( (string) $f_en, (string) $i_en ), 'gallery mapped in order' );

	// An attachment without a copy gets one when media duplication is on, and keeps its id when off.
	devorba_test_settings( array( 'media_duplicate' => 0 ) );
	$solo = (int) wp_insert_attachment( array( 'post_title' => 'Solo', 'post_mime_type' => 'image/jpeg', 'post_status' => 'inherit' ) );
	update_post_meta( $src, 'devorba_r_image', (string) $solo );
	$ru = devorba_duplicate_post( $src, 'ru' );
	devorba_assert_eq( get_post_meta( $ru, 'devorba_r_image', true ), (string) $solo, 'media_duplicate off: original attachment kept' );
	devorba_test_settings( array( 'media_duplicate' => 1 ) );
	$src2 = devorba_test_post( array(), 'ro' );
	update_post_meta( $src2, 'devorba_r_image', (string) $solo );
	update_post_meta( $src2, '_devorba_r_image', 'field_group_devorba_r2_image' );
	$en2 = devorba_duplicate_post( $src2, 'en' );
	$copy = devorba_get_translation( $solo, 'en', 'post_attachment' );
	devorba_assert( $copy && $copy !== $solo, 'media_duplicate on: copy created for the missing attachment' );
	devorba_assert_eq( get_post_meta( $en2, 'devorba_r_image', true ), (string) $copy, 'value points at the new copy' );
	acf_remove_local_field_group( 'group_devorba_r2' );
}

function test_taxonomy_field_mapped_to_term_translation() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r3', array( 'taxonomy' ), array( 'taxonomy' => array( 'taxonomy' => 'category', 'field_type' => 'multi_select', 'save_terms' => 0, 'load_terms' => 0 ) ) );
	$c1_ro = wp_insert_term( 'Unu', 'category' )['term_id'];
	$c1_en = wp_insert_term( 'One', 'category', array( 'slug' => 'one' ) )['term_id'];
	$c2_ro = wp_insert_term( 'Doi', 'category' )['term_id'];
	$c2_en = wp_insert_term( 'Two', 'category', array( 'slug' => 'two' ) )['term_id'];
	devorba_rel_link( 'tax_category', devorba_test_tt( $c1_ro, 'category' ), devorba_test_tt( $c1_en, 'category' ), 'en' );
	devorba_rel_link( 'tax_category', devorba_test_tt( $c2_ro, 'category' ), devorba_test_tt( $c2_en, 'category' ), 'en' );
	$src = devorba_test_post( array(), 'ro' );
	update_post_meta( $src, 'devorba_r_taxonomy', array( (string) $c2_ro, (string) $c1_ro ) );
	update_post_meta( $src, '_devorba_r_taxonomy', 'field_group_devorba_r3_taxonomy' );
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_taxonomy', true ), array( (string) $c2_en, (string) $c1_en ), 'term_id values mapped (not term_taxonomy_id), order kept' );

	update_post_meta( $src, 'devorba_r_taxonomy', (string) $c1_ro );
	$ru = devorba_duplicate_post( $src, 'ru' );
	devorba_assert_eq( get_post_meta( $ru, 'devorba_r_taxonomy', true ), (string) $c1_ro, 'term without a ru translation keeps its id' );
	acf_remove_local_field_group( 'group_devorba_r3' );
}

function test_relational_without_translation_keeps_original() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r4', array( 'relationship' ) );
	list( $a_ro, $a_en ) = devorba_rel_pair( 'A' );
	$lonely = devorba_test_post( array( 'post_title' => 'Lonely' ), 'ro' );
	$src    = devorba_test_post( array(), 'ro' );
	update_post_meta( $src, 'devorba_r_relationship', array( (string) $lonely, (string) $a_ro, 'junk' ) );
	update_post_meta( $src, '_devorba_r_relationship', 'field_group_devorba_r4_relationship' );
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_relationship', true ), array( (string) $lonely, (string) $a_en, 'junk' ), 'untranslated and non-numeric ids kept, others mapped' );
	acf_remove_local_field_group( 'group_devorba_r4' );
}

function test_relational_inside_repeater_mapped() {
	devorba_test_langs();
	devorba_acf_test_group(
		'group_devorba_r5',
		array(
			array(
				'key'        => 'field_devorba_r5_rows',
				'label'      => 'Rows',
				'name'       => 'rows',
				'type'       => 'repeater',
				'sub_fields' => array( array( 'key' => 'field_devorba_r5_page', 'label' => 'Page', 'name' => 'page', 'type' => 'post_object' ) ),
			),
		)
	);
	list( $a_ro, $a_en ) = devorba_rel_pair( 'A' );
	list( $b_ro, $b_en ) = devorba_rel_pair( 'B' );
	$src = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_r5_rows', array( array( 'field_devorba_r5_page' => $a_ro ), array( 'field_devorba_r5_page' => $b_ro ) ), $src );
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert_eq( (int) get_post_meta( $en, 'rows_0_page', true ), $a_en, 'row 0 mapped' );
	devorba_assert_eq( (int) get_post_meta( $en, 'rows_1_page', true ), $b_en, 'row 1 mapped' );
	devorba_assert_eq( get_post_meta( $en, 'rows', true ), '2', 'row count untouched' );
	acf_remove_local_field_group( 'group_devorba_r5' );
}

function test_link_field_internal_url_translated() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r6', array( 'link' ) );
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Despre', 'post_name' => 'despre' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_name' => 'about', 'post_status' => 'publish' ) );
	$link = array( 'title' => 'Despre noi', 'url' => get_permalink( $ro ), 'target' => '_blank' );
	$src  = devorba_test_post( array(), 'ro' );
	update_post_meta( $src, 'devorba_r_link', $link );
	update_post_meta( $src, '_devorba_r_link', 'field_group_devorba_r6_link' );
	$dup = devorba_duplicate_post( $src, 'en' );
	$out = get_post_meta( $dup, 'devorba_r_link', true );
	devorba_assert_eq( $out['url'], devorba_translate_url( get_permalink( $ro ), 'en' ), 'internal url translated' );
	devorba_assert( $out['url'] !== $link['url'], 'url actually changed' );
	devorba_assert_eq( array( $out['title'], $out['target'] ), array( 'Despre noi', '_blank' ), 'other link parts kept' );

	update_post_meta( $src, 'devorba_r_link', array( 'title' => 'Ext', 'url' => 'https://example.org/en/x', 'target' => '' ) );
	$dup2 = devorba_duplicate_post( $src, 'ru' );
	devorba_assert_eq( get_post_meta( $dup2, 'devorba_r_link', true )['url'], 'https://example.org/en/x', 'external url untouched' );
	acf_remove_local_field_group( 'group_devorba_r6' );
}

function test_copy_mode_relational_synced_mapped() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r7', array( 'post_object' ), array( 'post_object' => array( 'devorba_translate' => 'copy' ) ) );
	list( $a_ro, $a_en ) = devorba_rel_pair( 'A' );
	list( $b_ro, $b_en ) = devorba_rel_pair( 'B' );
	$src = devorba_test_post( array(), 'ro' );
	update_field( 'field_group_devorba_r7_post_object', $a_ro, $src );
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert_eq( (int) get_post_meta( $en, 'devorba_r_post_object', true ), $a_en, 'duplicate mapped' );
	update_field( 'field_group_devorba_r7_post_object', $b_ro, $src );
	wp_update_post( array( 'ID' => $src, 'post_title' => 'Changed' ) );
	devorba_assert_eq( (int) get_post_meta( $en, 'devorba_r_post_object', true ), $b_en, 'sync maps the value into the member language' );
	devorba_assert_eq( (int) get_post_meta( $src, 'devorba_r_post_object', true ), $b_ro, 'original untouched' );
	acf_remove_local_field_group( 'group_devorba_r7' );
}

function devorba_rel_link( string $type, int $source, int $id, string $lang ): void {
	\DeVorba\Core\Translations::set( $type, $id, $lang, \DeVorba\Core\Translations::row( $type, $source )['group_id'] );
}

function test_link_without_translation_keeps_original_url() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r8', array( 'link' ) );
	$lonely = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Singura', 'post_name' => 'singura' ), 'ro' );
	$ro     = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Despre', 'post_name' => 'despre' ), 'ro' );
	$pub    = devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $pub, 'post_name' => 'about', 'post_status' => 'publish' ) );
	$src = devorba_test_post( array(), 'ro' );
	update_post_meta( $src, '_devorba_r_link', 'field_group_devorba_r8_link' );
	update_post_meta( $src, 'devorba_r_link', array( 'title' => 'T', 'url' => get_permalink( $lonely ), 'target' => '' ) );
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_link', true )['url'], get_permalink( $lonely ), 'no translation: original url kept' );

	$src2 = devorba_test_post( array(), 'ro' );
	update_post_meta( $src2, '_devorba_r_link', 'field_group_devorba_r8_link' );
	update_post_meta( $src2, 'devorba_r_link', array( 'title' => 'T', 'url' => get_permalink( $ro ), 'target' => '' ) );
	$en2 = devorba_duplicate_post( $src2, 'en' );
	devorba_assert_eq( get_post_meta( $en2, 'devorba_r_link', true )['url'], home_url_raw( '/en/about/' ), 'translated page: en url' );

	$src3 = devorba_test_post( array(), 'ro' );
	update_post_meta( $src3, '_devorba_r_link', 'field_group_devorba_r8_link' );
	update_post_meta( $src3, 'devorba_r_link', array( 'title' => 'T', 'url' => home_url_raw( '/' ), 'target' => '' ) );
	$en3 = devorba_duplicate_post( $src3, 'en' );
	devorba_assert_eq( get_post_meta( $en3, 'devorba_r_link', true )['url'], home_url_raw( '/en/' ), 'home url goes to the language home' );
	acf_remove_local_field_group( 'group_devorba_r8' );
}

function test_link_internal_detection_scheme_and_relative() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r9', array( 'link' ) );
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Despre', 'post_name' => 'despre' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_name' => 'about', 'post_status' => 'publish' ) );
	$other   = preg_match( '#^https#', home_url_raw( '/' ) ) ? 'http://' : 'https://';
	$swapped = preg_replace( '#^https?://#', $other, home_url_raw( '/despre/' ) );
	$cases   = array(
		'other scheme'  => array( $swapped, home_url_raw( '/en/about/' ) ),
		'root-relative' => array( '/despre/', '/en/about/' ),
		'external host' => array( 'https://elsewhere.example/despre/', 'https://elsewhere.example/despre/' ),
	);
	foreach ( $cases as $label => $case ) {
		$src = devorba_test_post( array(), 'ro' );
		update_post_meta( $src, '_devorba_r_link', 'field_group_devorba_r9_link' );
		update_post_meta( $src, 'devorba_r_link', array( 'title' => 'T', 'url' => $case[0], 'target' => '' ) );
		$dup = devorba_duplicate_post( $src, 'en' );
		devorba_assert_eq( get_post_meta( $dup, 'devorba_r_link', true )['url'], $case[1], "link url: {$label}" );
	}
	acf_remove_local_field_group( 'group_devorba_r9' );
}

function test_single_taxonomy_value_and_flexible_subfield() {
	devorba_test_langs();
	devorba_acf_test_group(
		'group_devorba_r10',
		array(
			array( 'key' => 'field_devorba_r10_cat', 'label' => 'Cat', 'name' => 'devorba_r_cat', 'type' => 'taxonomy', 'taxonomy' => 'category', 'field_type' => 'select', 'save_terms' => 0, 'load_terms' => 0 ),
			array(
				'key'     => 'field_devorba_r10_flex',
				'label'   => 'Flex',
				'name'    => 'flex',
				'type'    => 'flexible_content',
				'layouts' => array(
					'layout_devorba_r10' => array(
						'key'        => 'layout_devorba_r10',
						'name'       => 'box',
						'label'      => 'Box',
						'sub_fields' => array( array( 'key' => 'field_devorba_r10_rel', 'label' => 'Rel', 'name' => 'rel', 'type' => 'relationship', 'parent_layout' => 'layout_devorba_r10' ) ),
					),
				),
			),
		)
	);
	$c_ro = wp_insert_term( 'Unu', 'category' )['term_id'];
	$c_en = wp_insert_term( 'One', 'category', array( 'slug' => 'one' ) )['term_id'];
	devorba_rel_link( 'tax_category', devorba_test_tt( $c_ro, 'category' ), devorba_test_tt( $c_en, 'category' ), 'en' );
	list( $a_ro, $a_en ) = devorba_rel_pair( 'A' );
	$src = devorba_test_post( array(), 'ro' );
	update_post_meta( $src, '_devorba_r_cat', 'field_devorba_r10_cat' );
	update_post_meta( $src, 'devorba_r_cat', (string) $c_ro );
	update_field( 'field_devorba_r10_flex', array( array( 'acf_fc_layout' => 'box', 'field_devorba_r10_rel' => array( $a_ro ) ) ), $src );
	devorba_assert_eq( get_post_meta( $src, '_flex_0_rel', true ), 'field_devorba_r10_rel', 'flexible subfield reference stored' );
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_r_cat', true ), (string) $c_en, 'single term value mapped, stays a string' );
	devorba_assert_eq( get_post_meta( $en, 'flex_0_rel', true ), array( (string) $a_en ), 'flexible content relationship mapped' );
	acf_remove_local_field_group( 'group_devorba_r10' );
}

/**
 * A ro post with the link field of group $group set to $url, duplicated into en: the en link url.
 */
function devorba_rel_link_after_duplicate( string $group, string $url ): string {
	$src = devorba_test_post( array(), 'ro' );
	update_post_meta( $src, '_devorba_r_link', "field_{$group}_link" );
	update_post_meta( $src, 'devorba_r_link', array( 'title' => 'T', 'url' => $url, 'target' => '' ) );
	$en = devorba_duplicate_post( $src, 'en' );
	return (string) get_post_meta( $en, 'devorba_r_link', true )['url'];
}

function test_link_only_resolved_targets_change() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r11', array( 'link' ) );
	$pdf = home_url_raw( '/wp-content/uploads/x.pdf' );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r11', $pdf ), $pdf, 'uploads url unchanged' );

	$lonely = wp_insert_term( 'Solitar', 'category', array( 'slug' => 'solitar' ) )['term_id'];
	$lonely_url = get_term_link( (int) $lonely, 'category' );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r11', $lonely_url ), $lonely_url, 'untranslated category archive unchanged' );

	$c_ro = (int) wp_insert_term( 'Stiri', 'category', array( 'slug' => 'stiri' ) )['term_id'];
	$c_en = (int) wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) )['term_id'];
	devorba_rel_link( 'tax_category', devorba_test_tt( $c_ro, 'category' ), devorba_test_tt( $c_en, 'category' ), 'en' );
	$expected = get_term_link( $c_en, 'category' );
	devorba_assert( false !== strpos( $expected, '/en/' ), 'sanity: en term link is under /en/' );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r11', get_term_link( $c_ro, 'category' ) ), $expected, 'translated category -> en term link' );

	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Despre', 'post_name' => 'despre' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	wp_update_post( array( 'ID' => $en, 'post_name' => 'about', 'post_status' => 'publish' ) );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r11', get_permalink( $ro ) . '?q=1#frag' ), home_url_raw( '/en/about/' ) . '?q=1#frag', 'query and fragment kept on a translated page' );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r11', home_url_raw( '/?s=abc' ) ), home_url_raw( '/?s=abc' ), 'query-only url unchanged' );
	acf_remove_local_field_group( 'group_devorba_r11' );
}

function test_link_attachment_url_and_static_front_page() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r12', array( 'link' ) );
	list( $att_ro, $att_en ) = devorba_rel_attachment();
	devorba_assert( $att_en && $att_en !== $att_ro, 'attachment has an en copy' );
	foreach ( array( $att_ro, $att_en ) as $id ) {
		update_post_meta( $id, '_wp_attached_file', '2026/01/doc.pdf' );
	}
	$file = home_url_raw( '/wp-content/uploads/2026/01/doc.pdf' );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r12', $file ), $file, 'file url of a translated attachment unchanged' );
	$page = get_attachment_link( $att_ro );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r12', $page ), $page, 'attachment page url unchanged' );

	$front_ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Acasa', 'post_name' => 'acasa' ), 'ro' );
	$front_en = devorba_duplicate_post( $front_ro, 'en' );
	wp_update_post( array( 'ID' => $front_en, 'post_status' => 'publish' ) );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $front_ro );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r12', home_url_raw( '/?s=abc' ) ), home_url_raw( '/?s=abc' ), 'static front page: query-only url unchanged' );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r12', home_url_raw( '/' ) . '#x' ), home_url_raw( '/en/' ) . '#x', 'static front page: home url keeps its fragment' );
	acf_remove_local_field_group( 'group_devorba_r12' );
}

function test_link_home_query_post_ids() {
	devorba_test_langs();
	devorba_rel_group( 'group_devorba_r13', array( 'link' ) );
	$page_ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Contact', 'post_name' => 'contact-ro' ), 'ro' );
	$page_en = devorba_duplicate_post( $page_ro, 'en' );
	wp_update_post( array( 'ID' => $page_en, 'post_name' => 'contact-en', 'post_status' => 'publish' ) );
	$expected = get_permalink( $page_en );
	devorba_assert( false !== strpos( $expected, '/en/' ), 'sanity: en page permalink is under /en/' );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r13', home_url_raw( '/?page_id=' . $page_ro ) ), $expected, '?page_id= of a translated page -> en permalink' );

	list( $post_ro, $post_en ) = devorba_rel_pair( 'Query target' );
	wp_update_post( array( 'ID' => $post_en, 'post_status' => 'publish' ) );
	$permalink = get_permalink( $post_en );
	$glue      = false === strpos( $permalink, '?' ) ? '?' : '&';
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r13', home_url_raw( '/?p=' . $post_ro . '&utm=1#x' ) ), $permalink . $glue . 'utm=1#x', '?p= of a translated post -> en permalink, other args and fragment kept' );

	list( $att_ro, $att_en ) = devorba_rel_attachment();
	devorba_assert( $att_en && $att_en !== $att_ro, 'attachment has an en copy' );
	$att_url = home_url_raw( '/?attachment_id=' . $att_ro );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r13', $att_url ), $att_url, '?attachment_id= unchanged' );

	$lonely = devorba_test_post( array( 'post_title' => 'Lonely' ), 'ro' );
	$lonely_url = home_url_raw( '/?p=' . $lonely );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r13', $lonely_url ), $lonely_url, '?p= of an untranslated post unchanged' );

	$show = get_option( 'show_on_front' );
	$front = get_option( 'page_on_front' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $page_ro );
	devorba_assert_eq( devorba_rel_link_after_duplicate( 'group_devorba_r13', home_url_raw( '/?s=abc' ) ), home_url_raw( '/?s=abc' ), 'static front page: ?s= unchanged' );
	update_option( 'show_on_front', $show );
	update_option( 'page_on_front', $front );
	acf_remove_local_field_group( 'group_devorba_r13' );
}
