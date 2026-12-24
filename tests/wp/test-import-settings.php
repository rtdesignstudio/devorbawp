<?php
use DeVorba\Core\Settings;
use DeVorba\Import\Engine;
use DeVorba\Import\Steps\SettingsStep;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

/**
 * Run the settings step on a fresh state; returns the new state.
 */
function devorba_run_settings_step(): array {
	return SettingsStep::run( Engine::defaults(), 200 );
}

function test_settings_imported_from_wpml_options() {
	register_post_type( 'mt_tour', array( 'public' => true, 'rewrite' => array( 'slug' => 'tour' ) ) );
	register_taxonomy( 'mt_place', 'mt_tour', array( 'public' => true ) );
	Seed::site(
		array( 'en', 'ro', 'ru' ),
		array(
			'urls'                     => array( 'directory_for_default_language' => 1 ),
			'custom_posts_sync_option' => array( 'post' => '1', 'page' => '2', 'mt_tour' => '1', 'mt_gone' => '1', 'attachment' => '0' ),
			'taxonomies_sync_option'   => array( 'category' => '1', 'mt_place' => '2', 'mt_gone_tax' => '1' ),
			'sync_page_parent'         => 0,
			'sync_page_template'       => 1,
			'sync_page_ordering'       => 0,
			'sync_post_date'           => 1,
			'sync_post_format'         => 0,
			'sync_sticky_flag'         => 0,
			'sync_comment_status'      => 1,
			'sync_post_taxonomies'     => 0,
			'sync_delete'              => 1,
			'seo'                      => array( 'head_langs' => 0 ),
		)
	);
	$state = devorba_run_settings_step();
	$s     = Settings::get();
	unregister_taxonomy( 'mt_place' );
	unregister_post_type( 'mt_tour' );

	devorba_assert( ! empty( $state['step_complete'] ), 'the step completes in one batch' );
	devorba_assert_eq( $s['languages'], array( 'en', 'ro', 'ru' ), 'languages in WPML order' );
	devorba_assert_eq( $s['default_language'], 'en', 'default language' );
	devorba_assert_eq( $s['url']['prefix_default'], 1, 'prefix for the default language' );
	devorba_assert_eq( $s['post_types'], array_merge( Settings::defaults()['post_types'], array( 'mt_tour' => 1, 'attachment' => 0 ) ), 'post types: defaults overlaid; 0 stays 0, 1 and 2 become 1, unknown ones are left out' );
	devorba_assert_eq( $s['taxonomies'], array_merge( Settings::defaults()['taxonomies'], array( 'mt_place' => 1 ) ), 'taxonomies' );
	devorba_assert_eq(
		$s['sync'],
		array(
			'parent'         => 0,
			'template'       => 1,
			'menu_order'     => 0,
			'date'           => 1,
			'format'         => 0,
			'sticky'         => 0,
			'comment_status' => 1,
			'taxonomies'     => 0,
			'delete'         => 1,
		),
		'sync flags'
	);
	devorba_assert_eq( $s['hreflang'], 0, 'hreflang from seo.head_langs' );
	devorba_assert_eq( $s['compat_wpml'], 1, 'compat on' );
	devorba_assert_eq( $state['report']['settings']['unknown_post_types'], array( 'mt_gone' ), 'unknown post type is reported' );
	devorba_assert_eq( $state['report']['settings']['unknown_taxonomies'], array( 'mt_gone_tax' ), 'unknown taxonomy is reported' );
	devorba_assert( false !== strpos( end( $state['log'] ), 'Settings imported' ), 'a summary line is logged' );
	devorba_assert_eq( get_option( 'icl_sitepress_settings' ), Seed::settings_array( array(
		'default_language'         => 'en',
		'active_languages'         => array( 'en', 'ro', 'ru' ),
		'languages_order'          => array( 'en', 'ro', 'ru' ),
		'urls'                     => array( 'directory_for_default_language' => 1 ),
		'custom_posts_sync_option' => array( 'post' => '1', 'page' => '2', 'mt_tour' => '1', 'mt_gone' => '1', 'attachment' => '0' ),
		'taxonomies_sync_option'   => array( 'category' => '1', 'mt_place' => '2', 'mt_gone_tax' => '1' ),
		'sync_page_parent'         => 0,
		'sync_page_template'       => 1,
		'sync_page_ordering'       => 0,
		'sync_post_date'           => 1,
		'sync_post_format'         => 0,
		'sync_sticky_flag'         => 0,
		'sync_comment_status'      => 1,
		'sync_post_taxonomies'     => 0,
		'sync_delete'              => 1,
		'seo'                      => array( 'head_langs' => 0 ),
	) ), 'WPML options are not modified' );
}

/**
 * 0.9.6: WPML SEO turns WPML's hreflang tags in the page off and lists them in the sitemap of Yoast
 * SEO or Rank Math instead. That sitemap has none without WPML: the tags go back to the page.
 */
function test_hreflang_of_the_seo_sitemap_goes_to_the_page() {
	$run = static function ( array $options, int $head = 0 ): array {
		Seed::site( array( 'ro', 'en' ), array( 'seo' => array( 'head_langs' => $head ) ) );
		foreach ( $options as $name => $value ) {
			update_option( $name, $value );
		}
		$state = devorba_run_settings_step();
		foreach ( array_keys( $options ) as $name ) {
			delete_option( $name );
		}
		return array( Settings::get()['hreflang'], $state['report']['settings']['hreflang_from_sitemap'] ?? 0, false !== strpos( \DeVorba\Import\Verify::build_report( $state )['text'], 'hreflang' ) );
	};
	$moved  = array( 'WPML(wpml-seo)' => array( 'command_disable_head_langs_complete' => true ) );
	$yoast  = array( 'active_plugins' => array( 'wordpress-seo/wp-seo.php' ) );
	$before = get_option( 'active_plugins', array() );
	try {
		devorba_assert_eq( $run( $moved + $yoast + array( 'wpseo' => array( 'enable_xml_sitemap' => true ) ) ), array( 1, 1, true ), 'Yoast sitemap: on, and the report says so' );
		devorba_assert_eq( $run( $moved + array( 'active_plugins' => array( 'seo-by-rank-math/rank-math.php' ), 'rank_math_modules' => array( 'sitemap' ) ) ), array( 1, 1, true ), 'Rank Math sitemap: on' );
		devorba_assert_eq( $run( $moved + $yoast + array( 'wpseo' => array( 'enable_xml_sitemap' => false ) ) ), array( 0, 0, false ), 'sitemap off: the site had no hreflang, it stays off' );
		devorba_assert_eq( $run( $yoast + array( 'wpseo' => array( 'enable_xml_sitemap' => true ) ) ), array( 0, 0, false ), 'without WPML SEO the choice made in WPML is kept' );
		devorba_assert_eq( $run( $moved + array( 'active_plugins' => array() ) ), array( 0, 0, false ), 'no SEO plugin: off' );
		devorba_assert_eq( $run( $moved + $yoast, 1 ), array( 1, 0, false ), 'on in WPML: on, nothing to report' );
	} finally {
		update_option( 'active_plugins', $before );
	}
}

function test_acf_keys_not_in_fields_v2() {
	Seed::site(
		array( 'ro', 'en' ),
		array(
			'translation-management' => array(
				'custom_fields_translation' => array( 'hero' => 2, 'plain' => 2, 'other' => 1, 'hidden' => 0, 'once' => 3 ),
			),
		)
	);
	$post = wp_insert_post( array( "post_title" => "t", "post_status" => "publish" ) );
	update_post_meta( $post, 'hero', 'x' );
	update_post_meta( $post, '_hero', 'field_5f0c0ffee0001' );
	update_post_meta( $post, '_other', 'not a field key' );
	devorba_run_settings_step();
	devorba_assert_eq(
		Settings::get()['fields'],
		array( 'plain' => 'translate', 'other' => 'copy', 'hidden' => 'ignore', 'once' => 'copy_once' ),
		'the ACF field stays out of the global fields (V2); the others get their mode'
	);
}

function test_slugs_from_wordpress_context() {
	register_post_type( 'mt_tour', array( 'public' => true, 'rewrite' => array( 'slug' => 'tour' ) ) );
	register_post_type( 'mt_adventures', array( 'public' => true, 'rewrite' => array( 'slug' => 'adventures' ) ) );
	register_post_type( 'mt_plain', array( 'public' => true, 'rewrite' => false ) );
	register_taxonomy( 'mt_place', 'mt_tour', array( 'public' => true, 'rewrite' => array( 'slug' => 'place' ) ) );
	Seed::site( array( 'ro', 'en', 'ru' ) );
	Seed::string( 'WordPress', 'URL slug: mt_tour', 'tour', array( 'ro' => 'tur', 'en' => 'tour', 'ru' => 'tury' ) );
	Seed::string( 'WordPress', 'URL slug: mt_adventures', 'mt_adventures', array( 'ro' => 'mt_adventures', 'en' => 'mt_adventures' ) );
	Seed::string( 'WordPress', 'URL slug: mt_plain', 'mt_plain', array( 'en' => 'plain-en' ) );
	Seed::string( 'WordPress', 'URL slug: mt_gone', 'gone', array( 'en' => 'gone-en' ) );
	Seed::string( 'WordPress', 'URL mt_place tax slug', 'place', array( 'en' => 'places', 'ru' => array( 'mesta', 2 ) ) );
	Seed::string( 'Other', 'URL slug: mt_tour', 'tour', array( 'en' => 'wrong' ) );
	$state = devorba_run_settings_step();
	$s     = Settings::get();
	foreach ( array( 'mt_place' ) as $t ) {
		unregister_taxonomy( $t );
	}
	foreach ( array( 'mt_tour', 'mt_adventures', 'mt_plain' ) as $t ) {
		unregister_post_type( $t );
	}
	devorba_assert_eq( $s['slugs']['post_type'], array( 'mt_tour' => array( 'ru' => 'tury' ) ), 'post type slugs: non-default languages only, translations equal to the original are skipped' );
	devorba_assert_eq( $s['slugs']['taxonomy'], array( 'mt_place' => array( 'en' => 'places' ) ), 'taxonomy slugs: only status-10 translations' );
	devorba_assert( in_array( 'mt_gone', $state['report']['settings']['unknown_post_types'], true ), 'a slug of an unregistered type is reported' );
}

function test_switcher_template_and_skip_missing() {
	Seed::site( array( 'ro', 'en' ), array( 'icl_lso_link_empty' => 1 ) );
	Seed::switcher( 'wpml-legacy-dropdown' );
	devorba_run_settings_step();
	$s = Settings::get();
	devorba_assert_eq( $s['compat_switcher_template'], 'dropdown', 'dropdown template' );
	devorba_assert_eq( $s['compat_skip_missing'], 0, 'link_empty = 1 means do not skip missing' );

	Seed::options( array( 'icl_lso_link_empty' => 0 ) );
	Seed::switcher( 'wpml-legacy-horizontal-list' );
	devorba_run_settings_step();
	$s = Settings::get();
	devorba_assert_eq( $s['compat_switcher_template'], 'list', 'other templates map to list' );
	devorba_assert_eq( $s['compat_skip_missing'], 1, 'link_empty = 0 skips missing' );
	devorba_assert_eq( Settings::defaults()['compat_skip_missing'], 1, 'default keeps the current behaviour' );
	devorba_assert_eq( Settings::defaults()['compat_switcher_template'], '', 'default template is empty' );
}

function test_switcher_slot_options_imported() {
	// A pilot site: vertical list, current language hidden, native names only, no flags.
	Seed::site( array( 'ro', 'en' ) );
	Seed::switcher(
		'wpml-legacy-vertical-list',
		'wpml-legacy-horizontal-list',
		array( 'display_flags' => 0, 'display_link_for_current_lang' => 0, 'display_names_in_native_lang' => 1, 'display_names_in_current_lang' => 0 ),
		array( 'display_flags' => 1, 'display_link_for_current_lang' => 1, 'display_names_in_native_lang' => 0, 'display_names_in_current_lang' => 1 )
	);
	devorba_run_settings_step();
	$s = Settings::get();
	devorba_assert_eq( $s['compat_switcher_template'], 'list_vertical', 'vertical list template' );
	devorba_assert_eq( $s['compat_switcher_current'], 0, 'current language hidden (the footer slot is not read)' );
	devorba_assert_eq( $s['compat_switcher_names'], 'native', 'native names only' );
	devorba_assert_eq( $s['compat_switcher_flags'], 0, 'no flags' );

	$cases = array(
		array( array( 1, 1 ), 'both' ),
		array( array( 0, 1 ), 'current' ),
		array( array( 0, 0 ), 'none' ),
	);
	foreach ( $cases as $case ) {
		Seed::switcher( 'wpml-legacy-horizontal-list', 'wpml-legacy-horizontal-list', array( 'display_flags' => 1, 'display_link_for_current_lang' => 1, 'display_names_in_native_lang' => $case[0][0], 'display_names_in_current_lang' => $case[0][1] ) );
		devorba_run_settings_step();
		$s = Settings::get();
		devorba_assert_eq( $s['compat_switcher_names'], $case[1], 'names mode ' . $case[1] );
		devorba_assert_eq( $s['compat_switcher_flags'], 1, 'flags on' );
		devorba_assert_eq( $s['compat_switcher_current'], 1, 'current language shown' );
		devorba_assert_eq( $s['compat_switcher_template'], 'list', 'horizontal list' );
	}

	// A slot without these options (older WPML) keeps the defaults.
	Seed::switcher( 'wpml-legacy-dropdown' );
	devorba_test_settings( array( 'compat_switcher_current' => 0, 'compat_switcher_names' => 'both', 'compat_switcher_flags' => 1 ) );
	devorba_run_settings_step();
	$s = Settings::get();
	devorba_assert_eq( array( $s['compat_switcher_current'], $s['compat_switcher_names'], $s['compat_switcher_flags'] ), array( 1, 'native', 0 ), 'missing options fall back to the defaults' );
}

function test_language_names_imported() {
	Seed::site( array( 'ro', 'en' ) );
	Seed::language_name( 'en', 'en', 'En' );
	Seed::language_name( 'ro', 'ro', 'Română' ); // same as the default: not stored
	Seed::language_name( 'ru', 'ru', 'Rusă' );   // not active: not stored
	Seed::language_name( 'en', 'ro', 'Engleză' ); // another display language: not read
	devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['language_names'], array( 'en' => 'En' ), 'only renamed active languages are stored' );
	devorba_assert_eq( devorba_active_languages()['en']['native'], 'En', 'the imported name is the native name' );
}

function test_language_names_merge_and_matrix() {
	Seed::site( array( 'ro', 'en', 'ru' ) );
	// Nothing in the WPML table: names set in DeVorbaWP stay.
	devorba_test_settings( array( 'language_names' => array( 'en' => 'Eng', 'de' => 'Deutsch!' ), 'language_display_names' => array( 'ro' => array( 'en' => 'Englezeşte' ) ) ) );
	devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['language_names'], array( 'en' => 'Eng', 'de' => 'Deutsch!' ), 'no WPML names: kept' );
	devorba_assert_eq( Settings::get()['language_display_names'], array( 'ro' => array( 'en' => 'Englezeşte' ) ), 'no WPML matrix: kept' );

	Seed::language_name( 'en', 'en', 'En' );
	Seed::language_name( 'ro', 'ro', 'Română' );
	Seed::language_name( 'en', 'ro', 'Engleză' );
	Seed::language_name( 'ru', 'ro', 'Rusă' );
	Seed::language_name( 'en', 'ru', 'Английский' );
	Seed::language_name( 'en', 'fr', 'Anglais' ); // display language not active: not read
	devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['language_names'], array( 'en' => 'En', 'de' => 'Deutsch!' ), 'WPML names win for the languages WPML defines; others kept' );
	devorba_assert_eq(
		Settings::get()['language_display_names'],
		array(
			'ro' => array( 'en' => 'Engleză', 'ru' => 'Rusă' ),
			'ru' => array( 'en' => 'Английский' ),
		),
		'matrix of the active languages imported'
	);
}

function test_dropdown_click_template_imported() {
	Seed::site( array( 'ro', 'en' ) );
	Seed::switcher( 'wpml-legacy-dropdown-click' );
	devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['compat_switcher_template'], 'dropdown_click', 'click dropdown kept apart' );
}

function test_slot_without_protected_properties_is_bounded() {
	global $wpdb;
	Seed::site( array( 'ro', 'en' ) );
	$key = "\0WPML_LS_Slot\0properties";
	$obj = static function ( string $class, string $slug, string $template, int $current ) use ( $key ): string {
		$props = 's:9:"slot_slug";s:' . strlen( $slug ) . ':"' . $slug . '";s:8:"template";s:' . strlen( $template ) . ':"' . $template . '";s:29:"display_link_for_current_lang";i:' . $current . ';';
		return 'O:' . strlen( $class ) . ':"' . $class . '":1:{s:' . strlen( $key ) . ':"' . $key . '";a:3:{' . $props . '}}';
	};
	// The shortcode slot (no display options of its own, no protected_properties) is followed by another slot.
	$raw = 'a:1:{s:7:"statics";a:2:{'
		. 's:17:"shortcode_actions";O:30:"WPML_LS_Shortcode_Actions_Slot":1:{s:' . strlen( $key ) . ':"' . $key . '";a:2:{s:9:"slot_slug";s:17:"shortcode_actions";s:8:"template";s:27:"wpml-legacy-horizontal-list";}}'
		. 's:6:"footer";' . $obj( 'WPML_LS_Footer_Slot', 'footer', 'wpml-legacy-dropdown', 0 )
		. '}}';
	$wpdb->replace( $wpdb->options, array( 'option_name' => 'wpml_language_switcher', 'option_value' => $raw, 'autoload' => 'no' ) );
	wp_cache_delete( 'wpml_language_switcher', 'options' );
	$source = new \DeVorba\Import\Source();
	devorba_assert_eq( $source->switcher_slot_flags(), array(), 'the next slot\'s options are not read' );
	devorba_assert_eq( $source->switcher_template(), 'wpml-legacy-horizontal-list', 'template of the slot itself' );
}

function test_widget_language_copied() {
	Seed::site( array( 'ro', 'en' ) );
	update_option( 'widget_text', array( 2 => array( 'title' => 'a', 'wpml_language' => 'en' ), 3 => array( 'title' => 'b', 'wpml_language' => 'all' ), 4 => array( 'title' => 'c' ), '_multiwidget' => 1 ) );
	update_option( 'widget_text_icl', array( 2 => array( 'title' => 'legacy', 'wpml_language' => 'en' ) ) );
	$state = devorba_run_settings_step();
	$text  = get_option( 'widget_text' );
	devorba_assert_eq( $text[2]['devorba_lang'], 'en', 'language copied' );
	devorba_assert_eq( $text[3]['devorba_lang'], '', 'all becomes empty' );
	devorba_assert( ! isset( $text[4]['devorba_lang'] ), 'instance without language untouched' );
	devorba_assert_eq( $text[2]['wpml_language'], 'en', 'the WPML key stays' );
	devorba_assert_eq( $text['_multiwidget'], 1, 'other keys stay' );
	devorba_assert( ! isset( get_option( 'widget_text_icl' )[2]['devorba_lang'] ), 'widget_*_icl legacy copies are not touched' );
	devorba_assert( false !== strpos( end( $state['log'] ), '2 widget' ), 'widget count in the summary' );

	// Running again changes nothing.
	devorba_run_settings_step();
	devorba_assert_eq( get_option( 'widget_text' ), $text, 'idempotent' );
}

function test_settings_step_runs_through_the_engine() {
	Seed::site( array( 'ro', 'en' ) );
	SettingsStep::register();
	try {
		$engine = new Engine();
		$engine->start( array() );
		$state = $engine->run_batch();
	} finally {
		Engine::reset_steps();
	}
	devorba_assert_eq( $state['step'], 'translations', 'the engine advances after the settings step' );
	devorba_assert_eq( $state['report']['settings']['unknown_post_types'], array(), 'the report survives in the state' );
	devorba_assert_eq( Settings::get()['languages'], array( 'ro', 'en' ), 'settings written' );
}

function test_compat_skip_missing_follows_setting() {
	$f = devorba_compat_fixture();
	devorba_test_go( get_permalink( $f['en'] ) );
	devorba_assert_eq( array_keys( icl_get_languages() ), array( 'ro', 'en' ), 'skip missing by default' );
	Settings::update( array_replace( Settings::get(), array( 'compat_skip_missing' => 0 ) ) );
	devorba_assert_eq( array_keys( icl_get_languages() ), array( 'ro', 'en', 'ru' ), 'the setting turns the default off' );
	devorba_assert_eq( array_keys( icl_get_languages( 'skip_missing=1' ) ), array( 'ro', 'en' ), 'an explicit argument still wins' );
}

function test_implicit_types_stay_translatable_w4() {
	register_post_type( 'mt_hotel', array( 'public' => true ) );
	register_post_type( 'mt_off', array( 'public' => true ) );
	register_taxonomy( 'mt_kind', 'mt_hotel', array( 'public' => true ) );
	Seed::site(
		array( 'ro', 'en' ),
		array(
			'custom_posts_sync_option' => array( 'mt_hotel' => '2', 'mt_off' => '0', 'page' => '0' ),
			'taxonomies_sync_option'   => array( 'mt_kind' => '1' ),
		)
	);
	devorba_run_settings_step();
	$s = Settings::get();
	unregister_taxonomy( 'mt_kind' );
	unregister_post_type( 'mt_hotel' );
	unregister_post_type( 'mt_off' );
	foreach ( array( 'post', 'page', 'attachment', 'wp_navigation', 'wp_block' ) as $t ) {
		devorba_assert_eq( $s['post_types'][ $t ], 1, "$t stays translatable" );
	}
	foreach ( array( 'category', 'post_tag', 'nav_menu' ) as $t ) {
		devorba_assert_eq( $s['taxonomies'][ $t ], 1, "$t stays translatable" );
	}
	devorba_assert_eq( array( $s['post_types']['mt_hotel'], $s['post_types']['mt_off'], $s['taxonomies']['mt_kind'] ), array( 1, 0, 1 ), 'listed custom types follow WPML' );
}

function test_widget_language_skips_the_wpml_own_widgets() {
	Seed::site( array( 'ro', 'en' ) );
	$own = array( 2 => array( 'title' => 'switcher', 'wpml_language' => 'en' ), '_multiwidget' => 1 );
	update_option( 'widget_icl_lang_sel_widget', $own );
	update_option( 'widget_text', array( 2 => array( 'title' => 'a', 'wpml_language' => 'en' ), '_multiwidget' => 1 ) );
	devorba_run_settings_step();
	devorba_assert_eq( get_option( 'widget_icl_lang_sel_widget' ), $own, 'the options of the WPML widgets (widget_icl_*) are never written' );
	devorba_assert_eq( get_option( 'widget_text' )[2]['devorba_lang'], 'en', 'other widgets still get their language' );
}

function test_wpml_media_duplication_imported() {
	Seed::site( array( 'ro', 'en' ) );
	foreach ( array( 1 => 1, 0 => 0 ) as $wpml => $expected ) {
		update_option( '_wpml_media', array( 'new_content_settings' => array( 'duplicate_media' => $wpml, 'duplicate_featured' => $wpml ) ) );
		devorba_test_settings( array( 'media_duplicate' => 1 - $expected ) );
		devorba_run_settings_step();
		devorba_assert_eq( Settings::get()['media_duplicate'], $expected, 'WPML Media duplicate_media=' . $wpml );
	}
	delete_option( '_wpml_media' );
	devorba_test_settings( array( 'media_duplicate' => 1 ) );
	devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['media_duplicate'], 1, 'without WPML Media settings the current value stays' );
}

/**
 * 0.9.1 (F2): with ACFML, WPML leaves an option field empty in a language that has no value of its
 * own; the import turns the options fallback off to match. Without ACFML the setting is left as it is.
 */
function test_wpml_import_with_acfml_turns_the_options_fallback_off() {
	delete_option( Settings::OPTION );
	Settings::flush_cache();
	Seed::site( array( 'ro', 'en', 'ru' ) );
	devorba_test_settings( array( 'acf_options_fallback' => 1 ) );
	$state = devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['acf_options_fallback'], 1, 'without ACFML: unchanged (on)' );
	devorba_assert_eq( Settings::get()['acf_options_per_language'], 0, 'without ACFML: Copy option fields stay shared' );
	devorba_assert( empty( $state['report']['settings']['acf_options_fallback_off'] ), 'without ACFML: nothing reported' );
	devorba_assert( empty( $state['report']['settings']['acf_options_per_language'] ), 'without ACFML: per language not reported' );
	devorba_test_settings( array( 'acf_options_fallback' => 0 ) );
	devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['acf_options_fallback'], 0, 'without ACFML: unchanged (off)' );

	devorba_test_settings( array( 'acf_options_fallback' => 1 ) );
	devorba_is_acfml_option( 'phone', 'field_is_phone', array( 'ro' => '+40 1', 'en' => '+44 1' ) );
	$state = devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['acf_options_fallback'], 0, 'option values stored per language by ACFML (en only): the fallback is off, as with WPML' );
	devorba_assert_eq( $state['report']['settings']['acf_options_fallback_off'] ?? null, 1, 'and reported' );
	devorba_assert_eq( Settings::get()['acf_options_per_language'], 1, 'ACFML: every language reads its own option values, whatever the Copy mode' );
	devorba_assert_eq( $state['report']['settings']['acf_options_per_language'] ?? null, 1, 'and reported' );
	$text = implode( "\n", \DeVorba\Import\ReportNotes::lines( $state['report'] ) );
	devorba_assert( false !== strpos( $text, 'every language has its own values, as with ACFML' ), 'the report explains per language: ' . $text );
	devorba_assert( false !== strpos( $text, 'languages without their own values stay empty, as with WPML' ) && false !== strpos( $text, 'ACF options fallback' ), 'the report says why and how to turn it on: ' . $text );
	delete_option( 'options_en_phone' );
	delete_option( '_options_en_phone' );

	devorba_test_settings( array( 'acf_options_fallback' => 1 ) );
	devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['acf_options_fallback'], 1, 'default-language values only: not ACFML' );

	// A plain options field whose name starts with a language code ("en_title"): options_en_title,
	// with its own field key, is not a per-language copy of another field.
	devorba_is_acfml_option( 'en_title', 'field_is_en_title', array( 'ro' => 'Titlu' ) );
	devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['acf_options_fallback'], 1, 'a field named en_* is not ACFML' );

	update_option( 'acfml_example_setting', 1 );
	devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['acf_options_fallback'], 0, 'an option of ACFML itself: off' );
	delete_option( 'acfml_example_setting' );
	devorba_test_settings( array( 'acf_options_fallback' => 1 ) );

	wp_cache_set( 'plugins', array( '' => array( 'acfml/wpml-acf.php' => array( 'Name' => 'Advanced Custom Fields Multilingual' ) ) ), 'plugins' );
	try {
		devorba_run_settings_step();
		devorba_assert_eq( Settings::get()['acf_options_fallback'], 0, 'ACFML installed (even inactive): off' );
		devorba_assert_eq( Settings::get()['acf_options_fallback_text'], 0, 'an ACFML without the text module: nothing is filled' );
		add_filter( 'devorba/import/acfml_text_fallback', '__return_true' );
		$state = devorba_run_settings_step();
		devorba_assert_eq( array( Settings::get()['acf_options_fallback'], Settings::get()['acf_options_fallback_text'] ), array( 0, 1 ), 'an ACFML with it: text fields only' );
		$text = implode( "\n", \DeVorba\Import\ReportNotes::lines( $state['report'] ) );
		devorba_assert( false !== strpos( $text, 'a text field set to Translate that was never saved' ), 'and the report says so: ' . $text );
		remove_filter( 'devorba/import/acfml_text_fallback', '__return_true' );
	} finally {
		wp_cache_delete( 'plugins', 'plugins' );
	}
}

/**
 * An ACF options value as ACF stores it: options_{name} (default language) or options_{lang}_{name}
 * (ACFML), each with its reference row (_options_...) holding the field key.
 *
 * @param array $values lang => value; the default language (ro) is stored without a language.
 */
function devorba_is_acfml_option( string $name, string $key, array $values ): void {
	foreach ( $values as $lang => $value ) {
		$prefix = 'ro' === $lang ? 'options_' : 'options_' . $lang . '_';
		update_option( $prefix . $name, $value );
		update_option( '_' . $prefix . $name, $key );
	}
}

/**
 * 0.9.1 (F1): WPML redirects untranslated content to the default language; the import sets the
 * setting `untranslated` to redirect, and says so.
 */
function test_wpml_import_redirects_untranslated_content() {
	Seed::site( array( 'ro', 'en', 'ru' ) );
	devorba_test_settings( array( 'untranslated' => '404' ) );
	$state = devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['untranslated'], 'redirect', 'untranslated content is redirected after a WPML import' );
	devorba_assert_eq( $state['report']['settings']['untranslated'] ?? null, 'redirect', 'reported' );
	$text = implode( "\n", \DeVorba\Import\ReportNotes::lines( $state['report'] ) );
	devorba_assert( false !== strpos( $text, 'redirected (301) to the default language' ), 'a report note: ' . $text );
}

/**
 * Store WPLANG even when its language pack is not installed (WordPress would keep the old value).
 */
function devorba_is_wplang( string $locale ): void {
	$keep = static function ( $value, $option = '', $original = null ) {
		return $original;
	};
	add_filter( 'sanitize_option_WPLANG', $keep, 10, 3 );
	update_option( 'WPLANG', $locale );
	remove_filter( 'sanitize_option_WPLANG', $keep, 10 );
}

/**
 * 0.9.1 (F3): WPML forces the locale of the default language in the admin and on the login screen;
 * WordPress reads WPLANG. When WPLANG is empty, the import sets it to the default language's locale.
 */
function test_wpml_import_sets_the_site_language() {
	Seed::site( array( 'ro', 'en' ) );
	update_option( 'WPLANG', '' );
	$state = devorba_run_settings_step();
	devorba_assert_eq( get_option( 'WPLANG' ), 'ro_RO', 'WPLANG becomes the default language locale' );
	devorba_assert_eq( $state['report']['settings']['site_locale'] ?? null, array( 'locale' => 'ro_RO', 'installed' => in_array( 'ro_RO', get_available_languages(), true ) ), 'reported, with whether its language pack is installed' );
	$text = implode( "\n", \DeVorba\Import\ReportNotes::lines( $state['report'] ) );
	devorba_assert( false !== strpos( $text, 'Site language set to ro_RO' ), 'a report note: ' . $text );
	if ( ! in_array( 'ro_RO', get_available_languages(), true ) ) {
		devorba_assert( false !== strpos( $text, 'shows English until' ), 'a missing language pack is noted: ' . $text );
		devorba_assert( false !== strpos( $text, 'the next save of Settings, General empties the site language' ), 'with what undoes it: ' . $text );
	}

	devorba_is_wplang( 'de_DE' );
	$state = devorba_run_settings_step();
	devorba_assert_eq( get_option( 'WPLANG' ), 'de_DE', 'a site language already set is kept' );
	devorba_assert( empty( $state['report']['settings']['site_locale'] ), 'nothing reported then' );

	Seed::site( array( 'en', 'ro' ) );
	update_option( 'WPLANG', '' );
	$state = devorba_run_settings_step();
	devorba_assert_eq( get_option( 'WPLANG' ), '', 'English (en_US) is what an empty WPLANG means: left empty' );
	devorba_assert( empty( $state['report']['settings']['site_locale'] ), 'nothing to report' );
}

/**
 * The dry run lists the settings the import sets (F1, F2, F3), as the import does.
 */
function test_analysis_lists_the_settings_the_import_sets() {
	Seed::site( array( 'ro', 'en', 'ru' ) );
	update_option( 'WPLANG', '' );
	devorba_is_acfml_option( 'phone', 'field_is_phone', array( 'ro' => '+40 1', 'ru' => '+7 1' ) );
	$a = \DeVorba\Import\Analysis::run();
	devorba_assert_eq( $a['settings'] ?? null, array( 'adjust_ids' => null, 'untranslated' => 'redirect', 'acf_options_fallback_off' => 1, 'acf_options_fallback_text' => 0, 'acf_options_per_language' => 1, 'site_locale' => 'ro_RO', 'site_locale_installed' => in_array( 'ro_RO', get_available_languages(), true ) ), 'the analysis has them' );
	$rows = array();
	foreach ( \DeVorba\Cli\ImportCommand::analysis_rows( $a ) as $r ) {
		if ( 'Settings the import sets' === $r['section'] ) {
			$rows[ $r['item'] ] = $r['value'];
		}
	}
	devorba_assert_eq( array_keys( $rows ), array( 'Content that is not translated', 'ACF options fallback', 'ACF options pages', 'Site language (WPLANG)' ), 'one row each' );
	devorba_assert( false !== strpos( $rows['ACF options pages'], 'every language has its own values' ), 'per language, with why: ' . $rows['ACF options pages'] );
	devorba_assert( 0 === strpos( $rows['Content that is not translated'], 'redirect' ), 'redirect: ' . $rows['Content that is not translated'] );
	devorba_assert( false !== strpos( $rows['ACF options fallback'], 'stay empty, as with WPML' ), 'fallback off, with why: ' . $rows['ACF options fallback'] );
	devorba_assert( 0 === strpos( $rows['Site language (WPLANG)'], 'ro_RO' ), 'the locale: ' . $rows['Site language (WPLANG)'] );

	delete_option( 'options_ru_phone' );
	delete_option( '_options_ru_phone' );
	devorba_is_wplang( 'ro_RO' );
	$a    = \DeVorba\Import\Analysis::run();
	$rows = array();
	foreach ( \DeVorba\Cli\ImportCommand::analysis_rows( $a ) as $r ) {
		if ( 'Settings the import sets' === $r['section'] ) {
			$rows[ $r['item'] ] = $r['value'];
		}
	}
	devorba_assert_eq( array_keys( $rows ), array( 'Content that is not translated' ), 'without ACFML and with WPLANG set: only the redirect' );
}

function test_import_brings_hidden_languages() {
	Seed::site( array( 'ro', 'en', 'ru' ), array( 'hidden_languages' => array( 'ru' ) ) );
	$state = devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['hidden_languages'], array( 'ru' ), 'ru stays hidden' );
	devorba_assert_eq( $state['report']['settings']['hidden_languages'] ?? null, array( 'ru' ), 'the report lists the hidden languages' );
}

function test_import_hidden_of_inactive_language_dropped() {
	Seed::site( array( 'ro', 'en' ), array( 'hidden_languages' => array( 'ru', 'en', 'ro' ) ) );
	$state = devorba_run_settings_step();
	devorba_assert_eq( Settings::get()['hidden_languages'], array( 'en' ), 'an inactive language and the default one are not hidden' );
	devorba_assert_eq( $state['report']['settings']['hidden_languages'] ?? null, array( 'en' ), 'the report lists what was saved' );

	Seed::options( array( 'active_languages' => array( 'ro', 'en' ), 'languages_order' => array( 'ro', 'en' ) ) );
	$state = devorba_run_settings_step();
	devorba_assert_eq( $state['report']['settings']['hidden_languages'] ?? null, array( 'en' ), 'without hidden_languages in WPML the current value is kept' );
}

/**
 * Malformed WPML hidden_languages (a nested array among the codes): the scalar codes are kept,
 * without an "Array to string conversion" warning (final review, Task 2 m3).
 */
function test_import_hidden_languages_malformed_no_warning() {
	Seed::site( array( 'ro', 'en', 'ru' ), array( 'hidden_languages' => array( array( 'en' ), 'ru', null ) ) );
	$warnings = array();
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
	set_error_handler(
		static function ( $errno, $errstr ) use ( &$warnings ) {
			$warnings[] = $errstr;
			return true;
		},
		E_WARNING | E_NOTICE
	);
	try {
		devorba_run_settings_step();
	} finally {
		restore_error_handler();
	}
	devorba_assert_eq( $warnings, array(), 'no PHP warning' );
	devorba_assert_eq( Settings::get()['hidden_languages'], array( 'ru' ), 'the scalar code is kept' );
}

function test_analysis_lists_hidden_languages() {
	Seed::site( array( 'ro', 'en', 'ru' ), array( 'hidden_languages' => array( 'ru' ) ) );
	$a = \DeVorba\Import\Analysis::run();
	devorba_assert_eq( $a['hidden_languages'] ?? null, array( 'ru' ), 'the analysis lists the hidden languages' );
	$row = null;
	foreach ( \DeVorba\Cli\ImportCommand::analysis_rows( $a ) as $r ) {
		if ( 'Languages' === $r['section'] ) {
			$row = $r;
		}
	}
	devorba_assert_eq( $row, array( 'section' => 'Languages', 'item' => 'hidden (stay hidden for visitors)', 'value' => 'ru' ), 'a row for them' );

	Seed::options( array( 'active_languages' => array( 'ro', 'en', 'ru' ), 'languages_order' => array( 'ro', 'en', 'ru' ) ) );
	$a = \DeVorba\Import\Analysis::run();
	devorba_assert_eq( $a['hidden_languages'], array(), 'none' );
	$values = array();
	foreach ( \DeVorba\Cli\ImportCommand::analysis_rows( $a ) as $r ) {
		if ( 'Languages' === $r['section'] ) {
			$values[] = $r['value'];
		}
	}
	devorba_assert_eq( $values, array( '-' ), 'a dash when none' );
}
