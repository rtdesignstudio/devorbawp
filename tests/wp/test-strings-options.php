<?php
use DeVorba\Config\Reader;
use DeVorba\Core\Context;
use DeVorba\Strings\Gettext;
use DeVorba\Strings\Options;
use DeVorba\Strings\Store;
use DeVorba\Strings\Widgets;

/**
 * Load the admin-texts fixture as the active config; returns the undo callable.
 */
function devorba_ao_config(): callable {
	$undo = devorba_config_use( array( __DIR__ . '/../fixtures/admin-texts-config.xml' ) );
	Options::reset();
	return static function () use ( $undo ): void {
		$undo();
		Options::reset();
	};
}

function devorba_ao_tr( string $domain, string $name, string $source, string $lang, string $value ): void {
	$id = Store::register( $domain, $name, $source );
	Store::set_translation( $id, $lang, $value );
}

function devorba_ao_front( string $path = '/en/' ): void {
	unset( $GLOBALS['current_screen'] );
	Gettext::reset();
	devorba_test_request( $path );
}

function devorba_ao_admin(): void {
	devorba_test_request( '/en/' );
	set_current_screen( 'dashboard' );
	Gettext::reset();
	Context::reset();
}

function test_admin_texts_simple_option() {
	devorba_test_langs();
	$undo = devorba_ao_config();
	update_option( 'date_format', 'j F Y' );
	devorba_ao_tr( 'admin_texts_date_format', 'date_format', 'j F Y', 'en', 'F j, Y' );
	devorba_ao_front( '/en/' );
	devorba_assert_eq( get_option( 'date_format' ), 'F j, Y', 'scalar option translated under its own name' );
	devorba_ao_front( '/ru/' );
	devorba_assert_eq( get_option( 'date_format' ), 'j F Y', 'language without a translation keeps the value' );
	$undo();
}

function test_admin_texts_nested_leaf_only() {
	devorba_test_langs();
	$undo = devorba_ao_config();
	$value = array(
		'phone'  => '0230 1',
		'email'  => 'a@b.c',
		'group'  => array( 'title' => 'Group', 'other' => 'Keep' ),
		'number' => 5,
	);
	update_option( 'theme_opts', $value );
	devorba_ao_tr( 'admin_texts_theme_opts', '[theme_opts]phone', '0230 1', 'en', 'Phone EN' );
	devorba_ao_tr( 'admin_texts_theme_opts', '[theme_opts]email', 'a@b.c', 'en', 'NOT DECLARED' );
	devorba_ao_tr( 'admin_texts_theme_opts', '[theme_opts][group]title', 'Group', 'en', 'Group EN' );
	devorba_ao_tr( 'admin_texts_theme_opts', '[theme_opts][group]other', 'Keep', 'en', 'NOT DECLARED' );
	devorba_ao_front( '/en/' );
	$got = get_option( 'theme_opts' );
	devorba_assert_eq( $got['phone'], 'Phone EN', 'declared leaf translated' );
	devorba_assert_eq( $got['group']['title'], 'Group EN', 'deep path [opt][k1]k2 translated' );
	devorba_assert_eq( $got['email'], 'a@b.c', 'undeclared key untouched even when a translation exists' );
	devorba_assert_eq( $got['group']['other'], 'Keep', 'undeclared deep key untouched' );
	devorba_assert_eq( $got['number'], 5, 'non-string untouched' );
	devorba_assert_eq( array_keys( $got ), array_keys( $value ), 'structure preserved' );
	$undo();
}

function test_admin_texts_wildcard() {
	devorba_test_langs();
	$undo = devorba_ao_config();
	update_option( 'wild_opts', array( 'a' => 'One', 'b' => 'Two', 'c' => array( 'x' => 'Nested' ), 'd' => 3 ) );
	devorba_ao_tr( 'admin_texts_wild_opts', '[wild_opts]a', 'One', 'en', 'One EN' );
	devorba_ao_tr( 'admin_texts_wild_opts', '[wild_opts]b', 'Two', 'en', 'Two EN' );
	devorba_ao_tr( 'admin_texts_wild_opts', '[wild_opts][c]x', 'Nested', 'en', 'NOT DECLARED' );
	update_option( 'theme_opts', array( 'item_1' => 'First', 'item_2' => 'Second', 'zzz' => 'Third' ) );
	devorba_ao_tr( 'admin_texts_theme_opts', '[theme_opts]item_1', 'First', 'en', 'First EN' );
	devorba_ao_tr( 'admin_texts_theme_opts', '[theme_opts]zzz', 'Third', 'en', 'NOT DECLARED' );
	devorba_ao_front( '/en/' );
	$got = get_option( 'wild_opts' );
	devorba_assert_eq( array( $got['a'], $got['b'] ), array( 'One EN', 'Two EN' ), '* matches every key of the level' );
	devorba_assert_eq( $got['c'], array( 'x' => 'Nested' ), 'a * leaf does not descend into arrays' );
	devorba_assert_eq( $got['d'], 3, 'non-string untouched' );
	$got = get_option( 'theme_opts' );
	devorba_assert_eq( array( $got['item_1'], $got['item_2'], $got['zzz'] ), array( 'First EN', 'Second', 'Third' ), 'item_* matches by pattern, other keys untouched' );
	$undo();
}

function test_admin_texts_theme_mods() {
	devorba_test_langs();
	$undo = devorba_ao_config();
	update_option( 'theme_mods_mytheme', array( 'mytheme_contact_hours' => 'Luni-Vineri', 'mytheme_phone' => '0230' ) );
	devorba_ao_tr( 'admin_texts_theme_mods_mytheme', '[theme_mods_mytheme]mytheme_contact_hours', 'Luni-Vineri', 'en', 'Mon-Fri' );
	devorba_ao_front( '/en/' );
	$sheet = static function () {
		return 'mytheme';
	};
	add_filter( 'pre_option_stylesheet', $sheet );
	devorba_assert_eq( get_theme_mod( 'mytheme_contact_hours' ), 'Mon-Fri', 'get_theme_mod goes through option_theme_mods_*' );
	devorba_assert_eq( get_theme_mod( 'mytheme_phone' ), '0230', 'undeclared theme mod untouched' );
	remove_filter( 'pre_option_stylesheet', $sheet );
	$undo();
}

function test_admin_texts_registered_on_save() {
	devorba_test_langs();
	$undo = devorba_ao_config();
	devorba_ao_admin();
	update_option( 'theme_opts', array( 'phone' => '0230 1', 'email' => 'a@b.c', 'group' => array( 'title' => 'Group', 'other' => 'x' ), 'item_9' => '', 'item_8' => 7 ) );
	$row = Store::find( 'admin_texts_theme_opts', '[theme_opts]phone' );
	devorba_assert_eq( $row['value'] ?? null, '0230 1', 'declared leaf registered with its value' );
	devorba_assert_eq( $row['lang'] ?? null, 'ro', 'source language is the default language' );
	devorba_assert( null !== Store::find( 'admin_texts_theme_opts', '[theme_opts][group]title' ), 'deep leaf registered' );
	devorba_assert_eq( Store::find( 'admin_texts_theme_opts', '[theme_opts]email' ), null, 'undeclared key not registered' );
	devorba_assert_eq( Store::find( 'admin_texts_theme_opts', '[theme_opts]item_9' ), null, 'empty string not registered' );
	devorba_assert_eq( Store::find( 'admin_texts_theme_opts', '[theme_opts]item_8' ), null, 'non-string not registered' );
	update_option( 'theme_opts', array( 'phone' => 'new phone' ) );
	devorba_assert_eq( Store::find( 'admin_texts_theme_opts', '[theme_opts]phone' )['value'], 'new phone', 'a changed value updates the registered source' );
	add_option( 'date_format_x', 'ignored' );
	devorba_assert_eq( Store::find( 'admin_texts_date_format_x', 'date_format_x' ), null, 'undeclared option ignored' );
	delete_option( 'wild_opts' );
	add_option( 'wild_opts', array( 'k' => 'Added' ) );
	devorba_assert( null !== Store::find( 'admin_texts_wild_opts', '[wild_opts]k' ), 'add_option registers too' );
	// A front request never registers (drop the row the config load registered first).
	$row = Store::find( 'admin_texts_date_format', 'date_format' );
	if ( $row ) {
		Store::delete( (int) $row['id'] );
	}
	devorba_ao_front( '/en/' );
	update_option( 'date_format', 'front value' );
	devorba_assert_eq( Store::find( 'admin_texts_date_format', 'date_format' ), null, 'nothing registered on a front request' );
	$undo();
}

function test_blogname_tagline_translated_and_registered() {
	devorba_test_langs();
	devorba_ao_admin();
	update_option( 'blogname', 'Biblioteca' );
	update_option( 'blogdescription', 'Comuna' );
	devorba_assert_eq( Store::find( 'WP', 'Blog Title' )['value'] ?? null, 'Biblioteca', 'site title registered as WP / Blog Title' );
	devorba_assert_eq( Store::find( 'WP', 'Tagline' )['value'] ?? null, 'Comuna', 'tagline registered as WP / Tagline' );
	devorba_ao_tr( 'WP', 'Blog Title', 'Biblioteca', 'en', 'Library' );
	devorba_ao_tr( 'WP', 'Tagline', 'Comuna', 'en', 'The commune' );
	devorba_ao_front( '/en/' );
	devorba_assert_eq( get_option( 'blogname' ), 'Library', 'blogname translated' );
	devorba_assert_eq( get_bloginfo( 'description' ), 'The commune', 'tagline translated through get_bloginfo' );
	devorba_ao_front( '/ru/' );
	devorba_assert_eq( get_option( 'blogname' ), 'Biblioteca', 'no translation keeps the original' );
	// Activation / upgrade registration.
	$wpdb_row = Store::find( 'WP', 'Blog Title' );
	Store::delete( (int) $wpdb_row['id'] );
	devorba_ao_admin();
	Options::register_all();
	devorba_assert_eq( Store::find( 'WP', 'Blog Title' )['value'] ?? null, 'Biblioteca', 'register_all registers the current site title' );
}

function test_register_all_declared_options() {
	devorba_test_langs();
	$undo = devorba_ao_config();
	devorba_ao_admin();
	update_option( 'date_format', 'j F Y' );
	Store::delete( (int) Store::find( 'admin_texts_date_format', 'date_format' )['id'] );
	Options::register_all();
	devorba_assert_eq( Store::find( 'admin_texts_date_format', 'date_format' )['value'] ?? null, 'j F Y', 'register_all registers declared options already stored' );
	$undo();
}

function test_widget_title_translated() {
	devorba_test_langs();
	devorba_ao_tr( 'Widgets', 'widget title - ' . md5( 'Latest posts' ), 'Latest posts', 'en', 'Newest' );
	devorba_ao_front( '/en/' );
	devorba_assert_eq( apply_filters( 'widget_title', 'Latest posts', array(), 'recent-posts' ), 'Newest', 'widget title translated' );
	devorba_assert_eq( apply_filters( 'widget_title', 'Other', array(), 'recent-posts' ), 'Other', 'other titles untouched' );
	devorba_ao_admin();
	$instance = apply_filters( 'widget_update_callback', array( 'title' => 'Archives', 'count' => 3 ), array(), array(), new stdClass() );
	devorba_assert_eq( $instance['title'], 'Archives', 'instance returned unchanged' );
	$row = Store::find( 'Widgets', 'widget title - ' . md5( 'Archives' ) );
	devorba_assert_eq( $row['value'] ?? null, 'Archives', 'title registered when the widget is saved' );
	apply_filters( 'widget_update_callback', array( 'title' => '' ), array(), array(), new stdClass() );
	apply_filters( 'widget_update_callback', array( 'title' => array() ), array(), array(), new stdClass() );
	devorba_assert_eq( Store::find( 'Widgets', 'widget title - ' . md5( '' ) ), null, 'empty title not registered' );
}

function test_options_untouched_in_admin() {
	devorba_test_langs();
	$undo = devorba_ao_config();
	update_option( 'date_format', 'j F Y' );
	update_option( 'blogname', 'Biblioteca' );
	devorba_ao_tr( 'admin_texts_date_format', 'date_format', 'j F Y', 'en', 'F j, Y' );
	devorba_ao_tr( 'WP', 'Blog Title', 'Biblioteca', 'en', 'Library' );
	devorba_ao_tr( 'Widgets', 'widget title - ' . md5( 'Latest posts' ), 'Latest posts', 'en', 'Newest' );
	devorba_ao_admin();
	devorba_assert_eq( get_option( 'date_format' ), 'j F Y', 'admin texts untouched in admin' );
	devorba_assert_eq( get_option( 'blogname' ), 'Biblioteca', 'blogname untouched in admin' );
	devorba_assert_eq( apply_filters( 'widget_title', 'Latest posts', array(), '' ), 'Latest posts', 'widget title untouched in admin' );
	$undo();
}

function test_options_cost_no_queries() {
	global $wpdb;
	devorba_test_langs();
	$undo = devorba_ao_config();
	update_option( 'theme_opts', array( 'phone' => 'p' ) );
	devorba_ao_tr( 'admin_texts_theme_opts', '[theme_opts]phone', 'p', 'en', 'p EN' );
	devorba_ao_front( '/en/' );
	get_option( 'theme_opts' );
	$before = $wpdb->num_queries;
	for ( $i = 0; $i < 200; $i++ ) {
		get_option( 'theme_opts' );
		get_option( 'blogname' );
		apply_filters( 'widget_title', 'T', array(), '' );
	}
	devorba_assert_eq( $wpdb->num_queries - $before, 0, '600 filtered reads run 0 queries' );
	$undo();
}

function test_register_all_reads_raw_option_values() {
	devorba_test_langs();
	update_option( 'blogname', 'Biblioteca' );
	devorba_ao_tr( 'WP', 'Blog Title', 'Biblioteca', 'en', 'Library' );
	devorba_ao_front( '/en/' );
	devorba_assert_eq( get_option( 'blogname' ), 'Library', 'precondition: the front request translates the title' );
	$seen = array();
	$spy  = static function ( $value ) use ( &$seen ) {
		$seen[] = $value;
		return $value;
	};
	add_filter( 'option_blogname', $spy, 11 );
	Options::register_all();
	remove_filter( 'option_blogname', $spy, 11 );
	devorba_assert( array() !== $seen, 'precondition: the option was read' );
	devorba_assert_eq( array_values( array_unique( $seen ) ), array( 'Biblioteca' ), 'register_all reads the raw value, not the translation' );
	devorba_assert_eq( get_option( 'blogname' ), 'Library', 'the translating filter is back afterwards' );
	devorba_assert( false !== has_filter( 'option_blogname', array( Options::class, 'filter_option' ) ), 'the filter is hooked again after register_all' );
}

function test_register_all_registers_widget_titles() {
	devorba_test_langs();
	$sidebars = get_option( 'sidebars_widgets', array() );
	update_option( 'sidebars_widgets', array( 'sidebar-1' => array( 'text-2', 'search-3', 'block-4', 'nope' ), 'wp_inactive_widgets' => array( 'text-9' ), 'array_version' => 3 ) );
	update_option( 'widget_text', array( 2 => array( 'title' => 'Contact us', 'text' => 'x' ), 9 => array( 'title' => 'Inactive' ), '_multiwidget' => 1 ) );
	update_option( 'widget_search', array( 3 => array( 'title' => '' ), '_multiwidget' => 1 ) );
	update_option( 'widget_block', array( 4 => array( 'content' => '<!-- wp:paragraph -->' ), '_multiwidget' => 1 ) );
	Widgets::register_all();
	devorba_assert_eq( Store::find( 'Widgets', Widgets::name( 'Contact us' ) )['value'] ?? null, 'Contact us', 'title of an existing classic widget is registered' );
	devorba_assert_eq( Store::find( 'Widgets', Widgets::name( 'Inactive' ) ), null, 'inactive widgets are not registered' );
	devorba_assert_eq( Store::find( 'Widgets', Widgets::name( '' ) ), null, 'empty titles are not registered' );
	update_option( 'sidebars_widgets', $sidebars );
}

/**
 * Stored (unfiltered) value of an option, straight from the database.
 *
 * @return mixed
 */
function devorba_ao_db( string $option ) {
	global $wpdb;
	return maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) ) );
}

function test_front_read_modify_write_keeps_originals() {
	devorba_test_langs();
	$undo = devorba_ao_config();
	update_option( 'theme_opts', array( 'phone' => 'Telefon RO', 'email' => 'a@b.c', 'group' => array( 'title' => 'Grup' ) ) );
	devorba_ao_tr( 'admin_texts_theme_opts', '[theme_opts]phone', 'Telefon RO', 'en', 'Phone EN' );
	devorba_ao_tr( 'admin_texts_theme_opts', '[theme_opts][group]title', 'Grup', 'en', 'Group EN' );
	devorba_ao_front( '/en/' );
	$value = get_option( 'theme_opts' );
	devorba_assert_eq( $value['phone'], 'Phone EN', 'precondition: the front read is translated' );
	$value['email'] = 'new@b.c';
	update_option( 'theme_opts', $value );
	$db = devorba_ao_db( 'theme_opts' );
	devorba_assert_eq( $db['phone'], 'Telefon RO', 'an unchanged translated leaf is saved as the original' );
	devorba_assert_eq( $db['group']['title'], 'Grup', 'an unchanged deep translated leaf is saved as the original' );
	devorba_assert_eq( $db['email'], 'new@b.c', 'the key the caller changed is saved' );
	$value          = get_option( 'theme_opts' );
	$value['phone'] = 'Telefon nou';
	update_option( 'theme_opts', $value );
	$db = devorba_ao_db( 'theme_opts' );
	devorba_assert_eq( $db['phone'], 'Telefon nou', 'a declared leaf the caller changed keeps the new value' );
	devorba_assert_eq( $db['group']['title'], 'Grup', 'other translated leaves still saved as originals' );
	$undo();
}

function test_front_set_theme_mod_keeps_translated_mods_original() {
	devorba_test_langs();
	$undo = devorba_ao_config();
	$sheet = static function () {
		return 'mytheme';
	};
	add_filter( 'pre_option_stylesheet', $sheet );
	update_option( 'theme_mods_mytheme', array( 'mytheme_contact_hours' => 'Luni-Vineri', 'mytheme_phone' => '0230' ) );
	devorba_ao_tr( 'admin_texts_theme_mods_mytheme', '[theme_mods_mytheme]mytheme_contact_hours', 'Luni-Vineri', 'en', 'Mon-Fri' );
	devorba_ao_front( '/en/' );
	devorba_assert_eq( get_theme_mod( 'mytheme_contact_hours' ), 'Mon-Fri', 'precondition: theme mod translated' );
	set_theme_mod( 'mytheme_phone', '0231' );
	$db = devorba_ao_db( 'theme_mods_mytheme' );
	devorba_assert_eq( $db['mytheme_contact_hours'] ?? null, 'Luni-Vineri', 'set_theme_mod of another key keeps the translated mod original' );
	devorba_assert_eq( $db['mytheme_phone'] ?? null, '0231', 'the new mod is saved' );
	remove_theme_mod( 'mytheme_phone' );
	$db = devorba_ao_db( 'theme_mods_mytheme' );
	devorba_assert_eq( $db['mytheme_contact_hours'] ?? null, 'Luni-Vineri', 'remove_theme_mod keeps the translated mod original' );
	remove_filter( 'pre_option_stylesheet', $sheet );
	$undo();
}

function test_front_blogname_write_keeps_original() {
	devorba_test_langs();
	update_option( 'blogname', 'Biblioteca' );
	devorba_ao_tr( 'WP', 'Blog Title', 'Biblioteca', 'en', 'Library' );
	devorba_ao_front( '/en/' );
	devorba_assert_eq( get_option( 'blogname' ), 'Library', 'precondition: title translated' );
	update_option( 'blogname', get_option( 'blogname' ) );
	devorba_assert_eq( devorba_ao_db( 'blogname' ), 'Biblioteca', 'writing back the served translation keeps the original title' );
	update_option( 'blogname', 'Biblioteca noua' );
	devorba_assert_eq( devorba_ao_db( 'blogname' ), 'Biblioteca noua', 'a real change is saved' );
}

function test_config_rebuild_registers_new_admin_texts() {
	devorba_test_langs();
	devorba_ao_admin();
	update_option( 'date_format', 'j F Y' );
	devorba_assert_eq( Store::find( 'admin_texts_date_format', 'date_format' ), null, 'precondition: not declared, not registered' );
	// A theme or plugin switch brings a config that declares the option: the rebuilt cache
	// registers it at once, before anyone saves it again.
	$undo = devorba_ao_config();
	devorba_assert_eq( Store::find( 'admin_texts_date_format', 'date_format' )['value'] ?? null, 'j F Y', 'config rebuild with a new admin text registers its current value' );
	$undo();
}

/**
 * Use a config whose only admin text is the wildcard option key woocommerce_*_settings (title,
 * description); returns the undo callable.
 */
function devorba_ao_wildcard_config(): callable {
	$path = wp_tempnam( 'devorba-config.xml' );
	file_put_contents( $path, '<wpml-config><admin-texts><key name="woocommerce_*_settings"><key name="title" /><key name="description" /></key></admin-texts></wpml-config>' );
	$undo = devorba_config_use( array( $path ) );
	Options::reset();
	return static function () use ( $undo, $path ): void {
		$undo();
		Options::reset();
		@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	};
}

function test_options_wildcard_expands() {
	global $wpdb;
	devorba_test_langs();
	devorba_ao_admin();
	// Stored while no config declares them (as before a plugin bringing the config is active).
	$none = devorba_config_use( array() );
	Options::reset();
	update_option( 'woocommerce_flat_rate_3_settings', array( 'title' => 'Tarif fix', 'cost' => '10' ) );
	update_option( 'woocommerce_cod_settings', array( 'title' => 'Ramburs', 'description' => 'Plătești la livrare', 'enabled' => 'yes' ) );
	update_option( 'woocommerce_other_thing', array( 'title' => 'Nu' ) );
	$none();
	devorba_assert_eq( Store::find( 'admin_texts_woocommerce_cod_settings', '[woocommerce_cod_settings]description' ), null, 'precondition: not registered without the config' );

	$undo = devorba_ao_wildcard_config();
	try {
		$expanded = Options::expand_patterns( array( 'woocommerce_*_settings' => array( 'title' => true ), 'date_format' => true ) );
		devorba_assert( isset( $expanded['woocommerce_flat_rate_3_settings'], $expanded['woocommerce_cod_settings'], $expanded['date_format'] ), 'expand_patterns lists the matching options and keeps the plain ones' );
		devorba_assert( ! isset( $expanded['woocommerce_*_settings'] ) && ! isset( $expanded['woocommerce_other_thing'] ), 'the pattern itself and options it does not match are left out' );
		devorba_assert_eq( $expanded['woocommerce_cod_settings'], array( 'title' => true ), 'a matched option gets the declaration of the pattern' );

		devorba_assert_eq( Store::find( 'admin_texts_woocommerce_flat_rate_3_settings', '[woocommerce_flat_rate_3_settings]title' )['value'] ?? null, 'Tarif fix', 'config rebuild registers the shipping instance title' );
		devorba_assert_eq( Store::find( 'admin_texts_woocommerce_cod_settings', '[woocommerce_cod_settings]description' )['value'] ?? null, 'Plătești la livrare', 'config rebuild registers the gateway description' );
		devorba_assert_eq( Store::find( 'admin_texts_woocommerce_flat_rate_3_settings', '[woocommerce_flat_rate_3_settings]cost' ), null, 'undeclared keys of a matched option are not registered' );

		// The expanded list is kept with the config: later requests run no query for it.
		$before = $wpdb->num_queries;
		Options::reset();
		devorba_assert_eq( $wpdb->num_queries - $before, 0, 'reading the declarations again runs no query' );

		devorba_ao_tr( 'admin_texts_woocommerce_cod_settings', '[woocommerce_cod_settings]title', 'Ramburs', 'en', 'Cash on delivery' );
		devorba_ao_front( '/en/' );
		devorba_assert_eq( get_option( 'woocommerce_cod_settings' )['title'] ?? null, 'Cash on delivery', 'a matched option is translated on the front' );
		devorba_assert_eq( get_option( 'woocommerce_cod_settings' )['enabled'] ?? null, 'yes', 'other keys untouched' );
	} finally {
		$undo();
	}
}

function test_options_wildcard_new_option() {
	global $wpdb;
	devorba_test_langs();
	devorba_ao_admin();
	$undo = devorba_ao_wildcard_config();
	try {
		add_option( 'woocommerce_free_shipping_7_settings', array( 'title' => 'Livrare gratuită', 'requires' => '' ) );
		devorba_assert_eq( Store::find( 'admin_texts_woocommerce_free_shipping_7_settings', '[woocommerce_free_shipping_7_settings]title' )['value'] ?? null, 'Livrare gratuită', 'an option added after the load is registered at add_option' );
		add_option( 'woocommerce_not_matching', array( 'title' => 'Nu' ) );
		devorba_assert_eq( Store::find( 'admin_texts_woocommerce_not_matching', '[woocommerce_not_matching]title' ), null, 'an option the pattern does not match is ignored' );
		update_option( 'woocommerce_free_shipping_7_settings', array( 'title' => 'Livrare gratis', 'requires' => '' ) );
		devorba_assert_eq( Store::find( 'admin_texts_woocommerce_free_shipping_7_settings', '[woocommerce_free_shipping_7_settings]title' )['value'] ?? null, 'Livrare gratis', 'its later updates are registered too' );

		// Remembered with the config: a later request knows it without a query.
		$before = $wpdb->num_queries;
		Options::reset();
		devorba_assert_eq( $wpdb->num_queries - $before, 0, 'reading the declarations again runs no query' );
		devorba_ao_tr( 'admin_texts_woocommerce_free_shipping_7_settings', '[woocommerce_free_shipping_7_settings]title', 'Livrare gratis', 'en', 'Free shipping' );
		devorba_ao_front( '/en/' );
		devorba_assert_eq( get_option( 'woocommerce_free_shipping_7_settings' )['title'] ?? null, 'Free shipping', 'the new option is translated in a later request' );
	} finally {
		$undo();
	}
}
