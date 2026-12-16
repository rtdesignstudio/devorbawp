<?php
/**
 * The WPML language switchers (wpml_language_switcher): menu slots become #devorba-switcher
 * items (Import\SwitcherMenus), WPML switcher items saved in menus are shown as DeVorbaWP
 * switchers, the other places are listed to redo by hand, and a cancel removes the items the
 * import created.
 */

use DeVorba\Core\Settings;
use DeVorba\Core\SwitcherMenu;
use DeVorba\Import\Engine;
use DeVorba\Import\Source;
use DeVorba\Import\SwitcherMenus;
use DeVorba\Import\Verify;
use DeVorba\Import\Steps\SettingsStep;
use DeVorba\Import\Steps\TranslationsStep;
use DeVorba\Installer;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';
require_once __DIR__ . '/lib-import.php';

/**
 * A WPML site in ro (default) and en, with the same DeVorba languages.
 */
function devorba_isw_site(): void {
	Seed::site( array( 'ro', 'en' ) );
	devorba_test_langs( array( 'ro', 'en' ) );
}

/**
 * A menu with custom links titled $titles; returns its term_id.
 */
function devorba_isw_menu( string $name, array $titles ): int {
	$menu = (int) wp_create_nav_menu( $name . ' ' . wp_generate_password( 6, false ) );
	foreach ( $titles as $title ) {
		wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-title'  => $title,
				'menu-item-url'    => home_url_raw( '/' . sanitize_title( $title ) . '/' ),
				'menu-item-type'   => 'custom',
				'menu-item-status' => 'publish',
			)
		);
	}
	return $menu;
}

/**
 * Link menus as one WPML translation group ([ lang => term_id ]), with the DeVorba tables empty
 * (what Engine::start leaves).
 */
function devorba_isw_group( array $menus ): void {
	global $wpdb;
	$tt = array();
	foreach ( $menus as $lang => $menu ) {
		$tt[ $lang ] = devorba_test_tt( $menu, 'nav_menu' );
	}
	Seed::group( 'tax_nav_menu', $tt, (string) array_keys( $menus )[0] );
	$wpdb->query( 'DELETE FROM ' . Installer::table() );
	$wpdb->query( 'DELETE FROM ' . Installer::import_log_table() );
	wp_cache_flush();
}

/**
 * Run the translations step to its end (it converts the switchers); returns the final state.
 */
function devorba_isw_translations( array $state = array() ): array {
	$state = array() === $state ? Engine::defaults() : $state;
	for ( $i = 0; $i < 100; $i++ ) {
		$state = TranslationsStep::run( $state, 1000 );
		if ( ! empty( $state['step_complete'] ) ) {
			return $state;
		}
	}
	throw new \Exception( 'the translations step did not complete' );
}

/**
 * Items of a menu, in order: [ title, url ] (whatever the language).
 */
function devorba_isw_items( int $menu ): array {
	$out = array();
	foreach ( (array) wp_get_nav_menu_items( $menu, array( 'post_status' => 'any' ) ) as $item ) {
		$out[] = array( (string) $item->title, (string) $item->url );
	}
	return $out;
}

function devorba_isw_switchers( int $menu ): int {
	$n = 0;
	foreach ( devorba_isw_items( $menu ) as $item ) {
		$n += SwitcherMenu::URL === $item[1] ? 1 : 0;
	}
	return $n;
}

function devorba_isw_count_items(): int {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'nav_menu_item'" );
}

function test_menu_slot_becomes_switcher_item_after() {
	devorba_isw_site();
	$menu = devorba_isw_menu( 'Principal', array( 'Acasa', 'Despre', 'Contact' ) );
	devorba_isw_group( array( 'ro' => $menu ) );
	Seed::switcher_menus( array( $menu => array( 'position_in_menu' => 'after' ) ) );
	$state = devorba_isw_translations();

	$items = devorba_isw_items( $menu );
	devorba_assert_eq( count( $items ), 4, 'one item added' );
	devorba_assert_eq( $items[3][1], '#devorba-switcher', 'after: the switcher is the last item' );
	devorba_assert_eq( $items[3][0], 'Languages', 'titled Languages' );
	devorba_assert_eq( array( $items[0][0], $items[1][0], $items[2][0] ), array( 'Acasa', 'Despre', 'Contact' ), 'the others keep their order' );
	devorba_assert_eq( $state['report']['switcher']['converted'], 1, 'one menu converted' );
	devorba_assert_eq( count( $state['report']['switcher']['created'] ), 1, 'its item recorded' );

	devorba_test_go( home_url_raw( '/en/' ) );
	$html = (string) wp_nav_menu(
		array(
			'menu'        => $menu,
			'echo'        => false,
			'fallback_cb' => false,
			'container'   => false,
		)
	);
	devorba_assert( false !== strpos( $html, devorba_home_url( 'en' ) ), 'the languages are rendered' );
	devorba_assert( false !== strpos( $html, 'devorba-menu-switcher' ), 'with the switcher class' );
}

function test_menu_slot_before_puts_item_first() {
	devorba_isw_site();
	$menu = devorba_isw_menu( 'Principal', array( 'Acasa', 'Despre', 'Contact' ) );
	devorba_isw_group( array( 'ro' => $menu ) );
	Seed::switcher_menus( array( $menu => array( 'position_in_menu' => 'before' ) ) );
	devorba_isw_translations();

	$items = devorba_isw_items( $menu );
	devorba_assert_eq( $items[0][1], '#devorba-switcher', 'before: the switcher is the first item' );
	devorba_assert_eq( array( $items[1][0], $items[2][0], $items[3][0] ), array( 'Acasa', 'Despre', 'Contact' ), 'the others keep their order' );
}

function test_slot_applies_to_menu_translations() {
	devorba_isw_site();
	$ro = devorba_isw_menu( 'Principal', array( 'Acasa', 'Contact' ) );
	$en = devorba_isw_menu( 'Main', array( 'Home', 'Contact' ) );
	devorba_isw_group( array( 'ro' => $ro, 'en' => $en ) );
	Seed::switcher_menus( array( $ro => array() ) );
	$state = devorba_isw_translations();

	devorba_assert_eq( array( devorba_isw_switchers( $ro ), devorba_isw_switchers( $en ) ), array( 1, 1 ), 'the menu and its translation get the switcher' );
	devorba_assert_eq( $state['report']['switcher']['converted'], 2, 'two menus converted' );
}

function test_convert_is_idempotent() {
	devorba_isw_site();
	$ro = devorba_isw_menu( 'Principal', array( 'Acasa' ) );
	$en = devorba_isw_menu( 'Main', array( 'Home' ) );
	devorba_isw_group( array( 'ro' => $ro, 'en' => $en ) );
	Seed::switcher_menus( array( $ro => array( 'position_in_menu' => 'before' ) ) );
	$state = devorba_isw_translations();
	$count = devorba_isw_count_items();

	// The last batch of the step runs again (a resume after an interruption): same import.
	$again = devorba_isw_translations( $state );
	devorba_assert_eq( array( devorba_isw_switchers( $ro ), devorba_isw_switchers( $en ) ), array( 1, 1 ), 'one switcher per menu' );
	devorba_assert_eq( devorba_isw_count_items(), $count, 'nothing created again' );
	sort( $state['report']['switcher']['created'] );
	sort( $again['report']['switcher']['created'] );
	devorba_assert_eq( $again['report']['switcher']['created'], $state['report']['switcher']['created'], 'the items of this import are still recorded (a cancel removes them)' );

	// Another import (a reset): the items of the finished one are not recorded as its own.
	$other            = Engine::defaults();
	$other['started'] = time() + 1000;
	$other            = devorba_isw_translations( $other );
	devorba_assert_eq( array( devorba_isw_switchers( $ro ), devorba_isw_switchers( $en ) ), array( 1, 1 ), 'still one switcher per menu' );
	devorba_assert_eq( $other['report']['switcher']['created'], array(), 'nothing created by the new import' );
	devorba_assert_eq( $other['report']['switcher']['converted'], 0, 'nothing converted by the new import' );
	SwitcherMenus::convert( new Source(), (string) ( time() + 5000 ) );
	devorba_assert_eq( devorba_isw_count_items(), $count, 'a direct call creates nothing either' );
}

function test_stored_wpml_ls_item_rendered_as_switcher() {
	devorba_isw_site();
	devorba_switcher_fixture();
	devorba_test_langs( array( 'ro', 'en' ) );
	$menu = devorba_isw_menu( 'Principal', array( 'Acasa' ) );
	wp_update_nav_menu_item(
		$menu,
		0,
		array(
			'menu-item-title'     => 'Language switcher',
			'menu-item-type'      => 'wpml_ls_menu_item',
			'menu-item-object'    => 'wpml_ls_menu_item',
			'menu-item-object-id' => 0,
			'menu-item-status'    => 'publish',
		)
	);
	devorba_isw_group( array( 'ro' => $menu ) );
	// A slot on the same menu: WPML's saved item already stands for it.
	Seed::switcher_menus( array( $menu => array() ) );

	devorba_test_go( home_url_raw( '/en/' ) );
	$items = array();
	$i     = 1;
	foreach ( wp_get_nav_menu_items( $menu ) as $item ) {
		$items[ $i++ ] = $item;
	}
	$out  = SwitcherMenu::menu_objects( $items );
	$left = array_filter(
		$out,
		static function ( $item ) {
			return 'wpml_ls_menu_item' === $item->type && empty( $item->devorba_language );
		}
	);
	devorba_assert_eq( count( $left ), 0, 'the WPML item is replaced' );
	$languages = array_values( array_filter( array_map( static function ( $item ) {
		return isset( $item->devorba_language ) ? (string) $item->devorba_language : '';
	}, $out ) ) );
	devorba_assert_eq( $languages, array( 'ro', 'en' ), 'by the languages' );

	$count  = devorba_isw_count_items();
	$result = SwitcherMenus::convert( new Source(), (string) ( time() + 5000 ) );
	devorba_assert_eq( $result['kept'], 1, 'the saved WPML item is counted' );
	devorba_assert_eq( array( $result['converted'], $result['created'] ), array( 0, array() ), 'its menu gets no second switcher' );
	devorba_assert_eq( devorba_isw_count_items(), $count, 'nothing written' );
}

function test_slot_display_settings_mapped() {
	$slot = array(
		'position'     => 'after',
		'hierarchical' => 1,
		'flags'        => array(
			'display_flags'                 => 1,
			'display_names_in_native_lang'  => 1,
			'display_names_in_current_lang' => 0,
			'display_link_for_current_lang' => 0,
		),
	);
	$second = array(
		'position'     => 'after',
		'hierarchical' => 0,
		'flags'        => array(
			'display_flags'                 => 0,
			'display_names_in_native_lang'  => 0,
			'display_names_in_current_lang' => 1,
			'display_link_for_current_lang' => 1,
		),
	);
	$out = SwitcherMenus::settings_from_slots( array( 'x' => 1 ), array( 7 => $slot, 8 => $second ) );
	devorba_assert_eq(
		array( $out['switcher_flags'], $out['switcher_names'], $out['switcher_current'], $out['switcher_layout'], $out['x'] ),
		array( 1, 'native', 0, 'dropdown', 1 ),
		'the first slot decides'
	);
	$slot['flags']['display_names_in_native_lang'] = 0;
	devorba_assert_eq( SwitcherMenus::settings_from_slots( array(), array( 7 => $slot ) )['switcher_names'], 'code', 'a flag without names shows the code' );
	$slot['flags']['display_names_in_current_lang'] = 1;
	devorba_assert_eq( SwitcherMenus::settings_from_slots( array(), array( 7 => $slot ) )['switcher_names'], 'current', 'current language names' );
	$slot['flags']['display_names_in_native_lang'] = 1;
	devorba_assert_eq( SwitcherMenus::settings_from_slots( array(), array( 7 => $slot ) )['switcher_names'], 'both', 'both names' );
	devorba_assert_eq( SwitcherMenus::settings_from_slots( array( 'a' => 1 ), array() ), array( 'a' => 1 ), 'no slot, nothing changes' );

	// Through the settings step.
	devorba_isw_site();
	$menu = devorba_isw_menu( 'Principal', array( 'Acasa' ) );
	Seed::switcher_menus(
		array(
			$menu => array(
				'is_hierarchical'               => 1,
				'display_flags'                 => 1,
				'display_names_in_native_lang'  => 1,
				'display_names_in_current_lang' => 0,
				'display_link_for_current_lang' => 0,
			),
		)
	);
	SettingsStep::run( Engine::defaults() );
	$settings = Settings::get();
	devorba_assert_eq(
		array( $settings['switcher_flags'], $settings['switcher_names'], $settings['switcher_current'], $settings['switcher_layout'] ),
		array( 1, 'native', 0, 'dropdown' ),
		'the settings step imports the slot look'
	);
	$slots = ( new Source() )->switcher_menu_slots();
	devorba_assert_eq( array_keys( $slots ), array( $menu ), 'slots by menu term_id' );
	devorba_assert_eq( $slots[ $menu ]['position'], 'after', 'position read' );
}

function test_other_places_listed_as_redo() {
	devorba_isw_site();
	Seed::switcher_menus( array(), array( 'sidebar-wpml' => array() ), true );
	$widgets                 = (array) get_option( 'sidebars_widgets', array() );
	$widgets['sidebar-lang'] = array( 'icl_lang_sel_widget-3' );
	update_option( 'sidebars_widgets', $widgets );
	$post = (int) wp_insert_post(
		array(
			'post_title'   => 'Shortcode page',
			'post_content' => 'Before [wpml_language_selector_widget] after',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		)
	);
	wp_insert_post(
		array(
			'post_title'   => 'Draft page',
			'post_content' => '[wpml_language_switcher]',
			'post_status'  => 'draft',
			'post_type'    => 'page',
		)
	);
	$result = SwitcherMenus::convert( new Source(), (string) ( time() + 5000 ) );
	$redo   = array();
	foreach ( $result['redo'] as $place ) {
		$redo[] = $place['kind'] . ': ' . $place['where'];
	}
	devorba_assert( in_array( 'widget_area: sidebar-wpml', $redo, true ), 'widget area slot: ' . implode( ' | ', $redo ) );
	devorba_assert( in_array( 'footer: footer', $redo, true ), 'footer slot' );
	devorba_assert( in_array( 'widget: sidebar-lang', $redo, true ), 'WPML widget instance' );
	devorba_assert( in_array( 'shortcode: Shortcode page (#' . $post . ')', $redo, true ), 'post with a shortcode' );
	devorba_assert_eq( count( $redo ), 4, 'drafts and hidden slots are left out' );
	devorba_assert_eq( $result['converted'], 0, 'nothing to convert' );
}

/**
 * WPML switchers placed as blocks (block themes: a template part, a navigation menu; or a post)
 * render nothing without WPML: they are listed to redo by hand, with their place (final review,
 * Task 6 M7).
 */
function test_switcher_blocks_listed_as_redo() {
	devorba_isw_site();
	$part = (int) wp_insert_post(
		array(
			'post_title'   => 'Header part',
			'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:wpml/language-switcher {"layout":"dropdown"} /--></div><!-- /wp:group -->',
			'post_status'  => 'publish',
			'post_type'    => 'wp_template_part',
		)
	);
	$nav  = (int) wp_insert_post(
		array(
			'post_title'   => 'Main navigation',
			'post_content' => '<!-- wp:navigation-link {"label":"Home"} /--><!-- wp:wpml/navigation-language-switcher /-->',
			'post_status'  => 'publish',
			'post_type'    => 'wp_navigation',
		)
	);
	wp_insert_post(
		array(
			'post_title'   => 'Draft with block',
			'post_content' => '<!-- wp:wpml/language-switcher /-->',
			'post_status'  => 'draft',
			'post_type'    => 'page',
		)
	);
	$result = SwitcherMenus::convert( new Source(), (string) ( time() + 5000 ) );
	$redo   = array();
	foreach ( $result['redo'] as $place ) {
		$redo[] = $place['kind'] . ': ' . $place['where'];
	}
	devorba_assert( in_array( 'block: Header part (#' . $part . ')', $redo, true ), 'switcher block in a template part: ' . implode( ' | ', $redo ) );
	devorba_assert( in_array( 'block: Main navigation (#' . $nav . ')', $redo, true ), 'navigation switcher block in a wp_navigation menu' );
	devorba_assert_eq( count( $redo ), 2, 'drafts are left out' );
}

function test_report_counts_converted_and_redo() {
	devorba_isw_site();
	$menu = devorba_isw_menu( 'Principal', array( 'Acasa' ) );
	devorba_isw_group( array( 'ro' => $menu ) );
	Seed::switcher_menus( array( $menu => array() ), array(), true );
	$state = devorba_isw_translations();
	$text  = Verify::build_report( $state )['text'];
	$name  = wp_get_nav_menu_object( $menu )->name;
	devorba_assert( false !== strpos( $text, 'Language switchers converted in menus: 1 (menus: ' . $name . '); WPML switcher items shown as DeVorbaWP switchers: 0.' ), 'converted line' );
	devorba_assert( false !== strpos( $text, "To redo by hand (WPML switchers that cannot be converted):\n  - footer: footer" ), 'redo lines' );
	devorba_assert( false !== strpos( $text, 'Theme code that calls the WPML switcher keeps working through the WPML compatibility layer.' ), 'theme code line' );

	devorba_assert_eq( \DeVorba\Import\ReportNotes::lines( array( 'switcher' => array( 'converted' => 0, 'kept' => 0, 'created' => array(), 'redo' => array() ) ) ), array(), 'nothing to say, no lines' );
}

function test_cancel_removes_created_items() {
	devorba_impf_steps();
	devorba_impf_site();
	$ro   = devorba_isw_menu( 'Principal', array( 'Acasa', 'Contact' ) );
	$en   = devorba_isw_menu( 'Main', array( 'Home', 'Contact' ) );
	$mine = devorba_isw_menu( 'Footer', array( 'Legal' ) );
	// The owner's own switcher item (made in Appearance > Menus): never removed.
	$own = (int) wp_update_nav_menu_item(
		$mine,
		0,
		array(
			'menu-item-title'  => 'Languages',
			'menu-item-url'    => SwitcherMenu::URL,
			'menu-item-type'   => 'custom',
			'menu-item-status' => 'publish',
		)
	);
	Seed::group( 'tax_nav_menu', array( 'ro' => devorba_test_tt( $ro, 'nav_menu' ), 'en' => devorba_test_tt( $en, 'nav_menu' ) ), 'ro' );
	Seed::switcher_menus( array( $ro => array( 'position_in_menu' => 'before' ) ) );
	$before = array( devorba_isw_items( $ro ), devorba_isw_items( $en ), devorba_isw_items( $mine ) );

	$engine = new Engine();
	$engine->start( array() );
	for ( $i = 0; $i < 100 && in_array( $engine->state()['step'], array( 'settings', 'translations' ), true ); $i++ ) {
		$engine->run_batch();
	}
	devorba_assert_eq( array( devorba_isw_switchers( $ro ), devorba_isw_switchers( $en ) ), array( 1, 1 ), 'the import converted the slot' );
	$engine->cancel();
	devorba_assert_eq( array( devorba_isw_items( $ro ), devorba_isw_items( $en ), devorba_isw_items( $mine ) ), $before, 'the created items are removed, nothing else' );
	devorba_assert( null !== get_post( $own ), 'the owner\'s switcher item is kept' );
}

function test_cancel_removes_items_of_an_unsaved_batch() {
	devorba_impf_steps();
	devorba_impf_site();
	$ro = devorba_isw_menu( 'Principal', array( 'Acasa' ) );
	Seed::group( 'tax_nav_menu', array( 'ro' => devorba_test_tt( $ro, 'nav_menu' ) ), 'ro' );
	Seed::switcher_menus( array( $ro => array() ) );
	$before = devorba_isw_items( $ro );

	$engine = new Engine();
	$engine->start( array() );
	$engine->run_batch(); // settings.
	$state = $engine->state();
	// The batch that converts the switchers dies before its state is saved.
	devorba_isw_translations( $state );
	devorba_assert_eq( devorba_isw_switchers( $ro ), 1, 'converted' );
	devorba_assert( empty( $engine->state()['report']['switcher'] ), 'not in the saved state' );
	$engine->cancel();
	devorba_assert_eq( devorba_isw_items( $ro ), $before, 'the cancel still finds the items this import created' );
}

function test_unreadable_switcher_option_converts_nothing() {
	global $wpdb;
	devorba_isw_site();
	$menu = devorba_isw_menu( 'Principal', array( 'Acasa' ) );
	foreach ( array( 'a:2:{s:5:"menus";a:1:{i:' . $menu . ';O:17:"WPML_LS_Menu_Slot":', 's:5:"menus";', 'a:1:{s:5:"menus";s:3:"abc";}', 'a:1:{s:5:"menus";a:1:{i:' . $menu . ';s:3:"abc";}}' ) as $raw ) {
		$wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => 'wpml_language_switcher',
				'option_value' => $raw,
				'autoload'     => 'no',
			)
		);
		wp_cache_delete( 'wpml_language_switcher', 'options' );
		$result = SwitcherMenus::convert( new Source(), (string) ( time() + 5000 ) );
		devorba_assert_eq( array( $result['converted'], $result['created'] ), array( 0, array() ), 'corrupt option: nothing converted (' . $raw . ')' );
		devorba_assert_eq( devorba_isw_switchers( $menu ), 0, 'no item' );
	}
}

function test_hook_that_throws_during_creation_leaves_a_marked_item() {
	devorba_impf_steps();
	devorba_impf_site();
	$ro   = devorba_isw_menu( 'Principal', array( 'Acasa', 'Contact' ) );
	$en   = devorba_isw_menu( 'Main', array( 'Home', 'Contact' ) );
	$mine = devorba_isw_menu( 'Footer', array( 'Legal' ) );
	Seed::group( 'tax_nav_menu', array( 'ro' => devorba_test_tt( $ro, 'nav_menu' ), 'en' => devorba_test_tt( $en, 'nav_menu' ) ), 'ro' );
	Seed::switcher_menus( array( $ro => array( 'position_in_menu' => 'before' ) ) );
	$before = array( devorba_isw_items( $ro ), devorba_isw_items( $en ), devorba_isw_items( $mine ) );

	$engine = new Engine();
	$engine->start( array() );
	$engine->run_batch(); // settings.
	$state = $engine->state();
	devorba_assert_eq( $state['step'], 'translations', 'at the translations step' );

	// Another plugin's hooks throw while an item is created: first a hook of the post save (the
	// ro item; core's menu item API has not finished), then the last hook of the menu item API
	// (the run again finds the ro item and stops at the en one).
	foreach ( array( 'save_post_nav_menu_item' => 1, 'wp_update_nav_menu_item' => 2 ) as $hook => $made ) {
		$thrower = static function () {
			throw new \RuntimeException( 'purge failed' );
		};
		add_action( $hook, $thrower );
		$thrown = '';
		try {
			devorba_isw_translations( $state );
		} catch ( \RuntimeException $e ) {
			$thrown = $e->getMessage();
		}
		remove_action( $hook, $thrower );
		devorba_assert_eq( $thrown, 'purge failed', "the hook threw ({$hook})" );
		devorba_assert_eq( count( SwitcherMenus::marked( (string) $state['started'] ) ), $made, "the half-made item carries the marker ({$hook})" );
		devorba_assert_eq( array( devorba_isw_switchers( $ro ), devorba_isw_switchers( $en ) ), array( 1, $made - 1 ), "each one in its menu, never twice ({$hook})" );
	}

	// A run again (the batch is retried): the item is this import's, completed, not doubled.
	$again = devorba_isw_translations( $state );
	devorba_assert_eq( array( devorba_isw_switchers( $ro ), devorba_isw_switchers( $en ) ), array( 1, 1 ), 'one switcher per menu' );
	devorba_assert_eq( $again['report']['switcher']['converted'], 2, 'both menus counted as converted' );
	$first = wp_get_nav_menu_items( $ro )[0];
	devorba_assert_eq( array( $first->url, $first->post_status, in_array( SwitcherMenus::ITEM_CLASS, (array) $first->classes, true ) ), array( SwitcherMenu::URL, 'publish', true ), 'the item is completed, first in the menu' );
	devorba_assert_eq( count( SwitcherMenus::marked( (string) $state['started'] ) ), 2, 'no extra item was made' );

	// Cancel without the retried state saved: everything this import created goes.
	$engine->cancel();
	devorba_assert_eq( array( devorba_isw_items( $ro ), devorba_isw_items( $en ), devorba_isw_items( $mine ) ), $before, 'the cancel removes the items, nothing else' );
	devorba_assert_eq( SwitcherMenus::marked( (string) $state['started'] ), array(), 'no marked item left' );
}

function test_hook_that_throws_then_cancel_removes_the_item() {
	devorba_impf_steps();
	devorba_impf_site();
	$ro = devorba_isw_menu( 'Principal', array( 'Acasa' ) );
	Seed::group( 'tax_nav_menu', array( 'ro' => devorba_test_tt( $ro, 'nav_menu' ) ), 'ro' );
	Seed::switcher_menus( array( $ro => array() ) );
	$before = devorba_isw_items( $ro );
	$engine = new Engine();
	$engine->start( array() );
	$engine->run_batch();
	$state   = $engine->state();
	$thrower = static function () {
		throw new \RuntimeException( 'purge failed' );
	};
	add_action( 'save_post', $thrower );
	try {
		devorba_isw_translations( $state );
	} catch ( \RuntimeException $e ) {
		unset( $e );
	}
	remove_action( 'save_post', $thrower );
	devorba_assert_eq( count( SwitcherMenus::marked( (string) $state['started'] ) ), 1, 'a half-made item is left' );
	$engine->cancel();
	devorba_assert_eq( devorba_isw_items( $ro ), $before, 'the cancel removes it' );
	devorba_assert_eq( SwitcherMenus::marked( (string) $state['started'] ), array(), 'nothing marked is left' );
}

function test_kept_counts_only_items_in_menus() {
	global $wpdb;
	devorba_isw_site();
	$menu = devorba_isw_menu( 'Principal', array( 'Acasa' ) );
	$add  = static function ( int $menu_id, string $status ) {
		return (int) wp_update_nav_menu_item(
			$menu_id,
			0,
			array(
				'menu-item-title'  => 'Language switcher',
				'menu-item-type'   => 'wpml_ls_menu_item',
				'menu-item-object' => 'wpml_ls_menu_item',
				'menu-item-status' => $status,
			)
		);
	};
	$add( $menu, 'publish' );
	$trashed = $add( $menu, 'publish' );
	$wpdb->update( $wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $trashed ) );
	$orphan = $add( $menu, 'publish' );
	$wpdb->delete( $wpdb->term_relationships, array( 'object_id' => $orphan ) );
	clean_post_cache( $trashed );
	$result = SwitcherMenus::convert( new Source(), (string) time() );
	devorba_assert_eq( $result['kept'], 1, 'trashed and orphaned WPML items are not counted' );
}
