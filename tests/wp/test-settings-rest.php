<?php
/**
 * The behaviours the old Settings screen (admin-post devorba_save_settings) was tested for, now
 * through POST /settings/{section} and SettingsCatalog, which both screens shared.
 */

use DeVorba\Admin\SettingsCatalog;
use DeVorba\Core\Settings;

require_once __DIR__ . '/test-admin-rest.php';

function test_old_settings_page_is_retired() {
	devorba_assert( ! file_exists( DEVORBA_PATH . 'includes/admin/class-settings-page.php' ), 'the old settings screen is gone' );
	devorba_assert( ! class_exists( 'DeVorba\\Admin\\SettingsPage' ), 'no SettingsPage class' );
	devorba_assert_eq( has_action( 'admin_post_devorba_save_settings' ), false, 'nothing answers the old form' );
}

function test_settings_save_requires_manage_options() {
	devorba_test_langs( array( 'ro' ) );
	$before = Settings::get();
	devorba_admin_user( 'editor' );
	foreach ( array_keys( SettingsCatalog::section_keys() ) as $section ) {
		$r = devorba_ar_rest( 'POST', '/settings/' . $section, array( 'languages' => array( 'ro', 'en' ), 'hreflang' => false ) );
		devorba_assert_eq( $r->get_status(), 403, 'an editor is refused: ' . $section );
	}
	devorba_assert_eq( Settings::get(), $before, 'settings untouched for the editor' );
	devorba_admin_user( 'administrator' );
	$r = devorba_ar_rest( 'POST', '/settings/languages', array( 'languages' => array( 'ro', 'en' ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'an administrator saves' );
	devorba_assert_eq( Settings::get()['languages'], array( 'ro', 'en' ), 'languages saved' );
}

function test_settings_sanitizes_and_flushes_rules() {
	devorba_test_langs( array( 'ro' ) );
	devorba_admin_user( 'administrator' );
	register_post_type(
		'proiect',
		array(
			'public'  => true,
			'label'   => 'proiect',
			'rewrite' => array( 'slug' => 'proiect' ),
		)
	);
	try {
		$r = devorba_ar_rest( 'POST', '/settings/languages', array( 'languages' => array( 'ro', array( 'x' ) ) ) );
		devorba_assert_eq( devorba_ar_code( $r ), 'rest_invalid_param', 'a language code that is not a string is refused' );
		devorba_ar_rest( 'POST', '/settings/languages', array( 'languages' => array( 'ro', 'EN ', 'zz', '<b>' ) ) );
		devorba_assert_eq( Settings::get()['languages'], array( 'ro', 'en' ), 'unknown language codes dropped' );

		$types = array();
		foreach ( array_keys( SettingsCatalog::content_objects()['post_types'] ) as $name ) {
			$types[ $name ] = isset( Settings::get()['post_types'][ $name ] ) ? (bool) Settings::get()['post_types'][ $name ] : false;
		}
		$types['proiect'] = true;
		$r                = devorba_ar_rest(
			'POST',
			'/settings/content',
			array(
				'post_types' => $types,
				'slugs'      => array( 'post_type' => array( 'proiect' => array( 'en' => 'Project ' ) ) ),
			)
		);
		devorba_assert_eq( $r->get_status(), 200, 'content saved' );
		devorba_assert_eq( Settings::get()['slugs']['post_type'], array( 'proiect' => array( 'en' => 'project' ) ), 'slug sanitized and stored' );
		devorba_assert_eq( Settings::get()['post_types']['proiect'], 1, 'type marked translated' );
		devorba_assert_eq( Settings::get()['languages'], array( 'ro', 'en' ), 'the content section keeps the languages' );
		$found = false;
		foreach ( array_keys( (array) get_option( 'rewrite_rules' ) ) as $regex ) {
			if ( false !== strpos( (string) $regex, '(en)/project/' ) ) {
				$found = true;
			}
		}
		devorba_assert( $found, 'rewrite rules carry the translated slug' );

		unset( $types['proiect'] );
		devorba_ar_rest( 'POST', '/settings/content', array( 'post_types' => $types ) );
		devorba_assert( ! isset( Settings::get()['post_types']['proiect'] ), 'a type left out follows the config again' );
	} finally {
		unregister_post_type( 'proiect' );
	}
}

function test_settings_default_must_be_active() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	$r = devorba_ar_rest(
		'POST',
		'/settings/languages',
		array(
			'languages'        => array( 'ro', 'en' ),
			'default_language' => 'ru',
			'confirm_default'  => true,
		)
	);
	devorba_assert_eq( $r->get_status(), 200, 'saved' );
	devorba_assert_eq( Settings::get()['default_language'], 'ro', 'an inactive default is ignored' );
	devorba_ar_rest( 'POST', '/settings/languages', array( 'languages' => array( 'en', 'ru' ), 'confirm_default' => true ) );
	devorba_assert_eq( Settings::get()['default_language'], 'en', 'a deactivated default gives way to the first language' );
}

function test_settings_language_order_and_prefix_default() {
	devorba_test_langs( array( 'ro' ) );
	devorba_admin_user( 'administrator' );
	devorba_ar_rest(
		'POST',
		'/settings/languages',
		array(
			'languages' => array( 'ro', 'ru', 'en', 'ru' ),
			'url'       => array( 'prefix_default' => true ),
		)
	);
	devorba_assert_eq( Settings::get()['languages'], array( 'ro', 'ru', 'en' ), 'the order sent is kept, duplicates dropped' );
	devorba_assert_eq( Settings::get()['url']['prefix_default'], 1, 'prefix default saved' );
	devorba_ar_rest( 'POST', '/settings/languages', array( 'url' => array( 'prefix_default' => false ) ) );
	devorba_assert_eq( Settings::get()['url']['prefix_default'], 0, 'and turned off' );
	devorba_assert_eq( Settings::get()['languages'], array( 'ro', 'ru', 'en' ), 'languages kept when absent' );
}

/**
 * The posted order is clamped to 1..999 (an unset position sorts after every set one) and ties keep
 * the posted order of the languages.
 */
function test_save_languages_clamps_the_order() {
	devorba_test_langs( array( 'ro' ) );
	$saved = SettingsCatalog::save_languages(
		Settings::get(),
		array(
			'languages' => array( 'en', 'de', 'ru', 'fr', 'ro' ),
			'order'     => array(
				'en' => '9999',
				'de' => '1',
				'ru' => '3',
				'ro' => '-5',
				'fr' => '',
			),
		)
	);
	devorba_assert( is_array( $saved ), 'saved' );
	// ro (-5) and de (1) both become 1: posted order; en (9999) becomes 999, before fr (unset).
	devorba_assert_eq( $saved['languages'], array( 'de', 'ro', 'ru', 'en', 'fr' ), 'order clamped to 1..999, unset last, ties in posted order' );
	devorba_assert_eq( $saved['default_language'], 'ro', 'the default is kept' );
	$saved = SettingsCatalog::save_languages( Settings::get(), array( 'languages' => array( 'ru', 'ro' ), 'order' => array( 'ru' => '1000', 'ro' => '999' ) ) );
	devorba_assert_eq( $saved['languages'], array( 'ru', 'ro' ), '1000 is clamped to 999 too: a tie, posted order' );
}

function test_settings_duplicate_slugs_save_nothing() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	register_post_type( 'proiect', array( 'public' => true, 'rewrite' => array( 'slug' => 'proiect' ) ) );
	register_post_type( 'oferta', array( 'public' => true, 'rewrite' => array( 'slug' => 'oferta' ) ) );
	try {
		$before = Settings::get();
		$r      = devorba_ar_rest(
			'POST',
			'/settings/content',
			array(
				'slugs' => array(
					'post_type' => array(
						'proiect' => array( 'en' => 'work' ),
						'oferta'  => array( 'en' => 'Work' ),
					),
				),
			)
		);
		devorba_assert_eq( devorba_ar_code( $r ), 'devorba_slug_duplicate', 'duplicate slugs refused' );
		devorba_assert_eq( Settings::get(), $before, 'nothing saved on duplicates' );
	} finally {
		unregister_post_type( 'proiect' );
		unregister_post_type( 'oferta' );
	}
}

function test_settings_sections_do_not_wipe_each_other() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	devorba_ar_rest( 'POST', '/settings/fields', array( 'fields' => array( 'price' => 'copy', 'subtitle' => 'translate', 'junk' => 'bogus', 'bad key!' => 'copy' ) ) );
	devorba_assert_eq( Settings::get()['fields'], array( 'price' => 'copy', 'subtitle' => 'translate', 'badkey' => 'copy' ), 'field modes saved, invalid modes dropped, keys cleaned' );
	devorba_ar_rest( 'POST', '/settings/fields', array( 'fields' => array( 'price' => '' ) ) );
	devorba_assert_eq( Settings::get()['fields'], array( 'subtitle' => 'translate', 'badkey' => 'copy' ), 'an empty mode removes the override' );

	devorba_ar_rest(
		'POST',
		'/settings/sync',
		array(
			'sync'            => array(
				'parent'     => true,
				'menu_order' => false,
			),
			'media_duplicate' => false,
		)
	);
	$s = Settings::get();
	devorba_assert_eq( $s['sync']['parent'], 1, 'sync flag on' );
	devorba_assert_eq( $s['sync']['menu_order'], 0, 'sync flag off' );
	devorba_assert_eq( $s['media_duplicate'], 0, 'media duplicate off' );
	devorba_assert_eq( $s['languages'], array( 'ro', 'en' ), 'languages untouched by the sync section' );
	devorba_assert_eq( $s['fields'], array( 'subtitle' => 'translate', 'badkey' => 'copy' ), 'fields untouched by the sync section' );

	devorba_assert_eq( Settings::get()['acf_options_per_language'], 0, 'ACF options per language: off by default' );
	devorba_ar_rest( 'POST', '/settings/advanced', array( 'hreflang' => true, 'compat_wpml' => false, 'acf_options_per_language' => true, 'sync' => array( 'delete' => true ) ) );
	$s = Settings::get();
	devorba_assert_eq( $s['acf_options_per_language'], 1, 'ACF options per language on' );
	devorba_assert_eq( $s['hreflang'], 1, 'hreflang on' );
	devorba_assert_eq( $s['compat_wpml'], 0, 'compat off' );
	devorba_assert_eq( $s['sync']['delete'], 1, 'deleting with the original on' );
	devorba_assert_eq( $s['sync']['parent'], 1, 'sync untouched by the advanced section' );
}

function test_settings_field_keys_bounded_and_filtered() {
	delete_transient( SettingsCatalog::KEYS_TRANSIENT );
	devorba_test_langs( array( 'ro', 'en' ) );
	$id = devorba_test_post( array(), 'ro' );
	update_post_meta( $id, 'visible_key', 'x' );
	update_post_meta( $id, '_hidden_key', 'x' );
	update_post_meta( $id, '_configured_hidden', 'x' );
	update_post_meta( $id, '_edit_lock', 'x' );
	devorba_test_settings( array( 'fields' => array( '_configured_hidden' => 'copy' ) ) );
	$keys = SettingsCatalog::meta_keys();
	devorba_assert( in_array( 'visible_key', $keys, true ), 'plain key listed' );
	devorba_assert( ! in_array( '_hidden_key', $keys, true ), 'protected key without a mode hidden' );
	devorba_assert( in_array( '_configured_hidden', $keys, true ), 'protected key with a mode shown' );
	devorba_assert( ! in_array( '_edit_lock', $keys, true ), 'internal key never shown' );
	devorba_assert_eq( SettingsCatalog::field_source( '_configured_hidden' ), 'setting', 'source is the setting' );
	devorba_assert_eq( SettingsCatalog::field_source( 'visible_key' ), 'default', 'source is the default' );
}

function test_settings_stale_slugs_are_kept_and_do_not_collide() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	register_post_type( 'proiect', array( 'public' => true, 'rewrite' => array( 'slug' => 'proiect' ) ) );
	try {
		devorba_test_settings(
			array(
				'slugs' => array(
					'post_type' => array(
						'gone'    => array( 'en' => 'work' ),
						'proiect' => array( 'ru' => 'work' ),
					),
				),
			)
		);
		$r = devorba_ar_rest( 'POST', '/settings/content', array( 'slugs' => array( 'post_type' => array( 'proiect' => array( 'en' => 'work' ) ) ) ) );
		devorba_assert_eq( $r->get_status(), 200, 'stale slugs do not block saving' );
		devorba_assert_eq(
			Settings::get()['slugs']['post_type'],
			array(
				'gone'    => array( 'en' => 'work' ),
				'proiect' => array( 'ru' => 'work', 'en' => 'work' ),
			),
			'stale entries (inactive type or language) are kept for when they come back'
		);
		$r = devorba_ar_rest( 'POST', '/settings/content', array( 'slugs' => array( 'post_type' => array( 'proiect' => array( 'en' => '' ) ) ) ) );
		devorba_assert_eq( $r->get_status(), 200, 'clearing an active slug saves' );
		devorba_assert_eq( Settings::get()['slugs']['post_type']['proiect'], array( 'ru' => 'work' ), 'cleared active slug removed, stale language kept' );
	} finally {
		unregister_post_type( 'proiect' );
	}
}

function test_settings_field_keys_cached_until_fields_saved() {
	devorba_test_langs( array( 'ro' ) );
	devorba_admin_user( 'administrator' );
	delete_transient( SettingsCatalog::KEYS_TRANSIENT );
	$id = devorba_test_post( array(), 'ro' );
	update_post_meta( $id, 'cached_a', 'x' );
	devorba_assert( in_array( 'cached_a', SettingsCatalog::meta_keys(), true ), 'key found' );
	update_post_meta( $id, 'cached_b', 'x' );
	devorba_assert( ! in_array( 'cached_b', SettingsCatalog::meta_keys(), true ), 'list served from the transient' );
	devorba_ar_rest( 'POST', '/settings/fields', array( 'fields' => array() ) );
	devorba_assert( in_array( 'cached_b', SettingsCatalog::meta_keys(), true ), 'saving the Fields section clears the cache' );
	devorba_assert( ! SettingsCatalog::keys_truncated(), 'not truncated below the limit' );
}

function test_settings_language_names_sanitized() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	devorba_ar_rest(
		'POST',
		'/settings/languages',
		array( 'language_names' => array( 'en' => ' En<script>x</script> ', 'ro' => '', 'xx' => 'X', 'ru' => str_repeat( 'Я', 80 ) ) )
	);
	$names = Settings::get()['language_names'];
	devorba_assert_eq( $names['en'] ?? null, 'Enx', 'tags and spaces stripped' );
	devorba_assert( ! isset( $names['ro'] ) && ! isset( $names['xx'] ), 'empty clears; unknown codes dropped' );
	devorba_assert_eq( mb_strlen( $names['ru'] ?? '' ), Settings::LANGUAGE_NAME_MAX, 'length limited' );
}
