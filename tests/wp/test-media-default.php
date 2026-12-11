<?php
/**
 * A pilot migration: media were copied for every language on duplication by default (22 attachments
 * shown three times). New installs now share one attachment; existing installs keep theirs.
 */
use DeVorba\Core\Settings;

function test_media_duplicate_is_off_for_new_installs() {
	devorba_assert_eq( Settings::defaults()['media_duplicate'], 0, 'default: translations share the attachment' );
	devorba_assert_eq( Settings::sanitize( array() )['media_duplicate'], 0, 'a site that never saved settings shares the attachment' );

	delete_option( Settings::OPTION );
	Settings::flush_cache();
	devorba_test_langs();
	$att = wp_insert_attachment( array( 'post_title' => 'Zz shared', 'post_mime_type' => 'image/jpeg' ), 'zz-shared.jpg' );
	$ro  = devorba_test_post( array(), 'ro' );
	set_post_thumbnail( $ro, $att );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert_eq( (int) get_post_thumbnail_id( $en ), (int) $att, 'the translation uses the same attachment' );
	devorba_assert_eq( count( devorba_get_translations( $att, 'post_attachment' ) ), 1, 'no per-language copy' );
}

function test_existing_installs_keep_media_duplicate() {
	// Settings stored by an older version, without the key: it was on for them.
	$stored = Settings::get();
	unset( $stored['media_duplicate'] );
	update_option( Settings::OPTION, $stored );
	Settings::flush_cache();
	\DeVorba\Plugin::keep_previous_defaults();
	devorba_assert_eq( get_option( Settings::OPTION )['media_duplicate'] ?? null, 1, 'stored settings without the key keep media copies on' );

	// A value the user chose stays.
	$stored['media_duplicate'] = 0;
	update_option( Settings::OPTION, $stored );
	\DeVorba\Plugin::keep_previous_defaults();
	devorba_assert_eq( get_option( Settings::OPTION )['media_duplicate'] ?? null, 0, 'an explicit value is kept' );

	// A new install has no stored settings: nothing is written.
	delete_option( Settings::OPTION );
	\DeVorba\Plugin::keep_previous_defaults();
	devorba_assert_eq( get_option( Settings::OPTION, 'none' ), 'none', 'a new install stores nothing' );
}

function test_existing_install_is_migrated_on_update() {
	$stored = Settings::get();
	unset( $stored['media_duplicate'] );
	update_option( Settings::OPTION, $stored );
	update_option( 'devorba_version', '0.4.0' );
	Settings::flush_cache();
	\DeVorba\Plugin::maybe_upgrade();
	devorba_assert_eq( Settings::get()['media_duplicate'], 1, 'an update from an older version keeps media copies on' );
}

/**
 * Review: the ACF/SCF options fallback, on by default in 0.5.1, stays off on sites upgraded from
 * 0.5.0 that already store per-language option values (nothing changes on their pages), with a
 * one-time notice about the new setting.
 */
function test_upgrade_keeps_options_without_fallback_on_multilingual_sites() {
	devorba_test_langs( array( 'ro', 'en' ) );
	$stored = get_option( Settings::OPTION );
	unset( $stored['acf_options_fallback'], $stored['media_duplicate'] );
	update_option( Settings::OPTION, $stored );
	update_option( 'options_en_phone', '+44 1' );
	delete_option( \DeVorba\Plugin::OPTIONS_FALLBACK_NOTICE );
	Settings::flush_cache();
	\DeVorba\Plugin::keep_previous_defaults();
	devorba_assert_eq( Settings::get()['acf_options_fallback'], 0, 'per-language values stored: the fallback stays off' );
	devorba_assert_eq( (int) get_option( \DeVorba\Plugin::OPTIONS_FALLBACK_NOTICE ), 1, 'a notice is pending' );

	delete_option( 'options_en_phone' );
	delete_option( \DeVorba\Plugin::OPTIONS_FALLBACK_NOTICE );
	unset( $stored['acf_options_fallback'] );
	update_option( Settings::OPTION, $stored );
	Settings::flush_cache();
	\DeVorba\Plugin::keep_previous_defaults();
	devorba_assert_eq( Settings::get()['acf_options_fallback'], 1, 'no per-language values: the fallback is on' );
	devorba_assert_eq( get_option( \DeVorba\Plugin::OPTIONS_FALLBACK_NOTICE, 'none' ), 'none', 'and no notice' );

	delete_option( Settings::OPTION );
	Settings::flush_cache();
	\DeVorba\Plugin::keep_previous_defaults();
	devorba_assert_eq( Settings::get()['acf_options_fallback'], 1, 'a new install: on' );
}

function test_options_fallback_notice_shows_once_and_is_dismissed() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	devorba_test_settings( array( 'acf_options_fallback' => 0 ) );
	update_option( \DeVorba\Plugin::OPTIONS_FALLBACK_NOTICE, 1 );
	$_GET['page'] = 'devorba-settings';
	ob_start();
	\DeVorba\Admin\UpgradeNotices::options_fallback();
	$html = (string) ob_get_clean();
	devorba_assert( false !== strpos( $html, 'Fill empty option fields from the default language' ), 'names the setting' );
	devorba_assert( false !== strpos( $html, 'devorba_dismiss_options_fallback' ), 'with a dismiss link' );
	$_GET['page'] = 'something-else';
	ob_start();
	\DeVorba\Admin\UpgradeNotices::options_fallback();
	devorba_assert_eq( (string) ob_get_clean(), '', 'not on other screens' );
	\DeVorba\Admin\UpgradeNotices::dismiss_options_fallback( false );
	devorba_assert_eq( get_option( \DeVorba\Plugin::OPTIONS_FALLBACK_NOTICE, 'none' ), 'none', 'dismissed for good' );
	$_GET['page'] = 'devorba-settings';
	ob_start();
	\DeVorba\Admin\UpgradeNotices::options_fallback();
	devorba_assert_eq( (string) ob_get_clean(), '', 'not shown again' );
}

function test_options_fallback_notice_hidden_once_the_setting_is_on() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_admin_user( 'administrator' );
	devorba_test_settings( array( 'acf_options_fallback' => 1 ) );
	update_option( \DeVorba\Plugin::OPTIONS_FALLBACK_NOTICE, 1 );
	$_GET['page'] = 'devorba-settings';
	ob_start();
	\DeVorba\Admin\UpgradeNotices::options_fallback();
	devorba_assert_eq( (string) ob_get_clean(), '', 'the setting is on already: no notice' );
}
