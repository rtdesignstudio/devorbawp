<?php
/**
 * 0.9.2 re-pilot: admin texts registered in WPML String Translation (option
 * _icl_admin_option_names), without a wpml-config.xml declaring them, are translated after the
 * import: the import keeps them as admin-text declarations of DeVorbaWP (merged into the config),
 * so Strings\Options serves their imported translations.
 */
use DeVorba\Config\Reader;
use DeVorba\Core\Settings;
use DeVorba\Import\Engine;
use DeVorba\Import\Steps\SettingsStep;
use DeVorba\Strings\Gettext;
use DeVorba\Strings\Options;
use DeVorba\Strings\Store;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

/**
 * The theme_mods option of the active theme.
 */
function devorba_iat_mods_option(): string {
	return 'theme_mods_' . get_option( 'stylesheet' );
}

/**
 * A WPML site (ro default, en) whose String Translation registered two theme mods (one nested)
 * and a key of a made-up plugin option; their en translations are imported strings.
 */
function devorba_iat_site( bool $declared = true ): void {
	Seed::site( array( 'ro', 'en' ) );
	$mods = devorba_iat_mods_option();
	update_option(
		$mods,
		array_merge(
			(array) get_option( $mods, array() ),
			array(
				'copyright_txt' => 'Drepturi rezervate',
				'nested'        => array( 'k' => 'Adresa', 'other' => 'Alt' ),
				'not_declared'  => 'Neatins',
			)
		)
	);
	update_option( 'acme_contact', array( 'phone' => 'Telefon RO', 'fax' => 'Fax RO' ) );
	if ( $declared ) {
		update_option(
			'_icl_admin_option_names',
			array(
				$mods          => array(
					'copyright_txt' => 1,
					'nested'        => array( 'k' => 1 ),
					''              => 1,
				),
				'acme_contact' => array( 'phone' => '1' ),
				'empty_one'    => array(),
			)
		);
	}
	foreach (
		array(
			array( 'admin_texts_' . $mods, '[' . $mods . ']copyright_txt', 'Drepturi rezervate', 'All rights reserved' ),
			array( 'admin_texts_' . $mods, '[' . $mods . '][nested]k', 'Adresa', 'Address' ),
			array( 'admin_texts_' . $mods, '[' . $mods . ']not_declared', 'Neatins', 'NOT DECLARED' ),
			array( 'admin_texts_acme_contact', '[acme_contact]phone', 'Telefon RO', 'Phone EN' ),
		) as $s
	) {
		$id = Store::register( $s[0], $s[1], $s[2] );
		Store::set_translation( $id, 'en', $s[3] );
	}
}

/**
 * The next request: the config is read again and Options hooks its declarations.
 */
function devorba_iat_next_request( string $path ): void {
	Reader::flush();
	Options::reset();
	unset( $GLOBALS['current_screen'] );
	Gettext::reset();
	devorba_test_request( $path );
}

function devorba_iat_cleanup(): void {
	delete_option( SettingsStep::ADMIN_TEXTS_OPTION );
	Reader::flush();
	Options::reset();
}

function test_import_declares_wpml_admin_texts() {
	devorba_iat_site();
	$state = SettingsStep::run( Engine::defaults(), 200 );
	$mods  = devorba_iat_mods_option();
	try {
		devorba_assert_eq(
			get_option( SettingsStep::ADMIN_TEXTS_OPTION ),
			array(
				$mods          => array( 'copyright_txt' => true, 'nested' => array( 'k' => true ) ),
				'acme_contact' => array( 'phone' => true ),
			),
			'stored as declarations (every level, any option; empty names and options dropped)'
		);
		devorba_assert_eq( $state['report']['settings']['admin_texts'] ?? null, array( $mods => 2, 'acme_contact' => 1 ), 'the report counts them per option' );
		$conf = Reader::load();
		devorba_assert_eq( $conf['admin_texts'][ $mods ] ?? null, array( 'copyright_txt' => true, 'nested' => array( 'k' => true ) ), 'merged into the config' );

		devorba_iat_next_request( '/en/' );
		devorba_assert_eq( get_theme_mod( 'copyright_txt' ), 'All rights reserved', 'en: get_theme_mod gives the imported translation' );
		devorba_assert_eq( get_theme_mod( 'nested' ), array( 'k' => 'Address', 'other' => 'Alt' ), 'en: a nested key too, the others as stored' );
		devorba_assert_eq( get_theme_mod( 'not_declared' ), 'Neatins', 'en: a key WPML did not register stays as stored' );
		devorba_assert_eq( get_option( 'acme_contact' ), array( 'phone' => 'Phone EN', 'fax' => 'Fax RO' ), 'en: any option, not only theme mods' );

		devorba_iat_next_request( '/' );
		devorba_assert_eq( get_theme_mod( 'copyright_txt' ), 'Drepturi rezervate', 'ro: unchanged' );

		// A config file declaring the same option is merged with them (deep merge).
		$file = wp_tempnam( 'devorba-config.xml' );
		file_put_contents( $file, '<wpml-config><admin-texts><key name="acme_contact"><key name="fax"/></key></admin-texts></wpml-config>' );
		$files = static function () use ( $file ) {
			return array( $file );
		};
		add_filter( 'devorba/config_files', $files );
		Reader::flush();
		devorba_assert_eq( Reader::get()['admin_texts']['acme_contact'] ?? null, array( 'phone' => true, 'fax' => true ), 'deep-merged with the config files' );
		remove_filter( 'devorba/config_files', $files );
		Reader::flush();
		wp_delete_file( $file );

		// Removed by deleting the option (documented): the config forgets them.
		delete_option( SettingsStep::ADMIN_TEXTS_OPTION );
		devorba_assert( ! isset( Reader::get()['admin_texts'][ $mods ] ), 'deleting the option drops the declarations' );
	} finally {
		devorba_iat_cleanup();
	}
}

function test_import_without_wpml_admin_texts_changes_nothing() {
	devorba_iat_site( false );
	Reader::flush();
	$before = Reader::get();
	$state  = SettingsStep::run( Engine::defaults(), 200 );
	try {
		devorba_assert_eq( get_option( SettingsStep::ADMIN_TEXTS_OPTION, 'none' ), 'none', 'nothing stored' );
		devorba_assert( ! isset( $state['report']['settings']['admin_texts'] ), 'nothing in the report' );
		Reader::flush();
		devorba_assert_eq( Reader::get(), $before, 'the config is unchanged' );
		devorba_iat_next_request( '/en/' );
		devorba_assert_eq( get_theme_mod( 'copyright_txt' ), 'Drepturi rezervate', 'en: not translated (not declared)' );
		// The cached config is read without a query on the front end.
		Reader::get();
		add_filter( 'devorba/config_revalidate', '__return_false' );
		$q   = 0;
		$spy = static function ( $sql ) use ( &$q ) {
			$q++;
			return $sql;
		};
		add_filter( 'query', $spy );
		$conf = Reader::load();
		remove_filter( 'query', $spy );
		remove_filter( 'devorba/config_revalidate', '__return_false' );
		devorba_assert_eq( $q, 0, 'front end: the cached config costs no query' );
		devorba_assert_eq( $conf, $before, 'and is the same' );
	} finally {
		devorba_iat_cleanup();
	}
}

function test_import_reruns_drop_admin_texts_gone_from_wpml() {
	devorba_iat_site();
	SettingsStep::run( Engine::defaults(), 200 );
	delete_option( '_icl_admin_option_names' );
	SettingsStep::run( Engine::defaults(), 200 );
	devorba_assert_eq( get_option( SettingsStep::ADMIN_TEXTS_OPTION, 'none' ), 'none', 'a new import without them removes them' );
	devorba_iat_cleanup();
}

function test_dry_run_and_report_list_wpml_admin_texts() {
	devorba_iat_site();
	$mods = devorba_iat_mods_option();
	$a    = \DeVorba\Import\Analysis::run();
	devorba_assert_eq( $a['admin_texts'] ?? null, array( $mods => 2, 'acme_contact' => 1 ), 'the analysis counts them per option' );
	$rows = array();
	foreach ( \DeVorba\Cli\ImportCommand::analysis_rows( $a ) as $r ) {
		if ( 0 === strpos( $r['section'], 'Admin texts' ) ) {
			$rows[ $r['item'] ] = $r['value'];
		}
	}
	devorba_assert_eq( $rows, array( $mods => '2', 'acme_contact' => '1' ), 'one dry-run row per option' );
	$lines = \DeVorba\Import\ReportNotes::lines( array( 'settings' => array( 'admin_texts' => array( $mods => 2, 'acme_contact' => 1 ) ) ) );
	$text  = implode( "\n", $lines );
	devorba_assert( false !== strpos( $text, $mods ) && false !== strpos( $text, 'acme_contact' ) && false !== strpos( $text, SettingsStep::ADMIN_TEXTS_OPTION ), 'the report names the options and how to remove them: ' . $text );
}

function test_cancel_restores_imported_admin_texts() {
	global $wpdb;
	devorba_iat_site();
	$mods = devorba_iat_mods_option();
	foreach ( array( 'absent' => null, 'present' => array( 'old_option' => array( 'k' => true ) ) ) as $case => $previous ) {
		delete_option( SettingsStep::ADMIN_TEXTS_OPTION );
		if ( null !== $previous ) {
			add_option( SettingsStep::ADMIN_TEXTS_OPTION, $previous, '', false );
		}
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name IN ('" . Engine::STATE . "', 'devorba_migrated_at')" );
		wp_cache_flush();
		$engine = new Engine();
		$engine->start( array() );
		SettingsStep::run( $engine->state(), 200 );
		devorba_assert( isset( get_option( SettingsStep::ADMIN_TEXTS_OPTION )[ $mods ] ), "{$case}: the step wrote them" );
		$engine->cancel();
		wp_cache_flush();
		devorba_assert_eq( get_option( SettingsStep::ADMIN_TEXTS_OPTION, 'none' ), null === $previous ? 'none' : $previous, "{$case}: cancel puts the option back as it was" );
	}
	devorba_iat_cleanup();
}

function test_dry_run_skips_admin_texts_a_config_file_declares() {
	devorba_iat_site();
	$mods = devorba_iat_mods_option();
	$file = wp_tempnam( 'devorba-config.xml' );
	file_put_contents( $file, '<wpml-config><admin-texts><key name="acme_contact"><key name="phone"/></key></admin-texts></wpml-config>' );
	$files = static function () use ( $file ) {
		return array( $file );
	};
	add_filter( 'devorba/config_files', $files );
	Reader::flush();
	try {
		$a = \DeVorba\Import\Analysis::run();
		devorba_assert_eq( $a['admin_texts'] ?? null, array( $mods => 2 ), 'an option a config file declares (same keys) is not counted' );
	} finally {
		remove_filter( 'devorba/config_files', $files );
		Reader::flush();
		wp_delete_file( $file );
	}
}

function test_import_skips_stray_names_and_untranslated_config_leaves() {
	Seed::site( array( 'ro', 'en' ) );
	update_option( 'acme_seo', array( 'title' => 'Titlu', 'unused' => 'x', 'deep' => array( 'k' => 'Adânc' ), 'item_1' => 'Unu' ) );
	update_option( 'acme_plain', 'Text simplu' );
	update_option(
		'_icl_admin_option_names',
		array(
			0             => false,
			'7'           => array( 'k' => 1 ),
			'acme_no'     => false,
			'acme_null'   => null,
			'acme_plain'  => false,
			'acme_hand'   => 1,
			'acme_seo'    => array( 'title' => false, 'unused' => false, 'deep' => array( 'k' => false ), 'item_*' => false, 'none_*' => false, 'hand' => 1, 0 => 1 ),
			'gone_plugin' => array( 'title' => false, 'other' => array( 'k' => false ) ),
		)
	);
	Seed::string( 'admin_texts_acme_seo', '[acme_seo]title', 'Titlu', array( 'en' => 'Title' ) );
	Seed::string( 'admin_texts_acme_seo', '[acme_seo]unused', 'x' );
	Seed::string( 'admin_texts_acme_seo', '[acme_seo][deep]k', 'Adânc', array( 'en' => 'Deep' ) );
	Seed::string( 'admin_texts_acme_seo', '[acme_seo]item_1', 'Unu', array( 'en' => 'One' ) );
	Seed::string( 'admin_texts_acme_plain', 'acme_plain', 'Text simplu', array( 'en' => 'Plain text' ) );
	$state = SettingsStep::run( Engine::defaults(), 200 );
	try {
		$want = array(
			'acme_plain' => true,
			'acme_hand'  => true,
			'acme_seo'   => array( 'title' => true, 'deep' => array( 'k' => true ), 'item_*' => true, 'hand' => true, 0 => true ),
		);
		devorba_assert_eq( get_option( SettingsStep::ADMIN_TEXTS_OPTION ), $want, 'no stray "0", no key of a config file without a translation; those with one are kept' );
		devorba_assert_eq( $state['report']['settings']['admin_texts'], array( 'acme_plain' => 1, 'acme_hand' => 1, 'acme_seo' => 5 ), 'the report does not name them' );
		devorba_assert_eq( array_keys( \DeVorba\Import\Analysis::run()['admin_texts'] ), array( 'acme_plain', 'acme_hand', 'acme_seo' ), 'nor does the dry run' );
		devorba_test_langs( array( 'ro', 'en' ) );
		\DeVorba\Import\Steps\StringsStep::run( array(), 200 );
		devorba_iat_next_request( '/en/' );
		devorba_assert_eq( get_option( 'acme_seo' ), array( 'title' => 'Title', 'unused' => 'x', 'deep' => array( 'k' => 'Deep' ), 'item_1' => 'One' ), 'the imported translations of false keys are shown' );
		devorba_assert_eq( get_option( 'acme_plain' ), 'Plain text', 'of a plain option too' );
	} finally {
		devorba_iat_cleanup();
	}
}

function test_update_cleans_the_stored_stray_admin_text() {
	$version = get_option( 'devorba_version' );
	foreach ( array( 'with others' => array( 'acme' => array( 'k' => true, 0 => true ) ), 'alone' => array() ) as $case => $rest ) {
		delete_option( SettingsStep::ADMIN_TEXTS_OPTION );
		add_option( SettingsStep::ADMIN_TEXTS_OPTION, array( 0 => true ) + $rest, '', false );
		Reader::flush();
		devorba_assert( ! isset( Reader::get()['admin_texts'][0] ), "{$case}: not declared even before the clean-up" );
		update_option( 'devorba_version', '0.9.2-old' );
		\DeVorba\Plugin::maybe_upgrade();
		devorba_assert_eq( get_option( SettingsStep::ADMIN_TEXTS_OPTION, 'none' ), $rest ? $rest : 'none', "{$case}: the update removes it" );
	}
	update_option( 'devorba_version', $version );
	devorba_iat_cleanup();
}

function test_import_keeps_a_config_leaf_under_a_wildcard_option() {
	Seed::site( array( 'ro', 'en' ) );
	update_option( 'acme_one_settings', array( 'title' => 'Titlu', 'other' => 'Alt' ) );
	update_option( 'acme_plain_one', 'Text' );
	update_option(
		'_icl_admin_option_names',
		array(
			'acme_*_settings' => array( 'title' => false, 'other' => false ),
			'acme_plain_*'    => false,
			'gone_*_settings' => array( 'title' => false ),
		)
	);
	Seed::string( 'admin_texts_acme_one_settings', '[acme_one_settings]title', 'Titlu', array( 'en' => 'Title' ) );
	Seed::string( 'admin_texts_acme_plain_one', 'acme_plain_one', 'Text', array( 'en' => 'Text EN' ) );
	try {
		SettingsStep::run( Engine::defaults(), 200 );
		devorba_assert_eq( get_option( SettingsStep::ADMIN_TEXTS_OPTION ), array( 'acme_*_settings' => array( 'title' => true ), 'acme_plain_*' => true ), 'wildcard options keep the leaves with a translation, only those' );
		devorba_test_langs( array( 'ro', 'en' ) );
		\DeVorba\Import\Steps\StringsStep::run( array(), 200 );
		devorba_iat_next_request( '/en/' );
		devorba_assert_eq( get_option( 'acme_one_settings' ), array( 'title' => 'Title', 'other' => 'Alt' ), 'and it is shown' );
	} finally {
		devorba_iat_cleanup();
	}
}
