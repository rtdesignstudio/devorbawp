<?php
/**
 * Re-test: BiscuitWP's 57 strings were "untranslated" in en/ru although the plugin ships its own
 * translations (its banner was right in ru). A string an installed translation file of its own
 * domain translates (the plugin's or theme's languages folder, or wp-content/languages) counts as
 * translated and is shown as such, still overridable.
 */
use DeVorba\Strings\OwnFiles;
use DeVorba\Strings\Sources;
use DeVorba\Strings\Store;

function devorba_own_mo( string $path, array $map ): void {
	wp_mkdir_p( dirname( $path ) );
	$mo = new MO();
	foreach ( $map as $key => $translated ) {
		$parts = explode( "\4", $key );
		$entry = 2 === count( $parts ) ? array( 'context' => $parts[0], 'singular' => $parts[1] ) : array( 'singular' => $key );
		$mo->add_entry( new Translation_Entry( $entry + array( 'translations' => array( $translated ) ) ) );
	}
	$mo->export_to_file( $path );
}

function test_strings_translated_by_their_own_file_count_as_translated() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	$made = devorba_sources_write_files(
		WP_PLUGIN_DIR,
		array( 'zz-own/zz-own.php' => "<?php\n/**\n * Plugin Name: Zz Own\n * Text Domain: zz-own\n */\n__( 'Zz accept', 'zz-own' );\n__( 'Zz other', 'zz-own' );\n_x( 'Zz post', 'verb', 'zz-own' );\n" )
	);
	$file = WP_PLUGIN_DIR . '/zz-own/languages/zz-own-ru_RU.mo';
	devorba_own_mo( $file, array( 'Zz accept' => 'Принять', "verb\4Zz post" => 'Отправить' ) );
	try {
		( new \DeVorba\Cli\StringsCommand() )->run( array( 'plugin' => 'zz-own' ) );
		OwnFiles::flush();
		$accept = (int) Store::find( 'zz-own', md5( 'Zz accept' ) )['id'];
		$other  = (int) Store::find( 'zz-own', md5( 'Zz other' ) )['id'];

		$stats = Sources::stats( true );
		devorba_assert_eq( $stats['zz-own']['translated']['ru'] ?? 0, 2, 'ru: two strings translated by the plugin\'s own file (context too)' );
		devorba_assert_eq( $stats['zz-own']['translated']['en'] ?? 0, 0, 'en: no file' );
		devorba_assert_eq( Store::count_untranslated( array( $accept ), array( 'ru' ) ), 0, 'not untranslated in ru' );
		devorba_assert_eq( Store::count_untranslated( array( $other ), array( 'ru' ) ), 1, 'the other one is' );

		devorba_admin_user( 'administrator' );
		$untranslated = wp_list_pluck( (array) devorba_ar_rest( 'GET', '/strings', array( 'source' => 'plugin:zz-own/zz-own.php', 'status' => 'untranslated', 'lang' => 'ru' ) )->get_data()['items'], 'value' );
		devorba_assert_eq( $untranslated, array( 'Zz other' ), 'the Untranslated list leaves them out' );
		$items = array_column( (array) devorba_ar_rest( 'GET', '/strings', array( 'source' => 'plugin:zz-own/zz-own.php', 'status' => 'translated', 'lang' => 'ru' ) )->get_data()['items'], null, 'value' );
		devorba_assert_eq( array_keys( $items ), array( 'Zz accept', 'Zz post' ), 'the Translated list has them' );
		devorba_assert_eq( (array) $items['Zz accept']['own'], array( 'ru' => 'Принять' ), 'with the text of the plugin\'s file' );

		// Marked admin only: out of the numbers at once.
		OwnFiles::map( 'ru' );
		Store::set_scope( array( $accept ), 'admin' );
		devorba_assert_eq( isset( OwnFiles::map( 'ru' )[ $accept ] ), false, 'the map is recomputed after a mark' );
		Store::set_scope( array( $accept ), 'auto' );

		// A translation saved here wins and is counted once.
		Store::set_translation( $accept, 'ru', 'Принимаю' );
		devorba_assert_eq( Sources::stats( true )['zz-own']['translated']['ru'] ?? 0, 2, 'counted once' );
		$items = array_column( (array) devorba_ar_rest( 'GET', '/strings', array( 'source' => 'plugin:zz-own/zz-own.php', 'lang' => 'ru' ) )->get_data()['items'], null, 'value' );
		devorba_assert_eq( (array) $items['Zz accept']['own'], array(), 'no hint once translated here' );

		// A language pack in wp-content/languages/plugins counts too.
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		devorba_own_mo( WP_LANG_DIR . '/plugins/zz-own-ru_RU.mo', array( 'Zz other' => 'Другое' ) );
		OwnFiles::flush();
		devorba_assert_eq( Store::count_untranslated( array( $other ), array( 'ru' ) ), 0, 'a language pack translates it' );
	} finally {
		foreach ( array( WP_PLUGIN_DIR . '/zz-own/languages/zz-own-ru_RU.mo', WP_LANG_DIR . '/plugins/zz-own-ru_RU.mo' ) as $path ) {
			if ( file_exists( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		@rmdir( WP_PLUGIN_DIR . '/zz-own/languages' ); // phpcs:ignore
		@rmdir( WP_LANG_DIR . '/plugins' ); // phpcs:ignore
		@rmdir( WP_LANG_DIR ); // phpcs:ignore
		foreach ( $made as $path ) {
			is_dir( $path ) ? @rmdir( $path ) : @unlink( $path ); // phpcs:ignore
		}
		wp_cache_delete( 'plugins', 'plugins' );
		Sources::flush_installed();
	}
}
