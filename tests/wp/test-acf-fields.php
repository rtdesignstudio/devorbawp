<?php
/**
 * ACF/SCF per-field translation mode: field setting, inheritance, WPML preference fallback,
 * local JSON field groups and the sync rule for copied subfields (S2-S4).
 */

use DeVorba\Core\FieldModes;
use DeVorba\Integrations\Acf\Fields;

/**
 * Register a local (PHP) field group for the post type "post" with $fields.
 */
function devorba_acf_test_group( string $key, array $fields ): void {
	acf_add_local_field_group(
		array(
			'key'      => $key,
			'title'    => $key,
			'fields'   => $fields,
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	Fields::flush();
}

/**
 * A repeater "items" (key prefix $p) with a text subfield "title".
 */
function devorba_acf_test_repeater( string $p, string $repeater_mode, string $title_mode ): array {
	$title = array( 'key' => "field_{$p}_title", 'label' => 'Title', 'name' => 'title', 'type' => 'text' );
	if ( '' !== $title_mode ) {
		$title['devorba_translate'] = $title_mode;
	}
	return array(
		'key'               => "field_{$p}_items",
		'label'             => 'Items',
		'name'              => 'items',
		'type'              => 'repeater',
		'devorba_translate' => $repeater_mode,
		'sub_fields'        => array( $title ),
	);
}

function test_field_setting_saved_and_used_for_duplicate() {
	devorba_test_langs();
	$group = acf_update_field_group(
		array(
			'key'      => 'group_devorba_t1',
			'title'    => 'T1',
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	$field = acf_update_field(
		array(
			'key'               => 'field_devorba_t1_subtitle',
			'label'             => 'Subtitle',
			'name'              => 'subtitle',
			'type'              => 'text',
			'parent'            => $group['ID'],
			'devorba_translate' => 'ignore',
		)
	);
	$bogus = acf_update_field(
		array(
			'key'               => 'field_devorba_t1_bogus',
			'label'             => 'Bogus',
			'name'              => 'bogus',
			'type'              => 'text',
			'parent'            => $group['ID'],
			'devorba_translate' => 'shred',
		)
	);
	acf_get_store( 'fields' )->reset();
	Fields::flush();
	devorba_assert_eq( acf_get_field( 'field_devorba_t1_subtitle' )['devorba_translate'], 'ignore', 'setting stored with the field' );
	devorba_assert_eq( acf_get_field( 'field_devorba_t1_bogus' )['devorba_translate'], '', 'unknown value sanitized to the default' );

	ob_start();
	do_action( 'acf/render_field_settings', $field );
	$html = (string) ob_get_clean();
	devorba_assert( false !== strpos( $html, 'devorba_translate' ), 'select rendered in the field settings' );
	foreach ( array( __( 'Translation', 'devorba' ), __( 'Copy once', 'devorba' ), __( "Don't translate", 'devorba' ) ) as $label ) {
		devorba_assert( false !== strpos( $html, esc_html( $label ) ), "select shows the label {$label}" );
	}
	devorba_assert( false !== strpos( $html, 'value="ignore" selected' ) || false !== strpos( $html, "value=\"ignore\" selected=\"selected\"" ), 'saved value is selected' );

	$src = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_t1_subtitle', 'Subtitlu', $src );
	update_post_meta( $src, 'devorba_plain', 'x' );
	devorba_assert_eq( get_post_meta( $src, '_subtitle', true ), 'field_devorba_t1_subtitle', 'ACF wrote the reference' );
	devorba_assert_eq( Fields::mode_for_meta( 'subtitle', $src ), 'ignore', 'mode from the field setting' );
	devorba_assert_eq( Fields::mode_for_meta( 'devorba_plain', $src ), null, 'no ACF reference: null' );
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert( is_int( $en ), 'duplicated' );
	devorba_assert( ! metadata_exists( 'post', $en, 'subtitle' ), 'ignored field not copied' );
	devorba_assert( ! metadata_exists( 'post', $en, '_subtitle' ), 'its reference not copied either' );
	devorba_assert_eq( get_post_meta( $en, 'devorba_plain', true ), 'x', 'plain meta still copied' );
}

function test_reference_meta_follows_field() {
	devorba_acf_test_group(
		'group_devorba_t2',
		array( array( 'key' => 'field_devorba_t2_subtitle', 'label' => 'Subtitle', 'name' => 'subtitle', 'type' => 'text', 'devorba_translate' => 'copy' ) )
	);
	$id = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_t2_subtitle', 'S', $id );
	devorba_assert_eq( Fields::mode_for_meta( 'subtitle', $id ), 'copy', 'field mode' );
	devorba_assert_eq( Fields::mode_for_meta( '_subtitle', $id ), 'copy', 'reference meta follows its field (S3)' );
	devorba_assert_eq( FieldModes::mode( '_subtitle', $id ), 'copy', 'through FieldModes too' );
	acf_remove_local_field_group( 'group_devorba_t2' );
}

function test_subfield_inherits_parent_mode() {
	devorba_acf_test_group( 'group_devorba_t3', array( devorba_acf_test_repeater( 'devorba_t3', 'translate', '' ) ) );
	$id = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_t3_items', array( array( 'field_devorba_t3_title' => 'A' ), array( 'field_devorba_t3_title' => 'B' ) ), $id );
	devorba_assert_eq( get_post_meta( $id, '_items_1_title', true ), 'field_devorba_t3_title', 'subfield reference stored' );
	devorba_assert_eq( Fields::mode_for_meta( 'items_0_title', $id ), 'translate', 'subfield inherits the repeater mode' );
	devorba_assert_eq( Fields::mode_for_meta( '_items_1_title', $id ), 'translate', 'and so does its reference' );
	devorba_assert_eq( Fields::mode_for_meta( 'items', $id ), 'translate', 'repeater row count follows the repeater' );
	acf_remove_local_field_group( 'group_devorba_t3' );
}

function test_mode_from_local_json_field() {
	$path = static function ( $paths ) {
		$paths[] = DEVORBA_TEST_ROOT . '/tests/fixtures/acf-json';
		return $paths;
	};
	add_filter( 'acf/settings/load_json', $path );
	acf_get_instance( 'ACF_Local_JSON' )->include_fields();
	Fields::flush();
	$posts = get_posts( array( 'post_type' => array( 'acf-field', 'acf-field-group' ), 'post_status' => 'any', 'name' => 'field_devorba_json_motto', 'suppress_filters' => true ) );
	devorba_assert_eq( $posts, array(), 'no acf-field posts for the JSON group' );
	devorba_assert( acf_is_local_field( 'field_devorba_json_motto' ), 'field comes from local JSON' );

	$id = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_json_motto', 'M', $id );
	update_field( 'field_devorba_json_links', array( array( 'field_devorba_json_link_url' => 'https://example.org' ) ), $id );
	devorba_assert_eq( Fields::mode_for_meta( 'devorba_json_motto', $id ), 'copy', 'mode read from the JSON field' );
	devorba_assert_eq( Fields::mode_for_meta( 'devorba_json_links_0_url', $id ), 'translate', 'JSON subfield inherits from its JSON repeater' );

	remove_filter( 'acf/settings/load_json', $path );
	acf_remove_local_field_group( 'group_devorba_test' );
}

function test_wpml_preferences_fallback() {
	devorba_test_settings( array( 'compat_wpml' => 1 ) );
	$fields = array();
	foreach ( array( 0, 1, 2, 3 ) as $pref ) {
		$fields[] = array( 'key' => "field_devorba_t5_p{$pref}", 'label' => "P{$pref}", 'name' => "devorba_t5_p{$pref}", 'type' => 'text', 'wpml_cf_preferences' => $pref );
	}
	$fields[] = array( 'key' => 'field_devorba_t5_own', 'label' => 'Own', 'name' => 'devorba_t5_own', 'type' => 'text', 'wpml_cf_preferences' => 1, 'devorba_translate' => 'translate' );
	devorba_acf_test_group( 'group_devorba_t5', $fields );
	$id = devorba_test_post( array(), 'ro' );
	foreach ( array( 'p0', 'p1', 'p2', 'p3', 'own' ) as $s ) {
		update_field( "field_devorba_t5_{$s}", 'v', $id );
	}
	$expected = array( 'p0' => 'ignore', 'p1' => 'copy', 'p2' => 'translate', 'p3' => 'copy_once', 'own' => 'translate' );
	foreach ( $expected as $s => $mode ) {
		devorba_assert_eq( Fields::mode_for_meta( "devorba_t5_{$s}", $id ), $mode, "preference {$s} maps to {$mode}" );
	}
	devorba_assert_eq( FieldModes::mode( 'devorba_t5_p1', $id ), 'copy', 'preference 1 is copy through FieldModes' );

	// No explicit flush: changing the settings must drop the memoized modes.
	devorba_test_settings( array( 'compat_wpml' => 0 ) );
	devorba_assert_eq( Fields::mode_for_meta( 'devorba_t5_p1', $id ), null, 'compat off: no preference fallback' );
	devorba_assert_eq( FieldModes::mode( 'devorba_t5_p1', $id ), FieldModes::DEFAULT_MODE, 'compat off: default mode' );
	acf_remove_local_field_group( 'group_devorba_t5' );
}

function test_settings_override_field_setting() {
	devorba_acf_test_group(
		'group_devorba_t6',
		array( array( 'key' => 'field_devorba_t6_subtitle', 'label' => 'Subtitle', 'name' => 'subtitle', 'type' => 'text', 'devorba_translate' => 'ignore' ) )
	);
	$id = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_t6_subtitle', 'S', $id );
	devorba_assert_eq( FieldModes::mode( 'subtitle', $id ), 'ignore', 'field setting applies' );
	devorba_test_settings( array( 'fields' => array( 'subtitle' => 'copy' ) ) );
	devorba_assert_eq( FieldModes::mode( 'subtitle', $id ), 'copy', 'settings beat the field setting (S2)' );
	devorba_assert_eq( FieldModes::mode( '_subtitle', $id ), 'copy', 'reference follows the settings override too (S3)' );
	$src = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_t6_subtitle', 'S', $src );
	devorba_test_langs();
	$en = devorba_duplicate_post( $src, 'en' );
	devorba_assert_eq( get_post_meta( $en, 'subtitle', true ), 'S', 'value copied by the override' );
	devorba_assert_eq( get_post_meta( $en, '_subtitle', true ), 'field_devorba_t6_subtitle', 'with its reference' );
	acf_remove_local_field_group( 'group_devorba_t6' );
}

function test_field_mode_filter_values_validated() {
	$cb = static function () {
		return 'shred';
	};
	add_filter( 'devorba/field_mode', $cb );
	devorba_assert_eq( FieldModes::mode( 'devorba_t9_any', 1 ), FieldModes::DEFAULT_MODE, 'unknown mode from the filter is ignored' );
	remove_filter( 'devorba/field_mode', $cb );
}

function test_copy_subfield_under_translated_repeater_not_synced() {
	devorba_test_langs();
	devorba_acf_test_group( 'group_devorba_t7', array( devorba_acf_test_repeater( 'devorba_t7', 'translate', 'copy' ) ) );
	$ro = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_t7_items', array( array( 'field_devorba_t7_title' => 'A' ) ), $ro );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( get_post_meta( $en, 'items_0_title', true ), 'A', 'row copied on duplicate' );
	devorba_assert_eq( FieldModes::mode( 'items_0_title', $ro ), 'copy', 'subfield mode is copy' );
	$field = acf_get_field( 'field_devorba_t7_title' );
	devorba_assert_eq( Fields::effective_sync_mode( $field, 'copy' ), 'copy_once', 'copy under a translated repeater syncs as copy_once (S4)' );
	devorba_assert_eq( apply_filters( 'devorba/sync/field_mode', 'copy', 'items_0_title', $ro ), 'copy_once', 'sync filter applies S4' );

	update_post_meta( $en, 'items_0_title', 'A-en' );
	update_post_meta( $ro, 'items_0_title', 'B' );
	wp_update_post( array( 'ID' => $ro, 'post_title' => 'Changed' ) );
	devorba_assert_eq( get_post_meta( $en, 'items_0_title', true ), 'A-en', 'translated row not overwritten by sync' );
	acf_remove_local_field_group( 'group_devorba_t7' );
}

function test_copy_top_level_field_synced() {
	devorba_test_langs();
	devorba_acf_test_group(
		'group_devorba_t8',
		array(
			array( 'key' => 'field_devorba_t8_phone', 'label' => 'Phone', 'name' => 'devorba_t8_phone', 'type' => 'text', 'devorba_translate' => 'copy' ),
			devorba_acf_test_repeater( 'devorba_t8', 'copy', 'copy' ),
		)
	);
	$ro = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_t8_phone', '111', $ro );
	update_field( 'field_devorba_t8_items', array( array( 'field_devorba_t8_title' => 'A' ) ), $ro );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( Fields::effective_sync_mode( acf_get_field( 'field_devorba_t8_phone' ), 'copy' ), 'copy', 'top-level copy stays copy' );
	devorba_assert_eq( Fields::effective_sync_mode( acf_get_field( 'field_devorba_t8_title' ), 'copy' ), 'copy', 'copy under a copied repeater stays copy' );

	update_field( 'field_devorba_t8_phone', '222', $ro );
	update_post_meta( $ro, 'items_0_title', 'B' );
	wp_update_post( array( 'ID' => $ro, 'post_title' => 'Changed' ) );
	devorba_assert_eq( get_post_meta( $en, 'devorba_t8_phone', true ), '222', 'copied top-level field synced' );
	devorba_assert_eq( get_post_meta( $en, 'items_0_title', true ), 'B', 'copied subfield of a copied repeater synced' );

	update_post_meta( $en, 'devorba_t8_phone', '333' );
	wp_update_post( array( 'ID' => $en, 'post_title' => 'EN' ) );
	devorba_assert_eq( get_post_meta( $ro, 'devorba_t8_phone', true ), '222', 'R15: a translation save does not sync back' );
	acf_remove_local_field_group( 'group_devorba_t8' );
}

function test_resolution_memoized() {
	$p      = 'devorba_t10';
	$fields = array( devorba_acf_test_repeater( $p, 'translate', '' ) );
	devorba_acf_test_group( 'group_devorba_t10', $fields );
	$id   = devorba_test_post( array(), 'ro' );
	$rows = array();
	for ( $i = 0; $i < 50; $i++ ) {
		$rows[] = array( "field_{$p}_title" => "T{$i}" );
	}
	update_field( "field_{$p}_items", $rows, $id );
	Fields::flush();
	$calls = 0;
	$count = static function ( $field ) use ( &$calls ) {
		++$calls;
		return $field;
	};
	add_filter( 'acf/load_field', $count );
	acf_get_store( 'fields' )->reset();
	for ( $i = 0; $i < 50; $i++ ) {
		Fields::mode_for_meta( "items_{$i}_title", $id );
		Fields::mode_for_meta( "_items_{$i}_title", $id );
	}
	Fields::mode_for_meta( 'items_3_title', $id );
	remove_filter( 'acf/load_field', $count );
	devorba_assert( $calls <= 4, "field lookups bounded by distinct fields ({$calls} loads for 100 keys)" );
	acf_remove_local_field_group( 'group_devorba_t10' );
}

function test_clone_field_resolves_original() {
	devorba_acf_test_group(
		'group_devorba_t11src',
		array(
			array( 'key' => 'field_devorba_t11_label', 'label' => 'Label', 'name' => 'devorba_t11_label', 'type' => 'text', 'devorba_translate' => 'ignore' ),
			array( 'key' => 'field_devorba_t11_plain', 'label' => 'Plain', 'name' => 'devorba_t11_plain', 'type' => 'text' ),
		)
	);
	devorba_acf_test_group(
		'group_devorba_t11',
		array(
			array(
				'key'               => 'field_devorba_t11_clone',
				'label'             => 'Clone',
				'name'              => 'devorba_t11_clone',
				'type'              => 'clone',
				'clone'             => array( 'field_devorba_t11_label', 'field_devorba_t11_plain' ),
				'display'           => 'seamless',
				'prefix_name'       => 1,
				'devorba_translate' => 'copy',
			),
		)
	);
	$id = devorba_test_post( array(), 'ro' );
	update_post_meta( $id, 'devorba_t11_clone_devorba_t11_label', 'L' );
	update_post_meta( $id, '_devorba_t11_clone_devorba_t11_label', 'field_devorba_t11_clone_field_devorba_t11_label' );
	update_post_meta( $id, 'devorba_t11_clone_devorba_t11_plain', 'P' );
	update_post_meta( $id, '_devorba_t11_clone_devorba_t11_plain', 'field_devorba_t11_clone_field_devorba_t11_plain' );
	devorba_assert_eq( Fields::mode_for_meta( 'devorba_t11_clone_devorba_t11_label', $id ), 'ignore', 'seamless clone reference resolves to the cloned field' );
	devorba_assert_eq( Fields::mode_for_meta( 'devorba_t11_clone_devorba_t11_plain', $id ), 'copy', 'cloned field without a mode inherits from the clone field' );
	acf_remove_local_field_group( 'group_devorba_t11' );
	acf_remove_local_field_group( 'group_devorba_t11src' );
}

function test_parent_setting_beats_child_compat_preference() {
	devorba_test_settings( array( 'compat_wpml' => 1 ) );
	$sub = static function ( string $k, array $extra ) {
		return array_merge( array( 'key' => "field_devorba_t12_{$k}", 'label' => $k, 'name' => $k, 'type' => 'text' ), $extra );
	};
	devorba_acf_test_group(
		'group_devorba_t12',
		array(
			array(
				'key'               => 'field_devorba_t12_a',
				'label'             => 'A',
				'name'              => 'a',
				'type'              => 'repeater',
				'devorba_translate' => 'translate',
				'sub_fields'        => array(
					$sub( 'pref', array( 'wpml_cf_preferences' => 1 ) ),
					$sub( 'own', array( 'wpml_cf_preferences' => 1, 'devorba_translate' => 'ignore' ) ),
				),
			),
			array(
				'key'                 => 'field_devorba_t12_b',
				'label'               => 'B',
				'name'                => 'b',
				'type'                => 'group',
				'wpml_cf_preferences' => 2,
				'sub_fields'          => array(
					$sub( 'bpref', array( 'wpml_cf_preferences' => 1 ) ),
					$sub( 'bnone', array() ),
				),
			),
		)
	);
	$id = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_t12_a', array( array( 'field_devorba_t12_pref' => 'x', 'field_devorba_t12_own' => 'y' ) ), $id );
	update_field( 'field_devorba_t12_b', array( 'field_devorba_t12_bpref' => 'x', 'field_devorba_t12_bnone' => 'y' ), $id );
	devorba_assert_eq( Fields::mode_for_meta( 'a_0_pref', $id ), 'translate', 'parent setting beats the child preference (S7)' );
	devorba_assert_eq( Fields::mode_for_meta( 'a_0_own', $id ), 'ignore', 'own setting beats the parent setting' );
	devorba_assert_eq( Fields::mode_for_meta( 'b_bpref', $id ), 'copy', 'without settings, own preference beats the parent preference' );
	devorba_assert_eq( Fields::mode_for_meta( 'b_bnone', $id ), 'translate', 'parent preference when the child has none' );
	acf_remove_local_field_group( 'group_devorba_t12' );
}

function test_sync_ancestor_uses_full_mode() {
	devorba_acf_test_group(
		'group_devorba_t13',
		array(
			devorba_acf_test_repeater( 'devorba_t13', 'translate', 'copy' ),
			array(
				'key'               => 'field_devorba_t13_box',
				'label'             => 'Box',
				'name'              => 'box',
				'type'              => 'group',
				'devorba_translate' => 'copy',
				'sub_fields'        => array( array( 'key' => 'field_devorba_t13_phone', 'label' => 'Phone', 'name' => 'phone', 'type' => 'text', 'devorba_translate' => 'copy' ) ),
			),
		)
	);
	$id = devorba_test_post( array(), 'ro' );
	update_field( 'field_devorba_t13_items', array( array( 'field_devorba_t13_title' => 'A' ) ), $id );
	update_field( 'field_devorba_t13_box', array( 'field_devorba_t13_phone' => '1' ), $id );
	devorba_assert_eq( apply_filters( 'devorba/sync/field_mode', 'copy', 'items_0_title', $id ), 'copy_once', 'translated repeater: copy_once' );
	devorba_assert_eq( apply_filters( 'devorba/sync/field_mode', 'copy', 'box_phone', $id ), 'copy', 'copied group: copy' );
	devorba_test_settings( array( 'fields' => array( 'items' => 'copy', 'box' => 'translate' ) ) );
	devorba_assert_eq( apply_filters( 'devorba/sync/field_mode', 'copy', 'items_0_title', $id ), 'copy', 'settings make the repeater copy: subfield synced' );
	devorba_assert_eq( apply_filters( 'devorba/sync/field_mode', 'copy', '_items_0_title', $id ), 'copy', 'and its reference' );
	devorba_assert_eq( apply_filters( 'devorba/sync/field_mode', 'copy', 'box_phone', $id ), 'copy_once', 'settings make the group translate: copy_once' );
	acf_remove_local_field_group( 'group_devorba_t13' );
}

/**
 * The catalog's ACF lookup (one query per 200 listed keys) is cached with the listed meta keys
 * and forgotten with them. Only the references found in the database are cached; the modes are
 * resolved from the fields as before.
 */
function test_catalog_modes_query_cached_with_meta_keys() {
	global $wpdb;
	devorba_test_langs();
	devorba_acf_test_group(
		'group_devorba_cm',
		array(
			array( 'key' => 'field_devorba_cm_a', 'label' => 'A', 'name' => 'cm_a', 'type' => 'text', 'devorba_translate' => 'ignore' ),
			array( 'key' => 'field_devorba_cm_b', 'label' => 'B', 'name' => 'cm_b', 'type' => 'text', 'devorba_translate' => 'translate' ),
		)
	);
	$post = devorba_test_post( array(), 'ro' );
	update_post_meta( $post, 'cm_a', 'value' );
	update_post_meta( $post, '_cm_a', 'field_devorba_cm_a' );
	delete_transient( \DeVorba\Admin\SettingsCatalog::KEYS_TRANSIENT );
	$keys = array( 'cm_a', 'cm_b' );

	$first = Fields::catalog_modes( array(), $keys );
	devorba_assert_eq( $first, array( 'cm_a' => array( 'mode' => 'ignore', 'source' => 'acf' ) ), 'ACF mode of the listed key with a value' );
	$before = $wpdb->num_queries;
	devorba_assert_eq( Fields::catalog_modes( array(), $keys ), $first, 'same modes from the cache' );
	devorba_assert_eq( $wpdb->num_queries - $before, 0, 'no query for the cached lookup' );

	// A new ACF value waits for the cache, like the listed keys themselves.
	update_post_meta( $post, 'cm_b', 'value' );
	update_post_meta( $post, '_cm_b', 'field_devorba_cm_b' );
	devorba_assert( ! isset( Fields::catalog_modes( array(), $keys )['cm_b'] ), 'cached until the meta keys are forgotten' );
	delete_transient( \DeVorba\Admin\SettingsCatalog::KEYS_TRANSIENT );
	devorba_assert_eq( Fields::catalog_modes( array(), $keys )['cm_b'] ?? null, array( 'mode' => 'translate', 'source' => 'acf' ), 'forgotten with the meta keys' );

	// Another list of keys is not answered from the cache of this one.
	devorba_assert_eq( Fields::catalog_modes( array(), array( 'cm_b' ) ), array( 'cm_b' => array( 'mode' => 'translate', 'source' => 'acf' ) ), 'cache bound to the listed keys' );

	delete_transient( \DeVorba\Admin\SettingsCatalog::KEYS_TRANSIENT );
}

/**
 * The integration names the meta keys transient itself (no admin class loaded on every request),
 * and it is the catalog's.
 */
function test_catalog_cache_follows_the_catalog_transient_name() {
	devorba_assert_eq( Fields::META_KEYS_TRANSIENT, \DeVorba\Admin\SettingsCatalog::KEYS_TRANSIENT, 'same transient name' );
	$source = (string) file_get_contents( DEVORBA_PATH . 'includes/integrations/acf/class-fields.php' );
	devorba_assert( false === strpos( $source, 'SettingsCatalog' ), 'the ACF integration does not load SettingsCatalog' );
}
