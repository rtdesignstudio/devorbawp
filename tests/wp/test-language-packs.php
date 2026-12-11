<?php
/**
 * A pilot migration: ru_RU was not installed, so /ru/ showed WordPress texts in English. Adding a
 * language offers to install the WordPress, plugin and theme translations of its locale.
 * No network: api.wordpress.org and the downloads are answered by pre_http_request.
 */
use DeVorba\Admin\LanguagePacks;
use DeVorba\Admin\Rest;

/**
 * A zip holding $files (name => contents), as a translation package.
 */
function devorba_lp_zip( array $files ): string {
	$path = wp_tempnam( 'devorba-lp' ) . '.zip';
	$zip  = new ZipArchive();
	$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $files as $name => $contents ) {
		$zip->addFromString( $name, $contents );
	}
	$zip->close();
	return $path;
}

/**
 * Fake api.wordpress.org: ru_RU exists for core, Contact Form 7 and the active theme; nothing for
 * the other plugins. Records the requests in $GLOBALS['devorba_lp_requests'].
 */
function devorba_lp_mock( $pre, $args, $url ) {
	$GLOBALS['devorba_lp_requests'][] = $url;
	$theme = get_stylesheet();
	if ( false !== strpos( $url, 'api.wordpress.org/translations/' ) ) {
		$type = preg_match( '#translations/(core|plugins|themes)/#', $url, $m ) ? $m[1] : '';
		$slug = is_array( $args['body'] ?? null ) && isset( $args['body']['slug'] ) ? (string) $args['body']['slug'] : '';
		$list = array();
		if ( 'core' === $type || ( 'plugins' === $type && 'contact-form-7' === $slug ) || ( 'themes' === $type && $theme === $slug ) ) {
			$list[] = array(
				'language'     => 'ru_RU',
				'version'      => '1.0',
				'updated'      => '2026-01-01 00:00:00',
				'english_name' => 'Russian',
				'native_name'  => 'Русский',
				'package'      => 'https://downloads.wordpress.org/translation/' . $type . '/' . ( $slug ? $slug . '/' : '' ) . '1.0/ru_RU.zip',
				'iso'          => array( 'ru', 'rus' ),
				'strings'      => array( 'continue' => 'Продолжить' ),
			);
		}
		return array( 'headers' => array(), 'body' => wp_json_encode( array( 'translations' => $list ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	if ( false !== strpos( $url, 'downloads.wordpress.org/translation/' ) ) {
		if ( false !== strpos( $url, '/core/' ) ) {
			$name = 'ru_RU';
		} elseif ( false !== strpos( $url, '/plugins/' ) ) {
			$name = 'contact-form-7-ru_RU';
		} else {
			$name = $theme . '-ru_RU';
		}
		$zip = devorba_lp_zip( array( $name . '.mo' => ( new MO() )->export(), $name . '.po' => "msgid \"\"\nmsgstr \"\"\n" ) );
		copy( $zip, $args['filename'] );
		unlink( $zip );
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] );
	}
	return new WP_Error( 'devorba_lp_offline', 'No network in tests: ' . $url );
}

function devorba_lp_cleanup(): void {
	$theme = get_stylesheet();
	foreach ( array( WP_LANG_DIR . '/ru_RU', WP_LANG_DIR . '/plugins/contact-form-7-ru_RU', WP_LANG_DIR . '/themes/' . $theme . '-ru_RU' ) as $base ) {
		foreach ( array( '.mo', '.po', '.l10n.php' ) as $ext ) {
			if ( file_exists( $base . $ext ) ) {
				unlink( $base . $ext ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
	}
	foreach ( array( WP_LANG_DIR . '/plugins', WP_LANG_DIR . '/themes', WP_LANG_DIR . '/upgrade', WP_LANG_DIR ) as $dir ) {
		if ( is_dir( $dir ) ) {
			@rmdir( $dir ); // phpcs:ignore
		}
	}
	delete_site_transient( 'available_translations' );
	wp_clean_update_cache();
}

function test_missing_language_packs_are_offered() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_admin_user( 'administrator' );
	$missing = LanguagePacks::missing();
	devorba_assert_eq( array_column( $missing, 'locale' ), array( 'ro_RO', 'ru_RU' ), 'ro_RO and ru_RU are not installed (en_US is built in)' );
	devorba_assert_eq( $missing[1]['name'] ?? null, 'Русский', 'with the language name' );

	$r = devorba_ar_rest( 'GET', '/settings' );
	devorba_assert_eq( array_column( (array) ( $r->get_data()['languagePacks'] ?? array() ), 'locale' ), array( 'ro_RO', 'ru_RU' ), 'GET /settings lists them' );
	$r = devorba_ar_rest( 'POST', '/settings/languages', array( 'languages' => array( 'ro', 'en' ), 'default_language' => 'ro' ) );
	devorba_assert_eq( array_column( (array) ( $r->get_data()['languagePacks'] ?? array() ), 'locale' ), array( 'ro_RO' ), 'the save answers with the new list' );

	$cannot = static function ( $caps, $cap ) {
		return 'install_languages' === $cap ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $cannot, 10, 2 );
	devorba_assert_eq( LanguagePacks::missing(), array(), 'without install_languages nothing is offered' );
	remove_filter( 'map_meta_cap', $cannot, 10 );
}

function test_language_packs_installed_without_network() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_admin_user( 'administrator' );
	$GLOBALS['devorba_lp_requests'] = array();
	add_filter( 'pre_http_request', 'devorba_lp_mock', 10, 3 );
	try {
		$r = devorba_ar_rest( 'POST', '/language-packs', array( 'locale' => 'ru_RU' ) );
		devorba_assert_eq( $r->get_status(), 200, 'installed: ' . wp_json_encode( $r->get_data() ) );
		$data = $r->get_data();
		devorba_assert( in_array( 'WordPress', $data['installed'] ?? array(), true ), 'WordPress installed' );
		devorba_assert( in_array( 'Contact Form 7', $data['installed'] ?? array(), true ), 'Contact Form 7 installed' );
		devorba_assert( in_array( (string) wp_get_theme()->get( 'Name' ), $data['installed'] ?? array(), true ), 'the theme installed' );
		devorba_assert( in_array( 'Akismet Anti-spam: Spam Protection', $data['unavailable'] ?? array(), true ), 'a plugin without translations is reported unavailable' );
		devorba_assert( file_exists( WP_LANG_DIR . '/ru_RU.mo' ), 'core file in place' );
		devorba_assert( file_exists( WP_LANG_DIR . '/plugins/contact-form-7-ru_RU.mo' ), 'plugin file in place' );
		devorba_assert( in_array( 'ru_RU', get_available_languages(), true ), 'WordPress sees ru_RU' );
		devorba_assert_eq( array_column( (array) ( $data['languagePacks'] ?? array() ), 'locale' ), array( 'ro_RO' ), 'ru_RU no longer offered' );
		foreach ( $GLOBALS['devorba_lp_requests'] as $url ) {
			devorba_assert( false !== strpos( $url, 'wordpress.org' ), 'only wordpress.org was asked: ' . $url );
		}

		$r = devorba_ar_rest( 'POST', '/language-packs', array( 'locale' => 'de_DE' ) );
		devorba_assert_eq( $r->get_status(), 400, 'only the locale of an active language' );
		devorba_admin_user( 'editor' );
		devorba_assert_eq( devorba_ar_rest( 'POST', '/language-packs', array( 'locale' => 'ru_RU' ) )->get_status(), 403, 'an editor is refused' );
	} finally {
		remove_filter( 'pre_http_request', 'devorba_lp_mock', 10 );
		devorba_lp_cleanup();
	}
}

/**
 * Review: without a connection to WordPress.org everything is reported as failed (not as
 * "no translation there"), and the HTTP fallback warning of translations_api() stays out of the
 * REST answer.
 */
function test_language_packs_offline_are_failed_not_unavailable() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_admin_user( 'administrator' );
	$offline = static function () {
		return new WP_Error( 'http_request_failed', 'offline' );
	};
	add_filter( 'pre_http_request', $offline );
	$warnings = array();
	set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		static function ( $errno, $message ) use ( &$warnings ) {
			$warnings[] = $message;
			return true;
		}
	);
	try {
		delete_site_transient( 'available_translations' );
		$r    = devorba_ar_rest( 'POST', '/language-packs', array( 'locale' => 'ru_RU' ) );
		$data = $r->get_data();
		devorba_assert_eq( $r->get_status(), 200, 'answered' );
		devorba_assert( in_array( 'WordPress', $data['failed'] ?? array(), true ), 'WordPress failed' );
		devorba_assert( in_array( 'Contact Form 7', $data['failed'] ?? array(), true ), 'a plugin failed' );
		devorba_assert_eq( $data['unavailable'] ?? null, array(), 'nothing reported as missing on WordPress.org' );
		devorba_assert_eq( $data['unreachable'] ?? null, true, 'says WordPress.org could not be reached' );
		devorba_assert_eq( $warnings, array(), 'no PHP warning leaked' );
	} finally {
		restore_error_handler();
		remove_filter( 'pre_http_request', $offline );
		devorba_lp_cleanup();
	}
}

/**
 * Re-test: BiscuitWP (two main files in one folder) was listed twice; one translations request
 * per plugin folder.
 */
function test_language_packs_one_entry_per_plugin_folder() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_admin_user( 'administrator' );
	$dir = WP_PLUGIN_DIR . '/zz-two';
	wp_mkdir_p( $dir );
	file_put_contents( $dir . '/zz-two.php', "<?php\n/**\n * Plugin Name: Zz Two\n */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	file_put_contents( $dir . '/zz-other.php', "<?php\n/**\n * Plugin Name: Zz Two\n */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	wp_cache_delete( 'plugins', 'plugins' );
	$GLOBALS['devorba_lp_requests'] = array();
	add_filter( 'pre_http_request', 'devorba_lp_mock', 10, 3 );
	try {
		$data = devorba_ar_rest( 'POST', '/language-packs', array( 'locale' => 'ru_RU' ) )->get_data();
		devorba_assert_eq( count( array_keys( $data['unavailable'] ?? array(), 'Zz Two', true ) ), 1, 'listed once' );
	} finally {
		remove_filter( 'pre_http_request', 'devorba_lp_mock', 10 );
		devorba_lp_cleanup();
		unlink( $dir . '/zz-two.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		unlink( $dir . '/zz-other.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		wp_cache_delete( 'plugins', 'plugins' );
		\DeVorba\Strings\Sources::flush_installed();
	}
}
