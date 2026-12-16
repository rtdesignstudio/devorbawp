<?php
use DeVorba\Core\Translations;

/**
 * Two menus (ro and en), linked as translations, with one item each; ro is assigned to 'primary'.
 *
 * @return array{ro:int,en:int}
 */
function devorba_menus_fixture( bool $with_en = true ): array {
	devorba_test_langs();
	register_nav_menu( 'primary', 'Primary' );
	$ro = (int) wp_create_nav_menu( 'Meniu RO' );
	wp_update_nav_menu_item( $ro, 0, array( 'menu-item-title' => 'Acasa RO', 'menu-item-url' => 'https://example.org/ro', 'menu-item-status' => 'publish' ) );
	Translations::set( 'tax_nav_menu', devorba_test_tt( $ro, 'nav_menu' ), 'ro' );
	$en = 0;
	if ( $with_en ) {
		$en = (int) wp_create_nav_menu( 'Menu EN' );
		wp_update_nav_menu_item( $en, 0, array( 'menu-item-title' => 'Home EN', 'menu-item-url' => 'https://example.org/en', 'menu-item-status' => 'publish' ) );
		Translations::set( 'tax_nav_menu', devorba_test_tt( $en, 'nav_menu' ), 'en', (int) Translations::row( 'tax_nav_menu', devorba_test_tt( $ro, 'nav_menu' ) )['group_id'], 'ro' );
	}
	set_theme_mod( 'nav_menu_locations', array( 'primary' => $ro ) );
	return array( 'ro' => $ro, 'en' => $en );
}

function devorba_menus_render(): string {
	return (string) wp_nav_menu( array( 'theme_location' => 'primary', 'echo' => false, 'fallback_cb' => '__return_empty_string' ) );
}

function test_menu_location_translated() {
	$m = devorba_menus_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	$html = devorba_menus_render();
	devorba_assert( false !== strpos( $html, 'Home EN' ), 'en request renders the en menu' );
	devorba_assert( false === strpos( $html, 'Acasa RO' ), 'ro items are not rendered on /en/' );
	$locations = get_nav_menu_locations();
	devorba_assert_eq( (int) $locations['primary'], $m['en'], 'location resolves to the en menu term_id' );
}

function test_menu_location_without_translation_keeps_default() {
	$m = devorba_menus_fixture( false );
	devorba_test_go( home_url_raw( '/ru/' ) );
	$html = devorba_menus_render();
	devorba_assert( false !== strpos( $html, 'Acasa RO' ), 'no translation keeps the assigned menu' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( (int) get_nav_menu_locations()['primary'], $m['ro'], 'en without translation keeps the assigned menu' );
}

function test_menu_location_deleted_translation_keeps_default() {
	$m = devorba_menus_fixture();
	wp_delete_nav_menu( $m['en'] );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( (int) get_nav_menu_locations()['primary'], $m['ro'], 'a vanished translated menu falls back' );
}

function test_menu_location_default_language_and_admin_untouched() {
	$m = devorba_menus_fixture();
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( (int) get_nav_menu_locations()['primary'], $m['ro'], 'default language keeps its menu' );
	devorba_test_go( home_url_raw( '/en/' ) );
	set_current_screen( 'nav-menus' );
	devorba_assert_eq( (int) get_nav_menu_locations()['primary'], $m['ro'], 'admin sees the stored assignment' );
	unset( $GLOBALS['current_screen'] );
}

/**
 * One ro menu for every language (no translated menu), as WPML sites often have: page items
 * with and without an en translation, one whose en translation is private, a custom link and
 * a category. Assigned to 'primary'.
 *
 * @return array<string,int>
 */
function devorba_single_menu_fixture(): array {
	devorba_test_langs();
	register_nav_menu( 'primary', 'Primary' );
	$f            = array();
	$f['hall_ro'] = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'primaria', 'post_title' => 'Primăria' ), 'ro' );
	$f['hall_en'] = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'city-hall', 'post_title' => 'City hall' ), 'en' );
	Translations::set( 'post_page', $f['hall_en'], 'en', (int) Translations::row( 'post_page', $f['hall_ro'] )['group_id'], 'ro' );
	$f['news_ro'] = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'noutati', 'post_title' => 'Noutăți' ), 'ro' );
	$f['priv_ro'] = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'interne', 'post_title' => 'Interne' ), 'ro' );
	$f['priv_en'] = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'internal', 'post_title' => 'Internal', 'post_status' => 'private' ), 'en' );
	Translations::set( 'post_page', $f['priv_en'], 'en', (int) Translations::row( 'post_page', $f['priv_ro'] )['group_id'], 'ro' );
	$cat      = wp_insert_term( 'Anunturi', 'category' );
	$f['cat'] = (int) $cat['term_id'];
	Translations::set( 'tax_category', devorba_test_tt( $f['cat'], 'category' ), 'ro' );

	$f['menu'] = (int) wp_create_nav_menu( 'Principal' );
	Translations::set( 'tax_nav_menu', devorba_test_tt( $f['menu'], 'nav_menu' ), 'ro', null, null );
	$add = static function ( array $args ) use ( $f ): int {
		return (int) wp_update_nav_menu_item( $f['menu'], 0, array_merge( array( 'menu-item-status' => 'publish' ), $args ) );
	};
	$f['item_hall']   = $add( array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $f['hall_ro'], 'menu-item-title' => 'Eticheta primăriei', 'menu-item-classes' => 'is-cta' ) );
	$f['item_news']   = $add( array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $f['news_ro'] ) );
	$f['item_priv']   = $add( array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $f['priv_ro'] ) );
	$f['item_custom'] = $add( array( 'menu-item-title' => 'Contacte', 'menu-item-url' => 'https://example.org/contacte/' ) );
	$f['item_cat']    = $add( array( 'menu-item-type' => 'taxonomy', 'menu-item-object' => 'category', 'menu-item-object-id' => $f['cat'], 'menu-item-title' => 'Anunțuri' ) );
	set_theme_mod( 'nav_menu_locations', array( 'primary' => $f['menu'] ) );
	return $f;
}

/**
 * Items of the 'primary' location keyed by menu item ID.
 *
 * @return array<int,object>
 */
function devorba_single_menu_items(): array {
	$out = array();
	foreach ( (array) wp_get_nav_menu_items( get_nav_menu_locations()['primary'] ) as $item ) {
		$out[ (int) $item->ID ] = $item;
	}
	return $out;
}

function test_single_menu_translated_on_secondary_language() {
	$f = devorba_single_menu_fixture();
	wp_set_current_user( 0 );
	devorba_test_go( home_url_raw( '/en/' ) );
	$items = devorba_single_menu_items();

	devorba_assert( isset( $items[ $f['item_hall'] ] ), 'item with an en translation is kept' );
	$hall = $items[ $f['item_hall'] ];
	devorba_assert_eq( (int) $hall->object_id, $f['hall_en'], 'object_id is the translation' );
	devorba_assert_eq( $hall->title, 'City hall', 'title is the translated post title (custom label replaced)' );
	devorba_assert_eq( $hall->url, get_permalink( $f['hall_en'] ), 'url is the permalink of the translation' );
	devorba_assert( false !== strpos( $hall->url, '/en/city-hall/' ), 'url is under /en/' );
	devorba_assert( in_array( 'is-cta', (array) $hall->classes, true ), 'item classes are kept' );

	devorba_assert( ! isset( $items[ $f['item_news'] ] ), 'item without an en translation is dropped' );
	devorba_assert( ! isset( $items[ $f['item_priv'] ] ), 'item whose translation is private is dropped for visitors' );

	devorba_assert( isset( $items[ $f['item_custom'] ] ), 'custom item kept' );
	devorba_assert_eq( $items[ $f['item_custom'] ]->url, 'https://example.org/contacte/', 'custom item url untouched' );
	devorba_assert_eq( $items[ $f['item_custom'] ]->title, 'Contacte', 'custom item title untouched' );
	devorba_assert( isset( $items[ $f['item_cat'] ] ), 'taxonomy item kept' );
	devorba_assert_eq( (int) $items[ $f['item_cat'] ]->object_id, $f['cat'], 'taxonomy item object_id untouched' );
	devorba_assert_eq( $items[ $f['item_cat'] ]->title, 'Anunțuri', 'taxonomy item title untouched' );

	$html = devorba_menus_render();
	devorba_assert( false !== strpos( $html, 'City hall' ) && false === strpos( $html, 'Eticheta primăriei' ), 'rendered menu shows the translated title' );
	devorba_assert( false === strpos( $html, 'Noutăți' ), 'rendered menu omits the untranslated page' );
}

function test_single_menu_private_translation_visible_to_editors() {
	$f     = devorba_single_menu_fixture();
	$admin = (int) wp_insert_user( array( 'user_login' => 'menu_admin', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	wp_set_current_user( $admin );
	devorba_test_go( home_url_raw( '/en/' ) );
	$items = devorba_single_menu_items();
	wp_set_current_user( 0 );
	devorba_assert( isset( $items[ $f['item_priv'] ] ), 'a user who can read the private translation sees the item' );
	devorba_assert_eq( (int) $items[ $f['item_priv'] ]->object_id, $f['priv_en'], 'it points at the translation' );
}

function test_single_menu_current_item_on_translation() {
	$f = devorba_single_menu_fixture();
	devorba_test_go( get_permalink( $f['hall_en'] ) );
	devorba_assert( is_page( $f['hall_en'] ), 'setup: the en page is queried' );
	$html = devorba_menus_render();
	devorba_assert( (bool) preg_match( '/<li[^>]*class="[^"]*current-menu-item[^"]*"[^>]*><a[^>]*>City hall</', $html ), 'the translated item is marked current' );
}

function test_single_menu_default_language_unchanged() {
	$f = devorba_single_menu_fixture();
	devorba_test_go( home_url_raw( '/' ) );
	$items = devorba_single_menu_items();
	devorba_assert_eq( count( $items ), 5, 'every item is kept in the default language' );
	devorba_assert_eq( (int) $items[ $f['item_hall'] ]->object_id, $f['hall_ro'], 'object_id unchanged' );
	devorba_assert_eq( $items[ $f['item_hall'] ]->title, 'Eticheta primăriei', 'custom label kept' );
	devorba_assert_eq( $items[ $f['item_hall'] ]->url, get_permalink( $f['hall_ro'] ), 'url unchanged' );
}

function test_single_menu_translation_can_be_turned_off() {
	$f = devorba_single_menu_fixture();
	add_filter( 'devorba/translate_menu_items', '__return_false' );
	devorba_test_go( home_url_raw( '/en/' ) );
	$items = devorba_single_menu_items();
	devorba_assert_eq( count( $items ), 5, 'opted out: no item dropped' );
	devorba_assert_eq( (int) $items[ $f['item_hall'] ]->object_id, $f['hall_ro'], 'opted out: object_id unchanged' );
}

function test_language_specific_menu_items_unchanged() {
	$f  = devorba_single_menu_fixture();
	$en = (int) wp_create_nav_menu( 'Main EN' );
	Translations::set( 'tax_nav_menu', devorba_test_tt( $en, 'nav_menu' ), 'en', (int) Translations::row( 'tax_nav_menu', devorba_test_tt( $f['menu'], 'nav_menu' ) )['group_id'], 'ro' );
	$item = (int) wp_update_nav_menu_item( $en, 0, array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $f['hall_en'], 'menu-item-title' => 'Our town hall', 'menu-item-status' => 'publish' ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( (int) get_nav_menu_locations()['primary'], $en, 'location resolves to the en menu' );
	$items = devorba_single_menu_items();
	devorba_assert_eq( array_keys( $items ), array( $item ), 'the en menu items as stored' );
	devorba_assert_eq( $items[ $item ]->title, 'Our town hall', 'custom label of the en menu kept' );
	$ro_items = wp_get_nav_menu_items( $f['menu'] );
	devorba_assert_eq( count( (array) $ro_items ), 5, 'a menu with a translation in the current language is not translated item by item' );
}

/**
 * Renders the menu asked by `menu` (any form), with no location.
 *
 * @param mixed $menu
 */
function devorba_menus_render_arg( $menu, array $extra = array() ): string {
	return (string) wp_nav_menu( array_merge( array( 'menu' => $menu, 'echo' => false, 'fallback_cb' => '__return_empty_string' ), $extra ) );
}

function devorba_menus_assert_en( string $html, string $what ) {
	devorba_assert( false !== strpos( $html, 'Home EN' ), $what . ': the en menu is rendered' );
	devorba_assert( false === strpos( $html, 'Acasa RO' ), $what . ': the ro items are not rendered' );
}

function test_menu_arg_by_slug_translated() {
	$m = devorba_menus_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_menus_assert_en( devorba_menus_render_arg( get_term( $m['ro'], 'nav_menu' )->slug ), 'slug' );
}

function test_menu_arg_by_name_translated() {
	devorba_menus_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_menus_assert_en( devorba_menus_render_arg( 'Meniu RO' ), 'name' );
}

function test_menu_arg_by_id_translated() {
	$m = devorba_menus_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_menus_assert_en( devorba_menus_render_arg( $m['ro'] ), 'id' );
}

function test_menu_arg_by_term_object_translated() {
	$m = devorba_menus_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_menus_assert_en( devorba_menus_render_arg( get_term( $m['ro'], 'nav_menu' ) ), 'term object' );
}

function test_menu_arg_with_location_prefers_requested_menu_translation() {
	$m     = devorba_menus_fixture();
	$other = (int) wp_create_nav_menu( 'Other menu' );
	wp_update_nav_menu_item( $other, 0, array( 'menu-item-title' => 'Other item', 'menu-item-url' => 'https://example.org/o', 'menu-item-status' => 'publish' ) );
	set_theme_mod( 'nav_menu_locations', array( 'primary' => $other ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	$html = devorba_menus_render_arg( $m['ro'], array( 'theme_location' => 'primary' ) );
	devorba_menus_assert_en( $html, 'menu and location' );
	devorba_assert( false === strpos( $html, 'Other item' ), 'the location menu is not rendered' );
}

function test_menu_arg_of_other_secondary_language() {
	$m  = devorba_menus_fixture();
	$ru = (int) wp_create_nav_menu( 'Menu RU' );
	wp_update_nav_menu_item( $ru, 0, array( 'menu-item-title' => 'Glavnaya RU', 'menu-item-url' => 'https://example.org/ru', 'menu-item-status' => 'publish' ) );
	Translations::set( 'tax_nav_menu', devorba_test_tt( $ru, 'nav_menu' ), 'ru', (int) Translations::row( 'tax_nav_menu', devorba_test_tt( $m['ro'], 'nav_menu' ) )['group_id'], 'ro' );
	devorba_test_go( home_url_raw( '/ru/' ) );
	$html = devorba_menus_render_arg( $m['en'] );
	devorba_assert( false !== strpos( $html, 'Glavnaya RU' ), 'the ru translation of the requested en menu is rendered' );
	devorba_assert( false === strpos( $html, 'Home EN' ), 'the en menu is not rendered on /ru/' );
}

function test_menu_arg_without_translation_keeps_requested() {
	$m = devorba_menus_fixture( false );
	devorba_test_go( home_url_raw( '/en/' ) );
	$html = devorba_menus_render_arg( $m['ro'] );
	devorba_assert( false !== strpos( $html, 'Acasa RO' ), 'no translation: the requested menu is rendered' );
}

function test_menu_arg_default_language_and_admin_untouched() {
	$m = devorba_menus_fixture();
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( \DeVorba\Core\Menus::filter_nav_menu_args( array( 'menu' => $m['ro'] ) ), array( 'menu' => $m['ro'] ), 'default language untouched' );
	devorba_test_go( home_url_raw( '/en/' ) );
	set_current_screen( 'nav-menus' );
	devorba_assert_eq( \DeVorba\Core\Menus::filter_nav_menu_args( array( 'menu' => $m['ro'] ) ), array( 'menu' => $m['ro'] ), 'admin untouched' );
	unset( $GLOBALS['current_screen'] );
}

function test_menu_arg_unknown_menu_untouched() {
	devorba_menus_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( \DeVorba\Core\Menus::filter_nav_menu_args( array( 'menu' => 'no-such-menu' ) ), array( 'menu' => 'no-such-menu' ), 'unknown menu untouched' );
	devorba_assert_eq( \DeVorba\Core\Menus::filter_nav_menu_args( array( 'menu' => 999999 ) ), array( 'menu' => 999999 ), 'unknown id untouched' );
}

function test_menu_arg_costs_nothing_without_menu() {
	devorba_menus_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	$count = 0;
	$spy   = static function ( $q ) use ( &$count ) {
		++$count;
		return $q;
	};
	add_filter( 'query', $spy );
	$args = \DeVorba\Core\Menus::filter_nav_menu_args( array( 'theme_location' => 'primary' ) );
	remove_filter( 'query', $spy );
	devorba_assert_eq( $args, array( 'theme_location' => 'primary' ), 'args unchanged' );
	devorba_assert_eq( $count, 0, 'no query without a menu argument' );
}
