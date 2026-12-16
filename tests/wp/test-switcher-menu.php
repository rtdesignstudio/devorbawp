<?php
/**
 * The language switcher as a menu item: a custom link to #devorba-switcher in a classic menu, or a
 * navigation link with that URL in a block theme, becomes the languages on the site.
 */

use DeVorba\Core\SwitcherMenu;

/**
 * A menu: Home, the switcher item (label "Languages"), Contact. Returns the menu id.
 */
function devorba_sm_menu(): int {
	$menu = wp_create_nav_menu( 'Switcher menu ' . wp_generate_password( 6, false ) );
	$add  = static function ( string $title, string $url ) use ( $menu ) {
		return wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-title'  => $title,
				'menu-item-url'    => $url,
				'menu-item-type'   => 'custom',
				'menu-item-status' => 'publish',
			)
		);
	};
	$add( 'Home', home_url_raw( '/' ) );
	$add( 'Languages', SwitcherMenu::URL );
	$add( 'Contact', home_url_raw( '/contact/' ) );
	return (int) $menu;
}

function devorba_sm_render( int $menu ): string {
	return (string) wp_nav_menu(
		array(
			'menu'        => $menu,
			'echo'        => false,
			'fallback_cb' => false,
			'container'   => false,
		)
	);
}

/**
 * The <li> of the menu output whose link has hreflang $code, or ''.
 */
function devorba_sm_li( string $html, string $code ): string {
	return 1 === preg_match( '#<li[^>]*>(?:(?!</?li).)*hreflang="' . $code . '"(?:(?!</?li).)*#s', $html, $m ) ? $m[0] : '';
}

function test_switcher_menu_meta_box() {
	require_once ABSPATH . 'wp-admin/includes/template.php';
	global $wp_meta_boxes;
	SwitcherMenu::add_meta_box();
	devorba_assert( isset( $wp_meta_boxes['nav-menus']['side']['default']['devorba-switcher'] ), 'meta box on Appearance > Menus' );
	ob_start();
	SwitcherMenu::meta_box();
	$html = (string) ob_get_clean();
	devorba_assert( false !== strpos( $html, 'name="menu-item[-1][menu-item-type]" value="custom"' ), 'adds a custom link' );
	devorba_assert( false !== strpos( $html, 'name="menu-item[-1][menu-item-url]" value="#devorba-switcher"' ), 'to #devorba-switcher' );
	devorba_assert( false !== strpos( $html, 'name="menu-item[-1][menu-item-title]" value="Languages"' ), 'labelled Languages' );
	devorba_assert( false !== strpos( $html, 'id="submit-devorba-switcher-box"' ) && false !== strpos( $html, 'id="devorba-switcher-box"' ), 'Add to Menu button wired to its box (nav-menu.js)' );
}

function test_switcher_menu_list_layout() {
	devorba_switcher_fixture();
	$menu = devorba_sm_menu();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = devorba_sm_render( $menu );
	devorba_assert( false === strpos( $html, '#devorba-switcher' ) && false === strpos( $html, '>Languages<' ), 'the switcher item is replaced: ' . $html );
	devorba_assert_eq( substr_count( $html, '<li' ), 5, 'Home, ro, en, ru, Contact' );
	devorba_assert( strpos( $html, '>Home<' ) < strpos( $html, 'hreflang="ro"' ) && strpos( $html, 'hreflang="ru"' ) < strpos( $html, '>Contact<' ), 'languages in the place of the item, in settings order' );

	$ro = devorba_sm_li( $html, 'ro' );
	devorba_assert( false !== strpos( $ro, 'href="' . home_url_raw( '/despre/' ) . '"' ), 'ro links to the translation: ' . $ro );
	devorba_assert( false !== strpos( $ro, ' lang="ro"' ) && false !== strpos( $ro, 'devorba-menu-language-ro' ), 'lang and class' );
	devorba_assert( false !== strpos( $ro, 'devorba-switcher__flag' ) && false !== strpos( $ro, 'Română' ), 'flag and native name' );
	devorba_assert( false === strpos( $ro, 'current-menu-item' ), 'ro is not current' );

	$en = devorba_sm_li( $html, 'en' );
	devorba_assert( false !== strpos( $en, 'current-menu-item' ) && false !== strpos( $en, 'aria-current="page"' ), 'en is the current item: ' . $en );
	devorba_assert( false !== strpos( devorba_sm_li( $html, 'ru' ), 'href="' . home_url_raw( '/ru/' ) . '"' ), 'ru (no translation) goes to its home' );
	devorba_assert( 1 === substr_count( $html, 'aria-current' ), 'only one current item' );
}

function test_switcher_menu_dropdown_layout() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_layout' => 'dropdown' ) );
	$menu = devorba_sm_menu();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = devorba_sm_render( $menu );
	devorba_assert( 1 === preg_match( '#<li[^>]*class="(?=[^"]*menu-item-has-children)(?=[^"]*current-menu-item)[^"]*"[^>]*><a[^>]*hreflang="en"[^>]*>.*?English.*?</a>\s*<ul class="sub-menu">(.*?)</ul>#s', $html, $m ), 'the current language is the parent, with a submenu: ' . $html );
	devorba_assert( false !== strpos( $m[1], 'hreflang="ro"' ) && false !== strpos( $m[1], 'hreflang="ru"' ), 'the others are its children' );
	devorba_assert( false === strpos( $m[1], 'hreflang="en"' ), 'the current language is not repeated' );
	devorba_assert_eq( substr_count( $html, 'hreflang=' ), 3, 'three language links' );
}

function test_switcher_menu_hides_missing_and_current() {
	devorba_switcher_fixture();
	devorba_test_settings(
		array(
			'switcher_skip_missing' => 1,
			'switcher_current'      => 0,
			'switcher_flags'        => 0,
			'switcher_names'        => 'current',
		)
	);
	$menu = devorba_sm_menu();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = devorba_sm_render( $menu );
	devorba_assert( false === strpos( $html, 'hreflang="ru"' ), 'no translation in ru: hidden' );
	devorba_assert( false === strpos( $html, 'hreflang="en"' ), 'current language hidden in the list' );
	devorba_assert( false !== strpos( $html, '>Romanian<' ), 'name in the language of the page: ' . $html );
	devorba_assert( false === strpos( $html, '<img' ), 'no flags' );
}

function test_switcher_menu_dropdown_without_others() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_settings(
		array(
			'switcher_layout'       => 'dropdown',
			'switcher_skip_missing' => 1,
		)
	);
	$ro   = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'singur', 'post_title' => 'Singur' ), 'ro' );
	$menu = devorba_sm_menu();
	devorba_test_go( get_permalink( $ro ) );
	$html = devorba_sm_render( $menu );
	devorba_assert( false !== strpos( $html, 'hreflang="ro"' ) && false === strpos( $html, 'sub-menu' ), 'only the current language, no empty submenu: ' . $html );
}

function test_switcher_menu_leaves_other_menus_alone() {
	devorba_switcher_fixture();
	$menu  = wp_create_nav_menu( 'Plain menu' );
	wp_update_nav_menu_item(
		$menu,
		0,
		array(
			'menu-item-title'  => 'Home',
			'menu-item-url'    => home_url_raw( '/' ),
			'menu-item-type'   => 'custom',
			'menu-item-status' => 'publish',
		)
	);
	$calls = 0;
	add_filter(
		'devorba/switcher_items',
		static function ( $items ) use ( &$calls ) {
			$calls++;
			return $items;
		}
	);
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = devorba_sm_render( (int) $menu );
	devorba_assert( false === strpos( $html, 'hreflang' ), 'no languages added' );
	devorba_assert_eq( $calls, 0, 'switcher items not even computed' );
}

function test_switcher_menu_items_computed_once_per_request() {
	devorba_switcher_fixture();
	$menu  = devorba_sm_menu();
	$calls = 0;
	add_filter(
		'devorba/switcher_items',
		static function ( $items ) use ( &$calls ) {
			$calls++;
			return $items;
		}
	);
	devorba_test_go( home_url_raw( '/en/about/' ) );
	devorba_sm_render( $menu );
	devorba_sm_render( $menu );
	devorba_assert_eq( $calls, 1, 'two menus with the switcher, one computation' );
	devorba_test_go( home_url_raw( '/despre/' ) );
	$html = devorba_sm_render( $menu );
	devorba_assert( false !== strpos( devorba_sm_li( $html, 'ro' ), 'current-menu-item' ), 'another request: computed again' );
}

/* ------------------------------------------------------------ block themes */

function devorba_sm_link_block( array $attrs = array() ): array {
	return array(
		'blockName'    => 'core/navigation-link',
		'attrs'        => array_merge(
			array(
				'label' => 'Languages',
				'url'   => SwitcherMenu::URL,
				'kind'  => 'custom',
			),
			$attrs
		),
		'innerBlocks'  => array(),
		'innerHTML'    => '',
		'innerContent' => array(),
	);
}

function test_switcher_navigation_link_list() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = render_block( devorba_sm_link_block() );
	devorba_assert( false === strpos( $html, '#devorba-switcher' ) && false === strpos( $html, 'Languages' ), 'the link is replaced: ' . $html );
	devorba_assert_eq( substr_count( $html, 'class="wp-block-navigation-item__content' ), 3, 'one navigation link per language' );
	devorba_assert_eq( substr_count( $html, 'wp-block-navigation-link' ), 3, 'as navigation-link items' );
	$ro = devorba_sm_li( $html, 'ro' );
	devorba_assert( false !== strpos( $ro, 'href="' . home_url_raw( '/despre/' ) . '"' ) && false !== strpos( $ro, ' lang="ro"' ), 'ro: translation URL and lang: ' . $ro );
	devorba_assert( false !== strpos( $ro, 'devorba-switcher__flag' ) && false !== strpos( $ro, 'Română' ), 'ro: flag and name' );
	$en = devorba_sm_li( $html, 'en' );
	devorba_assert( false !== strpos( $en, 'current-menu-item' ) && false !== strpos( $en, 'aria-current="page"' ), 'en is current: ' . $en );
	devorba_assert_eq( substr_count( $html, 'aria-current' ), 1, 'one current link' );
}

function test_switcher_navigation_link_dropdown() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_layout' => 'dropdown' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = render_block( devorba_sm_link_block() );
	devorba_assert( false !== strpos( $html, 'wp-block-navigation-submenu' ), 'a navigation submenu: ' . $html );
	devorba_assert( 1 === preg_match( '#wp-block-navigation-submenu.*?English.*?<ul[^>]*wp-block-navigation__submenu-container[^>]*>(.*)</ul>#s', $html, $m ), 'the current language, then the submenu' );
	devorba_assert( false !== strpos( $m[1], 'hreflang="ro"' ) && false !== strpos( $m[1], 'hreflang="ru"' ) && false === strpos( $m[1], 'hreflang="en"' ), 'the others in the submenu' );
	devorba_assert( false === strpos( $html, '#devorba-switcher' ), 'marker gone' );
}

function test_switcher_navigation_inside_navigation_block() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = do_blocks( '<!-- wp:navigation {"overlayMenu":"never"} --><!-- wp:navigation-link {"label":"Home","url":"' . home_url_raw( '/' ) . '","kind":"custom"} /--><!-- wp:navigation-link {"label":"Languages","url":"#devorba-switcher","kind":"custom"} /--><!-- /wp:navigation -->' );
	devorba_assert( false !== strpos( $html, '>Home<' ), 'other links kept: ' . $html );
	devorba_assert_eq( substr_count( $html, 'hreflang=' ), 3, 'the three languages inside the navigation' );
	devorba_assert( false === strpos( $html, '#devorba-switcher' ), 'marker gone' );
}

function test_switcher_navigation_other_links_untouched() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$block = devorba_sm_link_block( array( 'url' => home_url_raw( '/contact/' ), 'label' => 'Contact' ) );
	$html  = render_block( $block );
	devorba_assert( false !== strpos( $html, '>Contact<' ) && false === strpos( $html, 'hreflang' ), 'a normal link renders as before' );
}

/**
 * A walker that prints the item titles escaped, as some themes do.
 */
class Devorba_Test_Escaping_Walker extends Walker_Nav_Menu {
	public function start_el( &$output, $data_object, $depth = 0, $args = null, $current_object_id = 0 ) {
		$output .= '<a href="' . esc_url( $data_object->url ) . '">' . esc_html( $data_object->title ) . '</a>';
	}

	public function end_el( &$output, $data_object, $depth = 0, $args = null ) {}
}

function test_switcher_menu_titles_are_plain_text_for_escaping_walkers() {
	devorba_switcher_fixture();
	$menu = devorba_sm_menu();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = (string) wp_nav_menu(
		array(
			'menu'        => $menu,
			'echo'        => false,
			'fallback_cb' => false,
			'container'   => false,
			'items_wrap'  => '%3$s',
			'walker'      => new Devorba_Test_Escaping_Walker(),
		)
	);
	devorba_assert( false === strpos( $html, '&lt;' ), 'no markup in the title itself: ' . $html );
	devorba_assert( false !== strpos( $html, '>Română</a>' ) && false !== strpos( $html, '>English</a>' ), 'the plain language names' );

	devorba_test_settings( array( 'switcher_names' => 'both' ) );
	$html = (string) wp_nav_menu(
		array(
			'menu'        => $menu,
			'echo'        => false,
			'fallback_cb' => false,
			'container'   => false,
			'items_wrap'  => '%3$s',
			'walker'      => new Devorba_Test_Escaping_Walker(),
		)
	);
	devorba_assert( false !== strpos( $html, '>Română (Romanian)</a>' ), 'both names, as text: ' . $html );
}

/**
 * Forget whether an earlier Navigation had submenus: core keeps it in a static for the request
 * (WP_Navigation_Block_Renderer::$has_submenus), which would hide the case under test.
 */
function devorba_sm_reset_navigation_renderer(): void {
	if ( class_exists( 'WP_Navigation_Block_Renderer' ) && property_exists( 'WP_Navigation_Block_Renderer', 'has_submenus' ) ) {
		$property = new ReflectionProperty( 'WP_Navigation_Block_Renderer', 'has_submenus' );
		$property->setAccessible( true );
		$property->setValue( null, false );
	}
}

/**
 * A Navigation block with $inner as its content: inline, or stored in a wp_navigation post
 * (what the Site Editor saves) referenced by "ref".
 *
 * @param string $inner Serialized inner blocks.
 * @param array  $attrs Navigation attributes.
 * @param bool   $ref   Store the content in a wp_navigation post.
 */
function devorba_sm_navigation( string $inner, array $attrs, bool $ref ): string {
	devorba_sm_reset_navigation_renderer();
	$attrs['overlayMenu'] = 'never';
	if ( $ref ) {
		$attrs['ref'] = wp_insert_post(
			array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_title'   => 'Switcher navigation',
				'post_content' => $inner,
			)
		);
		return do_blocks( '<!-- wp:navigation ' . wp_json_encode( $attrs ) . ' /-->' );
	}
	return do_blocks( '<!-- wp:navigation ' . wp_json_encode( $attrs ) . ' -->' . $inner . '<!-- /wp:navigation -->' );
}

const DEVORBA_SM_MARKER = '<!-- wp:navigation-link {"label":"Languages","url":"#devorba-switcher","kind":"custom"} /-->';

/**
 * The <li> of the language submenu (the one around the English toggle or link), or ''.
 */
function devorba_sm_language_submenu( string $html ): string {
	return 1 === preg_match( '#<li[^>]*class="(?=[^"]*wp-block-navigation-submenu)(?=[^"]*devorba-menu-language-en)[^"]*"[^>]*>.*?</ul></li>#s', $html, $m ) ? $m[0] : '';
}

function test_switcher_navigation_dropdown_opens_on_click_inline_and_stored() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_layout' => 'dropdown' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	foreach ( array( 'inline' => false, 'wp_navigation post' => true ) as $kind => $ref ) {
		$html    = devorba_sm_navigation( DEVORBA_SM_MARKER, array( 'openSubmenusOnClick' => true, 'submenuVisibility' => 'click' ), $ref );
		$submenu = devorba_sm_language_submenu( $html );
		devorba_assert( '' !== $submenu, $kind . ': a language submenu: ' . $html );
		devorba_assert( 1 === preg_match( '#class="[^"]*\bopen-on-click\b#', $submenu ), $kind . ': opens on click' );
		devorba_assert( false === strpos( $html, 'open-on-hover-click' ), $kind . ': not the hover variant' );
		devorba_assert( false !== strpos( $submenu, 'data-wp-interactive="core/navigation"' ), $kind . ': the submenu is interactive' );
		devorba_assert( 1 === preg_match( '#<button[^>]*wp-block-navigation-submenu__toggle[^>]*data-wp-on--click="actions.toggleMenuOnClick"[^>]*>.*?English#s', $submenu ) || 1 === preg_match( '#<button(?=[^>]*data-wp-on--click="actions.toggleMenuOnClick")(?=[^>]*wp-block-navigation-submenu__toggle)[^>]*>.*?English#s', $submenu ), $kind . ': the current language is a toggle that opens it: ' . $submenu );
		devorba_assert( 1 === preg_match( '#<ul[^>]*wp-block-navigation__submenu-container[^>]*>(.*)</ul>#s', $submenu, $m ), $kind . ': core submenu container' );
		devorba_assert( false !== strpos( $m[1], 'hreflang="ro"' ) && false !== strpos( $m[1], 'hreflang="ru"' ) && false === strpos( $m[1], 'hreflang="en"' ), $kind . ': the other languages in it' );
		devorba_assert( false === strpos( $html, '#devorba-switcher' ), $kind . ': marker gone' );
	}
}

function test_switcher_navigation_dropdown_on_hover_unchanged() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_layout' => 'dropdown' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	foreach ( array( 'inline' => false, 'wp_navigation post' => true ) as $kind => $ref ) {
		$submenu = devorba_sm_language_submenu( devorba_sm_navigation( DEVORBA_SM_MARKER, array(), $ref ) );
		devorba_assert( 1 === preg_match( '#class="[^"]*\bopen-on-hover-click\b#', $submenu ), $kind . ': opens on hover: ' . $submenu );
		devorba_assert( 1 === preg_match( '#<a(?=[^>]*hreflang="en")(?=[^>]*aria-current="page")[^>]*>.*?English#s', $submenu ), $kind . ': the current language is its link' );
		devorba_assert( false !== strpos( $submenu, 'hreflang="ro"' ) && false !== strpos( $submenu, 'hreflang="ru"' ), $kind . ': the others below' );
	}
}

function test_switcher_navigation_list_in_stored_navigation() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = devorba_sm_navigation( '<!-- wp:navigation-link {"label":"Home","url":"' . home_url_raw( '/' ) . '","kind":"custom"} /-->' . DEVORBA_SM_MARKER, array( 'openSubmenusOnClick' => true ), true );
	devorba_assert_eq( substr_count( $html, 'hreflang=' ), 3, 'three language links: ' . $html );
	devorba_assert( false === strpos( $html, 'wp-block-navigation-submenu' ), 'no submenu in the list layout' );
	devorba_assert( 1 === preg_match( '#<a(?=[^>]*hreflang="en")(?=[^>]*aria-current="page")#', $html ), 'en current' );
	devorba_assert( false !== strpos( $html, '>Home<' ) && false === strpos( $html, '#devorba-switcher' ), 'other links kept, marker gone' );
}

function test_switcher_navigation_with_other_submenus() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_layout' => 'dropdown' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$inner = '<!-- wp:navigation-submenu {"label":"About","url":"' . home_url_raw( '/about-us/' ) . '","kind":"custom"} --><!-- wp:navigation-link {"label":"Team","url":"' . home_url_raw( '/team/' ) . '","kind":"custom"} /--><!-- /wp:navigation-submenu -->' . DEVORBA_SM_MARKER;
	foreach ( array( 'inline' => false, 'wp_navigation post' => true ) as $kind => $ref ) {
		$html = devorba_sm_navigation( $inner, array( 'openSubmenusOnClick' => true, 'submenuVisibility' => 'click' ), $ref );
		devorba_assert_eq( substr_count( $html, 'data-wp-on--click="actions.toggleMenuOnClick"' ), 2, $kind . ': both submenus open on click: ' . $html );
		devorba_assert( false !== strpos( $html, '>Team<' ), $kind . ': the real submenu keeps its item' );
		$submenu = devorba_sm_language_submenu( $html );
		devorba_assert( false !== strpos( $submenu, 'hreflang="ro"' ) && false === strpos( $submenu, 'Team' ), $kind . ': the languages in their own submenu' );
	}
}

/**
 * A switcher link nested in a real submenu becomes a submenu inside it.
 */
function test_switcher_navigation_marker_nested_in_a_submenu() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_layout' => 'dropdown' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$inner = '<!-- wp:navigation-submenu {"label":"More","url":"' . home_url_raw( '/more/' ) . '","kind":"custom"} -->' . DEVORBA_SM_MARKER . '<!-- wp:navigation-link {"label":"Team","url":"' . home_url_raw( '/team/' ) . '","kind":"custom"} /--><!-- /wp:navigation-submenu -->';
	$html  = devorba_sm_navigation( $inner, array( 'openSubmenusOnClick' => true, 'submenuVisibility' => 'click' ), true );
	devorba_assert_eq( substr_count( $html, 'data-wp-on--click="actions.toggleMenuOnClick"' ), 2, 'the outer and the language submenu open on click: ' . $html );
	devorba_assert( false !== strpos( $html, '>Team<' ) && strpos( $html, 'hreflang="ru"' ) < strpos( $html, '>Team<' ), 'in place, before Team' );
	devorba_assert( false === strpos( $html, '#devorba-switcher' ), 'marker gone' );
}

function test_switcher_navigation_keeps_the_link_settings() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$attrs = array(
		'className'     => 'my-langs',
		'opensInNewTab' => true,
		'rel'           => 'nofollow',
		'title'         => 'Pick a language',
		'description'   => 'Other languages',
	);
	$html = render_block( devorba_sm_link_block( $attrs ) );
	devorba_assert_eq( substr_count( $html, 'my-langs' ), 3, 'each language keeps the class: ' . $html );
	devorba_assert_eq( substr_count( $html, 'target="_blank"' ), 3, 'opens in a new tab' );
	devorba_assert_eq( substr_count( $html, 'nofollow' ), 3, 'rel' );
	devorba_assert_eq( substr_count( $html, 'title="Pick a language"' ), 3, 'title' );
	devorba_assert_eq( substr_count( $html, 'Other languages' ), 3, 'description' );

	devorba_test_settings( array( 'switcher_layout' => 'dropdown' ) );
	$html = render_block( devorba_sm_link_block( $attrs ) );
	devorba_assert( 1 === preg_match( '#<li[^>]*class="(?=[^"]*wp-block-navigation-submenu)(?=[^"]*my-langs)[^"]*"#', $html ), 'the submenu keeps the class: ' . $html );
	devorba_assert( false !== strpos( $html, 'title="Pick a language"' ), 'and the title' );
}

function test_switcher_dropdown_without_anything_to_show() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_settings(
		array(
			'switcher_layout'       => 'dropdown',
			'switcher_skip_missing' => 1,
			'switcher_current'      => 0,
		)
	);
	$ro   = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'singur', 'post_title' => 'Singur' ), 'ro' );
	$menu = devorba_sm_menu();
	devorba_test_go( get_permalink( $ro ) );
	devorba_assert_eq( devorba_language_switcher(), '', 'current hidden, no other language: nothing, like the list' );
	devorba_assert_eq( devorba_language_switcher( array( 'style' => 'list' ) ), '', 'the list too' );
	devorba_assert( false === strpos( devorba_sm_render( $menu ), 'hreflang' ) && false === strpos( devorba_sm_render( $menu ), 'devorba-menu-language' ), 'menu: no language item' );
	devorba_assert_eq( render_block( devorba_sm_link_block() ), '', 'navigation: nothing' );
	devorba_test_settings( array( 'switcher_current' => 1 ) );
	devorba_assert( false !== strpos( devorba_language_switcher(), '<summary' ), 'with the current language shown: the dropdown button alone' );
}

function test_switcher_block_editor_controls_use_the_new_sizes() {
	$editor = (string) file_get_contents( DEVORBA_PATH . 'blocks/switcher/editor.js' );
	devorba_assert( false !== strpos( $editor, '__nextHasNoMarginBottom: true' ) && false !== strpos( $editor, '__next40pxDefaultSize: true' ), 'SelectControl without the deprecated margin and size' );
}

function test_switcher_menu_short_names() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_names' => 'code' ) );
	$menu = devorba_sm_menu();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$ro = devorba_sm_li( devorba_sm_render( $menu ), 'ro' );
	devorba_assert( false !== strpos( $ro, '>Ro</span>' ) && false !== strpos( $ro, 'aria-label="Ro – Română"' ) && false !== strpos( $ro, 'title="Română"' ) && false !== strpos( $ro, ' lang="ro"' ), 'menu: Ro, named Română: ' . $ro );
	$html = render_block( devorba_sm_link_block() );
	$ro   = devorba_sm_li( $html, 'ro' );
	devorba_assert( false !== strpos( $ro, '>Ro</span>' ) && false !== strpos( $ro, 'aria-label="Ro – Română"' ) && false !== strpos( $ro, 'title="Română"' ) && false !== strpos( $ro, ' lang="ro"' ), 'navigation: Ro, named Română: ' . $ro );
}

/* ------------------------------------------------ Pilot fix: WPML classes on migrated sites */

/**
 * The class attribute of the <li> whose link has hreflang $code.
 */
function devorba_sm_classes( string $html, string $code ): array {
	$li = devorba_sm_li( $html, $code );
	return 1 === preg_match( '#^<li[^>]*class="([^"]*)"#', $li, $m ) ? preg_split( '/\s+/', trim( $m[1] ) ) : array();
}

function devorba_sm_wpml_classes( array $classes ): array {
	return array_values( preg_grep( '/^wpml-ls-/', $classes ) );
}

function test_switcher_menu_wpml_classes_on_migrated_site() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'switcher_layout' => 'dropdown', 'compat_wpml' => 1 ) );
	update_option( \DeVorba\Import\Checks::MIGRATED_OPTION, time(), true );
	$menu = devorba_sm_menu();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = devorba_sm_render( $menu );
	devorba_assert_eq( devorba_sm_wpml_classes( devorba_sm_classes( $html, 'en' ) ), array( 'wpml-ls-item', 'wpml-ls-menu-item', 'wpml-ls-item-en', 'wpml-ls-current-language', 'wpml-ls-first-item' ), 'the switcher item (current language) gets the WPML classes: ' . $html );
	devorba_assert_eq( devorba_sm_wpml_classes( devorba_sm_classes( $html, 'ro' ) ), array( 'wpml-ls-item', 'wpml-ls-menu-item', 'wpml-ls-item-ro' ), 'a sub-item' );
	devorba_assert_eq( devorba_sm_wpml_classes( devorba_sm_classes( $html, 'ru' ) ), array( 'wpml-ls-item', 'wpml-ls-menu-item', 'wpml-ls-item-ru', 'wpml-ls-last-item' ), 'the last sub-item' );
	devorba_assert( in_array( 'devorba-menu-language-en', devorba_sm_classes( $html, 'en' ), true ) && in_array( 'menu-item-has-children', devorba_sm_classes( $html, 'en' ), true ), 'the DeVorbaWP classes stay' );

	devorba_test_settings( array( 'switcher_layout' => 'list' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = devorba_sm_render( $menu );
	devorba_assert( in_array( 'wpml-ls-first-item', devorba_sm_classes( $html, 'ro' ), true ) && in_array( 'wpml-ls-last-item', devorba_sm_classes( $html, 'ru' ), true ), 'list: first and last in their order' );
	devorba_assert( in_array( 'wpml-ls-current-language', devorba_sm_classes( $html, 'en' ), true ) && ! in_array( 'wpml-ls-current-language', devorba_sm_classes( $html, 'ro' ), true ), 'list: only the current language marked' );
}

function test_switcher_menu_wpml_classes_on_converted_item() {
	devorba_switcher_fixture();
	devorba_test_settings( array( 'compat_wpml' => 1 ) );
	delete_option( \DeVorba\Import\Checks::MIGRATED_OPTION );
	$menu = devorba_sm_menu();
	foreach ( wp_get_nav_menu_items( $menu ) as $item ) {
		if ( SwitcherMenu::URL === $item->url ) {
			update_post_meta( (int) $item->ID, \DeVorba\Import\SwitcherMenus::MARK, (string) time() );
		}
	}
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$html = devorba_sm_render( $menu );
	devorba_assert( in_array( 'wpml-ls-item-ro', devorba_sm_classes( $html, 'ro' ), true ), 'an item the import created gets the WPML classes before the import ends' );
	devorba_test_settings( array( 'compat_wpml' => 0 ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	devorba_assert( false === strpos( devorba_sm_render( $menu ), 'wpml-ls-' ), 'not with the WPML compatibility off' );
}

function test_switcher_menu_markup_unchanged_on_new_site() {
	devorba_switcher_fixture();
	delete_option( \DeVorba\Import\Checks::MIGRATED_OPTION );
	$menu = devorba_sm_menu();
	foreach ( array( 'dropdown', 'list' ) as $layout ) {
		devorba_test_settings( array( 'switcher_layout' => $layout, 'compat_wpml' => 0 ) );
		devorba_test_go( home_url_raw( '/en/about/' ) );
		$off = devorba_sm_render( $menu );
		devorba_test_settings( array( 'compat_wpml' => 1 ) );
		devorba_test_go( home_url_raw( '/en/about/' ) );
		$on = devorba_sm_render( $menu );
		devorba_assert( false === strpos( $on, 'wpml-ls-' ), "no WPML classes on a site never migrated ($layout)" );
		// wp_nav_menu() makes the ids it already printed unique: they are left out.
		$ids = static function ( string $html ): string {
			return (string) preg_replace( '/ id="[^"]*"/', '', $html );
		};
		devorba_assert_eq( $ids( $on ), $ids( $off ), "the same markup with the WPML compatibility on or off ($layout)" );
	}
}
