<?php
use DeVorba\Core\Translations;

function devorba_blocks_pair( string $type, array $ro_args, array $en_args ): array {
	devorba_test_langs();
	$ro = devorba_test_post( array_merge( array( 'post_type' => $type ), $ro_args ), 'ro' );
	$en = devorba_test_post( array_merge( array( 'post_type' => $type ), $en_args ), 'en' );
	Translations::set( 'post_' . $type, $en, 'en', (int) Translations::row( 'post_' . $type, $ro )['group_id'], 'ro' );
	return array( 'ro' => $ro, 'en' => $en );
}

function devorba_blocks_ref( string $name, array $attrs ): array {
	$block = parse_blocks( '<!-- wp:' . $name . ' ' . wp_json_encode( $attrs ) . ' /-->' )[0];
	return apply_filters( 'render_block_data', $block, $block, null );
}

function test_navigation_ref_resolved() {
	$p = devorba_blocks_pair( 'wp_navigation', array( 'post_title' => 'Nav RO' ), array( 'post_title' => 'Nav EN' ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_blocks_ref( 'navigation', array( 'ref' => $p['ro'] ) )['attrs']['ref'], $p['en'], 'navigation ref follows the language' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_blocks_ref( 'navigation', array( 'ref' => $p['ro'] ) )['attrs']['ref'], $p['ro'], 'default language keeps the ref' );
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert_eq( devorba_blocks_ref( 'navigation', array( 'ref' => $p['ro'] ) )['attrs']['ref'], $p['ro'], 'no translation keeps the ref' );
}

function test_reusable_block_ref_rendered_in_language() {
	$p = devorba_blocks_pair( 'wp_block', array( 'post_title' => 'B', 'post_content' => '<!-- wp:paragraph --><p>Text RO</p><!-- /wp:paragraph -->' ), array( 'post_title' => 'B', 'post_content' => '<!-- wp:paragraph --><p>Text EN</p><!-- /wp:paragraph -->' ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	$html = do_blocks( '<!-- wp:block {"ref":' . $p['ro'] . '} /-->' );
	devorba_assert( false !== strpos( $html, 'Text EN' ) && false === strpos( $html, 'Text RO' ), 'core/block renders the en content' );
}

function test_template_part_numeric_ref_resolved_and_draft_ignored() {
	$p = devorba_blocks_pair( 'wp_template_part', array( 'post_title' => 'H RO' ), array( 'post_title' => 'H EN' ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_blocks_ref( 'template-part', array( 'ref' => $p['ro'] ) )['attrs']['ref'], $p['en'], 'template-part ref follows the language' );
	devorba_assert_eq( devorba_blocks_ref( 'template-part', array( 'slug' => 'header' ) )['attrs']['slug'], 'header', 'slug-only template part untouched' );
	wp_update_post( array( 'ID' => $p['en'], 'post_status' => 'draft' ) );
	devorba_assert_eq( devorba_blocks_ref( 'template-part', array( 'ref' => $p['ro'] ) )['attrs']['ref'], $p['ro'], 'unpublished translation is ignored' );
}

function test_block_refs_untouched_in_admin() {
	$p = devorba_blocks_pair( 'wp_navigation', array( 'post_title' => 'Nav RO' ), array( 'post_title' => 'Nav EN' ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	set_current_screen( 'dashboard' );
	devorba_assert_eq( devorba_blocks_ref( 'navigation', array( 'ref' => $p['ro'] ) )['attrs']['ref'], $p['ro'], 'admin keeps the stored ref' );
	unset( $GLOBALS['current_screen'] );
}

/**
 * wp_template(_part) rows may share one slug across languages (raw insert path used by migrations).
 */
function devorba_template_post( string $type, string $slug, string $lang, string $title ): int {
	$keep = static function ( $override, $slug ) {
		return $slug;
	};
	add_filter( 'pre_wp_unique_post_slug', $keep, 10, 2 );
	$id = devorba_test_post( array( 'post_type' => $type, 'post_name' => $slug, 'post_title' => $title, 'post_content' => $title ), $lang );
	remove_filter( 'pre_wp_unique_post_slug', $keep, 10 );
	wp_set_post_terms( $id, get_stylesheet(), 'wp_theme' );
	return $id;
}

function devorba_template_ids( string $type, string $slug ): array {
	$ids = array();
	foreach ( get_block_templates( array( 'slug__in' => array( $slug ) ), $type ) as $t ) {
		$ids[] = (int) $t->wp_id;
	}
	return $ids;
}

function test_block_template_per_language() {
	devorba_test_langs();
	$ro = devorba_template_post( 'wp_template', 'single', 'ro', 'Single RO' );
	$en = devorba_template_post( 'wp_template', 'single', 'en', 'Single EN' );
	devorba_assert_eq( get_post( $ro )->post_name, get_post( $en )->post_name, 'fixture shares one slug' );
	$id = get_stylesheet() . '//single';
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_template_ids( 'wp_template', 'single' ), array( $en ), 'listing keeps only the en template on /en/' );
	devorba_assert_eq( (int) get_block_template( $id, 'wp_template' )->wp_id, $en, 'direct lookup returns the en template' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( devorba_template_ids( 'wp_template', 'single' ), array( $ro ), 'listing keeps the ro template on /' );
	devorba_assert_eq( (int) get_block_template( $id, 'wp_template' )->wp_id, $ro, 'direct lookup returns the ro template' );
}

function test_block_template_falls_back_to_default_language() {
	devorba_test_langs();
	$ro = devorba_template_post( 'wp_template_part', 'footer', 'ro', 'Footer RO' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( devorba_template_ids( 'wp_template_part', 'footer' ), array( $ro ), 'ro template used when en is missing' );
	devorba_assert_eq( (int) get_block_template( get_stylesheet() . '//footer', 'wp_template_part' )->wp_id, $ro, 'direct lookup falls back too' );
}

function test_block_template_file_template_untouched() {
	devorba_test_langs();
	devorba_test_go( home_url_raw( '/en/' ) );
	$all = get_block_templates( array(), 'wp_template' );
	foreach ( $all as $t ) {
		// plugin: templates of an active plugin (WooCommerce).
		devorba_assert( in_array( $t->source, array( 'theme', 'custom', 'plugin' ), true ), 'templates still come through' );
	}
	devorba_assert_eq( count( $all ), count( array_unique( array_map( function ( $t ) { return $t->id; }, $all ) ) ), 'no duplicate ids' );
}

function devorba_widget_instance( string $lang ): array {
	return array( 'title' => 'W', 'text' => 'x', 'devorba_lang' => $lang );
}

function devorba_widget_visible( array $instance ): bool {
	$widget = new WP_Widget_Text();
	return false !== apply_filters( 'widget_display_callback', $instance, $widget, array() );
}

function test_widget_language_visibility() {
	devorba_test_langs();
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert( ! devorba_widget_visible( devorba_widget_instance( 'en' ) ), 'en widget hidden on /' );
	devorba_assert( devorba_widget_visible( devorba_widget_instance( 'ro' ) ), 'ro widget shown on /' );
	devorba_assert( devorba_widget_visible( devorba_widget_instance( '' ) ), 'all-languages widget shown' );
	devorba_assert( devorba_widget_visible( array( 'title' => 'legacy' ) ), 'widget without the setting shown' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert( devorba_widget_visible( devorba_widget_instance( 'en' ) ), 'en widget shown on /en/' );
	devorba_assert( ! devorba_widget_visible( devorba_widget_instance( 'ro' ) ), 'ro widget hidden on /en/' );
}

function test_widget_visibility_ignored_in_admin() {
	devorba_test_langs();
	devorba_test_go( home_url_raw( '/' ) );
	set_current_screen( 'widgets' );
	devorba_assert( devorba_widget_visible( devorba_widget_instance( 'en' ) ), 'admin never hides widgets' );
	unset( $GLOBALS['current_screen'] );
}

function test_widget_update_sanitizes_language() {
	devorba_test_langs();
	$widget = new WP_Widget_Text();
	$apply  = function ( $value ) use ( $widget ) {
		return apply_filters( 'widget_update_callback', array( 'title' => 'T' ), array( 'devorba_lang' => $value ), array(), $widget );
	};
	devorba_assert_eq( $apply( 'en' )['devorba_lang'], 'en', 'active code kept' );
	devorba_assert_eq( $apply( '' )['devorba_lang'], '', 'empty means all' );
	devorba_assert_eq( $apply( 'xx' )['devorba_lang'], '', 'unknown code becomes all' );
	devorba_assert_eq( $apply( '"><script>' )['devorba_lang'], '', 'markup becomes all' );
}

function test_widget_form_field_is_escaped() {
	devorba_test_langs();
	$widget = new WP_Widget_Text();
	$widget->_set( 5 );
	ob_start();
	$ret = null;
	do_action_ref_array( 'in_widget_form', array( &$widget, &$ret, devorba_widget_instance( '"><b>' ) ) );
	$html = ob_get_clean();
	devorba_assert( false !== strpos( $html, 'devorba_lang' ), 'field rendered' );
	devorba_assert( false === strpos( $html, '"><b>' ), 'stored value is escaped' );
	devorba_assert( false !== strpos( $html, 'value="en"' ), 'active languages offered' );
	devorba_test_langs();
	ob_start();
	do_action_ref_array( 'in_widget_form', array( &$widget, &$ret, devorba_widget_instance( 'en' ) ) );
	devorba_assert( false !== strpos( ob_get_clean(), 'selected' ), 'current value selected' );
}
