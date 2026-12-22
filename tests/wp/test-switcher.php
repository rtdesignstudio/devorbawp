<?php
use DeVorba\Core\Translations;

function test_items_for_translated_page() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$items = devorba_get_switcher_items();
	devorba_assert_eq( array_column( $items, 'code' ), array( 'ro', 'en', 'ru' ), 'settings order' );
	$by = devorba_switcher_by_code( $items );
	devorba_assert_eq( $by['ro']['url'], home_url_raw( '/despre/' ), 'ro url is the translation permalink' );
	devorba_assert_eq( $by['en']['url'], home_url_raw( '/en/about/' ), 'en url' );
	devorba_assert( $by['en']['active'] && ! $by['ro']['active'], 'en is active' );
	devorba_assert( ! $by['ro']['missing'] && ! $by['en']['missing'], 'ro and en exist' );
	devorba_assert_eq( $by['en']['native'], 'English', 'native name' );
	devorba_assert_eq( $by['en']['locale'], 'en_US', 'locale' );
}

function test_switcher_missing_goes_home() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$by = devorba_switcher_by_code( devorba_get_switcher_items() );
	devorba_assert_eq( $by['ru']['url'], home_url_raw( '/ru/' ), 'missing ru goes to its home' );
	devorba_assert( $by['ru']['missing'], 'ru is missing' );
}

function test_skip_missing() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	devorba_assert_eq( array_column( devorba_get_switcher_items( array( 'skip_missing' => true ) ), 'code' ), array( 'ro', 'en' ), 'ru dropped' );
}

function test_unpublished_translation_is_missing() {
	$f = devorba_switcher_fixture();
	wp_update_post( array( 'ID' => $f['ro'], 'post_status' => 'draft' ) );
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$by = devorba_switcher_by_code( devorba_get_switcher_items() );
	devorba_assert( $by['ro']['missing'], 'draft translation counts as missing' );
	devorba_assert_eq( $by['ro']['url'], home_url_raw( '/' ), 'goes to ro home' );
}

function test_no_queried_object_links_home() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/?s=abc' ) );
	devorba_assert( is_search(), 'is search' );
	$by = devorba_switcher_by_code( devorba_get_switcher_items() );
	devorba_assert_eq( $by['ro']['url'], home_url_raw( '/?s=abc' ), 'a search keeps its words: ro' );
	devorba_assert_eq( $by['ru']['url'], home_url_raw( '/ru/?s=abc' ), 'and ru' );
	devorba_assert( $by['en']['active'], 'en active' );
	devorba_test_go( home_url_raw( '/en/?s=' . rawurlencode( 'a&b "c" ș' ) ) );
	$by = devorba_switcher_by_code( devorba_get_switcher_items() );
	devorba_assert_eq( $by['ru']['url'], home_url_raw( '/ru/?s=' . rawurlencode( 'a&b "c" ș' ) ), 'encoded' );
}

function test_html_escaped_and_accessible() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$h = devorba_language_switcher();
	devorba_assert( strpos( $h, '<nav class="devorba-switcher' ) === 0, 'nav wrapper' );
	devorba_assert( strpos( $h, 'aria-current="true"' ) !== false && strpos( $h, 'hreflang="en"' ) !== false && strpos( $h, 'lang="en"' ) !== false, 'a11y attributes' );
	devorba_assert( substr_count( $h, 'aria-current' ) === 1, 'only the active item' );
	devorba_assert( strpos( $h, '<ul' ) !== false && strpos( $h, '<details' ) === false, 'list has ul, no details' );
	devorba_assert( wp_style_is( 'devorba-switcher', 'enqueued' ), 'stylesheet enqueued on render' );
}

function test_dropdown_style() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$h = devorba_language_switcher( array( 'style' => 'dropdown' ) );
	devorba_assert( strpos( $h, '<details' ) !== false && strpos( $h, '<summary' ) !== false && strpos( $h, '<ul' ) !== false, 'details/summary/ul' );
	devorba_assert( strpos( $h, 'devorba-switcher--dropdown' ) !== false, 'dropdown class' );
}

function test_names_are_escaped() {
	devorba_switcher_fixture();
	add_filter(
		'devorba/switcher_items',
		function ( $items ) {
			$items[0]['native'] = '<script>x</script>';
			return $items;
		}
	);
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$h = devorba_language_switcher();
	devorba_assert( strpos( $h, '<script>' ) === false && strpos( $h, '&lt;script&gt;' ) !== false, 'escaped' );
}

function test_shortcode_and_block() {
	devorba_switcher_fixture();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	$h = do_shortcode( '[devorba_switcher style="dropdown" skip_missing="1"]' );
	devorba_assert( strpos( $h, '<details' ) !== false && strpos( $h, 'hreflang="ru"' ) === false, 'shortcode attrs applied' );
	devorba_assert( WP_Block_Type_Registry::get_instance()->is_registered( 'devorba/switcher' ), 'block registered' );
	$b = render_block( array( 'blockName' => 'devorba/switcher', 'attrs' => array( 'layout' => 'dropdown', 'skipMissing' => true ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
	devorba_assert( strpos( $b, '<details' ) !== false && strpos( $b, 'hreflang="ru"' ) === false, 'block attrs applied' );
	$attrs = WP_Block_Type_Registry::get_instance()->get_registered( 'devorba/switcher' )->attributes;
	devorba_assert( isset( $attrs['layout'] ) && 'string' === $attrs['layout']['type'], 'block attribute is layout (style is reserved by WordPress)' );
	devorba_assert( ! isset( $attrs['style'] ) || 'object' === ( $attrs['style']['type'] ?? '' ), 'no string style attribute of ours' );
	$editor = (string) file_get_contents( DEVORBA_PATH . 'blocks/switcher/editor.js' );
	devorba_assert( false !== strpos( $editor, "choice( props, 'layout'" ) && false === strpos( $editor, "'style'" ), 'editor uses the layout attribute' );
}

function test_on_archive_uses_translate_url() {
	devorba_test_langs();
	devorba_switch_language( 'ro' );
	$ro_term = wp_insert_term( 'Stiri', 'category', array( 'slug' => 'stiri' ) );
	devorba_switch_language( null );
	devorba_switch_language( 'en' );
	$en_term = wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) );
	devorba_switch_language( null );
	Translations::set( 'tax_category', (int) $en_term['term_taxonomy_id'], 'en', (int) Translations::row( 'tax_category', (int) $ro_term['term_taxonomy_id'] )['group_id'], 'ro' );
	devorba_test_go( home_url_raw( '/en/category/news/' ) );
	$by = devorba_switcher_by_code( devorba_get_switcher_items() );
	devorba_assert_eq( $by['ro']['url'], home_url_raw( '/category/stiri/' ), 'ro item is the translated term link' );
	devorba_assert( $by['ru']['missing'], 'ru term missing' );
}

function test_flag_urls() {
	devorba_test_langs( array( 'ro', 'en', 'ru', 'fr' ) );
	devorba_test_go( home_url_raw( '/' ) );
	$by = devorba_switcher_by_code( devorba_get_switcher_items() );
	devorba_assert( substr( $by['en']['flag_url'], -19 ) === 'assets/flags/gb.svg' && is_readable( DEVORBA_PATH . 'assets/flags/gb.svg' ), 'en flag' );
	devorba_assert( substr( $by['fr']['flag_url'], -19 ) === 'assets/flags/fr.svg', 'fr has a flag now' );
	devorba_assert_eq( \DeVorba\Core\Switcher::flag_url( 'xx' ), '', 'no flag for an unknown language' );
}

function test_block_editor_script_is_translated() {
	$script = wp_scripts()->registered['devorba-switcher-editor'] ?? null;
	devorba_assert( null !== $script && 'devorba' === $script->textdomain, 'the block editor script loads the devorba JS translations' );
	devorba_assert( false !== strpos( (string) $script->translations_path, 'languages' ), 'from the plugin languages folder' );
}
