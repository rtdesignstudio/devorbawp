<?php
/**
 * WPML-compatible legacy language switcher: list and dropdown markup, base CSS, skip-missing default.
 */

function devorba_compat_switcher_html( string $url ): string {
	devorba_test_go( $url );
	ob_start();
	do_action( 'wpml_add_language_selector' );
	return (string) ob_get_clean();
}

function devorba_compat_switcher_fixture(): array {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre', 'post_title' => 'Despre' ), 'ro' );
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'about', 'post_title' => 'About' ), 'en' );
	\DeVorba\Core\Translations::set( 'post_page', $en, 'en', (int) \DeVorba\Core\Translations::row( 'post_page', $ro )['group_id'], 'ro' );
	return array( 'ro' => $ro, 'en' => $en );
}

function test_dropdown_markup_matches_theme_selectors() {
	devorba_compat_switcher_fixture();
	devorba_test_settings( array( 'compat_switcher_template' => 'dropdown', 'compat_skip_missing' => 0 ) );
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );

	$dom = new DOMDocument();
	$dom->loadHTML( '<?xml encoding="utf-8"?><body>' . $h . '</body>' );
	$xp = new DOMXPath( $dom );
	$has = static function ( string $path ) use ( $xp ): int {
		return $xp->query( $path )->length;
	};
	$c = static function ( string $class ): string {
		return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
	};

	// Selectors used by the real themes (read-only references, WPML 4.9.2 legacy-dropdown template):
	//   theme-a     sass/plugins/_wpml.scss:     .wpml-ls-legacy-dropdown a.wpml-ls-item-toggle, .wpml-ls-current-language,
	//                                            .wpml-ls-sub-menu .wpml-ls-link, .wpml-ls-sub-menu .wpml-ls-item
	//   theme-b     scss/parts/_header.scss:     .wpml-ls-item a, .wpml-ls-item .wpml-ls-sub-menu li, .wpml-ls-item-toggle,
	//                                            .wpml-ls-item-legacy-dropdown
	//   theme-c     scss/plugins/wpml/_wpml.scss: .wpml-ls-legacy-dropdown a.wpml-ls-item-toggle, .wpml-ls-current-language
	//                                            .wpml-ls-item-toggle, .wpml-ls-sub-menu a / li; main.js: .wpml-ls
	$root = '//div[' . $c( 'wpml-ls-statics-shortcode_actions' ) . ' and ' . $c( 'wpml-ls' ) . ' and ' . $c( 'wpml-ls-legacy-dropdown' ) . ']';
	devorba_assert_eq( $has( $root ), 1, 'dropdown wrapper' );
	$li = $root . '/ul/li[' . $c( 'wpml-ls-slot-shortcode_actions' ) . ' and ' . $c( 'wpml-ls-item' ) . ' and ' . $c( 'wpml-ls-current-language' ) . ' and ' . $c( 'wpml-ls-item-legacy-dropdown' ) . ']';
	devorba_assert_eq( $has( $li ), 1, 'current language item' );
	devorba_assert_eq( $has( $li . '/a[' . $c( 'wpml-ls-item-toggle' ) . ']/span[' . $c( 'wpml-ls-native' ) . ' and .="English"]' ), 1, 'toggle with native name' );
	devorba_assert_eq( $has( $li . '/a[' . $c( 'wpml-ls-item-toggle' ) . ' and @aria-haspopup="true"]' ), 1, 'toggle announces the popup' );
	$sub = $li . '/ul[' . $c( 'wpml-ls-sub-menu' ) . ']';
	devorba_assert_eq( $has( $sub ), 1, 'sub menu' );
	devorba_assert_eq( $has( $sub . '/li[' . $c( 'wpml-ls-item' ) . ']' ), 2, 'the other languages (skip_missing off)' );
	devorba_assert_eq( $has( $sub . '/li/a[' . $c( 'wpml-ls-link' ) . ' and @hreflang and @lang]/span[' . $c( 'wpml-ls-native' ) . ']' ), 2, 'sub items: link + native span' );
	devorba_assert_eq( $has( $sub . '/li[' . $c( 'wpml-ls-item-ro' ) . ']/a[@href="' . home_url_raw( '/despre/' ) . '"]' ), 1, 'ro link points to the translation' );
	devorba_assert_eq( $has( $sub . '//*[' . $c( 'wpml-ls-current-language' ) . ' or ' . $c( 'wpml-ls-item-en' ) . ']' ), 0, 'current language is not repeated in the sub menu' );
	devorba_assert_eq( $has( $li . '/a[@aria-expanded="false"]' ), 1, 'toggle starts collapsed' );
	devorba_assert( false === strpos( $h, 'devorba-switcher' ), 'no DeVorba switcher markup' );
}

function test_list_markup_unchanged() {
	devorba_compat_switcher_fixture();
	foreach ( array( '', 'list' ) as $template ) {
		devorba_test_settings( array( 'compat_switcher_template' => $template ) );
		$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
		devorba_assert( 1 === preg_match( '#^<div role="navigation" aria-label="[^"]+" class="wpml-ls-statics-shortcode_actions wpml-ls wpml-ls-legacy-list-horizontal"><ul>#', $h ), "list wrapper ($template)" );
		devorba_assert( false !== strpos( $h, '<li class="wpml-ls-slot-shortcode_actions wpml-ls-item wpml-ls-item-en wpml-ls-current-language wpml-ls-last-item wpml-ls-item-legacy-list-horizontal">' ), "current item ($template)" );
		devorba_assert( false === strpos( $h, 'wpml-ls-sub-menu' ), "no dropdown markup ($template)" );
	}
	devorba_test_settings( array( 'compat_switcher_template' => 'dropdown' ) );
	add_filter( 'devorba/compat/switcher_template', static function () {
		return 'list';
	} );
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( false !== strpos( $h, 'wpml-ls-legacy-list-horizontal' ), 'filter switches the variant' );
}

/** Forget the switcher assets, which persist across tests in one process. */
function devorba_compat_switcher_reset_assets(): void {
	foreach ( array( wp_styles(), wp_scripts() ) as $deps ) {
		$deps->dequeue( 'devorba-compat-wpml-ls' );
		$deps->done = array_values( array_diff( $deps->done, array( 'devorba-compat-wpml-ls' ) ) );
	}
}

function test_css_enqueued_only_when_rendered() {
	global $wp_actions;
	devorba_compat_switcher_reset_assets();
	unset( $wp_actions['wp_head'] ); // the head has not been printed yet
	devorba_compat_switcher_fixture();
	devorba_test_settings( array( 'compat_switcher_template' => 'dropdown' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	devorba_assert( ! wp_style_is( 'devorba-compat-wpml-ls', 'enqueued' ), 'not enqueued before rendering' );
	ob_start();
	do_action( 'wpml_add_language_selector' );
	ob_end_clean();
	devorba_assert( wp_style_is( 'devorba-compat-wpml-ls', 'enqueued' ), 'enqueued when rendered' );
	devorba_assert_eq( wp_styles()->registered['devorba-compat-wpml-ls']->ver, DEVORBA_VERSION, 'versioned with the plugin' );
	devorba_assert( false !== strpos( (string) wp_styles()->registered['devorba-compat-wpml-ls']->src, 'assets/compat/wpml-ls.css' ), 'css file' );
	devorba_assert( is_readable( DEVORBA_PATH . 'assets/compat/wpml-ls.css' ), 'css file exists' );

	wp_dequeue_style( 'devorba-compat-wpml-ls' );
	add_filter( 'devorba/compat/switcher_css', '__return_false' );
	ob_start();
	do_action( 'wpml_add_language_selector' );
	$h = (string) ob_get_clean();
	remove_filter( 'devorba/compat/switcher_css', '__return_false' );
	devorba_assert( ! wp_style_is( 'devorba-compat-wpml-ls', 'enqueued' ), 'filter turns the css off' );
	devorba_assert( '' !== $h, 'markup still printed' );
}

function test_skip_missing_default_from_setting() {
	devorba_compat_switcher_fixture();
	foreach ( array( 'list', 'dropdown' ) as $template ) {
		devorba_test_settings( array( 'compat_switcher_template' => $template, 'compat_skip_missing' => 1 ) );
		$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
		devorba_assert( false === strpos( $h, 'hreflang="ru"' ), "setting on: missing language omitted ($template)" );
		devorba_assert( false !== strpos( $h, 'hreflang="ro"' ), "setting on: translated language kept ($template)" );
		devorba_test_settings( array( 'compat_skip_missing' => 0 ) );
		$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
		devorba_assert( 1 === preg_match( '#hreflang="ru"[^>]*href|href="[^"]*"[^>]*hreflang="ru"#', $h ), "setting off: missing language linked ($template)" );
	}
}

function test_css_printed_inline_after_head() {
	global $wp_actions;
	devorba_compat_switcher_fixture();
	devorba_test_settings( array( 'compat_switcher_template' => 'dropdown' ) );
	devorba_compat_switcher_reset_assets();
	$wp_actions['wp_head'] = 1; // the head is already out: a switcher in the page body
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	$link = strpos( $h, 'wpml-ls.css' );
	devorba_assert( false !== $link && $link < strpos( $h, 'wpml-ls-legacy-dropdown' ), 'stylesheet printed before the markup' );
	devorba_assert( wp_style_is( 'devorba-compat-wpml-ls', 'done' ), 'marked as printed' );
	ob_start();
	do_action( 'wpml_add_language_selector' );
	$again = (string) ob_get_clean();
	devorba_assert( false === strpos( $again, 'wpml-ls.css' ), 'printed once per request' );
}

/**
 * Classes add no specificity (any theme rule with a class wins), elements do (the element resets
 * of a theme lose): "html body div:where(.wpml-ls) ul". One exception: the items name their class, so
 * a theme's ".wpml-ls-item { display: none }" (for menu items) does not hide the list, as with WPML.
 */
function test_css_beats_element_resets_and_no_class_rule() {
	$css = (string) file_get_contents( DEVORBA_PATH . 'assets/compat/wpml-ls.css' );
	$css = preg_replace( '#/\*.*?\*/#s', '', $css );
	preg_match_all( '#([^{}]+)\{#', $css, $m );
	foreach ( $m[1] as $selectors ) {
		if ( false !== strpos( $selectors, '@media' ) ) {
			continue;
		}
		foreach ( explode( ',', $selectors ) as $selector ) {
			$selector = trim( $selector );
			if ( in_array( $selector, array( ':where(.wpml-ls-flag)', ':where(.wpml-ls-legacy-list-horizontal .wpml-ls-current-language > a)' ), true ) ) {
				continue; // Not in WPML's styles: loses to everything.
			}
			devorba_assert( 0 === strpos( $selector, 'html body ' ), 'wins over element resets: ' . $selector );
			$outside = (string) preg_replace( '#:where\([^()]*\)#', '', $selector );
			if ( ' li.wpml-ls-item' === substr( $outside, -16 ) ) {
				$outside = substr( $outside, 0, -13 );
			}
			devorba_assert( false === strpbrk( str_replace( '::after', '', $outside ), '.#[:' ), 'no class, id, attribute or state outside :where(): ' . $selector );
		}
	}
}

function test_dropdown_script_enqueued_only_for_dropdown() {
	global $wp_actions;
	devorba_compat_switcher_fixture();
	unset( $wp_actions['wp_head'] );
	devorba_compat_switcher_reset_assets();
	devorba_test_settings( array( 'compat_switcher_template' => 'list' ) );
	devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( ! wp_script_is( 'devorba-compat-wpml-ls', 'enqueued' ), 'no script for the list' );
	devorba_test_settings( array( 'compat_switcher_template' => 'dropdown' ) );
	devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( wp_script_is( 'devorba-compat-wpml-ls', 'enqueued' ), 'script for the dropdown' );
	devorba_assert( ! empty( wp_scripts()->registered['devorba-compat-wpml-ls']->extra['group'] ), 'in the footer' );
	devorba_assert( is_readable( DEVORBA_PATH . 'assets/compat/wpml-ls.js' ), 'script file exists' );
	devorba_compat_switcher_reset_assets();
	add_filter( 'devorba/compat/switcher_js', '__return_false' );
	devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	remove_filter( 'devorba/compat/switcher_js', '__return_false' );
	devorba_assert( ! wp_script_is( 'devorba-compat-wpml-ls', 'enqueued' ), 'filter turns the script off' );
}

function test_dropdown_aria_edge_cases() {
	$lang = static function ( string $code, bool $active ): array {
		return array( 'active' => $active ? '1' : 0, 'native_name' => strtoupper( $code ), 'url' => 'https://example.test/' . $code . '/' );
	};
	$h = \DeVorba\Compat\Wpml\SwitcherLegacy::dropdown_html( array( 'ro' => $lang( 'ro', true ) ) );
	devorba_assert( false === strpos( $h, 'aria-haspopup' ) && false === strpos( $h, 'wpml-ls-sub-menu' ), 'no popup announced without a sub menu' );
	$h = \DeVorba\Compat\Wpml\SwitcherLegacy::dropdown_html( array( 'ro' => $lang( 'ro', false ), 'en' => $lang( 'en', false ) ) );
	devorba_assert( false === strpos( $h, 'Current language' ), 'no active language: first one is not labelled current' );
}

function test_vertical_list_without_current_language() {
	// A pilot site: WPML printed only the other language, as a vertical list, with its custom native name.
	devorba_compat_switcher_fixture();
	devorba_test_settings(
		array(
			'compat_switcher_template' => 'list_vertical',
			'compat_switcher_current'  => 0,
			'compat_switcher_names'    => 'native',
			'compat_switcher_flags'    => 0,
			'compat_skip_missing'      => 1,
			'language_names'           => array( 'ro' => 'Ro' ),
		)
	);
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( 1 === preg_match( '#^<div role="navigation" aria-label="[^"]+" class="wpml-ls-statics-shortcode_actions wpml-ls wpml-ls-legacy-list-vertical"><ul><li class="wpml-ls-slot-shortcode_actions wpml-ls-item wpml-ls-item-ro wpml-ls-first-item wpml-ls-last-item wpml-ls-item-legacy-list-vertical"><a href="' . preg_quote( home_url_raw( '/despre/' ), '#' ) . '"[^>]* class="wpml-ls-link"[^>]*><span class="wpml-ls-native" lang="ro">Ro</span></a></li></ul></div>$#', $h ), 'vertical list with the other language only: ' . $h );
	devorba_assert( false === strpos( $h, 'wpml-ls-item-en' ), 'current language hidden' );
	devorba_assert( false === strpos( $h, 'wpml-ls-flag' ), 'no flags' );
}

function test_list_name_modes_and_flags() {
	devorba_compat_switcher_fixture();
	devorba_test_settings( array( 'compat_switcher_template' => 'list', 'compat_skip_missing' => 1, 'compat_switcher_flags' => 0 ) );

	devorba_test_settings( array( 'compat_switcher_names' => 'both' ) );
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native" lang="ro">Română</span><span class="wpml-ls-display"><span class="wpml-ls-bracket"> (</span>Romanian<span class="wpml-ls-bracket">)</span></span></a>' ), 'both: native name and translated name in brackets: ' . $h );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native">English</span></a>' ), 'both: the current language shows its native name only' );

	devorba_test_settings( array( 'compat_switcher_names' => 'current' ) );
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( false !== strpos( $h, '><span class="wpml-ls-display">Romanian</span></a>' ), 'current: translated name only' );
	devorba_assert( false === strpos( $h, 'lang="ro">Română' ), 'current: no native name' );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native">English</span></a>' ), 'current: the current language keeps its name' );

	devorba_test_settings( array( 'compat_switcher_names' => 'native', 'compat_switcher_flags' => 1 ) );
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	$flag = \DeVorba\Core\Switcher::flag_url( 'ro' );
	devorba_assert( '' !== $flag, 'ro has a flag image' );
	devorba_assert( false !== strpos( $h, '<img class="wpml-ls-flag" src="' . esc_url( $flag ) . '" alt="" width="16" height="12" /><span class="wpml-ls-native" lang="ro">Română</span>' ), 'flag before the name, empty alt next to a name: ' . $h );

	devorba_test_settings( array( 'compat_switcher_names' => 'none' ) );
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( false !== strpos( $h, 'alt="Romanian" width="16" height="12" /></a>' ), 'flags only: the flag carries the name' );
	devorba_assert( false === strpos( $h, 'wpml-ls-native' ), 'flags only: no name spans' );
}

function test_defaults_keep_the_list_and_dropdown() {
	$d = \DeVorba\Core\Settings::defaults();
	devorba_assert_eq( array( $d['compat_switcher_current'], $d['compat_switcher_names'], $d['compat_switcher_flags'], $d['language_names'] ), array( 1, 'native', 0, array() ), 'defaults keep the earlier markup' );
	devorba_compat_switcher_fixture();
	devorba_test_settings( array( 'compat_switcher_template' => 'dropdown', 'compat_skip_missing' => 1, 'language_names' => array( 'en' => 'En' ) ) );
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native">En</span></a><ul class="wpml-ls-sub-menu">' ), 'dropdown toggle uses the custom name: ' . $h );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native" lang="ro">Română</span>' ), 'sub item span carries lang' );
}

function test_translated_names_follow_the_current_language() {
	// Review: WPML's translated_name is the name in the current language (icl_languages_translations),
	// not the English name.
	devorba_compat_switcher_fixture();
	devorba_test_settings(
		array(
			'compat_switcher_template'  => 'list',
			'compat_switcher_names'     => 'current',
			'compat_switcher_flags'     => 0,
			'compat_skip_missing'       => 0,
			'language_display_names'    => array(
				'ro' => array( 'en' => 'Engleză', 'ru' => 'Rusă' ),
				'ru' => array( 'en' => 'Английский' ),
			),
		)
	);
	$h = devorba_compat_switcher_html( home_url_raw( '/despre/' ) );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-display">Engleză</span>' ) && false !== strpos( $h, '<span class="wpml-ls-display">Rusă</span>' ), 'ro page: names in Romanian: ' . $h );
	$h = devorba_compat_switcher_html( home_url_raw( '/ru/' ) );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-display">Английский</span>' ), 'ru page: en in Russian: ' . $h );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-display">Română</span>' ), 'ru page: no Russian name for ro: its native name, not the English one' );
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-display">Romanian</span>' ), 'en page without names: the English name' );

	devorba_test_settings( array( 'compat_switcher_names' => 'none', 'compat_switcher_flags' => 1 ) );
	$h = devorba_compat_switcher_html( home_url_raw( '/despre/' ) );
	devorba_assert( false !== strpos( $h, 'alt="Engleză"' ), 'flag alt in the current language' );

	devorba_test_go( home_url_raw( '/despre/' ) );
	$langs = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
	devorba_assert_eq( $langs['en']['translated_name'], 'Engleză', 'wpml_active_languages translated_name' );
	devorba_assert_eq( $langs['ro']['translated_name'], 'Română', 'current language: its native name' );
}

function test_flags_only_without_a_flag_file_prints_the_name() {
	$langs = array(
		'xx' => array( 'active' => 0, 'native_name' => 'Xish', 'translated_name' => 'Xish', 'url' => 'https://example.test/xx/', 'country_flag_url' => '' ),
		'ro' => array( 'active' => '1', 'native_name' => 'Română', 'translated_name' => 'Română', 'url' => 'https://example.test/', 'country_flag_url' => '' ),
	);
	$h = \DeVorba\Compat\Wpml\SwitcherLegacy::list_html( $langs, false, array( 'current' => true, 'names' => 'none', 'flags' => true ) );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native" lang="xx">Xish</span></a>' ), 'no flag image: the native name instead of an empty link: ' . $h );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native">Română</span></a>' ), 'current language too' );
	$h = \DeVorba\Compat\Wpml\SwitcherLegacy::dropdown_html( $langs, array( 'current' => true, 'names' => 'none', 'flags' => true ) );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native">Română</span></a>' ), 'dropdown toggle too: ' . $h );
}

function test_dropdown_toggle_follows_the_name_mode() {
	$langs = array(
		'ro' => array( 'active' => '1', 'native_name' => 'Ro', 'translated_name' => 'Română', 'url' => 'https://example.test/', 'country_flag_url' => '' ),
		'en' => array( 'active' => 0, 'native_name' => 'English', 'translated_name' => 'Engleză', 'url' => 'https://example.test/en/', 'country_flag_url' => '' ),
	);
	$h = \DeVorba\Compat\Wpml\SwitcherLegacy::dropdown_html( $langs, array( 'current' => true, 'names' => 'current', 'flags' => false ) );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native">Română</span></a><ul' ), 'current mode: translated name in the toggle: ' . $h );
	$h = \DeVorba\Compat\Wpml\SwitcherLegacy::dropdown_html( $langs, array( 'current' => true, 'names' => 'native', 'flags' => false ) );
	devorba_assert( false !== strpos( $h, '<span class="wpml-ls-native">Ro</span></a><ul' ), 'native mode: native name in the toggle' );
}

function test_dropdown_click_keeps_its_classes() {
	devorba_compat_switcher_fixture();
	devorba_test_settings( array( 'compat_switcher_template' => 'dropdown_click', 'compat_skip_missing' => 1 ) );
	$h = devorba_compat_switcher_html( home_url_raw( '/en/about/' ) );
	devorba_assert( false !== strpos( $h, 'class="wpml-ls-statics-shortcode_actions wpml-ls wpml-ls-legacy-dropdown wpml-ls-legacy-dropdown-click"' ), 'wrapper carries the -click class: ' . $h );
	devorba_assert( false !== strpos( $h, 'wpml-ls-item-legacy-dropdown wpml-ls-item-legacy-dropdown-click' ), 'item carries the -click class' );
	devorba_assert( false !== strpos( $h, 'wpml-ls-sub-menu' ), 'same dropdown markup' );
}
