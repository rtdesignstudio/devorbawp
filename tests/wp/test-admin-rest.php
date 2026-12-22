<?php
/**
 * REST API of the new admin (devorba/v1): settings per section, statistics, strings (sources,
 * list, update, delete), the scan and .po tools, and the strings capability.
 */

use DeVorba\Admin\App;
use DeVorba\Admin\Rest;
use DeVorba\Admin\SettingsCatalog;
use DeVorba\Admin\Stats;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Import\Engine;
use DeVorba\Strings\Scanner;
use DeVorba\Strings\Store;

require_once __DIR__ . '/test-admin.php';
require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

/**
 * Dispatch a REST request to devorba/v1$route. GET: query params; other methods: a JSON body.
 */
function devorba_ar_rest( string $method, string $route, array $params = array() ): \WP_REST_Response {
	$request = new \WP_REST_Request( $method, '/' . Rest::NS . $route );
	if ( 'GET' === $method ) {
		$request->set_query_params( $params );
	} else {
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $params ) );
	}
	return rest_do_request( $request );
}

/**
 * Dispatch a GET built from a full URL path with its query string (values URL-encoded as a
 * browser sends them).
 */
function devorba_ar_get_url( string $path_and_query ): \WP_REST_Response {
	$parts   = explode( '?', $path_and_query, 2 );
	$request = new \WP_REST_Request( 'GET', '/' . Rest::NS . $parts[0] );
	if ( isset( $parts[1] ) ) {
		parse_str( $parts[1], $query );
		$request->set_query_params( $query );
	}
	return rest_do_request( $request );
}

function devorba_ar_code( \WP_REST_Response $response ): string {
	$data = $response->get_data();
	return $response->is_error() && is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
}

function devorba_ar_string( string $text, string $domain = 'default', string $context = '' ): int {
	return Store::register( $domain, md5( $text ), $text, $context );
}

/**
 * A settings state that uses every section, including values only an import from WPML sets.
 */
function devorba_ar_rich_settings(): void {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	$s                                       = Settings::get();
	$s['url']['prefix_default']              = 1;
	$s['hidden_languages']                   = array( 'ru' );
	$s['language_names']                     = array(
		'en' => 'English (UK)',
		'ru' => 'Русский язык',
		'de' => 'Deutsch (inactive)',
	);
	$s['language_display_names']             = array(
		'ro' => array(
			'en' => 'Engleză',
			'ru' => 'Rusă',
		),
		'en' => array( 'ro' => 'Romanian' ),
	);
	$s['post_types']['page']                 = 0;
	$s['taxonomies']['post_tag']             = 0;
	$s['slugs']['taxonomy']['category']      = array(
		'en' => 'topics',
		'ru' => 'темы',
	);
	$s['slugs']['post_type']['zz_gone_type'] = array( 'en' => 'gone' );
	$s['fields']                             = array(
		'price'  => 'copy',
		'note'   => 'copy_once',
		'zz_*'   => 'translate',
		'skip_x' => 'ignore',
	);
	$s['sync']['date']                       = 0;
	$s['sync']['delete']                     = 1;
	$s['media_duplicate']                    = 0;
	$s['compat_switcher_template']           = 'dropdown_click';
	$s['compat_switcher_names']              = 'both';
	$s['compat_switcher_current']            = 0;
	$s['compat_switcher_flags']              = 1;
	$s['compat_skip_missing']                = 0;
	$s['switcher_layout']                    = 'dropdown';
	$s['switcher_dropdown_open']             = 'hover';
	$s['switcher_flags']                     = 0;
	$s['switcher_names']                     = 'current';
	$s['switcher_current']                   = 0;
	$s['switcher_skip_missing']              = 1;
	$s['hreflang']                           = 0;
	$s['untranslated']                       = 'redirect';
	$s['adjust_ids']                         = 1;
	$s['compat_wpml']                        = 0;
	$s['strings_autoregister']               = 1;
	$s['strings_autoregister_domains']       = array( 'my-theme', 'Other_Dom' );
	$s['widget_languages']                   = array( 'text-2' => array( 'en' ) );
	Settings::update( $s );
}

/**
 * The part of $settings a section owns, by its schema paths ('sync.delete' => [ sync => [ delete ] ]).
 */
function devorba_ar_section_payload( array $settings, array $paths ): array {
	$out = array();
	foreach ( $paths as $path ) {
		$keys = explode( '.', $path );
		if ( 1 === count( $keys ) ) {
			$out[ $keys[0] ] = $settings[ $keys[0] ];
		} else {
			$out[ $keys[0] ][ $keys[1] ] = $settings[ $keys[0] ][ $keys[1] ];
		}
	}
	return $out;
}

function test_settings_roundtrip_every_section_keeps_values() {
	devorba_ar_rich_settings();
	devorba_admin_user( 'administrator' );
	$before = Settings::get();

	$r = devorba_ar_rest( 'GET', '/settings' );
	devorba_assert_eq( $r->get_status(), 200, 'GET /settings' );
	$data = $r->get_data();
	devorba_assert_eq( $data['settings'] ?? null, $before, 'GET returns Settings::get()' );
	devorba_assert_eq( array_keys( $data['schema'] ?? array() ), array( 'languages', 'content', 'fields', 'sync', 'integrations', 'switcher', 'advanced' ), 'one schema entry per section' );
	foreach ( array( 'languages', 'postTypes', 'taxonomies', 'fields' ) as $key ) {
		devorba_assert( isset( $data['catalog'][ $key ] ), 'catalog has ' . $key );
	}
	devorba_assert_eq( count( $data['catalog']['languages'] ), count( \DeVorba\Core\Languages::known() ), 'catalog lists every known language' );
	devorba_assert( in_array( 'page', array_column( $data['catalog']['postTypes'], 'name' ), true ), 'catalog lists the public post types' );
	devorba_assert( in_array( 'price', array_column( $data['catalog']['fields']['keys'], 'key' ), true ), 'catalog lists the configured field keys' );

	// Every top-level key of the settings belongs to one section, except the widget languages
	// (kept in each widget's form), the URL mode (one value only) and the ACF text rule (set by the
	// WPML import only).
	$owned = array();
	foreach ( $data['schema'] as $paths ) {
		foreach ( $paths as $path ) {
			$owned[ explode( '.', $path )[0] ] = true;
		}
	}
	devorba_assert_eq( array_values( array_diff( array_keys( $before ), array_keys( $owned ) ) ), array( 'acf_options_fallback_text', 'widget_languages' ), 'every setting but these two is in a section' );

	foreach ( $data['schema'] as $section => $paths ) {
		$payload = devorba_ar_section_payload( $data['settings'], $paths );
		$r       = devorba_ar_rest( 'POST', '/settings/' . $section, $payload );
		devorba_assert_eq( $r->get_status(), 200, "POST /settings/{$section} succeeds" );
		devorba_assert_eq( Settings::get(), $before, "POST /settings/{$section} with the values from GET loses nothing" );
		devorba_assert_eq( $r->get_data()['settings'] ?? null, $before, "POST /settings/{$section} returns the new settings" );
	}

	// A change goes through, only in its section.
	$r = devorba_ar_rest( 'POST', '/settings/advanced', array( 'hreflang' => true, 'sync' => array( 'delete' => false ), 'compat_switcher_names' => 'none' ) );
	devorba_assert_eq( $r->get_status(), 200, 'advanced change' );
	devorba_assert_eq( Settings::get()['hreflang'], 1, 'hreflang saved' );
	devorba_assert_eq( Settings::get()['sync']['delete'], 0, 'sync.delete belongs to advanced' );
	devorba_assert_eq( Settings::get()['compat_switcher_names'], 'both', 'a key of another section is ignored' );
	$r = devorba_ar_rest( 'POST', '/settings/sync', array( 'sync' => array( 'date' => true ) ) );
	devorba_assert_eq( Settings::get()['sync']['date'], 1, 'sync flag saved' );
	devorba_assert_eq( Settings::get()['sync']['delete'], 0, 'absent flags keep their value' );
	$r = devorba_ar_rest( 'POST', '/settings/advanced', array( 'strings_autoregister_domains' => "a-dom, b_dom\nc" ) );
	devorba_assert_eq( Settings::get()['strings_autoregister_domains'], array( 'a-dom', 'b_dom', 'c' ), 'domains as text are split like the old screen' );
	$r = devorba_ar_rest( 'POST', '/settings/fields', array( 'fields' => array( 'price' => '', 'new_key' => 'translate', '_edit_lock' => 'copy' ) ) );
	$fields = Settings::get()['fields'];
	devorba_assert( ! isset( $fields['price'] ) && 'translate' === ( $fields['new_key'] ?? '' ) && 'copy_once' === ( $fields['note'] ?? '' ), 'fields: empty removes, a mode sets, others are kept' );
	devorba_assert( ! isset( $fields['_edit_lock'] ), 'internal keys are never set' );
	$names = Settings::get()['language_names'];
	$r     = devorba_ar_rest( 'POST', '/settings/languages', array( 'languages' => array( 'ro', 'ru', 'en' ), 'language_names' => array( 'en' => 'English (UK)' ) ) );
	devorba_assert_eq( Settings::get()['languages'], array( 'ro', 'ru', 'en' ), 'languages reordered' );
	devorba_assert_eq( Settings::get()['language_names'], array_merge( $names, array( 'en' => 'English (UK)' ) ), 'language_names is merged: the name sent is set, the others are kept' );
}

/**
 * The field catalog says where each key's mode comes from: a setting made here (exact or a
 * pattern), the ACF field, the XML configuration, or the default; and what the key has without
 * any setting (what "Inherit" falls back to).
 */
function test_fields_catalog_reports_source() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	$xml  = '<wpml-config><custom-fields><custom-field action="translate">fc_cfg</custom-field><custom-field action="copy">fc_both</custom-field></custom-fields></wpml-config>';
	$path = wp_tempnam( 'devorba-config.xml' );
	file_put_contents( $path, $xml );
	$files = static function () use ( $path ) {
		return array( $path );
	};
	add_filter( 'devorba/config_files', $files );
	\DeVorba\Config\Reader::flush();
	acf_add_local_field_group(
		array(
			'key'      => 'group_devorba_fc',
			'title'    => 'FC',
			'fields'   => array(
				array( 'key' => 'field_devorba_fc_acf', 'label' => 'A', 'name' => 'fc_acf', 'type' => 'text', 'devorba_translate' => 'ignore' ),
				array( 'key' => 'field_devorba_fc_both', 'label' => 'B', 'name' => 'fc_both', 'type' => 'text', 'devorba_translate' => 'translate' ),
				array( 'key' => 'field_devorba_fc_plain', 'label' => 'P', 'name' => 'fc_plain', 'type' => 'text' ),
			),
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	\DeVorba\Integrations\Acf\Fields::flush();
	$post = devorba_test_post( array(), 'ro' );
	foreach ( array( 'fc_acf', 'fc_both', 'fc_plain', 'fc_set', 'fc_cfg', 'fc_none', 'fc_pat_a' ) as $key ) {
		update_post_meta( $post, $key, 'value' );
	}
	foreach ( array( 'fc_acf', 'fc_both', 'fc_plain' ) as $key ) {
		update_post_meta( $post, '_' . $key, 'field_devorba_' . $key );
	}
	devorba_test_settings(
		array(
			'fields' => array(
				'fc_set'  => 'copy',
				'fc_both' => 'ignore',
				'fc_pat*' => 'translate',
			),
		)
	);
	delete_transient( SettingsCatalog::KEYS_TRANSIENT );

	$keys = array();
	foreach ( devorba_ar_rest( 'GET', '/settings' )->get_data()['catalog']['fields']['keys'] as $entry ) {
		$keys[ $entry['key'] ] = $entry;
	}
	$expect = array(
		// key => source, mode, baseSource, baseMode.
		'fc_acf'   => array( 'acf', 'ignore', 'acf', 'ignore' ),
		'fc_both'  => array( 'setting', 'ignore', 'acf', 'translate' ),
		'fc_plain' => array( 'default', 'copy_once', 'default', 'copy_once' ),
		'fc_set'   => array( 'setting', 'copy', 'default', 'copy_once' ),
		'fc_cfg'   => array( 'config', 'translate', 'config', 'translate' ),
		'fc_none'  => array( 'default', 'copy_once', 'default', 'copy_once' ),
		'fc_pat_a' => array( 'setting', 'translate', 'default', 'copy_once' ),
		'fc_pat*'  => array( 'setting', 'translate', 'default', 'copy_once' ),
	);
	foreach ( $expect as $key => $want ) {
		devorba_assert( isset( $keys[ $key ] ), "catalog lists {$key}" );
		$entry = isset( $keys[ $key ] ) ? $keys[ $key ] : array();
		devorba_assert_eq(
			array( $entry['source'] ?? null, $entry['mode'] ?? null, $entry['baseSource'] ?? null, $entry['baseMode'] ?? null ),
			$want,
			"source and mode of {$key}"
		);
	}
	devorba_assert( ! isset( $keys['_fc_acf'] ), 'ACF reference keys are not listed' );
	// The mode shown is the one the site uses for the key on a post.
	devorba_assert_eq( \DeVorba\Core\FieldModes::mode( 'fc_acf', $post ), 'ignore', 'ACF mode used on the post' );
	devorba_assert_eq( \DeVorba\Core\FieldModes::mode( 'fc_both', $post ), 'ignore', 'the setting wins over ACF on the post' );

	remove_filter( 'devorba/config_files', $files );
	\DeVorba\Config\Reader::flush();
	wp_delete_file( $path );
}

function test_switcher_rare_values_roundtrip() {
	devorba_ar_rich_settings();
	devorba_admin_user( 'administrator' );
	$paths = devorba_ar_rest( 'GET', '/settings' )->get_data()['schema']['switcher'];
	devorba_assert_eq( $paths, array( 'switcher_layout', 'switcher_dropdown_open', 'switcher_flags', 'switcher_names', 'switcher_current', 'switcher_skip_missing', 'compat_switcher_template', 'compat_switcher_current', 'compat_switcher_names', 'compat_switcher_flags', 'compat_skip_missing' ), 'switcher keys: the DeVorbaWP switcher, then the WPML-compatible one' );
	foreach ( array( array( 'dropdown_click', 'both' ), array( '', 'none' ), array( 'list_vertical', 'current' ) ) as $pair ) {
		devorba_test_settings( array( 'compat_switcher_template' => $pair[0], 'compat_switcher_names' => $pair[1] ) );
		$before  = Settings::get();
		$payload = devorba_ar_section_payload( devorba_ar_rest( 'GET', '/settings' )->get_data()['settings'], $paths );
		$r       = devorba_ar_rest( 'POST', '/settings/switcher', $payload );
		devorba_assert_eq( $r->get_status(), 200, 'switcher saved: ' . $pair[0] . '/' . $pair[1] );
		devorba_assert_eq( Settings::get(), $before, 'switcher values survive: template "' . $pair[0] . '", names ' . $pair[1] );
	}
	$r = devorba_ar_rest( 'POST', '/settings/switcher', array( 'compat_switcher_template' => 'carousel' ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_invalid_value', 'an unknown template is refused' );
	devorba_assert_eq( $r->get_status(), 400, 'with 400' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'POST', '/settings/switcher', array( 'compat_switcher_names' => 'flags' ) ) ), 'devorba_invalid_value', 'unknown names refused' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'POST', '/settings/switcher', array( 'switcher_layout' => 'carousel' ) ) ), 'devorba_invalid_value', 'unknown layout refused' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'POST', '/settings/switcher', array( 'switcher_dropdown_open' => 'focus' ) ) ), 'devorba_invalid_value', 'unknown opening refused' );
	devorba_assert_eq( devorba_ar_rest( 'POST', '/settings/switcher', array( 'switcher_dropdown_open' => 'hover' ) )->get_status(), 200, 'hover saved' );
	devorba_assert_eq( Settings::get()['switcher_dropdown_open'], 'hover', 'hover stored' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'POST', '/settings/switcher', array( 'switcher_names' => 'none' ) ) ), 'devorba_invalid_value', 'flags-only names refused for the DeVorbaWP switcher' );
	devorba_assert_eq( Settings::get()['compat_switcher_template'], 'list_vertical', 'nothing saved by refused requests' );
	$r = devorba_ar_rest( 'POST', '/settings/switcher', array( 'switcher_layout' => 'dropdown', 'switcher_flags' => false, 'switcher_names' => 'both', 'switcher_current' => 0, 'switcher_skip_missing' => true ) );
	devorba_assert_eq( $r->get_status(), 200, 'appearance saved' );
	$s = Settings::get();
	devorba_assert_eq( array( $s['switcher_layout'], $s['switcher_flags'], $s['switcher_names'], $s['switcher_current'], $s['switcher_skip_missing'] ), array( 'dropdown', 0, 'both', 0, 1 ), 'appearance stored' );
	devorba_assert_eq( $s['compat_switcher_template'], 'list_vertical', 'compat settings untouched' );
}

function test_settings_section_errors() {
	devorba_ar_rich_settings();
	devorba_admin_user( 'administrator' );
	$r = devorba_ar_rest( 'POST', '/settings/widgets', array() );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_invalid_section', 'unknown section' );
	devorba_assert_eq( $r->get_status(), 404, 'with 404' );
	$r = devorba_ar_rest( 'POST', '/settings/languages', array( 'languages' => array( 'xx' ) ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_no_language', 'no valid language' );
	$r = devorba_ar_rest( 'POST', '/settings/languages', array( 'default_language' => 'en' ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_confirm_default', 'changing the default needs a confirmation' );
	devorba_assert_eq( $r->get_status(), 409, 'with 409' );
	devorba_assert_eq( Settings::get()['default_language'], 'ro', 'not changed' );
	$r = devorba_ar_rest( 'POST', '/settings/languages', array( 'default_language' => 'en', 'confirm_default' => true ) );
	devorba_assert_eq( $r->get_status(), 200, 'confirmed' );
	devorba_assert_eq( Settings::get()['default_language'], 'en', 'default changed' );
	devorba_test_settings( array( 'default_language' => 'ro' ) );
	$r = devorba_ar_rest( 'POST', '/settings/content', array( 'slugs' => array( 'taxonomy' => array( 'category' => array( 'en' => 'same' ), 'post_format' => array( 'en' => 'same' ) ) ) ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_slug_duplicate', 'duplicate slugs refused' );
	$r = devorba_ar_rest( 'POST', '/settings/content', array( 'slugs' => array( 'taxonomy' => array( 'category' => array( 'en' => 'Teme Noi', 'ru' => 'темы' ) ) ) ) );
	devorba_assert_eq( Settings::get()['slugs']['taxonomy']['category'], array( 'en' => 'teme-noi', 'ru' => 'темы' ), 'a new slug is sanitized, an unchanged one is kept as stored' );
	$r = devorba_ar_rest( 'POST', '/settings/content', array( 'post_types' => array( 'post' => 1 ), 'taxonomies' => array( 'category' => 1, 'post_tag' => 0 ) ) );
	devorba_assert( ! isset( Settings::get()['post_types']['page'] ), 'a public type absent from post_types follows the config again' );
	devorba_assert_eq( Settings::get()['post_types']['wp_block'] ?? null, 1, 'non-public types are kept' );
}

function test_strings_capability_meta_cap() {
	devorba_admin_user( 'editor' );
	devorba_assert( current_user_can( Rest::STRINGS_CAP ), 'editors can translate strings' );
	devorba_assert( App::config()['canTranslate'], 'App config: canTranslate' );
	devorba_assert( ! App::config()['canManage'], 'App config: an editor cannot manage' );
	devorba_admin_user( 'author' );
	devorba_assert( ! current_user_can( Rest::STRINGS_CAP ), 'authors cannot' );
	$filter = static function () {
		return 'edit_posts';
	};
	add_filter( 'devorba/strings_capability', $filter );
	devorba_assert( current_user_can( Rest::STRINGS_CAP ), 'the filter grants it to authors' );
	remove_filter( 'devorba/strings_capability', $filter );
	$filter = static function () {
		return 'manage_options';
	};
	add_filter( 'devorba/strings_capability', $filter );
	devorba_admin_user( 'editor' );
	devorba_assert( ! current_user_can( Rest::STRINGS_CAP ), 'or takes it from editors' );
	remove_filter( 'devorba/strings_capability', $filter );
	$filter = static function () {
		return '';
	};
	add_filter( 'devorba/strings_capability', $filter );
	devorba_admin_user( 'administrator' );
	devorba_assert( ! current_user_can( Rest::STRINGS_CAP ), 'an empty filter value allows nobody' );
	remove_filter( 'devorba/strings_capability', $filter );
}

/**
 * Every route of the new admin: [ method, route, capability kind ].
 */
function devorba_ar_routes( int $id ): array {
	return array(
		array( 'GET', '/settings', 'manage' ),
		array( 'POST', '/settings/advanced', 'manage' ),
		array( 'GET', '/stats', 'manage' ),
		array( 'GET', '/strings/sources', 'translate' ),
		array( 'GET', '/strings', 'translate' ),
		array( 'POST', '/strings/' . $id, 'translate' ),
		array( 'DELETE', '/strings', 'manage' ),
		array( 'POST', '/strings/delete', 'manage' ),
		array( 'POST', '/strings/scan', 'manage' ),
		array( 'GET', '/strings/po', 'manage' ),
		array( 'POST', '/strings/po', 'manage' ),
	);
}

function test_editor_can_translate_but_not_manage() {
	devorba_test_langs();
	$id = devorba_ar_string( 'Zzar editor text' );
	devorba_admin_user( 'editor' );
	$params = array(
		'translations' => array( 'en' => 'Editor text' ),
		'ids'          => array( $id ),
		'source'       => 'wordpress:core',
		'domain'       => 'default',
		'lang'         => 'en',
		'hreflang'     => false,
	);
	foreach ( devorba_ar_routes( $id ) as $route ) {
		$r = devorba_ar_rest( $route[0], $route[1], $params );
		if ( 'translate' === $route[2] ) {
			devorba_assert_eq( $r->get_status(), 200, "an editor may {$route[0]} {$route[1]}" );
		} else {
			devorba_assert_eq( $r->get_status(), 403, "an editor is refused {$route[0]} {$route[1]}" );
		}
	}
	devorba_assert_eq( Store::translations_of( array( $id ) )[ $id ]['en'] ?? null, 'Editor text', 'the editor translated the string' );
	devorba_assert( null !== Store::find( 'default', md5( 'Zzar editor text' ) ), 'the editor could not delete it' );
	devorba_assert_eq( Settings::get()['hreflang'], 1, 'nor change settings' );

	devorba_admin_user( 'author' );
	foreach ( devorba_ar_routes( $id ) as $route ) {
		devorba_assert_eq( devorba_ar_rest( $route[0], $route[1], $params )->get_status(), 403, "an author is refused {$route[0]} {$route[1]}" );
	}
}

/**
 * A pilot migration: POST /strings/scan without source, as an editor, answered 400 (the parameters
 * were validated before the permission). Every route refuses first, whatever is sent.
 */
function test_permission_is_checked_before_the_parameters() {
	devorba_test_langs();
	$id = devorba_ar_string( 'Zzar params text' );
	devorba_admin_user( 'editor' );
	foreach ( devorba_ar_routes( $id ) as $route ) {
		if ( 'manage' === $route[2] ) {
			devorba_assert_eq( devorba_ar_rest( $route[0], $route[1] )->get_status(), 403, "an editor is refused {$route[0]} {$route[1]} without parameters" );
		}
	}
	devorba_admin_user( 'administrator' );
	$r = devorba_ar_rest( 'POST', '/strings/scan' );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_invalid_source', 'an administrator without source gets the source error' );
}

function test_rest_requires_nonce_and_login() {
	devorba_test_langs();
	$id     = devorba_ar_string( 'Zzar login text' );
	$routes = rest_get_server()->get_routes();
	foreach ( devorba_ar_routes( $id ) as $route ) {
		$pattern = preg_replace( '#/\d+$#', '/(?P<id>\d+)', $route[1] );
		$pattern = '/settings/advanced' === $route[1] ? '/settings/(?P<section>[a-z_]+)' : $pattern;
		devorba_assert( isset( $routes[ '/' . Rest::NS . $pattern ] ), 'route registered: ' . $pattern );
		foreach ( (array) ( $routes[ '/' . Rest::NS . $pattern ] ?? array() ) as $handler ) {
			devorba_assert( isset( $handler['permission_callback'] ) && is_callable( $handler['permission_callback'] ), 'permission_callback on ' . $pattern );
		}
	}
	wp_set_current_user( 0 );
	$params = array(
		'translations' => array( 'en' => 'Logged out' ),
		'ids'          => array( $id ),
		'source'       => 'wordpress:core',
		'domain'       => 'default',
		'lang'         => 'en',
	);
	foreach ( devorba_ar_routes( $id ) as $route ) {
		$r = devorba_ar_rest( $route[0], $route[1], $params );
		devorba_assert_eq( $r->get_status(), 401, "logged out is refused {$route[0]} {$route[1]}" );
		devorba_assert_eq( devorba_ar_code( $r ), 'rest_forbidden', "no data, only the error: {$route[0]} {$route[1]}" );
	}
	devorba_assert( ! isset( Store::translations_of( array( $id ) )[ $id ] ), 'nothing written by logged-out requests' );

	// Cookie authentication: without the wp_rest nonce the request runs as logged out.
	$admin = devorba_admin_user( 'administrator' );
	global $wp_rest_auth_cookie;
	$saved_cookie = $wp_rest_auth_cookie;
	$saved_server = $_SERVER;
	$saved_req    = $_REQUEST;
	$wp_rest_auth_cookie = true;
	try {
		unset( $_SERVER['HTTP_X_WP_NONCE'] );
		$_REQUEST = array();
		devorba_assert_eq( rest_get_server()->check_authentication(), true, 'no nonce: cookie authentication drops the user' );
		devorba_assert_eq( devorba_ar_rest( 'GET', '/strings' )->get_status(), 401, 'no nonce: strings refused' );
		devorba_assert_eq( devorba_ar_rest( 'GET', '/settings' )->get_status(), 401, 'no nonce: settings refused' );
		wp_set_current_user( $admin );
		$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
		devorba_assert_eq( @rest_get_server()->check_authentication(), true, 'a valid nonce authenticates' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		devorba_assert_eq( devorba_ar_rest( 'GET', '/strings' )->get_status(), 200, 'with the nonce: allowed' );
	} finally {
		$wp_rest_auth_cookie = $saved_cookie;
		$_SERVER             = $saved_server;
		$_REQUEST            = $saved_req;
	}
}

function test_strings_filters_and_pagination() {
	devorba_test_langs();
	devorba_admin_user( 'editor' );
	$a = devorba_ar_string( 'Zzar alpha' );
	$b = devorba_ar_string( 'Zzar beta', 'default', 'menu' );
	$c = devorba_ar_string( 'Zzar gamma' );
	$d = devorba_ar_string( 'Zzar delta' );
	$e = devorba_ar_string( 'Zzar plugin', 'contact-form-7' );
	Store::set_translation( $a, 'en', 'Alpha EN' );
	Store::set_translation( $b, 'ru', 'Бета' );
	Store::replace_locations( array( 'default' ), array( $b => array( array( 'header.php', 42 ), array( 'footer.php', 7 ) ) ) );

	$r = devorba_ar_get_url( '/strings?source=wordpress%3Acore&status=untranslated&lang=en&search=Zzar' );
	devorba_assert_eq( $r->get_status(), 200, 'list' );
	$data = $r->get_data();
	devorba_assert_eq( array_column( $data['items'], 'id' ), array( $b, $c, $d ), 'only the untranslated core strings, in order' );
	devorba_assert_eq( $data['total'], 3, 'total' );
	$item = $data['items'][0];
	devorba_assert_eq( array_keys( $item ), array( 'id', 'domain', 'context', 'value', 'locations', 'adminOnly', 'where', 'translations', 'own', 'format', 'originalLang', 'place' ), 'item shape' );
	devorba_assert_eq( array( $item['originalLang'], $item['place'] ), array( 'ro', '' ), 'the original language is the string\'s, no place' );
	devorba_assert_eq( array( $item['domain'], $item['context'], $item['value'] ), array( 'default', 'menu', 'Zzar beta' ), 'item fields' );
	devorba_assert_eq( $item['locations'], array( 'header.php:42', 'footer.php:7' ), 'locations as file:line' );
	devorba_assert_eq( $item['translations'], array( 'ru' => 'Бета' ), 'translations by language' );
	devorba_assert( is_object( $data['items'][1]['translations'] ) || array() === $data['items'][1]['translations'], 'no translations' );

	$data = devorba_ar_get_url( '/strings?source=wordpress%3Acore&status=untranslated&lang=en&search=Zzar&per_page=2&page=2' )->get_data();
	devorba_assert_eq( array_column( $data['items'], 'id' ), array( $d ), 'second page' );
	devorba_assert_eq( $data['total'], 3, 'total on every page' );
	$data = devorba_ar_get_url( '/strings?source=wordpress%3Acore&status=translated&lang=en&search=Zzar' )->get_data();
	devorba_assert_eq( array_column( $data['items'], 'id' ), array( $a ), 'translated' );
	$data = devorba_ar_get_url( '/strings?search=Zzar&per_page=100' )->get_data();
	devorba_assert_eq( $data['total'], 5, 'no source: every source' );
	$data = devorba_ar_get_url( '/strings?source=plugin%3Acontact-form-7%2Fwp-contact-form-7.php&search=Zzar' )->get_data();
	devorba_assert_eq( array_column( $data['items'], 'id' ), array( $e ), 'a plugin source id with ":" and "/" URL-encoded' );
	$data = devorba_ar_get_url( '/strings?search=' . rawurlencode( 'Бета' ) )->get_data();
	devorba_assert_eq( array_column( $data['items'], 'id' ), array( $b ), 'search in translations' );

	update_option( Scanner::LAST_SCAN_OPTION, array( 'time' => time(), 'source' => 'theme:x', 'new' => array( $c, $e ) ), false );
	$data = devorba_ar_get_url( '/strings?new=1' )->get_data();
	devorba_assert_eq( array_column( $data['items'], 'id' ), array( $e, $c ), 'new=1: the strings of the last scan (by domain, then id)' );

	foreach ( array( 'source=nope', 'source=plugin%3A..%2F..%2Fwp-config.php', 'source=other%3Anever-registered', 'source=' . rawurlencode( str_repeat( 'x', 300 ) ) ) as $bad ) {
		$r = devorba_ar_get_url( '/strings?' . $bad );
		devorba_assert_eq( devorba_ar_code( $r ), 'devorba_invalid_source', 'unknown source refused: ' . $bad );
		devorba_assert_eq( $r->get_status(), 400, 'with 400: ' . $bad );
	}
	devorba_assert_eq( devorba_ar_code( devorba_ar_get_url( '/strings?status=untranslated&lang=de' ) ), 'devorba_invalid_lang', 'an inactive language is refused' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_get_url( '/strings?per_page=101' ) ), 'rest_invalid_param', 'per_page at most 100' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_get_url( '/strings?status=maybe' ) ), 'rest_invalid_param', 'status enum' );
}

/**
 * after=ID: the strings that come after ID in the list order (domain, then id), for "Next
 * untranslated" in one request; at=ID: the page of the filter that holds ID, with its number.
 */
function test_strings_after_and_at() {
	devorba_test_langs();
	devorba_admin_user( 'editor' );
	$p1 = devorba_ar_string( 'Zzaf plugin one', 'contact-form-7' );
	$p2 = devorba_ar_string( 'Zzaf plugin two', 'contact-form-7' );
	$c1 = devorba_ar_string( 'Zzaf core one' );
	$c2 = devorba_ar_string( 'Zzaf core two' );
	$c3 = devorba_ar_string( 'Zzaf core three' );
	Store::set_translation( $p2, 'en', 'Two' );
	Store::set_translation( $c1, 'en', 'One' );

	// Order: contact-form-7 (p1, p2), then default (c1, c2, c3).
	$data = devorba_ar_get_url( "/strings?search=Zzaf&status=untranslated&lang=en&after={$p1}&per_page=1" )->get_data();
	devorba_assert_eq( array_column( $data['items'], 'id' ), array( $c2 ), 'the next untranslated after p1 is in the next domain' );
	$data = devorba_ar_get_url( "/strings?search=Zzaf&status=untranslated&lang=en&after={$c2}" )->get_data();
	devorba_assert_eq( array_column( $data['items'], 'id' ), array( $c3 ), 'after an id in the same domain' );
	devorba_assert_eq( $data['total'], 1, 'total counts what comes after' );
	$data = devorba_ar_get_url( "/strings?search=Zzaf&status=untranslated&lang=en&after={$c3}" )->get_data();
	devorba_assert_eq( $data['items'], array(), 'nothing after the last one' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_get_url( '/strings?after=0' ) ), 'rest_invalid_param', 'after is a positive id' );

	// The page holding c2 among all the strings, 2 per page: p1 p2 | c1 c2 | c3.
	$data = devorba_ar_get_url( "/strings?search=Zzaf&per_page=2&at={$c2}" )->get_data();
	devorba_assert_eq( $data['page'], 2, 'page of the string' );
	devorba_assert_eq( array_column( $data['items'], 'id' ), array( $c1, $c2 ), 'that page' );
	devorba_assert_eq( $data['total'], 5, 'total of the filter' );
	$data = devorba_ar_get_url( "/strings?search=Zzaf&per_page=2&status=untranslated&lang=en&at={$c3}" )->get_data();
	devorba_assert_eq( array( $data['page'], array_column( $data['items'], 'id' ) ), array( 2, array( $c3 ) ), 'page within the filter: p1 c2 | c3' );
	$data = devorba_ar_get_url( "/strings?search=Zzaf&per_page=2&page=3&at=999999999" )->get_data();
	devorba_assert_eq( $data['page'], 3, 'an unknown id keeps the asked page' );
	$data = devorba_ar_get_url( '/strings?search=Zzaf&per_page=2&page=2' )->get_data();
	devorba_assert_eq( $data['page'], 2, 'the page is always returned' );
}

function test_string_update_empty_deletes_translation() {
	devorba_test_langs();
	devorba_admin_user( 'editor' );
	$id = devorba_ar_string( 'Zzar update' );
	$r  = devorba_ar_rest( 'POST', '/strings/' . $id, array( 'translations' => array( 'en' => "Line\r\nTwo", 'ru' => 'Обновить', 'ro' => 'Actualizează' ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'saved' );
	$stored = Store::translations_of( array( $id ) )[ $id ];
	ksort( $stored );
	devorba_assert_eq( $stored, array( 'en' => "Line\nTwo", 'ro' => 'Actualizează', 'ru' => 'Обновить' ), 'line breaks normalised; the default language is a target too' );
	devorba_assert_eq( $r->get_data()['translations'] ?? null, array( 'en' => "Line\nTwo", 'ru' => 'Обновить', 'ro' => 'Actualizează' ), 'returns the item' );

	$r = devorba_ar_rest( 'POST', '/strings/' . $id, array( 'translations' => array( 'en' => '' ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'empty value' );
	devorba_assert( ! isset( Store::translations_of( array( $id ) )[ $id ]['en'] ), 'an empty value deletes the translation' );
	devorba_assert_eq( Store::translations_of( array( $id ) )[ $id ]['ru'] ?? null, 'Обновить', 'other languages untouched' );

	$r = devorba_ar_rest( 'POST', '/strings/' . $id, array( 'translations' => array( 'de' => 'Neu' ) ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_invalid_lang', 'an inactive language is refused' );
	$r = devorba_ar_rest( 'POST', '/strings/999999999', array( 'translations' => array( 'en' => 'x' ) ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_string_not_found', 'unknown string' );
	devorba_assert_eq( $r->get_status(), 404, 'with 404' );
	$r = devorba_ar_rest( 'POST', '/strings/' . $id, array( 'translations' => array( 'en' => str_repeat( 'a', Rest::MAX_TRANSLATION + 1 ) ) ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'rest_invalid_param', 'longer than the maximum length' );
	$r = devorba_ar_rest( 'POST', '/strings/' . $id, array( 'translations' => array( 'en' => array( 'x' ) ) ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'rest_invalid_param', 'values must be strings' );

	// Markup: kept as typed for unfiltered_html (see test_unsafe_translations_* for the others).
	$html = 'Bun <script>alert(1)</script><b>ok</b>';
	devorba_ar_rest( 'POST', '/strings/' . $id, array( 'translations' => array( 'en' => $html ) ) );
	devorba_assert_eq( Store::translations_of( array( $id ) )[ $id ]['en'] ?? null, $html, 'stored as typed with unfiltered_html' );
}

/**
 * Take unfiltered_html from every user while $fn runs.
 */
function devorba_ar_without_unfiltered_html( callable $fn ): void {
	$deny = static function ( $caps, $cap ) {
		return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $deny, 10, 2 );
	try {
		$fn();
	} finally {
		remove_filter( 'map_meta_cap', $deny, 10 );
	}
}

function test_unsafe_translations_without_unfiltered_html_are_refused() {
	devorba_test_langs();
	devorba_admin_user( 'editor' );
	$plain  = devorba_ar_string( 'Zzar send' );
	$marked = devorba_ar_string( 'Zzar click <strong>here</strong>' );
	$quoted = devorba_ar_string( 'Zzar say "hi"' );
	devorba_ar_without_unfiltered_html(
		static function () use ( $plain, $marked, $quoted ) {
			devorba_assert( ! current_user_can( 'unfiltered_html' ) && current_user_can( Rest::STRINGS_CAP ), 'fixture: a translator without unfiltered_html' );
			foreach ( array( '" onfocus="alert(1)', 'x" autofocus onfocus="alert(1)', '<b>Trimite</b>', 'a > b', '<img src=x onerror=alert(1)>' ) as $bad ) {
				$r = devorba_ar_rest( 'POST', '/strings/' . $plain, array( 'translations' => array( 'en' => $bad, 'ru' => 'Отправить' ) ) );
				devorba_assert_eq( devorba_ar_code( $r ), 'devorba_unsafe_translation', 'refused: ' . $bad );
				devorba_assert_eq( $r->get_status(), 400, 'with 400: ' . $bad );
				devorba_assert( '' !== (string) ( $r->get_data()['message'] ?? '' ), 'with a message' );
			}
			devorba_assert( ! isset( Store::translations_of( array( $plain ) )[ $plain ] ), 'nothing written by a refused request, not even the safe language' );

			$r = devorba_ar_rest( 'POST', '/strings/' . $plain, array( 'translations' => array( 'en' => "Don't send", 'ru' => "it's" ) ) );
			devorba_assert_eq( $r->get_status(), 200, 'apostrophes are allowed' );
			devorba_assert_eq( Store::translations_of( array( $plain ) )[ $plain ]['en'] ?? null, "Don't send", 'stored' );

			$r = devorba_ar_rest( 'POST', '/strings/' . $marked, array( 'translations' => array( 'en' => 'Apasă <strong>aici</strong> <em>acum</em><script>x</script>' ) ) );
			devorba_assert_eq( $r->get_status(), 200, 'markup of the original is allowed' );
			// WordPress 7.2's kses drops the text of a script element too (before: kept as text).
			$expected = version_compare( get_bloginfo( 'version' ), '7.2', '>=' ) ? 'Apasă <strong>aici</strong> acum' : 'Apasă <strong>aici</strong> acumx';
			devorba_assert_eq( Store::translations_of( array( $marked ) )[ $marked ]['en'] ?? null, $expected, 'tags the original has are kept, others stripped' );
			devorba_ar_rest( 'POST', '/strings/' . $marked, array( 'translations' => array( 'en' => '<strong onclick=alert(1)>aici</strong>' ) ) );
			devorba_assert_eq( Store::translations_of( array( $marked ) )[ $marked ]['en'] ?? null, '<strong>aici</strong>', 'with the attribute rules of wp_kses_post' );
			$r = devorba_ar_rest( 'POST', '/strings/' . $marked, array( 'translations' => array( 'en' => '<strong class="a">aici</strong>' ) ) );
			devorba_assert_eq( devorba_ar_code( $r ), 'devorba_unsafe_translation', 'a quote the original lacks is refused even inside an allowed tag' );

			$r = devorba_ar_rest( 'POST', '/strings/' . $quoted, array( 'translations' => array( 'en' => 'Spune "salut"' ) ) );
			devorba_assert_eq( $r->get_status(), 200, 'a quote the original has is allowed' );
		}
	);

	// With unfiltered_html: unchanged, stored as typed.
	devorba_admin_user( 'administrator' );
	$r = devorba_ar_rest( 'POST', '/strings/' . $plain, array( 'translations' => array( 'en' => '" onfocus="x' ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'administrator with unfiltered_html' );
	devorba_assert_eq( Store::translations_of( array( $plain ) )[ $plain ]['en'] ?? null, '" onfocus="x', 'stored as typed' );
}

function test_unsafe_translations_skipped_by_the_po_import() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$plain  = devorba_ar_string( 'Zzar old send', 'zz-ar-unsafe' );
	$marked = devorba_ar_string( 'Zzar old <b>bold</b>', 'zz-ar-unsafe' );
	Store::set_translation( $plain, 'ru', "Don't" );
	devorba_ar_without_unfiltered_html(
		static function () use ( $plain, $marked ) {
			$po = "msgid \"Zzar old send\"\nmsgstr \"x\\\" onmouseover=\\\"alert(1)\"\n\nmsgid \"Zzar old <b>bold</b>\"\nmsgstr \"<b>aldin</b><u>u</u>\"\n";
			$r  = \DeVorba\Admin\PoTransfer::import_content( $po, 'zz-ar-unsafe', 'ru', false );
			devorba_assert_eq( array( $r['updated'], $r['unsafe'] ?? null ), array( 1, 1 ), 'the .po import skips the unsafe entry and counts it' );
			$stored = Store::translations_of( array( $plain, $marked ) );
			devorba_assert_eq( $stored[ $plain ]['ru'] ?? null, "Don't", 'unsafe entry not imported' );
			devorba_assert_eq( $stored[ $marked ]['ru'] ?? null, '<b>aldin</b>u', 'safe entry imported with the tags of the original only' );
		}
	);
}

function test_delete_strings_route() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$a = devorba_ar_string( 'Zzar del a' );
	$b = devorba_ar_string( 'Zzar del b' );
	$r = devorba_ar_rest( 'DELETE', '/strings', array( 'ids' => array( $a, $b, 999999999 ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'deleted' );
	devorba_assert_eq( $r->get_data()['deleted'] ?? null, 2, 'counts the strings that existed' );
	devorba_assert( null === Store::find( 'default', md5( 'Zzar del a' ) ) && null === Store::find( 'default', md5( 'Zzar del b' ) ), 'gone' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'DELETE', '/strings', array( 'ids' => array() ) ) ), 'rest_invalid_param', 'an empty list is refused' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'DELETE', '/strings', array( 'ids' => array( 0 ) ) ) ), 'rest_invalid_param', 'ids are positive' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'DELETE', '/strings', array() ) ), 'rest_missing_callback_param', 'ids are required' );
}

function test_sources_route_counts_active_non_default_languages() {
	devorba_test_langs();
	devorba_admin_user( 'editor' );
	$a = devorba_ar_string( 'Zzar src a', 'contact-form-7' );
	$b = devorba_ar_string( 'Zzar src b', 'contact-form-7' );
	Store::set_translation( $a, 'en', 'A' );
	Store::set_translation( $a, 'ro', 'A ro' );
	Store::set_translation( $b, 'de', 'B de' );
	update_option( Scanner::LAST_SCAN_OPTION, array( 'time' => 123, 'source' => 'plugin:contact-form-7/wp-contact-form-7.php', 'new' => array( $b ) ), false );
	$r = devorba_ar_rest( 'GET', '/strings/sources' );
	devorba_assert_eq( $r->get_status(), 200, 'sources' );
	$data = $r->get_data();
	devorba_assert_eq( array_column( $data['groups'], 'group' ), array( 'theme', 'wordpress', 'plugins', 'other' ), 'the groups' );
	$cf7 = null;
	foreach ( $data['groups'][2]['sources'] as $source ) {
		if ( 'plugin:contact-form-7/wp-contact-form-7.php' === $source['id'] ) {
			$cf7 = $source;
		}
	}
	devorba_assert_eq( $cf7['count'] ?? null, 2, 'count' );
	devorba_assert_eq( $cf7['translated'] ?? null, array( 'en' => 1, 'ru' => 0 ), 'translated: only the active, non-default languages, each present' );
	devorba_assert_eq( $data['lastScan'] ?? null, array( 'time' => 123, 'source' => 'plugin:contact-form-7/wp-contact-form-7.php', 'count' => 1 ), 'the last scan' );
	delete_option( Scanner::LAST_SCAN_OPTION );
	devorba_assert_eq( devorba_ar_rest( 'GET', '/strings/sources' )->get_data()['lastScan'], null, 'no scan yet' );
}

function test_scan_route_passes_its_target_as_source() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$dir  = sys_get_temp_dir() . '/devorba-ar-scan-' . wp_generate_password( 6, false );
	wp_mkdir_p( $dir );
	file_put_contents( $dir . '/a.php', "<?php\n__( 'Zzar scanned', 'zz-ar-scan' );\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$stub = static function () use ( $dir ) {
		return $dir;
	};
	add_filter( 'stylesheet_directory', $stub );
	add_filter( 'template_directory', $stub );
	try {
		$r = devorba_ar_rest( 'POST', '/strings/scan', array( 'source' => 'theme:' . get_stylesheet() ) );
		devorba_assert_eq( $r->get_status(), 200, 'theme scan' );
		devorba_assert_eq( $r->get_data()['new'] ?? null, 1, 'one new string' );
		devorba_assert_eq( $r->get_data()['lastScan']['source'] ?? null, 'theme:' . get_stylesheet(), 'recorded with the theme source, like the CLI' );
		devorba_assert( null !== Store::find( 'zz-ar-scan', md5( 'Zzar scanned' ) ), 'registered' );

		$r = devorba_ar_rest( 'POST', '/strings/scan', array( 'source' => 'plugin:contact-form-7/wp-contact-form-7.php' ) );
		devorba_assert_eq( $r->get_status(), 200, 'plugin scan' );
		devorba_assert_eq( get_option( Scanner::LAST_SCAN_OPTION )['source'] ?? null, 'plugin:contact-form-7/wp-contact-form-7.php', 'recorded with the plugin source, like the CLI' );

		foreach ( array( 'wordpress:core', 'other:zz-ar-scan', 'plugin:../../wp-config.php', 'plugin:nope/nope.php', 'theme:not-the-active-one', 'x' ) as $bad ) {
			$r = devorba_ar_rest( 'POST', '/strings/scan', array( 'source' => $bad ) );
			devorba_assert_eq( devorba_ar_code( $r ), 'devorba_invalid_source', 'not scannable: ' . $bad );
		}
		$r = devorba_ar_rest( 'POST', '/strings/scan', array( 'source' => 'plugin:hello.php' ) );
		devorba_assert_eq( devorba_ar_code( $r ), 'devorba_scan_unsupported', 'a single-file plugin cannot be scanned' );
	} finally {
		// The route raised the time limit of this process; WP-CLI runs without one (later tests check it).
		set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions
		remove_filter( 'stylesheet_directory', $stub );
		remove_filter( 'template_directory', $stub );
		unlink( $dir . '/a.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}

function devorba_ar_po_file( string $content, string $name = 'x.po' ): array {
	$tmp = tempnam( sys_get_temp_dir(), 'dvar' );
	file_put_contents( $tmp, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	return array(
		'name'     => $name,
		'tmp_name' => $tmp,
		'error'    => UPLOAD_ERR_OK,
		'size'     => strlen( $content ),
	);
}

function devorba_ar_upload( array $body, ?array $file ): \WP_REST_Response {
	$request = new \WP_REST_Request( 'POST', '/' . Rest::NS . '/strings/po' );
	$request->set_body_params( $body );
	if ( null !== $file ) {
		$request->set_file_params( array( 'po_file' => $file ) );
	}
	return rest_do_request( $request );
}

function test_po_routes() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$id = devorba_ar_string( 'Zzar po', 'zz-ar-po' );
	Store::set_translation( $id, 'en', 'Zzar po EN' );

	$r = devorba_ar_rest( 'GET', '/strings/po', array( 'domain' => 'zz-ar-po', 'lang' => 'en' ) );
	devorba_assert_eq( $r->get_status(), 200, 'export' );
	devorba_assert( false !== strpos( (string) $r->get_data(), 'msgstr "Zzar po EN"' ), 'the file content' );
	$headers = $r->get_headers();
	devorba_assert_eq( $headers['Content-Disposition'] ?? '', 'attachment; filename="' . \DeVorba\Strings\Po::filename( 'zz-ar-po', 'en' ) . '"', 'download name' );
	devorba_assert( 0 === strpos( $headers['Content-Type'] ?? '', 'text/x-gettext-translation' ), 'content type' );
	// The server sends the body as is, not as JSON.
	ob_start();
	$served = Rest::serve_raw( false, $r, new \WP_REST_Request( 'GET', '/' . Rest::NS . '/strings/po' ), rest_get_server() );
	$out    = (string) ob_get_clean();
	devorba_assert( true === $served && $out === $r->get_data(), 'the raw file is printed' );
	ob_start();
	$served = Rest::serve_raw( false, devorba_ar_rest( 'GET', '/strings/sources' ), new \WP_REST_Request( 'GET', '/' . Rest::NS . '/strings/sources' ), rest_get_server() );
	ob_end_clean();
	devorba_assert( false === $served, 'other routes are served as JSON' );

	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'GET', '/strings/po', array( 'domain' => 'zz-ar-po', 'lang' => 'de' ) ) ), 'devorba_po_bad_target', 'inactive language' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'GET', '/strings/po', array( 'domain' => 'nope', 'lang' => 'en' ) ) ), 'devorba_po_bad_target', 'unknown domain' );

	$po = "msgid \"Zzar po\"\nmsgstr \"Importat <script>x</script>\"\n";
	devorba_assert_eq( devorba_ar_code( devorba_ar_upload( array( 'domain' => 'zz-ar-po', 'lang' => 'ru' ), null ) ), 'devorba_po_missing', 'no file' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_upload( array( 'domain' => 'zz-ar-po', 'lang' => 'ru' ), devorba_ar_po_file( $po ) ) ), 'devorba_po_upload_error', 'a file PHP did not upload is refused' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_upload( array( 'domain' => 'nope', 'lang' => 'ru' ), devorba_ar_po_file( $po ) ) ), 'devorba_po_bad_target', 'unknown domain' );

	Rest::$uploaded_file_check = static function () {
		return true;
	};
	try {
		devorba_assert_eq( devorba_ar_code( devorba_ar_upload( array( 'domain' => 'zz-ar-po', 'lang' => 'ru' ), devorba_ar_po_file( $po, 'x.txt' ) ) ), 'devorba_po_bad_type', 'not a .po name' );
		$big = devorba_ar_po_file( str_repeat( 'a', \DeVorba\Admin\PoTransfer::MAX_UPLOAD + 1 ) );
		$r   = devorba_ar_upload( array( 'domain' => 'zz-ar-po', 'lang' => 'ru' ), $big );
		devorba_assert_eq( devorba_ar_code( $r ), 'devorba_po_too_large', 'larger than 2 MB' );
		devorba_assert_eq( $r->get_status(), 413, 'with 413' );
		devorba_assert_eq( devorba_ar_code( devorba_ar_upload( array( 'domain' => 'zz-ar-po', 'lang' => 'ru' ), devorba_ar_po_file( '<?php echo 1;' ) ) ), 'devorba_po_invalid', 'not PO' );
		$r = devorba_ar_upload( array( 'domain' => 'zz-ar-po', 'lang' => 'ru' ), devorba_ar_po_file( $po ) );
		devorba_assert_eq( $r->get_status(), 200, 'imported' );
		devorba_assert_eq( $r->get_data()['updated'] ?? null, 1, 'one translation' );
		devorba_assert_eq( Store::translations_of( array( $id ) )[ $id ]['ru'] ?? null, 'Importat <script>x</script>', 'stored as in the file for unfiltered_html' );
		$r = devorba_ar_upload( array( 'domain' => 'zz-ar-po', 'lang' => 'ru', 'register_unknown' => '1' ), devorba_ar_po_file( "msgid \"Zzar po new\"\nmsgstr \"Nou\"\n" ) );
		devorba_assert_eq( $r->get_data()['registered'] ?? null, 1, 'register_unknown registers the new string' );
	} finally {
		set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- the import raised it; WP-CLI runs without one.
		Rest::$uploaded_file_check = null;
	}
}

function test_stats_counts_cache_and_todo() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	delete_transient( Stats::TRANSIENT );
	$p1 = devorba_test_post( array( 'post_title' => 'Zzar p1' ), 'ro' );
	$p2 = devorba_test_post( array( 'post_title' => 'Zzar p2' ), 'ro' );
	$p1en = devorba_test_post( array( 'post_title' => 'Zzar p1 en' ), 'en' );
	Stats::get();
	Translations::set( 'post_post', $p1en, 'en', (int) Translations::row( 'post_post', $p1 )['group_id'] );
	devorba_assert_eq( get_transient( Stats::TRANSIENT ), false, 'a link write clears the cached numbers' );

	$s = Store::register( 'zz-ar-stats', md5( 'Zzar s' ), 'Zzar s' );
	Store::set_translation( $s, 'de', 'S de' );
	$r = devorba_ar_rest( 'GET', '/stats' );
	devorba_assert_eq( $r->get_status(), 200, 'stats' );
	$data = $r->get_data();
	$post = null;
	foreach ( $data['content'] as $row ) {
		if ( 'post_type' === $row['kind'] && 'post' === $row['name'] ) {
			$post = $row;
		}
	}
	devorba_assert( null !== $post, 'posts are counted' );
	devorba_assert_eq( array_keys( $post['translated'] ), array( 'en', 'ru' ), 'content per active non-default language' );
	devorba_assert( $post['total'] >= 2 && $post['translated']['en'] >= 1, 'originals and translations' );
	devorba_assert_eq( array_keys( $data['strings']['untranslated'] ), array( 'en', 'ru' ), 'untranslated strings per active non-default language' );
	$stats = \DeVorba\Strings\Sources::stats( true );
	$total = array_sum( array_column( $stats, 'count' ) );
	$en    = 0;
	foreach ( $stats as $domain ) {
		$en += $domain['translated']['en'] ?? 0;
	}
	devorba_assert_eq( $data['strings']['untranslated']['en'], $total - $en, 'untranslated = strings - translated' );
	devorba_assert( is_array( get_transient( Stats::TRANSIENT ) ), 'the numbers are cached' );
	foreach ( array( 'migrated', 'inProgress', 'done', 'step' ) as $key ) {
		devorba_assert( array_key_exists( $key, $data['import'] ), 'import state has ' . $key );
	}
	$codes = array_column( $data['todo'], 'code' );
	devorba_assert( in_array( 'content_missing', $codes, true ), 'todo: content without a translation' );
	foreach ( $data['todo'] as $todo ) {
		devorba_assert_eq( array_intersect( array( 'code', 'label', 'link' ), array_keys( $todo ) ), array( 'code', 'label', 'link' ), 'todo shape' );
	}

	// The cache holds content counts only: string writes keep it (their numbers are read live).
	Store::set_translation( $s, 'en', 'S en' );
	devorba_assert( is_array( get_transient( Stats::TRANSIENT ) ), 'a string translation keeps the cached content numbers' );
	devorba_assert_eq( devorba_ar_rest( 'GET', '/stats' )->get_data()['strings']['untranslated']['en'], $total - $en - 1, 'while the string numbers follow at once' );
	Translations::remove( 'post_post', $p2 );
	devorba_assert_eq( get_transient( Stats::TRANSIENT ), false, 'removing a link clears them' );

	// Post status changes of translatable types clear them too.
	Stats::get();
	wp_update_post( array( 'ID' => $p1, 'post_status' => 'draft' ) );
	devorba_assert_eq( get_transient( Stats::TRANSIENT ), false, 'a status change clears them' );
	Stats::get();
	wp_trash_post( $p1 );
	devorba_assert_eq( get_transient( Stats::TRANSIENT ), false, 'trashing clears them' );
	Stats::get();
	$untagged = (int) wp_insert_post( array( 'post_title' => 'Zzar nav', 'post_type' => 'wp_navigation', 'post_status' => 'draft' ) );
	Stats::get();
	wp_delete_post( $p2, true );
	devorba_assert_eq( get_transient( Stats::TRANSIENT ), false, 'deleting clears them' );
	Stats::get();
	$rev = (int) wp_insert_post( array( 'post_title' => 'Zzar not translatable', 'post_type' => 'revision', 'post_status' => 'inherit' ) );
	devorba_assert( is_array( get_transient( Stats::TRANSIENT ) ), 'a type that is not translatable keeps them' );
	unset( $untagged, $rev );

	update_option( Scanner::LAST_SCAN_OPTION, array( 'time' => time(), 'source' => 'theme:x', 'new' => array( $s, $s + 100000 ) ), false );
	update_option( Engine::STATE, array( 'step' => 'strings', 'updated' => time() - 3600 ), false );
	$todo = devorba_ar_rest( 'GET', '/stats' )->get_data()['todo'];
	$by   = array_column( $todo, null, 'code' );
	devorba_assert( isset( $by['new_strings'] ) && 1 === $by['new_strings']['count'] && false !== strpos( $by['new_strings']['label'], '1' ), 'todo: N new strings at the last scan, still untranslated (a deleted id is not counted)' );
	devorba_assert( false !== strpos( $by['new_strings']['link'], 'page=devorba-strings' ) && false !== strpos( $by['new_strings']['link'], 'new=1' ), 'linked to the new strings' );
	devorba_assert( isset( $by['import_unfinished'] ), 'todo: the unfinished import' );
	devorba_assert_eq( devorba_ar_rest( 'GET', '/stats' )->get_data()['import']['inProgress'], true, 'import in progress' );
}

function test_safe_text_guards_entities_and_kses_output() {
	devorba_test_langs();
	devorba_admin_user( 'editor' );
	$plain  = devorba_ar_string( 'Zzar entity send' );
	$marked = devorba_ar_string( 'Zzar entity <strong>here</strong>' );
	$amp    = devorba_ar_string( 'Zzar a &quot;b&quot; &lt;c&gt;' );
	devorba_ar_without_unfiltered_html(
		static function () use ( $plain, $marked, $amp ) {
			$bad = array( '&quot; onfocus=&quot;x', '&QUOT; x', '&#34; x', '&#034; x', '&#x22; x', '&#X0022; x', '&lt;script&gt;', '&#60;b', '&#x3C;b', '&#x003c;b', '&#62; x', '&#x3e; x', '&GT; x', '&quot x' );
			foreach ( $bad as $value ) {
				$r = devorba_ar_rest( 'POST', '/strings/' . $plain, array( 'translations' => array( 'en' => $value ) ) );
				devorba_assert_eq( devorba_ar_code( $r ), 'devorba_unsafe_translation', 'entity refused: ' . $value );
			}
			devorba_assert( ! isset( Store::translations_of( array( $plain ) )[ $plain ] ), 'nothing written' );
			devorba_assert_eq( devorba_ar_rest( 'POST', '/strings/' . $plain, array( 'translations' => array( 'en' => 'Tom &amp; Jerry &#39;x&#39; &#340;' ) ) )->get_status(), 200, 'other entities pass' );

			// kses output: an unquoted attribute comes back quoted, which the original lacks.
			$r = devorba_ar_rest( 'POST', '/strings/' . $marked, array( 'translations' => array( 'en' => '<strong class=a>aici</strong>' ) ) );
			devorba_assert_eq( devorba_ar_code( $r ), 'devorba_unsafe_translation', 'a quote added by kses is refused too' );
			$r = devorba_ar_rest( 'POST', '/strings/' . $marked, array( 'translations' => array( 'en' => '<strong>aici</strong>' ) ) );
			devorba_assert_eq( $r->get_status(), 200, 'the tag of the original without attributes passes' );

			// The original has the characters as entities: their entity or literal forms pass.
			$r = devorba_ar_rest( 'POST', '/strings/' . $amp, array( 'translations' => array( 'en' => 'x &quot;y&quot; &#60;z&#62; "w"' ) ) );
			devorba_assert_eq( $r->get_status(), 200, 'guarded characters the original has as entities are allowed' );
		}
	);
	devorba_assert_eq( \DeVorba\Strings\SafeText::filter( 'a', 'b' ), 'b', 'plain text unchanged' );
}

function test_stats_cleared_by_the_importer() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	Stats::get();
	\DeVorba\Import\Engine::clear_caches();
	devorba_assert_eq( get_transient( Stats::TRANSIENT ), false, 'Engine::clear_caches() clears the Overview numbers' );

	\DeVorba\Tests\Wpml\Seed::site( array( 'ro', 'en' ) );
	$ro = (int) wp_insert_post( array( 'post_title' => 'Zzar imp ro', 'post_status' => 'publish' ) );
	$en = (int) wp_insert_post( array( 'post_title' => 'Zzar imp en', 'post_status' => 'publish' ) );
	\DeVorba\Tests\Wpml\Seed::group( 'post_post', array( 'ro' => $ro, 'en' => $en ), 'ro' );
	\DeVorba\Import\Steps\SettingsStep::register();
	\DeVorba\Import\Steps\TranslationsStep::register();
	Stats::get();
	$engine = new Engine();
	$engine->start( array( 'batch' => 50 ) );
	devorba_assert_eq( get_transient( Stats::TRANSIENT ), false, 'starting an import (empty_tables) clears them' );
	$state = $engine->state();
	for ( $i = 0; $i < 50 && 'translations' !== $state['step']; $i++ ) {
		Stats::get();
		$state = $engine->run_batch();
	}
	$cleared = array();
	for ( $i = 0; $i < 50 && 'translations' === $state['step']; $i++ ) {
		Stats::get();
		$state     = $engine->run_batch();
		$cleared[] = false === get_transient( Stats::TRANSIENT );
	}
	devorba_assert( true === ( $cleared[0] ?? false ), 'the translations batch that writes the links clears them' );
	$post = array_column( Stats::get()['content'], null, 'name' )['post'] ?? array();
	devorba_assert( ( $post['translated']['en'] ?? 0 ) >= 1, 'the imported link is counted' );
}

function test_stats_post_hooks_use_counted_types() {
	devorba_test_langs();
	devorba_test_settings( array( 'post_types' => array( 'page' => 0 ) ) );
	$page = (int) wp_insert_post( array( 'post_title' => 'Zzar untranslated page', 'post_type' => 'page', 'post_status' => 'draft' ) );
	Stats::get();
	wp_update_post( array( 'ID' => $page, 'post_status' => 'publish' ) );
	devorba_assert_eq( get_transient( Stats::TRANSIENT ), false, 'a public type counts even when it is not translatable' );
	Stats::get();
	$gone            = new \WP_Post( (object) array( 'ID' => 999999999, 'post_type' => 'post' ) );
	Stats::on_deleted( 999999999, $gone );
	devorba_assert_eq( get_transient( Stats::TRANSIENT ), false, 'deleted_post uses the post passed, the row is gone' );
	Stats::get();
	Stats::on_deleted( 999999999, new \WP_Post( (object) array( 'ID' => 999999999, 'post_type' => 'attachment' ) ) );
	devorba_assert( is_array( get_transient( Stats::TRANSIENT ) ), 'attachments are not counted' );
}

function test_settings_catalog_tells_the_theme_kind() {
	devorba_admin_user( 'administrator' );
	$theme = devorba_ar_rest( 'GET', '/settings' )->get_data()['catalog']['theme'] ?? null;
	devorba_assert( is_array( $theme ), 'catalog.theme' );
	devorba_assert_eq( $theme['blockTheme'] ?? null, wp_is_block_theme(), 'whether the theme is a block theme (navigation link)' );
	devorba_assert_eq( $theme['menus'] ?? null, current_theme_supports( 'menus' ), 'whether it has classic menus (Appearance > Menus)' );
	devorba_assert( false !== strpos( (string) ( $theme['menusUrl'] ?? '' ), 'nav-menus.php' ), 'link to Appearance > Menus' );
}

/**
 * 0.9.1 (F1): the setting `untranslated` is in the Advanced section: '404' or 'redirect', anything
 * else is refused and saves nothing.
 */
function test_settings_untranslated_in_advanced() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	devorba_assert( in_array( 'untranslated', \DeVorba\Admin\SettingsCatalog::section_keys()['advanced'], true ), 'in the Advanced section' );
	$r = devorba_ar_rest( 'POST', '/settings/advanced', array( 'untranslated' => 'redirect' ) );
	devorba_assert_eq( $r->get_status(), 200, 'redirect saved' );
	devorba_assert_eq( Settings::get()['untranslated'], 'redirect', 'redirect stored' );
	$r = devorba_ar_rest( 'POST', '/settings/advanced', array( 'untranslated' => 'home', 'hreflang' => false ) );
	devorba_assert_eq( devorba_ar_code( $r ), 'devorba_invalid_value', 'an unknown mode is refused' );
	devorba_assert_eq( array( Settings::get()['untranslated'], Settings::get()['hreflang'] ), array( 'redirect', 1 ), 'nothing saved by the refused request' );
	devorba_assert_eq( devorba_ar_rest( 'POST', '/settings/advanced', array( 'untranslated' => '404' ) )->get_status(), 200, '404 saved' );
	devorba_assert_eq( Settings::get()['untranslated'], '404', '404 stored' );
	devorba_assert_eq( devorba_ar_rest( 'POST', '/settings/advanced', array( 'hreflang' => true ) )->get_status(), 200, 'without the key' );
	devorba_assert_eq( Settings::get()['untranslated'], '404', 'an absent key keeps its value' );
}
