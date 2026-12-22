<?php
/**
 * ACF/SCF options pages per language: "options" is read and saved as options_{lang} (the ACFML convention).
 */

use DeVorba\Core\Context;
use DeVorba\Integrations\Acf\Fields;
use DeVorba\Integrations\Acf\Options;

/**
 * Register a local options field group (location: options page) with text fields; $extra by field name.
 */
function devorba_opt_group( array $names, array $extra = array() ): void {
	// Local groups and fields outlive the test transaction: start clean.
	acf_remove_local_field_group( 'group_devorba_opt' );
	$fields = array();
	foreach ( $names as $name ) {
		acf_remove_local_field( 'field_devorba_o_' . $name );
		$fields[] = array_merge(
			array( 'key' => 'field_devorba_o_' . $name, 'label' => $name, 'name' => $name, 'type' => 'text' ),
			isset( $extra[ $name ] ) ? $extra[ $name ] : array()
		);
	}
	acf_add_local_field_group(
		array(
			'key'      => 'group_devorba_opt',
			'title'    => 'Options',
			'fields'   => $fields,
			'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'devorba-opt' ) ) ),
		)
	);
	Fields::flush();
	// ACF caches values and fields across tests.
	acf_get_store( 'values' )->reset();
	acf_get_store( 'fields' )->reset();
}

/**
 * Store an option value and its ACF reference row, as ACF/ACFML do ($prefix: options or options_en).
 */
function devorba_opt_set( string $prefix, string $name, $value ): void {
	update_option( $prefix . '_' . $name, $value );
	update_option( '_' . $prefix . '_' . $name, 'field_devorba_o_' . $name );
}

function devorba_opt_admin( string $working ): int {
	$id = wp_insert_user( array( 'user_login' => 'op' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	update_user_meta( $id, 'devorba_admin_lang', $working );
	wp_set_current_user( $id );
	set_current_screen( 'dashboard' );
	Context::reset();
	return (int) $id;
}

function test_options_read_per_language() {
	devorba_test_langs();
	devorba_opt_group( array( 'phone' ) );
	devorba_opt_set( 'options', 'phone', 'RO-1' );
	devorba_opt_set( 'options_en', 'phone', 'EN-1' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'phone', 'option' ), 'EN-1', 'option read from options_en on /en/' );
	devorba_assert_eq( get_field( 'phone', 'options' ), 'EN-1', 'options too' );
	devorba_assert_eq( get_field( 'phone', 'options_en' ), 'EN-1', 'explicit options_en unchanged' );
	devorba_opt_set( 'options_ru', 'phone', 'RU-1' );
	devorba_assert_eq( get_field( 'phone', 'options_ru' ), 'RU-1', 'explicit options_ru untouched' );
	devorba_assert_eq( apply_filters( 'acf/validate_post_id', 'theme_settings', 'theme_settings' ), 'theme_settings', 'custom options post id untouched (ACFML parity)' );
	devorba_assert_eq( apply_filters( 'acf/validate_post_id', 12, 12 ), 12, 'a post id is not rewritten' );
}

function test_options_default_language_unchanged() {
	devorba_test_langs();
	devorba_opt_group( array( 'phone' ) );
	devorba_opt_set( 'options', 'phone', 'RO-1' );
	devorba_opt_set( 'options_en', 'phone', 'EN-1' );
	devorba_test_request( home_url_raw( '/' ) );
	devorba_assert_eq( get_field( 'phone', 'option' ), 'RO-1', 'default language reads options_phone' );
	devorba_assert_eq( apply_filters( 'acf/validate_post_id', 'options', 'option' ), 'options', 'not rewritten' );
}

function test_existing_acfml_option_values_read_on_en() {
	devorba_test_langs();
	devorba_opt_group( array( 'phone' ) );
	devorba_opt_set( 'options_en', 'phone', '+44 1' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'phone', 'option' ), '+44 1', 'ACFML rows read as-is' );
	devorba_assert_eq( get_field( 'phone', 'option', false ), '+44 1', 'unformatted too' );
}

function test_options_saved_per_admin_language() {
	devorba_test_langs();
	devorba_opt_group( array( 'phone' ) );
	devorba_opt_admin( 'en' );
	update_field( 'phone', 'saved-en', 'option' );
	devorba_assert_eq( get_option( 'options_en_phone' ), 'saved-en', 'saved to options_en_phone' );
	devorba_assert_eq( get_option( 'options_phone', 'none' ), 'none', 'default row untouched' );
	devorba_assert_eq( get_option( '_options_en_phone' ), 'field_devorba_o_phone', 'reference saved with the language prefix' );
	$_POST = array( '_acf_screen' => 'options', 'acf' => array( 'field_devorba_o_phone' => 'posted-en' ) );
	acf_save_post( acf_get_valid_post_id( 'options' ) ); // What the options page screen does.
	devorba_assert_eq( get_option( 'options_en_phone' ), 'posted-en', 'options page save goes to the language row' );
	update_user_meta( get_current_user_id(), 'devorba_admin_lang', 'ro' );
	Context::reset();
	update_field( 'phone', 'saved-ro', 'option' );
	devorba_assert_eq( get_option( 'options_phone' ), 'saved-ro', 'default language admin saves options_phone' );
}

function test_options_admin_all_uses_default() {
	devorba_test_langs();
	devorba_opt_group( array( 'phone' ) );
	devorba_opt_set( 'options', 'phone', 'RO-1' );
	devorba_opt_set( 'options_en', 'phone', 'EN-1' );
	devorba_opt_admin( 'all' );
	devorba_assert_eq( Context::current(), 'all', 'admin on all' );
	devorba_assert_eq( get_field( 'phone', 'option' ), 'RO-1', 'all edits the default language' );
	update_field( 'phone', 'RO-2', 'option' );
	devorba_assert_eq( get_option( 'options_phone' ), 'RO-2', 'saved to options' );
	devorba_assert_eq( get_option( 'options_en_phone' ), 'EN-1', 'en untouched' );
}

function test_options_fallback_to_default_by_default() {
	// A pilot migration: the phone and email of the footer vanished on /en/ and /ru/ until they were set
	// to Copy. An empty field of another language now shows the default language's value.
	devorba_test_langs();
	devorba_opt_group(
		array( 'phone', 'plain', 'addr', 'legacy', 'own' ),
		array(
			'legacy' => array( 'devorba_options_fallback' => 0 ), // Saved unticked by 0.5.0: the old default.
			'own'    => array( Options::NO_FALLBACK => 1 ),
		)
	);
	devorba_opt_set( 'options', 'phone', 'RO-1' );
	devorba_opt_set( 'options', 'plain', 'RO-p' );
	devorba_opt_set( 'options', 'addr', 'RO-a' );
	devorba_opt_set( 'options', 'legacy', 'RO-l' );
	devorba_opt_set( 'options', 'own', 'RO-o' );
	devorba_opt_set( 'options_en', 'addr', 'EN-a' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'phone', 'option' ), 'RO-1', 'empty en value falls back to options' );
	devorba_assert_eq( get_field( 'plain', 'option' ), 'RO-p', 'by default, without any setting' );
	devorba_assert_eq( get_field( 'legacy', 'option' ), 'RO-l', 'a field saved unticked before falls back too' );
	devorba_assert_eq( get_field( 'own', 'option' ), null, '"Leave empty in other languages" turns it off' );
	devorba_assert_eq( get_field( 'addr', 'option' ), 'EN-a', 'a translated value wins' );
	devorba_opt_set( 'options_en', 'phone', '' );
	wp_cache_flush();
	devorba_assert_eq( get_field( 'phone', 'option' ), 'RO-1', 'empty string falls back too' );
	devorba_assert_eq( get_option( 'options_en_plain', 'none' ), 'none', 'a read never writes' );
}

function test_options_fallback_setting_sanitized_and_rendered() {
	devorba_test_langs();
	$out   = apply_filters( 'acf/update_field', array( 'key' => 'field_x', 'type' => 'text', Options::NO_FALLBACK => 'yes' ) );
	devorba_assert_eq( $out[ Options::NO_FALLBACK ], 1, 'checked value normalised to 1' );
	$out = apply_filters( 'acf/update_field', array( 'key' => 'field_x', 'type' => 'text', Options::NO_FALLBACK => '' ) );
	devorba_assert_eq( $out[ Options::NO_FALLBACK ], 0, 'unchecked is 0' );
	devorba_assert_eq( true, has_action( 'acf/render_field_settings', array( Options::class, 'render_setting' ) ) !== false, 'setting rendered' );
}

function test_options_page_notice_shows_language_and_links() {
	devorba_test_langs();
	acf_add_options_page( array( 'page_title' => 'Opt', 'menu_slug' => 'devorba-opt' ) );
	devorba_opt_admin( 'en' );
	$_GET['page'] = 'devorba-opt';
	ob_start();
	Options::notice();
	$html = (string) ob_get_clean();
	devorba_assert_eq( true, false !== strpos( $html, 'English' ), 'names the edited language' );
	devorba_assert_eq( true, false !== strpos( $html, 'devorba_admin_lang' ), 'links to switch language' );
	devorba_assert_eq( true, false !== strpos( $html, 'Empty fields show the value from Română on the site.' ), 'explains the fallback' );
	update_user_meta( get_current_user_id(), 'devorba_admin_lang', 'all' );
	Context::reset();
	ob_start();
	Options::notice();
	$html = (string) ob_get_clean();
	devorba_assert_eq( true, false !== strpos( $html, 'default language' ), 'all explains the default language is edited' );
	$_GET['page'] = 'something-else';
	ob_start();
	Options::notice();
	devorba_assert_eq( '', (string) ob_get_clean(), 'no notice on other screens' );
}

function test_options_fallback_not_on_explicit_id_admin_or_default() {
	devorba_test_langs();
	devorba_opt_group( array( 'phone' ), array( 'phone' => array( 'devorba_options_fallback' => 1 ) ) );
	devorba_opt_set( 'options', 'phone', 'RO-1' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'phone', 'option' ), 'RO-1', 'rewritten read falls back' );
	devorba_assert_eq( true, empty( get_field( 'phone', 'options_en' ) ), 'explicit options_en does not fall back' );
	devorba_assert_eq( true, empty( acf_get_value( 'options_en', acf_get_field( 'field_devorba_o_phone' ) ) ), 'direct value load does not fall back' );
	// Default language request: nothing to fall back from.
	devorba_test_request( home_url_raw( '/' ) );
	acf_get_store( 'values' )->reset();
	devorba_opt_set( 'options', 'phone', '' );
	devorba_assert_eq( true, empty( get_field( 'phone', 'option' ) ), 'default language: no fallback' );
	devorba_opt_set( 'options', 'phone', 'RO-1' );
	acf_get_store( 'values' )->reset();
	// Admin edit form in en: an empty field stays empty.
	devorba_opt_set( 'options_en', 'phone', '' ); // A saved empty value: only the form guard stops the fallback.
	devorba_opt_admin( 'en' );
	devorba_assert_eq( is_admin(), true, 'admin screen' );
	devorba_assert_eq( true, empty( get_field( 'phone', 'option' ) ), 'admin form shows only the language value' );
}

/**
 * Register the local options group with full field definitions (removing any earlier local fields with the same keys).
 */
function devorba_opt_group_fields( array $fields ): void {
	acf_remove_local_field_group( 'group_devorba_opt' );
	$walk = function ( array $list ) use ( &$walk ) {
		foreach ( $list as $f ) {
			acf_remove_local_field( $f['key'] );
			if ( ! empty( $f['sub_fields'] ) ) {
				$walk( $f['sub_fields'] );
			}
		}
	};
	$walk( $fields );
	acf_add_local_field_group(
		array(
			'key'      => 'group_devorba_opt',
			'title'    => 'Options',
			'fields'   => $fields,
			'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'devorba-opt' ) ) ),
		)
	);
	Fields::flush();
	acf_get_store( 'values' )->reset();
	acf_get_store( 'fields' )->reset();
}

/**
 * A repeater "slides" (sub field "title") and a group "box" (sub field "t"), both with the options fallback.
 */
function devorba_opt_container_fields(): void {
	devorba_opt_group_fields(
		array(
			array(
				'key'                      => 'field_devorba_o_slides',
				'label'                    => 'Slides',
				'name'                     => 'slides',
				'type'                     => 'repeater',
				'devorba_options_fallback' => 1,
				'sub_fields'               => array( array( 'key' => 'field_devorba_o_slides_title', 'label' => 'Title', 'name' => 'title', 'type' => 'text', 'parent' => 'field_devorba_o_slides' ) ),
			),
			array(
				'key'                      => 'field_devorba_o_box',
				'label'                    => 'Box',
				'name'                     => 'box',
				'type'                     => 'group',
				'devorba_options_fallback' => 1,
				'sub_fields'               => array( array( 'key' => 'field_devorba_o_box_t', 'label' => 'T', 'name' => 't', 'type' => 'text', 'parent' => 'field_devorba_o_box' ) ),
			),
		)
	);
}

/**
 * Titles read with a have_rows()/get_sub_field() loop over the "slides" option.
 */
function devorba_opt_loop_titles(): array {
	$titles = array();
	while ( have_rows( 'slides', 'option' ) ) {
		the_row();
		$titles[] = get_sub_field( 'title' );
	}
	return $titles;
}

function test_options_fallback_repeater_and_group() {
	devorba_test_langs();
	devorba_opt_container_fields();
	devorba_test_request( home_url_raw( '/' ) );
	update_field( 'field_devorba_o_slides', array( array( 'field_devorba_o_slides_title' => 'A' ), array( 'field_devorba_o_slides_title' => 'B' ) ), 'option' );
	update_field( 'field_devorba_o_box', array( 'field_devorba_o_box_t' => 'RO-t' ), 'option' );
	devorba_assert_eq( get_option( 'options_slides' ), 2, 'default rows stored in options' );
	acf_get_store( 'values' )->reset();
	devorba_test_request( home_url_raw( '/en/' ) );
	$slides = get_field( 'slides', 'option' );
	devorba_assert_eq( is_array( $slides ) ? wp_list_pluck( $slides, 'title' ) : $slides, array( 'A', 'B' ), 'repeater without en rows falls back' );
	devorba_assert_eq( devorba_opt_loop_titles(), array( 'A', 'B' ), 'have_rows/get_sub_field loop over the fallback rows' );
	devorba_assert_eq( get_field( 'box', 'option' ), array( 't' => 'RO-t' ), 'group without an en reference falls back' );
	devorba_assert_eq( true, empty( get_field( 'slides', 'options_en' ) ), 'explicit options_en: no fallback' );
}

function test_options_fallback_repeater_empty_and_own_rows() {
	devorba_test_langs();
	devorba_opt_container_fields();
	devorba_test_request( home_url_raw( '/' ) );
	update_field( 'field_devorba_o_slides', array( array( 'field_devorba_o_slides_title' => 'A' ) ), 'option' );
	update_field( 'field_devorba_o_box', array( 'field_devorba_o_box_t' => 'RO-t' ), 'option' );
	// en saved with no rows and an empty group: the repeater is empty (falls back), the group exists (kept).
	update_option( 'options_en_slides', '' );
	update_option( '_options_en_slides', 'field_devorba_o_slides' );
	update_option( 'options_en_box', '' );
	update_option( '_options_en_box', 'field_devorba_o_box' );
	acf_get_store( 'values' )->reset();
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_opt_loop_titles(), array( 'A' ), 'repeater saved with no rows falls back' );
	devorba_assert_eq( get_field( 'box', 'option' ), array( 't' => 'RO-t' ), 'a group saved empty for en falls back, like a repeater without rows' );
	// en with its own rows.
	devorba_test_request( home_url_raw( '/' ) );
	devorba_opt_admin( 'en' );
	update_field( 'field_devorba_o_slides', array( array( 'field_devorba_o_slides_title' => 'EN-A' ) ), 'option' );
	devorba_assert_eq( get_option( 'options_en_slides_0_title' ), 'EN-A', 'en row saved per language' );
	devorba_test_reset_request();
	acf_get_store( 'values' )->reset();
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_opt_loop_titles(), array( 'EN-A' ), 'own en rows win' );
}

/**
 * Text fields "copyf" (Copy), "ign" (Don't translate), "tr" (Translate), "once" (Copy once) and "none" (no mode).
 */
function devorba_opt_mode_fields(): void {
	devorba_opt_group(
		array( 'copyf', 'ign', 'tr', 'once', 'none' ),
		array(
			'copyf' => array( 'devorba_translate' => 'copy' ),
			'ign'   => array( 'devorba_translate' => 'ignore' ),
			'tr'    => array( 'devorba_translate' => 'translate' ),
			'once'  => array( 'devorba_translate' => 'copy_once' ),
		)
	);
	foreach ( array( 'copyf', 'ign', 'tr', 'once', 'none' ) as $name ) {
		devorba_opt_set( 'options', $name, 'RO-' . $name );
	}
}

function test_options_copy_and_ignore_fields_shared_on_read() {
	devorba_test_langs();
	devorba_opt_mode_fields();
	devorba_opt_set( 'options_en', 'ign', 'EN-stale' ); // An older per-language row is not used.
	devorba_opt_set( 'options_en', 'tr', 'EN-tr' );
	devorba_opt_set( 'options_en', 'once', 'EN-once' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'copyf', 'option' ), 'RO-copyf', 'copy field shows the default language value on /en/' );
	devorba_assert_eq( get_field( 'ign', 'option' ), 'RO-ign', 'ignore field is shared too' );
	devorba_assert_eq( get_field( 'tr', 'option' ), 'EN-tr', 'translate field stays per language' );
	devorba_assert_eq( get_field( 'once', 'option' ), 'EN-once', 'copy once stays per language' );
	devorba_assert_eq( get_field( 'none', 'option' ), 'RO-none', 'a field without a mode and no en value shows the default language value (read only)' );
	devorba_assert_eq( get_option( 'options_en_none', 'none' ), 'none', 'nothing written for it' );
	acf_get_store( 'values' )->reset(); // Rewritten and explicit reads share ACF's value cache (follow-up).
	devorba_assert_eq( get_field( 'ign', 'options_en' ), 'EN-stale', 'explicit options_en on the front end is read as stored' );
	// Admin options form in en shows the shared value.
	devorba_opt_admin( 'en' );
	acf_get_store( 'values' )->reset();
	devorba_assert_eq( acf_get_value( 'options_en', acf_get_field( 'field_devorba_o_copyf' ) ), 'RO-copyf', 'admin form shows the shared value' );
	devorba_assert_eq( acf_get_value( 'options_en', acf_get_field( 'field_devorba_o_tr' ) ), 'EN-tr', 'admin form: translate field per language' );
}

function test_options_copy_field_saved_to_options() {
	devorba_test_langs();
	devorba_opt_mode_fields();
	devorba_opt_admin( 'en' );
	$_POST = array(
		'_acf_screen' => 'options',
		'acf' => array(
			'field_devorba_o_copyf' => 'posted-copy',
			'field_devorba_o_tr'    => 'posted-tr',
			'field_devorba_o_once'  => 'posted-once',
		),
	);
	acf_save_post( acf_get_valid_post_id( 'options' ) ); // What the options page screen does.
	devorba_assert_eq( get_option( 'options_copyf' ), 'posted-copy', 'en options page save of a copy field writes options' );
	devorba_assert_eq( get_option( 'options_en_copyf', 'none' ), 'none', 'no options_en row for a copy field' );
	devorba_assert_eq( get_option( '_options_copyf' ), 'field_devorba_o_copyf', 'reference kept on options' );
	devorba_assert_eq( get_option( 'options_en_tr' ), 'posted-tr', 'translate field saved per language' );
	devorba_assert_eq( get_option( 'options_tr' ), 'RO-tr', 'default translate value untouched' );
	devorba_assert_eq( get_option( 'options_en_once' ), 'posted-once', 'copy once saved per language' );
	update_field( 'ign', 'via-api', 'option' );
	devorba_assert_eq( get_option( 'options_ign' ), 'via-api', 'update_field through the rewrite writes options for a shared field' );
	devorba_assert_eq( get_option( 'options_en_ign', 'none' ), 'none', 'no options_en row' );
}

function test_options_compat_preference_copy_is_shared() {
	devorba_test_settings( array( 'compat_wpml' => 1 ) );
	devorba_test_langs();
	devorba_opt_group(
		array( 'pref1', 'pref2' ),
		array(
			'pref1' => array( 'wpml_cf_preferences' => 1 ),
			'pref2' => array( 'wpml_cf_preferences' => 2 ),
		)
	);
	devorba_opt_set( 'options', 'pref1', 'RO-1' );
	devorba_opt_set( 'options', 'pref2', 'RO-2' );
	devorba_opt_set( 'options_en', 'pref2', 'EN-2' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'pref1', 'option' ), 'RO-1', 'preference 1 (copy) is shared' );
	devorba_assert_eq( get_field( 'pref2', 'option' ), 'EN-2', 'preference 2 (translate) per language' );
}

function test_options_notice_on_page_with_option_post_id() {
	devorba_test_langs();
	acf_add_options_page( array( 'page_title' => 'Opt2', 'menu_slug' => 'devorba-opt2', 'post_id' => 'option' ) );
	devorba_opt_admin( 'en' );
	$_GET['page'] = 'devorba-opt2';
	ob_start();
	Options::notice();
	$html = (string) ob_get_clean();
	devorba_assert_eq( true, false !== strpos( $html, 'English' ), 'notice on a page registered with post_id "option"' );
	devorba_assert_eq( true, false !== strpos( $html, esc_html__( "Fields set to Copy or Don't translate are shared by all languages.", 'devorba' ) ), 'notice explains shared fields' );
}

function test_options_fallback_setting_only_on_top_level_fields() {
	devorba_test_langs();
	ob_start();
	Options::render_setting( array( 'key' => 'field_devorba_o_top', 'name' => 'top', 'type' => 'text', 'parent' => 'group_devorba_opt', 'prefix' => 'acf_fields[1]' ) );
	$top = (string) ob_get_clean();
	devorba_assert_eq( true, false !== strpos( $top, Options::NO_FALLBACK ), 'setting on a top-level field' );
	devorba_assert_eq( true, false !== strpos( $top, __( 'Options pages only: when a language has no value of its own, the site shows the default language value. Tick to leave it empty instead.', 'devorba' ) ), 'instructions say options pages only' );
	ob_start();
	Options::render_setting( array( 'key' => 'field_devorba_o_sub', 'name' => 'sub', 'type' => 'text', 'parent' => 'field_devorba_o_slides', 'prefix' => 'acf_fields[2]' ) );
	devorba_assert_eq( '', trim( (string) ob_get_clean() ), 'no setting on a sub field (local parent key)' );
	$repeater = wp_insert_post( array( 'post_type' => 'acf-field', 'post_status' => 'publish', 'post_title' => 'R', 'post_name' => 'field_devorba_o_dbrep' ) );
	ob_start();
	Options::render_setting( array( 'key' => 'field_devorba_o_dbsub', 'name' => 'dbsub', 'type' => 'text', 'parent' => $repeater, 'prefix' => 'acf_fields[3]' ) );
	devorba_assert_eq( '', trim( (string) ob_get_clean() ), 'no setting on a sub field (database parent)' );
}

/**
 * Text fields "copyf" (Copy) and "ign" (Don't translate) on options, options_en holding older values.
 */
function devorba_opt_shared_with_stale_en(): void {
	devorba_opt_mode_fields();
	devorba_opt_set( 'options_en', 'copyf', 'EN-copyf-stale' );
	devorba_opt_set( 'options_en', 'ign', 'EN-ign-stale' );
}

/**
 * The value of a text input rendered for a field key, or null.
 */
function devorba_opt_rendered_value( string $html, string $key ): ?string {
	if ( ! preg_match( '/<input[^>]*name="acf\[' . preg_quote( $key, '/' ) . '\]"[^>]*>/', $html, $input ) ) {
		return null;
	}
	return preg_match( '/value="([^"]*)"/', $input[0], $value ) ? html_entity_decode( $value[1] ) : null;
}

function test_acf_form_two_shared_fields_on_en_keeps_default() {
	devorba_test_langs();
	devorba_opt_shared_with_stale_en();
	devorba_test_request( home_url_raw( '/en/' ) );
	get_field( 'tr', 'option' ); // A rewritten read earlier on the page must not leak into the form.
	ob_start();
	acf_form(
		array(
			'post_id' => 'options',
			'fields'  => array( 'field_devorba_o_copyf', 'field_devorba_o_ign' ),
			'form'    => false,
		)
	);
	$html  = (string) ob_get_clean();
	$copyf = devorba_opt_rendered_value( $html, 'field_devorba_o_copyf' );
	$ign   = devorba_opt_rendered_value( $html, 'field_devorba_o_ign' );
	devorba_assert_eq( array( $copyf, $ign ), array( 'EN-copyf-stale', 'EN-ign-stale' ), 'a front-end form shows both shared fields from the same row (options_en)' );
	// What the front-end form submit does: acf_save_post() with the form's post ID, here after a
	// rewritten read earlier in the same request.
	get_field( 'copyf', 'option' );
	$_POST = array( 'acf' => array( 'field_devorba_o_copyf' => (string) $copyf, 'field_devorba_o_ign' => (string) $ign ) );
	acf_save_post( 'options_en' );
	devorba_assert_eq( get_option( 'options_copyf' ), 'RO-copyf', 'the default copy value is kept' );
	devorba_assert_eq( get_option( 'options_ign' ), 'RO-ign', 'the default ignore value is kept' );
	devorba_assert_eq( get_option( 'options_en_ign' ), 'EN-ign-stale', 'the form saved to the row it showed' );
	acf_get_store( 'values' )->reset();
	devorba_assert_eq( get_field( 'ign', 'option' ), 'RO-ign', 'the front end still reads the shared value' );
}

/**
 * Repeaters "srep" (Copy) and "trep" (Translate) with a sub field "title"; $sub_modes: sub field mode by repeater name.
 */
function devorba_opt_repeater_fields( array $sub_modes = array() ): void {
	$fields = array();
	foreach ( array( 'srep' => 'copy', 'trep' => 'translate' ) as $name => $mode ) {
		$sub = array( 'key' => 'field_devorba_o_' . $name . '_title', 'label' => 'Title', 'name' => 'title', 'type' => 'text', 'parent' => 'field_devorba_o_' . $name );
		if ( isset( $sub_modes[ $name ] ) ) {
			$sub['devorba_translate'] = $sub_modes[ $name ];
		}
		$fields[] = array(
			'key'               => 'field_devorba_o_' . $name,
			'label'             => $name,
			'name'              => $name,
			'type'              => 'repeater',
			'devorba_translate' => $mode,
			'sub_fields'        => array( $sub ),
		);
	}
	devorba_opt_group_fields( $fields );
}

/**
 * Titles of a repeater read with get_field(), or the raw value when it is not an array.
 *
 * @return mixed
 */
function devorba_opt_titles( string $name, string $post_id ) {
	acf_get_store( 'values' )->reset();
	$rows = get_field( $name, $post_id );
	return is_array( $rows ) ? array_values( wp_list_pluck( $rows, 'title' ) ) : $rows;
}

function test_add_row_on_shared_repeater_writes_options() {
	devorba_test_langs();
	devorba_opt_repeater_fields();
	devorba_test_request( home_url_raw( '/' ) );
	update_field( 'srep', array( array( 'title' => 'A' ) ), 'option' );
	update_field( 'trep', array( array( 'title' => 'TA' ) ), 'option' );
	devorba_test_request( home_url_raw( '/en/' ) );
	acf_get_store( 'values' )->reset();
	devorba_assert_eq( add_row( 'srep', array( 'title' => 'B' ), 'option' ), 2, 'add_row counts the shared rows' );
	devorba_assert_eq( get_option( 'options_srep' ), 2, 'add_row on a shared repeater writes options' );
	devorba_assert_eq( get_option( 'options_srep_1_title' ), 'B', 'the new row is on options' );
	devorba_assert_eq( get_option( 'options_en_srep', 'none' ), 'none', 'no options_en rows for a shared repeater' );
	devorba_assert_eq( devorba_opt_titles( 'srep', 'option' ), array( 'A', 'B' ), 'read back on /en/' );
	update_row( 'srep', 1, array( 'title' => 'A2' ), 'option' );
	devorba_assert_eq( get_option( 'options_srep_0_title' ), 'A2', 'update_row writes options' );
	update_sub_field( array( 'srep', 2, 'title' ), 'B2', 'option' );
	devorba_assert_eq( get_option( 'options_srep_1_title' ), 'B2', 'update_sub_field writes options' );
	devorba_assert_eq( get_option( 'options_en_srep_1_title', 'none' ), 'none', 'update_sub_field: no options_en row' );
	delete_row( 'srep', 1, 'option' );
	devorba_assert_eq( get_option( 'options_srep' ), 1, 'delete_row writes options' );
	devorba_assert_eq( devorba_opt_titles( 'srep', 'option' ), array( 'B2' ), 'read back on /en/ after delete_row' );
	// Inside a have_rows() loop, update_sub_field() writes the row being read.
	acf_get_store( 'values' )->reset();
	while ( have_rows( 'srep', 'option' ) ) {
		the_row();
		update_sub_field( 'title', 'L-' . get_sub_field( 'title' ) );
	}
	devorba_assert_eq( get_option( 'options_srep_0_title' ), 'L-B2', 'update_sub_field in a loop writes options' );
	devorba_assert_eq( get_option( 'options_en_srep_0_title', 'none' ), 'none', 'loop: no options_en row' );
	// A translated repeater stays per language.
	add_row( 'trep', array( 'title' => 'TB' ), 'option' );
	devorba_assert_eq( get_option( 'options_trep' ), 1, 'translated repeater: options untouched' );
	devorba_assert_eq( get_option( 'options_en_trep' ), 1, 'translated repeater: options_en row added (en had none)' );
	devorba_assert_eq( devorba_opt_titles( 'trep', 'option' ), array( 'TB' ), 'translated repeater read back on /en/' );
	devorba_test_request( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_opt_titles( 'srep', 'option' ), array( 'L-B2' ), 'the default language sees the shared rows' );
	devorba_assert_eq( devorba_opt_titles( 'trep', 'option' ), array( 'TA' ), 'the default language keeps its translated rows' );
}

function test_explicit_options_lang_write_not_redirected() {
	devorba_test_langs();
	devorba_opt_mode_fields();
	devorba_opt_repeater_fields();
	devorba_opt_group( array( 'copyf', 'ign' ), array( 'copyf' => array( 'devorba_translate' => 'copy' ), 'ign' => array( 'devorba_translate' => 'ignore' ) ) );
	devorba_opt_set( 'options', 'copyf', 'RO-copyf' );
	devorba_opt_set( 'options', 'ign', 'RO-ign' );
	devorba_test_request( home_url_raw( '/en/' ) );
	// A rewrite with no read or write after it (code that only computes the post ID) leaves no stale flag.
	acf_get_valid_post_id( 'options' );
	update_field( 'copyf', 'EN-x', 'options_en' );
	devorba_assert_eq( get_option( 'options_en_copyf' ), 'EN-x', 'explicit options_en write stays on options_en' );
	devorba_assert_eq( get_option( 'options_copyf' ), 'RO-copyf', 'options untouched' );
	// Nor after a rewritten read.
	get_field( 'ign', 'option' );
	update_field( 'field_devorba_o_ign', 'EN-y', 'options_en' );
	devorba_assert_eq( get_option( 'options_en_ign' ), 'EN-y', 'explicit write by key after a rewritten read stays on options_en' );
	devorba_assert_eq( get_option( 'options_ign' ), 'RO-ign', 'options untouched after a rewritten read' );
	// Nor after a delete through the rewrite.
	delete_field( 'copyf', 'option' );
	update_field( 'copyf', 'EN-z', 'options_en' );
	devorba_assert_eq( get_option( 'options_en_copyf' ), 'EN-z', 'explicit write after delete_field stays on options_en' );
	devorba_assert_eq( get_option( 'options_copyf' ), 'RO-copyf', 'options untouched after delete_field' );
}

function test_group_saved_empty_falls_back() {
	devorba_test_langs();
	devorba_opt_container_fields();
	devorba_test_request( home_url_raw( '/' ) );
	update_field( 'field_devorba_o_box', array( 'field_devorba_o_box_t' => 'RO-t' ), 'option' );
	// The en options page saved with the group left empty.
	devorba_opt_admin( 'en' );
	update_field( 'field_devorba_o_box', array( 'field_devorba_o_box_t' => '' ), 'option' );
	devorba_assert_eq( get_option( '_options_en_box' ), 'field_devorba_o_box', 'en group saved' );
	devorba_assert_eq( get_field( 'box', 'option' ), array( 't' => '' ), 'the admin form shows only the language value' );
	devorba_test_reset_request();
	acf_get_store( 'values' )->reset();
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'box', 'option' ), array( 't' => 'RO-t' ), 'a group saved empty falls back to the default language' );
	// A group with a value of its own is kept.
	update_option( 'options_en_box_t', 'EN-t' );
	update_option( '_options_en_box_t', 'field_devorba_o_box_t' );
	acf_get_store( 'values' )->reset();
	devorba_assert_eq( get_field( 'box', 'option' ), array( 't' => 'EN-t' ), 'a group with its own value is kept' );
}

/**
 * For each mode: a text field "t_{mode}", a repeater "r_{mode}" (sub field "title") and a group
 * "g_{mode}" (sub field "t"). $sub_mode: an own mode for every sub field.
 */
function devorba_opt_matrix_fields( string $sub_mode = '' ): array {
	$modes  = array( 'translate', 'copy', 'copy_once', 'ignore' );
	$fields = array();
	foreach ( $modes as $mode ) {
		$fields[] = array( 'key' => 'field_devorba_o_t_' . $mode, 'label' => 't', 'name' => 't_' . $mode, 'type' => 'text', 'devorba_translate' => $mode );
		foreach ( array( 'r' => array( 'repeater', 'title' ), 'g' => array( 'group', 't' ) ) as $prefix => $shape ) {
			$sub = array( 'key' => 'field_devorba_o_' . $prefix . '_' . $mode . '_sub', 'label' => 'sub', 'name' => $shape[1], 'type' => 'text', 'parent' => 'field_devorba_o_' . $prefix . '_' . $mode );
			if ( '' !== $sub_mode ) {
				$sub['devorba_translate'] = $sub_mode;
			}
			$fields[] = array(
				'key'               => 'field_devorba_o_' . $prefix . '_' . $mode,
				'label'             => $prefix,
				'name'              => $prefix . '_' . $mode,
				'type'              => $shape[0],
				'devorba_translate' => $mode,
				'sub_fields'        => array( $sub ),
			);
		}
	}
	devorba_opt_group_fields( $fields );
	return $modes;
}

/**
 * Write a value to the text field, the repeater (one row) and the group of a mode through "option".
 */
function devorba_opt_matrix_write( string $mode, string $value ): void {
	update_field( 't_' . $mode, $value, 'option' );
	update_field( 'r_' . $mode, array( array( 'title' => $value ) ), 'option' );
	update_field( 'g_' . $mode, array( 't' => $value ), 'option' );
}

/**
 * Read the three values of a mode back through "option" (cache cleared first).
 */
function devorba_opt_matrix_read( string $mode ): array {
	acf_get_store( 'values' )->reset();
	$rows  = get_field( 'r_' . $mode, 'option' );
	$group = get_field( 'g_' . $mode, 'option' );
	return array(
		get_field( 't_' . $mode, 'option' ),
		is_array( $rows ) ? implode( ',', wp_list_pluck( $rows, 'title' ) ) : $rows,
		is_array( $group ) && isset( $group['t'] ) ? $group['t'] : $group,
	);
}

/**
 * Option rows stored for a prefix (options or options_en), name => value, without references.
 */
function devorba_opt_rows( string $prefix ): array {
	global $wpdb;
	$like = $wpdb->esc_like( $prefix . '_' ) . '%';
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $like ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$out  = array();
	foreach ( $rows as $row ) {
		$out[ $row['option_name'] ] = $row['option_value'];
	}
	return $out;
}

function test_options_round_trip_matrix_for_every_mode() {
	devorba_test_langs();
	foreach ( array( '', 'translate', 'copy' ) as $sub_mode ) {
		foreach ( array_keys( devorba_opt_rows( 'options' ) + devorba_opt_rows( '_options' ) ) as $name ) {
			delete_option( $name ); // Rows of the previous round (options_en_* and _options_en_* included).
		}
		$modes = devorba_opt_matrix_fields( $sub_mode );
		$label = '' === $sub_mode ? '' : ' (sub fields set to ' . $sub_mode . ')';
		devorba_test_request( home_url_raw( '/' ) );
		foreach ( $modes as $mode ) {
			devorba_opt_matrix_write( $mode, 'RO-' . $mode );
			devorba_assert_eq( devorba_opt_matrix_read( $mode ), array_fill( 0, 3, 'RO-' . $mode ), "default language reads its write: $mode$label" );
		}
		devorba_assert_eq( devorba_opt_rows( 'options_en' ), array(), "default language writes nothing on options_en$label" );
		devorba_test_request( home_url_raw( '/en/' ) );
		foreach ( $modes as $mode ) {
			devorba_opt_matrix_write( $mode, 'EN-' . $mode );
			devorba_assert_eq( devorba_opt_matrix_read( $mode ), array_fill( 0, 3, 'EN-' . $mode ), "en reads its write: $mode$label" );
		}
		devorba_test_request( home_url_raw( '/' ) );
		foreach ( $modes as $mode ) {
			$shared = 'copy' === $mode || 'ignore' === $mode;
			devorba_assert_eq( devorba_opt_matrix_read( $mode ), array_fill( 0, 3, ( $shared ? 'EN-' : 'RO-' ) . $mode ), "default language after the en write: $mode$label" );
		}
		$en = devorba_opt_rows( 'options_en' );
		foreach ( $modes as $mode ) {
			$shared = 'copy' === $mode || 'ignore' === $mode;
			$own    = array_filter(
				array_keys( $en ),
				function ( $name ) use ( $mode ) {
					return 1 === preg_match( '/^options_en_[trg]_' . $mode . '($|_(?!once))/', $name );
				}
			);
			devorba_assert_eq( count( $own ) > 0, ! $shared, "options_en rows only for per-language fields: $mode$label" );
		}
		// Sub field writes follow the top-level field.
		devorba_test_request( home_url_raw( '/en/' ) );
		foreach ( $modes as $mode ) {
			update_sub_field( array( 'r_' . $mode, 1, 'title' ), 'SUB-' . $mode, 'option' );
			$shared = 'copy' === $mode || 'ignore' === $mode;
			devorba_assert_eq( get_option( ( $shared ? 'options' : 'options_en' ) . '_r_' . $mode . '_0_title' ), 'SUB-' . $mode, "update_sub_field goes where the repeater is read: $mode$label" );
			devorba_assert_eq( devorba_opt_matrix_read( $mode )[1], 'SUB-' . $mode, "update_sub_field read back on en: $mode$label" );
		}
		devorba_test_request( home_url_raw( '/' ) );
		foreach ( array( 'translate', 'copy_once' ) as $mode ) {
			devorba_assert_eq( get_option( 'options_r_' . $mode . '_0_title' ), 'RO-' . $mode, "en sub field write leaves the default row: $mode$label" );
		}
	}
}

function test_options_default_language_admin_save_writes_options_only() {
	devorba_test_langs();
	foreach ( array( 'ro', 'all' ) as $working ) {
		devorba_opt_matrix_fields();
		devorba_opt_admin( $working );
		$posted = array();
		foreach ( array( 'translate', 'copy', 'copy_once', 'ignore' ) as $mode ) {
			$posted[ 'field_devorba_o_t_' . $mode ] = $working . '-' . $mode;
			$posted[ 'field_devorba_o_r_' . $mode ] = array( 'row-0' => array( 'field_devorba_o_r_' . $mode . '_sub' => $working . '-r-' . $mode ) );
			$posted[ 'field_devorba_o_g_' . $mode ] = array( 'field_devorba_o_g_' . $mode . '_sub' => $working . '-g-' . $mode );
		}
		$_POST = array( '_acf_screen' => 'options', 'acf' => $posted );
		acf_save_post( acf_get_valid_post_id( 'options' ) );
		devorba_assert_eq( get_option( 'options_t_copy' ), $working . '-copy', "admin $working: saved to options" );
		devorba_assert_eq( get_option( 'options_r_translate_0_title' ), $working . '-r-translate', "admin $working: repeater rows on options" );
		devorba_assert_eq( get_option( 'options_g_ignore_t' ), $working . '-g-ignore', "admin $working: group on options" );
		devorba_assert_eq( devorba_opt_rows( 'options_en' ) + devorba_opt_rows( 'options_ru' ), array(), "admin $working: nothing written to another language" );
		devorba_test_reset_request();
	}
}

function test_options_admin_en_save_routes_containers_by_top_level_mode() {
	devorba_test_langs();
	devorba_opt_matrix_fields( 'translate' ); // Sub fields set to Translate follow their container anyway.
	devorba_test_request( home_url_raw( '/' ) );
	update_field( 'r_copy', array( array( 'title' => 'RO-c' ) ), 'option' );
	update_field( 'r_translate', array( array( 'title' => 'RO-t' ) ), 'option' );
	devorba_opt_admin( 'en' );
	$_POST = array(
		'_acf_screen' => 'options',
		'acf' => array(
			'field_devorba_o_r_copy'      => array( 'row-0' => array( 'field_devorba_o_r_copy_sub' => 'EN-c' ), 'row-1' => array( 'field_devorba_o_r_copy_sub' => 'EN-c2' ) ),
			'field_devorba_o_r_translate' => array( 'row-0' => array( 'field_devorba_o_r_translate_sub' => 'EN-t' ) ),
			'field_devorba_o_g_copy'      => array( 'field_devorba_o_g_copy_sub' => 'EN-g' ),
		),
	);
	acf_save_post( acf_get_valid_post_id( 'options' ) );
	devorba_assert_eq( array( get_option( 'options_r_copy' ), get_option( 'options_r_copy_1_title' ) ), array( 2, 'EN-c2' ), 'shared repeater rows saved on options' );
	devorba_assert_eq( get_option( 'options_g_copy_t' ), 'EN-g', 'shared group saved on options' );
	devorba_assert_eq( get_option( 'options_en_r_translate_0_title' ), 'EN-t', 'translated repeater saved on options_en' );
	devorba_assert_eq( get_option( 'options_r_translate_0_title' ), 'RO-t', 'default translated row untouched' );
	$en = array_keys( devorba_opt_rows( 'options_en' ) );
	devorba_assert_eq( preg_grep( '/_copy/', $en ), array(), 'no options_en rows for shared containers' );
}

function test_options_delete_on_en_keeps_shared_default() {
	devorba_test_langs();
	devorba_opt_mode_fields();
	devorba_opt_set( 'options_en', 'copyf', 'EN-stale' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( delete_field( 'copyf', 'option' ), true, 'delete_field runs' );
	devorba_assert_eq( get_option( 'options_copyf' ), 'RO-copyf', 'delete_field never deletes the shared value' );
	devorba_assert_eq( get_option( 'options_en_copyf', 'none' ), 'none', 'it removes the language row' );
	acf_get_store( 'values' )->reset();
	devorba_assert_eq( get_field( 'copyf', 'option' ), 'RO-copyf', 'the shared value is still read on en' );
	delete_field( 'copyf', 'options_en' );
	devorba_assert_eq( get_option( 'options_copyf' ), 'RO-copyf', 'explicit delete keeps the shared value' );
	// A front-end form submit with an emptied shared field writes options_en only.
	$_POST = array( 'acf' => array( 'field_devorba_o_ign' => '' ) );
	acf_save_post( 'options_en' );
	devorba_assert_eq( get_option( 'options_ign' ), 'RO-ign', 'front-end save of an empty shared field keeps the default' );
}

function test_options_shared_write_read_back_in_the_same_request() {
	devorba_test_langs();
	devorba_opt_mode_fields();
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'copyf', 'option' ), 'RO-copyf', 'shared value read (and cached) on en' );
	update_field( 'copyf', 'EN-new', 'option' );
	devorba_assert_eq( get_field( 'copyf', 'option' ), 'EN-new', 'the cached read does not outlive the redirected write' );
}

function test_options_save_hook_rewritten_read_does_not_route_front_save() {
	devorba_test_langs();
	devorba_opt_shared_with_stale_en();
	devorba_test_request( home_url_raw( '/en/' ) );
	$hook = function () {
		get_field( 'copyf', 'option' ); // A save hook reading the old value, between the save start and ACF's own save.
	};
	add_action( 'acf/save_post', $hook, 5 );
	$_POST = array( 'acf' => array( 'field_devorba_o_copyf' => 'EN-posted', 'field_devorba_o_ign' => 'EN-posted-ign' ) );
	acf_save_post( 'options_en' ); // Front-end form submit.
	remove_action( 'acf/save_post', $hook, 5 );
	devorba_assert_eq( get_option( 'options_copyf' ), 'RO-copyf', 'front-end save after a save hook read keeps the default copy value' );
	devorba_assert_eq( get_option( 'options_ign' ), 'RO-ign', 'front-end save after a save hook read keeps the default ignore value' );
	devorba_assert_eq( get_option( 'options_en_ign' ), 'EN-posted-ign', 'the front-end save went to options_en' );
}

function test_options_admin_save_redirects_only_the_options_form_fields() {
	devorba_test_langs();
	devorba_opt_mode_fields();
	devorba_opt_admin( 'en' );
	$post = wp_insert_post( array( 'post_title' => 'P', 'post_status' => 'publish' ) );
	$hook = function ( $post_id ) {
		update_field( 'ign', 'EN-by-hook', 'options_en' ); // Explicit options_en write by a hook.
	};
	add_action( 'acf/save_post', $hook, 20 );
	$_POST = array( 'acf' => array( 'field_devorba_o_tr' => 'x' ) );
	acf_save_post( $post ); // Another admin form (a post) is saved.
	devorba_assert_eq( get_option( 'options_en_ign' ), 'EN-by-hook', 'explicit write during another admin save stays on options_en' );
	devorba_assert_eq( get_option( 'options_ign' ), 'RO-ign', 'options untouched during another admin save' );
	update_option( 'options_en_ign', 'reset' );
	$_POST = array( '_acf_screen' => 'options', 'acf' => array( 'field_devorba_o_copyf' => 'EN-copy' ) );
	acf_save_post( acf_get_valid_post_id( 'options' ) ); // The en options page, without the ign field.
	remove_action( 'acf/save_post', $hook, 20 );
	devorba_assert_eq( get_option( 'options_copyf' ), 'EN-copy', 'the options form field is saved to options' );
	devorba_assert_eq( get_option( 'options_ign' ), 'RO-ign', 'a field the options form did not submit is not redirected' );
	devorba_assert_eq( get_option( 'options_en_ign' ), 'EN-by-hook', 'the hook write stays on options_en' );
}

function test_options_loop_write_follows_the_loop_after_other_reads() {
	devorba_test_langs();
	devorba_opt_repeater_fields();
	devorba_test_request( home_url_raw( '/' ) );
	update_field( 'srep', array( array( 'title' => 'A' ), array( 'title' => 'B' ) ), 'option' );
	update_field( 'trep', array( array( 'title' => 'T' ) ), 'option' );
	$post = wp_insert_post( array( 'post_title' => 'P', 'post_status' => 'publish' ) );
	devorba_test_request( home_url_raw( '/en/' ) );
	acf_get_store( 'values' )->reset();
	while ( have_rows( 'srep', 'option' ) ) {
		the_row();
		while ( have_rows( 'trep', 'option' ) ) { // A nested loop on another field.
			the_row();
		}
		get_field( 'anything', $post ); // A read for the current post inside the loop.
		update_sub_field( 'title', 'L-' . get_sub_field( 'title' ) );
	}
	devorba_assert_eq( array( get_option( 'options_srep_0_title' ), get_option( 'options_srep_1_title' ) ), array( 'L-A', 'L-B' ), 'loop writes go where the loop reads (options)' );
	devorba_assert_eq( get_option( 'options_en_srep_0_title', 'none' ), 'none', 'no options_en row' );
	// An explicit options_en loop on the same field is not routed by the earlier rewritten loop.
	devorba_opt_set( 'options_en', 'srep', 1 );
	update_option( 'options_en_srep_0_title', 'EN' );
	update_option( '_options_en_srep_0_title', 'field_devorba_o_srep_title' );
	acf_get_store( 'values' )->reset();
	while ( have_rows( 'srep', 'options_en' ) ) {
		the_row();
		update_sub_field( 'title', 'X-' . get_sub_field( 'title' ) );
	}
	devorba_assert_eq( get_option( 'options_en_srep_0_title' ), 'X-EN', 'explicit loop writes options_en' );
	devorba_assert_eq( get_option( 'options_srep_0_title' ), 'L-A', 'explicit loop leaves options' );
}

function test_options_update_field_null_through_rewrite_clears_shared_value() {
	devorba_test_langs();
	devorba_opt_mode_fields();
	devorba_test_request( home_url_raw( '/en/' ) );
	update_field( 'copyf', null, 'option' );
	devorba_assert_eq( get_option( 'options_copyf', 'none' ), 'none', 'update_field( x, null, option ) is a rewritten write: it clears the shared value' );
	acf_get_store( 'values' )->reset();
	devorba_assert_eq( get_field( 'copyf', 'option' ), null, 'read back: no value' );
	update_field( 'tr', null, 'option' );
	devorba_assert_eq( get_option( 'options_tr' ), 'RO-tr', 'a per-language field keeps the default value' );
}

function test_options_two_level_nested_sub_fields_follow_top_level_mode() {
	devorba_test_langs();
	$label = function ( string $parent, string $mode = '' ) {
		$f = array( 'key' => $parent . '_label', 'label' => 'L', 'name' => 'label', 'type' => 'text', 'parent' => $parent );
		return '' === $mode ? $f : $f + array( 'devorba_translate' => $mode );
	};
	$fields = array();
	foreach ( array( 'copy' => 'translate', 'translate' => 'copy' ) as $mode => $inner_mode ) {
		$fields[] = array(
			'key' => 'field_devorba_o_gw_' . $mode, 'label' => 'gw', 'name' => 'gw_' . $mode, 'type' => 'group', 'devorba_translate' => $mode,
			'sub_fields' => array( array( 'key' => 'field_devorba_o_gw_' . $mode . '_items', 'label' => 'i', 'name' => 'items', 'type' => 'repeater', 'parent' => 'field_devorba_o_gw_' . $mode, 'devorba_translate' => $inner_mode, 'sub_fields' => array( $label( 'field_devorba_o_gw_' . $mode . '_items', $inner_mode ) ) ) ),
		);
		$fields[] = array(
			'key' => 'field_devorba_o_rr_' . $mode, 'label' => 'rr', 'name' => 'rr_' . $mode, 'type' => 'repeater', 'devorba_translate' => $mode,
			'sub_fields' => array( array( 'key' => 'field_devorba_o_rr_' . $mode . '_inner', 'label' => 'in', 'name' => 'inner', 'type' => 'repeater', 'parent' => 'field_devorba_o_rr_' . $mode, 'devorba_translate' => $inner_mode, 'sub_fields' => array( $label( 'field_devorba_o_rr_' . $mode . '_inner', $inner_mode ) ) ) ),
		);
	}
	devorba_opt_group_fields( $fields );
	devorba_test_request( home_url_raw( '/' ) );
	foreach ( array( 'copy', 'translate' ) as $mode ) {
		update_field( 'gw_' . $mode, array( 'items' => array( array( 'label' => 'RO' ) ) ), 'option' );
		update_field( 'rr_' . $mode, array( array( 'inner' => array( array( 'label' => 'RO' ) ) ) ), 'option' );
	}
	devorba_test_request( home_url_raw( '/en/' ) );
	foreach ( array( 'copy', 'translate' ) as $mode ) {
		$target = 'copy' === $mode ? 'options' : 'options_en';
		update_field( 'gw_' . $mode, array( 'items' => array( array( 'label' => 'EN' ) ) ), 'option' );
		devorba_assert_eq( get_option( $target . '_gw_' . $mode . '_items_0_label' ), 'EN', "repeater in a group follows the group ($mode)" );
		update_field( 'rr_' . $mode, array( array( 'inner' => array( array( 'label' => 'EN' ) ) ) ), 'option' );
		update_sub_field( array( 'rr_' . $mode, 1, 'inner', 1, 'label' ), 'EN-sub', 'option' );
		devorba_assert_eq( get_option( $target . '_rr_' . $mode . '_0_inner_0_label' ), 'EN-sub', "repeater in a repeater follows the outer repeater ($mode)" );
		acf_get_store( 'values' )->reset();
		$rows = get_field( 'rr_' . $mode, 'option' );
		devorba_assert_eq( $rows[0]['inner'][0]['label'], 'EN-sub', "read back on en ($mode)" );
		$group = get_field( 'gw_' . $mode, 'option' );
		devorba_assert_eq( $group['items'][0]['label'], 'EN', "group read back on en ($mode)" );
	}
	devorba_assert_eq( get_option( 'options_rr_translate_0_inner_0_label' ), 'RO', 'translated outer repeater keeps the default rows' );
	devorba_assert_eq( get_option( 'options_en_gw_copy_items_0_label', 'none' ), 'none', 'no options_en row under a shared group' );
}

function test_options_explicit_writes_after_leaving_a_rewritten_loop_stay_explicit() {
	devorba_test_langs();
	devorba_opt_repeater_fields();
	devorba_test_request( home_url_raw( '/' ) );
	update_field( 'srep', array( array( 'title' => 'A' ), array( 'title' => 'B' ) ), 'option' );
	devorba_test_request( home_url_raw( '/en/' ) );
	acf_get_store( 'values' )->reset();
	while ( have_rows( 'srep', 'option' ) ) {
		the_row();
		break; // The loop stays in ACF's loop stack.
	}
	update_field( 'srep', array( array( 'title' => 'EN-1' ) ), 'options_en' );
	devorba_assert_eq( array( get_option( 'options_en_srep' ), get_option( 'options_en_srep_0_title' ) ), array( 1, 'EN-1' ), 'explicit repeater write: rows and count on options_en' );
	update_sub_field( array( 'srep', 1, 'title' ), 'EN-2', 'options_en' );
	devorba_assert_eq( get_option( 'options_en_srep_0_title' ), 'EN-2', 'explicit array update_sub_field writes options_en' );
	devorba_assert_eq( array( get_option( 'options_srep' ), get_option( 'options_srep_0_title' ), get_option( 'options_srep_1_title' ) ), array( 2, 'A', 'B' ), 'the shared rows on options are unchanged' );
	acf_remove_loop( 'active' );
}

function test_options_admin_programmatic_save_is_not_the_options_form() {
	devorba_test_langs();
	devorba_opt_mode_fields();
	devorba_opt_admin( 'en' );
	acf_save_post( 'options_en', array( 'field_devorba_o_copyf' => 'EN-prog' ) ); // No options page screen marker.
	devorba_assert_eq( get_option( 'options_copyf' ), 'RO-copyf', 'admin programmatic save keeps the shared default' );
	devorba_assert_eq( get_option( 'options_en_copyf' ), 'EN-prog', 'admin programmatic save writes options_en' );
	$_POST = array( '_acf_screen' => 'options' );
	acf_save_post( 'options_en', array( 'field_devorba_o_copyf' => 'EN-form' ) );
	devorba_assert_eq( get_option( 'options_copyf' ), 'EN-form', 'the options page form (screen marker) writes options' );
}

function test_options_rewritten_loop_records_are_pruned() {
	devorba_test_langs();
	devorba_opt_repeater_fields();
	devorba_test_request( home_url_raw( '/' ) );
	update_field( 'srep', array( array( 'title' => 'A' ) ), 'option' );
	devorba_test_request( home_url_raw( '/en/' ) );
	$loops = new ReflectionProperty( Options::class, 'loops' );
	$loops->setAccessible( true );
	while ( have_rows( 'srep', 'option' ) ) {
		the_row();
		devorba_assert_eq( array_keys( $loops->getValue() ), array( 'selector=srep/post_id=options_en' ), 'the rewritten loop is recorded while it runs' );
	}
	get_field( 'anything', 'options_en' ); // An explicit ID after the loop ended.
	devorba_assert_eq( $loops->getValue(), array(), 'records of ended loops are pruned' );
}

function test_options_fallback_site_setting_off() {
	devorba_test_langs();
	devorba_test_settings( array( 'acf_options_fallback' => 0 ) );
	devorba_opt_group( array( 'phone' ) );
	devorba_opt_set( 'options', 'phone', 'RO-1' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'phone', 'option' ), null, 'site setting off: an empty field stays empty (0.5.0 behaviour)' );
}

function test_options_fallback_legacy_opt_in_kept_when_site_setting_off() {
	devorba_test_langs();
	devorba_test_settings( array( 'acf_options_fallback' => 0 ) );
	devorba_opt_group( array( 'phone', 'plain' ), array( 'phone' => array( 'devorba_options_fallback' => 1 ) ) );
	devorba_opt_set( 'options', 'phone', 'RO-1' );
	devorba_opt_set( 'options', 'plain', 'RO-p' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'phone', 'option' ), 'RO-1', 'site off: a field ticked in 0.5.0 still falls back' );
	devorba_assert_eq( get_field( 'plain', 'option' ), null, 'site off: other fields stay empty' );
}

/**
 * An ACFML-style "Theme settings" group (0.9.1 pilot): a Copy group "help_section" (title, email), a
 * Copy repeater "links" (label) and a Translate text "tagline", set by their WPML preference. The
 * default language (ro) and en have values, ru has none (ACFML never saved the ru page).
 */
function devorba_opt_acfml_fixture(): void {
	devorba_test_settings( array( 'compat_wpml' => 1 ) );
	devorba_test_langs();
	devorba_opt_group_fields(
		array(
			array(
				'key'                 => 'field_devorba_o_help',
				'label'               => 'Help',
				'name'                => 'help_section',
				'type'                => 'group',
				'wpml_cf_preferences' => 1,
				'sub_fields'          => array(
					array( 'key' => 'field_devorba_o_help_title', 'label' => 'Title', 'name' => 'title', 'type' => 'text', 'parent' => 'field_devorba_o_help', 'wpml_cf_preferences' => 2 ),
					array( 'key' => 'field_devorba_o_help_email', 'label' => 'Email', 'name' => 'email', 'type' => 'email', 'parent' => 'field_devorba_o_help', 'wpml_cf_preferences' => 1 ),
				),
			),
			array(
				'key'                 => 'field_devorba_o_links',
				'label'               => 'Links',
				'name'                => 'links',
				'type'                => 'repeater',
				'wpml_cf_preferences' => 1,
				'sub_fields'          => array( array( 'key' => 'field_devorba_o_links_label', 'label' => 'Label', 'name' => 'label', 'type' => 'text', 'parent' => 'field_devorba_o_links' ) ),
			),
			array( 'key' => 'field_devorba_o_tagline', 'label' => 'Tagline', 'name' => 'tagline', 'type' => 'text', 'wpml_cf_preferences' => 2 ),
		)
	);
	$rows = array(
		'options'    => array( 'Ajutor', 'help@example.org', 'Despre', 'Slogan' ),
		'options_en' => array( 'Help', 'help-en@example.org', 'About', 'Tagline' ),
	);
	foreach ( $rows as $prefix => $v ) {
		update_option( $prefix . '_help_section', '' );
		update_option( '_' . $prefix . '_help_section', 'field_devorba_o_help' );
		update_option( $prefix . '_help_section_title', $v[0] );
		update_option( '_' . $prefix . '_help_section_title', 'field_devorba_o_help_title' );
		update_option( $prefix . '_help_section_email', $v[1] );
		update_option( '_' . $prefix . '_help_section_email', 'field_devorba_o_help_email' );
		update_option( $prefix . '_links', 1 );
		update_option( '_' . $prefix . '_links', 'field_devorba_o_links' );
		update_option( $prefix . '_links_0_label', $v[2] );
		update_option( '_' . $prefix . '_links_0_label', 'field_devorba_o_links_label' );
		devorba_opt_set( $prefix, 'tagline', $v[3] );
	}
}

/**
 * What a page shows in the current language: get_field, a have_rows loop on the group and the repeater.
 */
function devorba_opt_acfml_read(): array {
	acf_get_store( 'values' )->reset();
	$sub = array();
	while ( have_rows( 'help_section', 'option' ) ) {
		the_row();
		$sub[] = get_sub_field( 'title' ) . '|' . get_sub_field( 'email' );
	}
	$labels = array();
	while ( have_rows( 'links', 'option' ) ) {
		the_row();
		$labels[] = get_sub_field( 'label' );
	}
	ob_start();
	the_field( 'tagline', 'option' );
	$tagline = ob_get_clean();
	return array(
		'help'    => get_field( 'help_section', 'option' ),
		'email'   => get_field( 'help_section_email', 'option' ),
		'sub'     => $sub,
		'labels'  => $labels,
		'tagline' => $tagline,
	);
}

function test_options_per_language_reads_acfml_values_whatever_the_mode() {
	devorba_opt_acfml_fixture();
	devorba_test_settings( array( 'acf_options_per_language' => 1, 'acf_options_fallback' => 0 ) );
	devorba_test_request( home_url_raw( '/en/' ) );
	$en = devorba_opt_acfml_read();
	devorba_assert_eq( $en['help'], array( 'title' => 'Help', 'email' => 'help-en@example.org' ), 'en: the Copy group reads options_en_* (as ACFML)' );
	devorba_assert_eq( $en['email'], 'help-en@example.org', 'en: its Copy email sub field too (get_field by meta name)' );
	devorba_assert_eq( $en['sub'], array( 'Help|help-en@example.org' ), 'en: have_rows/get_sub_field on the group' );
	devorba_assert_eq( $en['labels'], array( 'About' ), 'en: have_rows on the Copy repeater reads the en rows' );
	devorba_assert_eq( $en['tagline'], 'Tagline', 'en: the_field of the Translate field' );
	devorba_test_request( home_url_raw( '/ru/' ) );
	$ru = devorba_opt_acfml_read();
	devorba_assert_eq( true, empty( $ru['help']['title'] ) && empty( $ru['help']['email'] ), 'ru: no options_ru values, the group is empty (WPML parity)' );
	devorba_assert_eq( true, empty( $ru['email'] ), 'ru: the email is empty' );
	devorba_assert_eq( true, array() === $ru['sub'] || array( '|' ) === $ru['sub'], 'ru: the group loop shows nothing' );
	devorba_assert_eq( $ru['labels'], array(), 'ru: the repeater has no rows' );
	devorba_assert_eq( $ru['tagline'], '', 'ru: the tagline is empty' );
	devorba_test_request( home_url_raw( '/' ) );
	$ro = devorba_opt_acfml_read();
	devorba_assert_eq( $ro['help'], array( 'title' => 'Ajutor', 'email' => 'help@example.org' ), 'ro: the default language reads options' );
	devorba_assert_eq( $ro['sub'], array( 'Ajutor|help@example.org' ), 'ro: group loop' );
	devorba_assert_eq( $ro['labels'], array( 'Despre' ), 'ro: repeater loop' );
	devorba_assert_eq( $ro['tagline'], 'Slogan', 'ro: tagline' );
}

function test_options_per_language_off_keeps_copy_shared() {
	devorba_opt_acfml_fixture();
	devorba_test_settings( array( 'acf_options_per_language' => 0, 'acf_options_fallback' => 0 ) );
	devorba_test_request( home_url_raw( '/en/' ) );
	$en = devorba_opt_acfml_read();
	devorba_assert_eq( $en['help'], array( 'title' => 'Ajutor', 'email' => 'help@example.org' ), 'setting off: the Copy group is shared (default language values)' );
	devorba_assert_eq( $en['labels'], array( 'Despre' ), 'setting off: the Copy repeater is shared' );
	devorba_assert_eq( $en['tagline'], 'Tagline', 'setting off: the Translate field is per language' );
	devorba_test_request( home_url_raw( '/ru/' ) );
	$ru = devorba_opt_acfml_read();
	devorba_assert_eq( $ru['help'], array( 'title' => 'Ajutor', 'email' => 'help@example.org' ), 'setting off: ru shows the shared group' );
	devorba_assert_eq( $ru['tagline'], '', 'setting off, fallback off: the ru tagline is empty' );
}

function test_options_per_language_with_fallback_on() {
	devorba_opt_acfml_fixture();
	devorba_test_settings( array( 'acf_options_per_language' => 1, 'acf_options_fallback' => 1 ) );
	devorba_test_request( home_url_raw( '/ru/' ) );
	$ru = devorba_opt_acfml_read();
	devorba_assert_eq( $ru['help'], array( 'title' => 'Ajutor', 'email' => 'help@example.org' ), 'per language, fallback on: ru without values shows the default language' );
	devorba_assert_eq( $ru['tagline'], 'Slogan', 'and the tagline' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_opt_acfml_read()['email'], 'help-en@example.org', 'en keeps its own values' );
}

function test_options_per_language_admin_save_writes_the_language() {
	devorba_opt_acfml_fixture();
	devorba_test_settings( array( 'acf_options_per_language' => 1, 'acf_options_fallback' => 0 ) );
	devorba_opt_admin( 'en' );
	acf_get_store( 'values' )->reset();
	$group = acf_get_value( 'options_en', acf_get_field( 'field_devorba_o_help' ) );
	devorba_assert_eq( is_array( $group ) ? array_values( $group ) : $group, array( 'Help', 'help-en@example.org' ), 'admin form in en shows the en values of a Copy group' );
	$_POST = array(
		'_acf_screen' => 'options',
		'acf'         => array(
			'field_devorba_o_help'  => array( 'field_devorba_o_help_title' => 'Help 2', 'field_devorba_o_help_email' => 'new-en@example.org' ),
			'field_devorba_o_links' => array( 'row-0' => array( 'field_devorba_o_links_label' => 'About 2' ) ),
		),
	);
	acf_save_post( acf_get_valid_post_id( 'options' ) );
	devorba_assert_eq( get_option( 'options_en_help_section_email' ), 'new-en@example.org', 'en admin save of a Copy group writes options_en_*' );
	devorba_assert_eq( get_option( 'options_en_links_0_label' ), 'About 2', 'and of a Copy repeater' );
	devorba_assert_eq( get_option( 'options_help_section_email' ), 'help@example.org', 'the default language is untouched' );
	devorba_assert_eq( get_option( 'options_links_0_label' ), 'Despre', 'its rows too' );
	update_field( 'tagline', 'via-api', 'option' );
	devorba_assert_eq( get_option( 'options_en_tagline' ), 'via-api', 'update_field through the rewrite writes the language' );
	update_field( 'help_section', array( 'email' => 'api@example.org' ), 'option' );
	devorba_assert_eq( get_option( 'options_en_help_section_email' ), 'api@example.org', 'a Copy field through the rewrite writes the language' );
	devorba_assert_eq( get_option( 'options_help_section_email' ), 'help@example.org', 'not options' );
}

function test_options_per_language_notice() {
	devorba_test_langs();
	acf_add_options_page( array( 'page_title' => 'Opt', 'menu_slug' => 'devorba-opt' ) );
	devorba_opt_admin( 'en' );
	$_GET['page'] = 'devorba-opt';
	ob_start();
	Options::notice();
	devorba_assert_eq( true, false !== strpos( (string) ob_get_clean(), 'shared by all languages' ), 'setting off: Copy fields are said to be shared' );
	devorba_test_settings( array( 'acf_options_per_language' => 1 ) );
	ob_start();
	Options::notice();
	$html = (string) ob_get_clean();
	devorba_assert_eq( false, strpos( $html, 'shared by all languages' ), 'setting on: not said' );
	devorba_assert_eq( true, false !== strpos( $html, 'own value in each language' ), 'setting on: every field has its own value' );
}

/**
 * 0.9.4 (a pilot migration): ACFML 5.4 shows the default language's value of a text option field
 * set to Translate that was never saved in the language, and of nothing else.
 */
function test_options_text_fallback_as_acfml() {
	devorba_opt_acfml_fixture();
	devorba_test_settings( array( 'acf_options_per_language' => 1, 'acf_options_fallback' => 0, 'acf_options_fallback_text' => 1 ) );
	devorba_test_request( home_url_raw( '/ru/' ) );
	$ru = devorba_opt_acfml_read();
	devorba_assert_eq( $ru['tagline'], 'Slogan', 'ru: the Translate text field, never saved, shows the ro value' );
	devorba_assert( empty( $ru['help']['title'] ) && empty( $ru['email'] ), 'ru: the Copy group stays empty' );
	devorba_assert_eq( $ru['labels'], array(), 'ru: the repeater stays empty' );
	devorba_opt_set( 'options_ru', 'tagline', '' );
	devorba_assert_eq( devorba_opt_acfml_read()['tagline'], '', 'ru: a field saved empty stays empty' );
	devorba_test_request( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_opt_acfml_read()['tagline'], 'Tagline', 'en: its own value' );
}
