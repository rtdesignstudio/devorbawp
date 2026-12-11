<?php
use DeVorba\Strings\Store;

function devorba_strings_queries( callable $fn ): int {
	global $wpdb;
	$before = $wpdb->num_queries;
	$fn();
	return $wpdb->num_queries - $before;
}

function test_register_upsert_and_find() {
	devorba_test_langs();
	// Values are updated only outside front-end requests (U8): run as an admin screen.
	set_current_screen( 'dashboard' );
	$id = Store::register( 'theme', 'hello', 'Hello', 'ctx' );
	devorba_assert( $id > 0, 'register returns an id' );
	devorba_assert_eq( Store::register( 'theme', 'hello', 'Hello', 'ctx' ), $id, 'same key returns the same id' );
	$row = Store::find( 'theme', 'hello', 'ctx' );
	devorba_assert_eq( (int) $row['id'], $id, 'find returns the row' );
	devorba_assert_eq( $row['value'], 'Hello', 'value stored' );
	devorba_assert_eq( $row['lang'], 'ro', 'empty lang means the default language' );
	devorba_assert_eq( Store::find( 'theme', 'hello' ), null, 'context is part of the key' );
	Store::map( 'en' );
	$v = Store::version();
	Store::register( 'theme', 'hello', 'Hello', 'ctx' );
	devorba_assert_eq( Store::version(), $v, 'unchanged register does not bump the version' );
	Store::map( 'en' );
	devorba_assert_eq( Store::register( 'theme', 'hello', 'Hello again', 'ctx' ), $id, 'changed value keeps the id' );
	devorba_assert_eq( Store::find( 'theme', 'hello', 'ctx' )['value'], 'Hello again', 'value updated' );
	devorba_assert( Store::version() !== $v, 'changed register bumps the version' );
	devorba_assert_eq( Store::gettext_name( 'Read more' ), md5( 'Read more' ), 'gettext name is md5 of the text' );
}

function test_set_and_delete_translation() {
	devorba_test_langs();
	$id = Store::register( 'theme', 'bye', 'Bye' );
	devorba_assert( Store::set_translation( $id, 'en', 'Goodbye' ), 'set_translation succeeds' );
	devorba_assert_eq( Store::map( 'en' )['theme']['']['bye'], 'Goodbye', 'translation in the map' );
	Store::set_translation( $id, 'en', 'See you' );
	devorba_assert_eq( Store::map( 'en' )['theme']['']['bye'], 'See you', 'translation updated in place' );
	devorba_assert( Store::set_translation( $id, 'en', '' ), 'empty value succeeds' );
	devorba_assert( ! isset( Store::map( 'en' )['theme'] ), 'empty value removes the translation' );
	devorba_assert( ! Store::set_translation( 999999, 'en', 'x' ), 'unknown string fails' );
	Store::set_translation( $id, 'ru', 'Poka' );
	Store::delete( $id );
	devorba_assert_eq( Store::find( 'theme', 'bye' ), null, 'string deleted' );
	devorba_assert_eq( Store::map( 'ru' ), array(), 'translations deleted with the string' );
}

function test_map_single_query_and_cached() {
	devorba_test_langs();
	$id = Store::register( 'd', 'n', 'N' );
	Store::set_translation( $id, 'en', 'EN' );
	wp_cache_flush();
	get_option( 'devorba_strings_version' );
	$first = devorba_strings_queries( function () use ( &$map ) { $map = Store::map( 'en' ); } );
	devorba_assert_eq( $map['d']['']['n'], 'EN', 'map content' );
	devorba_assert( $first <= 2, 'cold map uses a single query (plus the option load)' );
	devorba_assert_eq( devorba_strings_queries( function () { Store::map( 'en' ); } ), 0, 'cached map uses 0 queries' );
	devorba_assert_eq( devorba_strings_queries( function () { Store::map( 'ru' ); Store::map( 'ru' ); } ) <= 1, true, 'empty map is cached too' );
}

function test_translation_visible_after_save_with_version_bump() {
	devorba_test_langs();
	$id = Store::register( 'd', 'x', 'X' );
	devorba_assert_eq( Store::map( 'en' ), array(), 'warm cache with an empty map' );
	$v = Store::version();
	Store::set_translation( $id, 'en', 'Ex' );
	devorba_assert( Store::version() !== $v, 'set_translation bumps the version' );
	devorba_assert_eq( Store::map( 'en' )['d']['']['x'], 'Ex', 'new translation visible immediately' );
	$v = Store::version();
	Store::delete( $id );
	devorba_assert( Store::version() !== $v, 'delete bumps the version' );
}

function test_schema_v2_upgrade_from_v1() {
	global $wpdb;
	foreach ( array( 'devorba_strings', 'devorba_string_translations' ) as $t ) {
		devorba_assert_eq( $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}{$t}'" ), $wpdb->prefix . $t, "{$t} exists" );
	}
	$unique = array();
	foreach ( $wpdb->get_results( "SHOW INDEX FROM {$wpdb->prefix}devorba_strings", ARRAY_A ) as $r ) {
		if ( '0' === (string) $r['Non_unique'] && 'key_hash' === $r['Column_name'] ) {
			$unique[] = $r['Key_name'];
		}
	}
	devorba_assert( (bool) $unique, 'unique key on key_hash' );
	devorba_assert_eq( DEVORBA_DB_VERSION, 5, 'db version constant is 5' );
	update_option( 'devorba_db_version', 1 );
	\DeVorba\Installer::install();
	devorba_assert_eq( (int) get_option( 'devorba_db_version' ), 5, 'install upgrades the stored version to 5' );
	$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}devorba_strings" ); // phpcs:ignore WordPress.DB
	devorba_assert( in_array( 'auto_admin', $columns, true ) && in_array( 'scope', $columns, true ), 'schema 5: the admin-only columns' );
}

function test_db_upgrade_registers_site_strings() {
	devorba_test_langs();
	$sidebars = get_option( 'sidebars_widgets', array() );
	update_option( 'blogname', 'Biblioteca Upgrade' );
	update_option( 'blogdescription', 'Comuna Upgrade' );
	update_option( 'sidebars_widgets', array( 'sidebar-1' => array( 'text-2' ), 'array_version' => 3 ) );
	update_option( 'widget_text', array( 2 => array( 'title' => 'Upgrade widget', 'text' => 'x' ), '_multiwidget' => 1 ) );
	foreach ( array( array( 'WP', 'Blog Title' ), array( 'WP', 'Tagline' ), array( 'Widgets', \DeVorba\Strings\Widgets::name( 'Upgrade widget' ) ) ) as $key ) {
		$row = Store::find( $key[0], $key[1] );
		if ( $row ) {
			Store::delete( (int) $row['id'] );
		}
	}
	// Stage-2 install: schema 1, plugin version unchanged (only the db version moves).
	update_option( 'devorba_db_version', 1 );
	update_option( 'devorba_version', DEVORBA_VERSION );
	\DeVorba\Plugin::maybe_install();
	\DeVorba\Plugin::maybe_upgrade();
	devorba_assert_eq( (int) get_option( 'devorba_db_version' ), DEVORBA_DB_VERSION, 'schema upgraded' );
	devorba_assert_eq( Store::find( 'WP', 'Blog Title' )['value'] ?? null, 'Biblioteca Upgrade', 'db upgrade registers the site title' );
	devorba_assert_eq( Store::find( 'WP', 'Tagline' )['value'] ?? null, 'Comuna Upgrade', 'db upgrade registers the tagline' );
	devorba_assert_eq( Store::find( 'Widgets', \DeVorba\Strings\Widgets::name( 'Upgrade widget' ) )['value'] ?? null, 'Upgrade widget', 'db upgrade registers widget titles' );
	update_option( 'sidebars_widgets', $sidebars );
}

function test_db_upgrade_registers_admin_texts() {
	devorba_test_langs();
	$undo = devorba_config_use( array( __DIR__ . '/../fixtures/admin-texts-config.xml' ) );
	\DeVorba\Strings\Options::reset();
	update_option( 'date_format', 'j F Y' );
	$row = Store::find( 'admin_texts_date_format', 'date_format' );
	if ( $row ) {
		Store::delete( (int) $row['id'] );
	}
	update_option( 'devorba_db_version', 1 );
	update_option( 'devorba_version', DEVORBA_VERSION );
	\DeVorba\Plugin::maybe_install();
	\DeVorba\Plugin::maybe_upgrade();
	devorba_assert_eq( Store::find( 'admin_texts_date_format', 'date_format' )['value'] ?? null, 'j F Y', 'db upgrade registers declared admin texts' );
	$undo();
	\DeVorba\Strings\Options::reset();
}

function test_plugin_version_bumped_for_stage_3() {
	devorba_assert( version_compare( DEVORBA_VERSION, '0.3.0', '>=' ), 'plugin version moved to 0.3.0 for stage 3 (existing installs run the upgrade)' );
}

function test_plugin_version_bumped_for_stage_4a() {
	devorba_assert( version_compare( DEVORBA_VERSION, '0.4.0', '>=' ), 'plugin version moved to 0.4.0 for stage 4a (the import: new assets and strings; existing installs run the upgrade)' );
	$header = get_file_data( DEVORBA_FILE, array( 'version' => 'Version' ) );
	devorba_assert_eq( $header['version'], DEVORBA_VERSION, 'the plugin header and DEVORBA_VERSION agree' );
}

function test_public_api_functions() {
	devorba_test_langs();
	$id = devorba_register_string( 'plug', 'title', 'Title', 'c' );
	devorba_assert( $id > 0, 'devorba_register_string' );
	devorba_assert_eq( devorba_translate_string( 'Title', 'plug', 'title', 'en', 'c' ), 'Title', 'no translation returns the original' );
	devorba_assert( devorba_add_string_translation( 'plug', 'title', 'en', 'Titlu EN', 'c' ), 'devorba_add_string_translation' );
	devorba_assert_eq( devorba_translate_string( 'Title', 'plug', 'title', 'en', 'c' ), 'Titlu EN', 'translation returned' );
	devorba_assert_eq( devorba_translate_string( 'Title', 'plug', 'title', 'ru', 'c' ), 'Title', 'other language falls back' );
	devorba_assert_eq( devorba_translate_string( 'Title', 'plug', 'title', 'en' ), 'Title', 'context mismatch falls back' );
	devorba_switch_language( 'en' );
	devorba_assert_eq( devorba_translate_string( 'Title', 'plug', 'title', null, 'c' ), 'Titlu EN', 'null lang uses the current language' );
	devorba_switch_language( null );
	devorba_assert( ! devorba_add_string_translation( 'plug', 'missing', 'en', 'x' ), 'unknown string returns false' );
}

function test_register_survives_lost_insert_race() {
	global $wpdb;
	devorba_test_langs();
	$done = false;
	$hook = function ( $query ) use ( &$done, $wpdb ) {
		if ( ! $done && 0 === strpos( $query, 'INSERT INTO ' . Store::strings_table() ) ) {
			$done = true;
			// Another request wins the race: same key inserted just before ours.
			$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Store::strings_table() . ' (domain, context, name, value, lang, key_hash) VALUES (%s, %s, %s, %s, %s, %s)', 'race', '', 'k', 'Winner', 'ro', Store::key_hash( 'race', '', 'k' ) ) );
		}
		return $query;
	};
	add_filter( 'query', $hook );
	$id = Store::register( 'race', 'k', 'Loser' );
	remove_filter( 'query', $hook );
	devorba_assert( $done, 'race simulated' );
	devorba_assert( $id > 0, 'loser still gets the id' );
	devorba_assert_eq( $id, (int) Store::find( 'race', 'k' )['id'], 'id is the winner row' );
	devorba_assert_eq( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::strings_table() . " WHERE domain = 'race'" ), 1, 'one row' );
}

function test_version_token_unique_and_coalesced() {
	devorba_test_langs();
	$id = Store::register( 'v', 'a', 'A' );
	Store::map( 'en' );
	$v1 = Store::version();
	Store::set_translation( $id, 'en', 'A1' );
	$v2 = Store::version();
	devorba_assert( $v1 !== $v2, 'write after a map read changes the token' );
	Store::set_translation( $id, 'ru', 'A2' );
	devorba_assert_eq( Store::version(), $v2, 'writes without a map read in between share the token' );
	devorba_assert_eq( Store::map( 'ru' )['v']['']['a'], 'A2', 'map still fresh after coalesced write' );
	Store::set_translation( $id, 'ru', 'A3' );
	devorba_assert_eq( Store::map( 'ru' )['v']['']['a'], 'A3', 'write after read is visible' );
}

function test_coalesced_write_gets_final_bump_on_shutdown() {
	devorba_test_langs();
	$id = Store::register( 'sd', 'a', 'A' ); // Bumps (first write).
	$v1 = Store::version();
	Store::set_translation( $id, 'en', 'A1' ); // Coalesced: no map read since the bump.
	devorba_assert_eq( Store::version(), $v1, 'coalesced write does not bump' );
	Store::flush_pending(); // What the shutdown hook runs.
	devorba_assert( Store::version() !== $v1, 'shutdown issues one final bump' );
	$v2 = Store::version();
	Store::flush_pending();
	devorba_assert_eq( Store::version(), $v2, 'no further bump when nothing is pending' );
}

function test_known_hashes_not_stale_after_coalesced_write() {
	devorba_test_langs();
	$id = Store::register( 'kh', 'a', 'A' );
	devorba_assert_eq( array_keys( Store::known_hashes( array( 'kh' ) ) ), array( Store::key_hash( 'kh', '', 'a' ) ), 'known set read' );
	Store::delete( $id ); // Would share the token the set was cached under, were reading it not counted as a read.
	devorba_assert_eq( Store::known_hashes( array( 'kh' ) ), array(), 'known set sees the delete' );
	Store::register( 'kh', 'b', 'B' );
	devorba_assert_eq( array_keys( Store::known_hashes( array( 'kh' ) ) ), array( Store::key_hash( 'kh', '', 'b' ) ), 'known set sees the insert' );
}

function test_register_rejects_overlong_keys() {
	devorba_test_langs();
	set_current_screen( 'dashboard' );
	$long = str_repeat( 'o', 191 );
	devorba_assert_eq( Store::register( 'admin_texts_' . $long, $long, 'x' ), 0, 'domain/name over 190 characters: rejected, not truncated' );
	devorba_assert_eq( Store::register( 'd', $long, 'x' ), 0, 'name over 190 characters rejected' );
	devorba_assert_eq( Store::register( 'd', 'n', 'x', $long ), 0, 'context over 190 characters rejected' );
	devorba_assert( Store::register( 'd', str_repeat( 'ă', 190 ), 'x' ) > 0, '190 multibyte characters accepted' );
	devorba_assert_eq(
		Store::register_many(
			array(
				array( 'domain' => 'admin_texts_' . $long, 'name' => $long, 'value' => 'x' ),
				array( 'domain' => 'd', 'name' => 'ok', 'value' => 'y', 'context' => $long ),
				array( 'domain' => 'd', 'name' => 'ok', 'value' => 'y' ),
			)
		),
		1,
		'register_many skips over-length keys'
	);
	devorba_assert_eq( Store::find( 'admin_texts_' . substr( $long, 0, 178 ), substr( $long, 0, 190 ) ), null, 'nothing stored under a truncated key' );
	// admin_texts_ + a 191-character option name (a separate key from the rows above).
	$option = str_repeat( 'p', 191 );
	$undo   = devorba_config_use( array( devorba_config_tmp( '<wpml-config><admin-texts><key name="' . $option . '" /></admin-texts></wpml-config>' ) ) );
	\DeVorba\Strings\Options::reset();
	update_option( $option, 'Valoare' );
	global $wpdb;
	devorba_assert_eq( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}devorba_strings WHERE value = %s", 'Valoare' ) ), 0, 'an over-length admin-text option is not registered' );
	$undo();
	\DeVorba\Strings\Options::reset();
}
