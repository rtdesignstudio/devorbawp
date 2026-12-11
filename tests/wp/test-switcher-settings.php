<?php
/**
 * The switcher settings (Settings → Language switcher → Appearance) are the defaults of the block,
 * the shortcode and devorba_language_switcher(); each can still override them. With the default
 * settings, every switcher renders exactly what it rendered before the settings existed.
 */

use DeVorba\Core\Settings;

/**
 * Markup rendered by the switcher before the settings existed (tests/fixtures/switcher/), on
 * /en/about/ of devorba_switcher_fixture().
 */
function devorba_switcher_golden( string $name ): string {
	$html = (string) file_get_contents( DEVORBA_PATH . 'tests/fixtures/switcher/' . $name . '.html' );
	return str_replace( array( '{HOME}', '{PLUGIN}' ), array( home_url_raw( '/' ), DEVORBA_URL ), $html );
}

function devorba_switcher_block( array $attrs ): string {
	return render_block(
		array(
			'blockName'    => 'devorba/switcher',
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		)
	);
}

function test_switcher_default_settings_keep_the_old_markup() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$list     = devorba_switcher_golden( 'list' );
	$dropdown = devorba_switcher_golden( 'dropdown-skip' );
	devorba_assert( '' !== $list && '' !== $dropdown, 'golden fixtures read' );

	devorba_assert_eq( devorba_language_switcher(), $list, 'PHP function without arguments: unchanged' );
	devorba_assert_eq( devorba_switcher_block( array() ), $list, 'a block saved with the default attributes (none in its markup): unchanged' );
	devorba_assert_eq( do_shortcode( '[devorba_switcher]' ), $list, 'shortcode without attributes: unchanged' );
	devorba_assert_eq( devorba_switcher_block( array( 'layout' => 'dropdown', 'skipMissing' => true ) ), $dropdown, 'a block saved as dropdown hiding missing: unchanged' );
	devorba_assert_eq( do_shortcode( '[devorba_switcher style="dropdown" skip_missing="1"]' ), $dropdown, 'shortcode with its attributes: unchanged' );
	devorba_assert_eq( devorba_language_switcher( array( 'style' => 'dropdown', 'skip_missing' => true ) ), $dropdown, 'PHP function with its arguments: unchanged' );
	// A block saved by hand with the old default values spelled out renders the same too.
	devorba_assert_eq( devorba_switcher_block( array( 'layout' => 'list', 'skipMissing' => false ) ), $list, 'explicit old defaults: unchanged' );
}

function test_switcher_block_attributes_inherit_the_settings() {
	$attrs = WP_Block_Type_Registry::get_instance()->get_registered( 'devorba/switcher' )->attributes;
	foreach ( array( 'layout', 'skipMissing', 'flags', 'names', 'showCurrent' ) as $name ) {
		devorba_assert( isset( $attrs[ $name ] ), "block attribute {$name}" );
		devorba_assert( ! array_key_exists( 'default', $attrs[ $name ] ), "block attribute {$name} has no default: absent means the settings" );
	}
}

function test_switcher_settings_are_the_defaults_everywhere() {
	devorba_switcher_fixture();
	devorba_test_settings(
		array(
			'switcher_layout'       => 'dropdown',
			'switcher_skip_missing' => 1,
		)
	);
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$dropdown = devorba_switcher_golden( 'dropdown-skip' );
	devorba_assert_eq( devorba_language_switcher(), $dropdown, 'PHP function follows the settings' );
	devorba_assert_eq( devorba_switcher_block( array() ), $dropdown, 'block follows the settings' );
	devorba_assert_eq( do_shortcode( '[devorba_switcher]' ), $dropdown, 'shortcode follows the settings' );

	// Local overrides win.
	$list = devorba_switcher_golden( 'list' );
	devorba_assert_eq( devorba_switcher_block( array( 'layout' => 'list', 'skipMissing' => false ) ), $list, 'block attributes override the settings' );
	devorba_assert_eq( do_shortcode( '[devorba_switcher style="list" skip_missing="0"]' ), $list, 'shortcode attributes override the settings' );
	devorba_assert_eq( devorba_language_switcher( array( 'style' => 'list', 'skip_missing' => false ) ), $list, 'PHP arguments override the settings' );
}

function test_switcher_flags_setting_and_override() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_flags' => 0 ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	devorba_assert( false === strpos( devorba_language_switcher(), '<img' ), 'no flags' );
	devorba_assert( false === strpos( devorba_switcher_block( array() ), '<img' ), 'block: no flags' );
	devorba_assert( false !== strpos( do_shortcode( '[devorba_switcher flags="1"]' ), 'devorba-switcher__flag' ), 'shortcode turns flags back on' );
	devorba_assert( false !== strpos( devorba_switcher_block( array( 'flags' => true ) ), 'devorba-switcher__flag' ), 'block turns flags back on' );
	devorba_assert( false !== strpos( devorba_language_switcher( array( 'flags' => true ) ), 'devorba-switcher__flag' ), 'PHP turns flags back on' );
}

function test_switcher_names_modes() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );

	devorba_test_settings( array( 'switcher_names' => 'current' ) );
	$h = devorba_language_switcher();
	devorba_assert( false !== strpos( $h, '<span class="devorba-switcher__name">Romanian</span>' ), 'ro named in English: ' . $h );
	devorba_assert( false === strpos( $h, 'Română' ), 'no native name' );
	devorba_assert( false === strpos( $h, ' lang="ro"' ) && false !== strpos( $h, 'hreflang="ro"' ), 'text in the page language: no lang="ro" on it, hreflang kept' );

	devorba_test_settings( array( 'switcher_names' => 'both' ) );
	$h = devorba_language_switcher();
	devorba_assert( false !== strpos( $h, '<span class="devorba-switcher__name" lang="ro">Română</span> <span class="devorba-switcher__translated">(Romanian)</span>' ), 'native, then the name in the page language: ' . $h );
	devorba_assert( false === strpos( $h, '(English)' ), 'the same name is not repeated' );

	// Overrides.
	devorba_assert( false !== strpos( do_shortcode( '[devorba_switcher names="native"]' ), '>Română</span>' ) && false === strpos( do_shortcode( '[devorba_switcher names="native"]' ), '(Romanian)' ), 'shortcode names override' );
	devorba_assert( false === strpos( devorba_switcher_block( array( 'names' => 'current' ) ), 'Română' ), 'block names override' );
	devorba_assert( false !== strpos( do_shortcode( '[devorba_switcher names="evil"]' ), '(Romanian)' ), 'an unknown value keeps the setting' );
}

function test_switcher_current_language_hidden() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_current' => 0 ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$h = devorba_language_switcher();
	devorba_assert( false === strpos( $h, 'hreflang="en"' ) && false !== strpos( $h, 'hreflang="ro"' ), 'list without the current language' );
	$h = devorba_language_switcher( array( 'style' => 'dropdown' ) );
	devorba_assert( 1 === preg_match( '#<summary[^>]*>.*English.*</summary>#', $h ), 'the dropdown still shows it, as its button' );
	devorba_assert( false === strpos( $h, 'hreflang="en"' ), 'but not in its menu' );
	devorba_assert( false !== strpos( devorba_switcher_block( array( 'showCurrent' => true ) ), 'hreflang="en"' ), 'block shows it again' );
	devorba_assert( false !== strpos( do_shortcode( '[devorba_switcher current="1"]' ), 'hreflang="en"' ), 'shortcode shows it again' );
}

function test_switcher_options_resolve() {
	devorba_test_settings(
		array(
			'switcher_layout'       => 'dropdown',
			'switcher_flags'        => 0,
			'switcher_names'        => 'both',
			'switcher_current'      => 0,
			'switcher_skip_missing' => 1,
		)
	);
	devorba_assert_eq(
		\DeVorba\Core\Switcher::options( array() ),
		array(
			'style'        => 'dropdown',
			'flags'        => false,
			'names'        => 'both',
			'current'      => false,
			'skip_missing' => true,
			'open'         => 'click',
		),
		'settings are the defaults'
	);
	devorba_assert_eq(
		\DeVorba\Core\Switcher::options( array( 'style' => 'list', 'flags' => 1, 'names' => 'native', 'current' => '1', 'skip_missing' => null, 'order' => 'settings' ) ),
		array(
			'style'        => 'list',
			'flags'        => true,
			'names'        => 'native',
			'current'      => true,
			'skip_missing' => true,
			'order'        => 'settings',
			'open'         => 'click',
		),
		'given values win; null means the setting; other args are kept'
	);
	devorba_assert_eq( Settings::get()['switcher_layout'], 'dropdown', 'settings stored' );
}

function test_switcher_dropdown_opens_on_click_by_default() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_layout' => 'dropdown', 'switcher_skip_missing' => 1 ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	devorba_assert_eq( devorba_language_switcher(), devorba_switcher_golden( 'dropdown-skip' ), 'click: the <details> markup of before' );
	devorba_assert( ! wp_script_is( 'devorba-switcher-hover', 'enqueued' ), 'click: no script' );
}

function test_switcher_dropdown_on_hover() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_layout' => 'dropdown', 'switcher_dropdown_open' => 'hover' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$h = devorba_language_switcher();
	devorba_assert( 0 === strpos( $h, '<nav class="devorba-switcher devorba-switcher--dropdown devorba-switcher--hover"' ), 'hover variant: ' . $h );
	devorba_assert( false !== strpos( $h, '<summary class="devorba-switcher__summary">' ) && false === strpos( $h, 'aria-expanded' ), 'no aria-expanded from the server: the script adds it and keeps it in sync (without the script, the <details> state is exposed natively)' );
	devorba_assert( false !== strpos( $h, '<details class="devorba-switcher__details">' ) && false !== strpos( $h, 'hreflang="ro"' ), 'still a <details> with the links (works without the script)' );
	devorba_assert( wp_script_is( 'devorba-switcher-hover', 'enqueued' ), 'the hover script is loaded' );
	$script = wp_scripts()->registered['devorba-switcher-hover'];
	devorba_assert( false !== strpos( (string) $script->src, 'assets/switcher-hover.js' ) && array() === $script->deps, 'a small script of its own, no dependencies' );
	devorba_assert_eq( (int) ( $script->extra['group'] ?? 0 ), 1, 'in the footer' );
	devorba_assert_eq( $script->extra['strategy'] ?? '', 'defer', 'and deferred' );
}

function test_switcher_dropdown_open_overrides() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	devorba_assert( false !== strpos( do_shortcode( '[devorba_switcher style="dropdown" open="hover"]' ), 'devorba-switcher--hover' ), 'shortcode open="hover"' );
	devorba_assert( false !== strpos( devorba_language_switcher( array( 'style' => 'dropdown', 'open' => 'hover' ) ), 'devorba-switcher--hover' ), 'PHP open => hover' );
	devorba_assert( false !== strpos( devorba_switcher_block( array( 'layout' => 'dropdown', 'dropdownOpen' => 'hover' ) ), 'devorba-switcher--hover' ), 'block dropdownOpen' );
	devorba_test_settings( array( 'switcher_layout' => 'dropdown', 'switcher_dropdown_open' => 'hover' ) );
	devorba_assert( false === strpos( do_shortcode( '[devorba_switcher open="click"]' ), 'devorba-switcher--hover' ), 'shortcode back to click' );
	devorba_assert( false === strpos( devorba_switcher_block( array( 'dropdownOpen' => 'click' ) ), 'devorba-switcher--hover' ), 'block back to click' );
	devorba_assert( false !== strpos( do_shortcode( '[devorba_switcher open="sideways"]' ), 'devorba-switcher--hover' ), 'an unknown value keeps the setting' );
	devorba_assert( false === strpos( devorba_language_switcher( array( 'style' => 'list' ) ), 'hover' ), 'a list has no opening' );
	$attrs = WP_Block_Type_Registry::get_instance()->get_registered( 'devorba/switcher' )->attributes;
	devorba_assert( isset( $attrs['dropdownOpen'] ) && ! array_key_exists( 'default', $attrs['dropdownOpen'] ), 'block attribute dropdownOpen, inheriting the setting' );
	$editor = (string) file_get_contents( DEVORBA_PATH . 'blocks/switcher/editor.js' );
	devorba_assert( false !== strpos( $editor, "'dropdownOpen'" ), 'in the block sidebar' );
}

function test_switcher_short_names() {
	devorba_assert_eq( \DeVorba\Core\Switcher::short_name( 'ro', array( 'ro', 'en', 'ru' ) ), 'Ro', 'ro -> Ro' );
	devorba_assert_eq( \DeVorba\Core\Switcher::short_name( 'zh-hans', array( 'ro', 'zh-hans' ) ), 'Zh', 'first part of the code' );
	devorba_assert_eq( \DeVorba\Core\Switcher::short_name( 'pt-br', array( 'pt', 'pt-br' ) ), 'Pt-BR', 'a collision: the whole code, region uppercased' );
	devorba_assert_eq( \DeVorba\Core\Switcher::short_name( 'pt', array( 'pt', 'pt-br' ) ), 'Pt', 'the plain one keeps its short code' );
	devorba_assert_eq( \DeVorba\Core\Switcher::short_name( 'pt-br', array( 'ro', 'pt-br' ) ), 'Pt', 'no collision: the first part' );
}

function test_switcher_short_names_in_the_switcher() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_names' => 'code' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$h = devorba_language_switcher();
	devorba_assert( 1 === preg_match( '#<a(?=[^>]*hreflang="ro")(?=[^>]*\slang="ro")(?=[^>]*aria-label="Ro – Română")(?=[^>]*title="Română")[^>]*>.*?<span class="devorba-switcher__name">Ro</span></a>#', $h ), 'Ro, named "Ro – Română" (the visible text first), Română as tooltip, lang and hreflang kept: ' . $h );
	devorba_assert( false !== strpos( $h, '>En</span>' ) && false !== strpos( $h, '>Ru</span>' ), 'En, Ru' );
	devorba_assert( false !== strpos( $h, 'devorba-switcher__flag' ), 'with flags' );
	devorba_test_settings( array( 'switcher_flags' => 0 ) );
	devorba_assert( false === strpos( devorba_language_switcher(), '<img' ), 'without flags' );
	$h = devorba_language_switcher( array( 'style' => 'dropdown' ) );
	devorba_assert( false !== strpos( $h, '<summary class="devorba-switcher__summary" aria-label="En – English" title="English"><span class="devorba-switcher__name">En</span></summary>' ), 'dropdown button: En, named "En – English": ' . $h );
	devorba_assert( false !== strpos( do_shortcode( '[devorba_switcher names="code"]' ), '>Ro</span>' ), 'shortcode names="code"' );
	devorba_test_settings( array( 'switcher_names' => 'native' ) );
	devorba_assert( false !== strpos( devorba_switcher_block( array( 'names' => 'code' ) ), '>Ro</span>' ), 'block names code' );
	devorba_assert( false === strpos( devorba_language_switcher(), 'aria-label="Ro' ) && false === strpos( devorba_language_switcher(), 'title=' ), 'native names: no extra label' );
	$item = array( 'code' => 'ro', 'native' => '', 'active' => false );
	devorba_assert_eq( \DeVorba\Core\Switcher::name_attributes( $item, array( 'names' => 'code' ) ), ' lang="ro"', 'no native name: no empty aria-label or title' );
	devorba_assert_eq( \DeVorba\Core\Switcher::name_attributes( array( 'code' => 'zh-hans', 'native' => '中文', 'active' => false ), array( 'names' => 'code' ) ), ' lang="zh-hans" aria-label="Zh – 中文" title="中文"', 'the accessible name starts with the visible text (WCAG 2.5.3)' );
	devorba_assert_eq( \DeVorba\Core\Switcher::label_text( array( 'code' => 'ro', 'native' => 'Română', 'active' => false ), array( 'names' => 'code' ) ), 'Ro', 'plain text: Ro' );
}
