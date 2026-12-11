<?php
/**
 * Admin translations shipped in languages/.
 */

require_once __DIR__ . '/test-admin-app.php';

function test_ro_and_ru_catalogs_translate_admin_strings() {
	$cases = array(
		'ro_RO' => array( 'Settings saved.', 'Setările au fost salvate.' ),
		'ru_RU' => array( 'Settings saved.', 'Настройки сохранены.' ),
	);
	foreach ( $cases as $locale => $case ) {
		$mo = DEVORBA_PATH . 'languages/devorba-' . $locale . '.mo';
		devorba_assert( is_readable( $mo ), $locale . ' .mo exists' );
		$domain = 'devorba-test-' . $locale;
		devorba_assert( load_textdomain( $domain, $mo ), $locale . ' .mo loads' );
		devorba_assert_eq( __( $case[0], $domain ), $case[1], $locale . ' translates a known admin string' ); // phpcs:ignore WordPress.WP.I18n
		unload_textdomain( $domain );
	}
}

function test_plugin_loads_its_catalog_for_the_site_locale() {
	$locale = static function () {
		return 'ro_RO';
	};
	add_filter( 'plugin_locale', $locale );
	remove_filter( 'override_load_textdomain', 'devorba_test_skip_plugin_catalog', 1 );
	unload_textdomain( 'devorba', true ); // Reloadable: a non-reloadable unload blocks just-in-time loading for the rest of the run.
	\DeVorba\Plugin::load_textdomain();
	$translated = __( 'Settings saved.', 'devorba' );
	remove_filter( 'plugin_locale', $locale );
	unload_textdomain( 'devorba', true ); // Reloadable: a non-reloadable unload blocks just-in-time loading for the rest of the run.
	add_filter( 'override_load_textdomain', 'devorba_test_skip_plugin_catalog', 1, 2 );
	devorba_assert_eq( $translated, 'Setările au fost salvate.', 'plugin loads its own ro_RO catalog' );
}

function test_front_end_plugin_strings_follow_the_language() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	remove_filter( 'override_load_textdomain', 'devorba_test_skip_plugin_catalog', 1 );
	try {
		devorba_test_go( home_url_raw( '/ru/' ) );
		devorba_assert_eq( __( 'Settings saved.', 'devorba' ), 'Настройки сохранены.', 'ru page: plugin strings in Russian' );
		devorba_test_go( home_url_raw( '/' ) );
		devorba_assert_eq( __( 'Settings saved.', 'devorba' ), 'Setările au fost salvate.', 'ro page: plugin strings in Romanian' );
		devorba_test_go( home_url_raw( '/en/' ) );
		devorba_assert_eq( __( 'Settings saved.', 'devorba' ), 'Settings saved.', 'en page: plugin strings in English' );
	} finally {
		devorba_test_reset_request();
		unload_textdomain( 'devorba', true );
		add_filter( 'override_load_textdomain', 'devorba_test_skip_plugin_catalog', 1, 2 );
	}
}

function test_ro_cleanup_texts_agree_in_number() {
	// A pilot migration: "Se șterge exact următoarele" needs the plural verb. "al căror nume
	// începe" stays: the possessive agrees with "nume", not with the plural possessor.
	$domain = 'devorba-test-ro-grammar';
	load_textdomain( $domain, DEVORBA_PATH . 'languages/devorba-ro_RO.mo' );
	// phpcs:disable WordPress.WP.I18n
	devorba_assert_eq( __( 'Database tables whose name starts with %s.', $domain ), 'Tabelele bazei de date al căror nume începe cu %s.', 'tables: possessive agrees with nume' );
	devorba_assert( false !== strpos( __( 'Options whose name starts with %1$s, and the transients whose name starts with %2$s (upper or lower case).', $domain ), 'Opțiunile al căror nume începe cu %1$s și transient-urile al căror nume începe cu' ), 'options and transients: possessive agrees with nume' );
	devorba_assert( false !== strpos( __( 'Deactivate every WPML plugin and add-on first. Exactly this is removed:', $domain ), 'Se șterg exact următoarele:' ), 'plural verb' );
	// phpcs:enable
	unload_textdomain( $domain );
	$guide = (string) file_get_contents( DEVORBA_PATH . 'docs/migration-guide.ro.md' );
	devorba_assert( false === strpos( $guide, 'ale căror nume' ) && false === strpos( $guide, 'Se șterge exact' ), 'migration guide uses the same wording' );
}

/**
 * The admin app's translations reach its script handle (wp_set_script_translations()) as one
 * catalog for build/admin/index.js that also holds the texts of the lazily loaded chunks
 * (fields-table, strings-list): they share the handle's wp.i18n data for the devorba domain.
 */
function test_admin_app_js_catalogs_cover_the_lazy_chunks() {
	$cases = array(
		'ro_RO' => array( 'Search fields', 'Context and location', 'Settings saved.' ),
		'ru_RU' => array( 'Search fields', 'Context and location', 'Settings saved.' ),
	);
	devorba_app_forget_assets();
	ob_start();
	\DeVorba\Admin\App::mount( 'settings' );
	ob_end_clean();
	foreach ( $cases as $locale => $texts ) {
		$filter = static function () use ( $locale ) {
			return $locale;
		};
		add_filter( 'determine_locale', $filter );
		$json = load_script_textdomain( \DeVorba\Admin\App::HANDLE, 'devorba', DEVORBA_PATH . 'languages' );
		remove_filter( 'determine_locale', $filter );
		devorba_assert( is_string( $json ), $locale . ': a JSON catalog for the admin app' );
		$data     = json_decode( (string) $json, true );
		$messages = $data['locale_data']['messages'] ?? ( $data['locale_data']['devorba'] ?? array() );
		foreach ( $texts as $text ) {
			devorba_assert( '' !== (string) ( $messages[ $text ][0] ?? '' ) && $text !== $messages[ $text ][0], $locale . ' translates "' . $text . '"' );
		}
		$md5 = md5( 'build/admin/index.js' );
		devorba_assert( is_readable( DEVORBA_PATH . 'languages/devorba-' . $locale . '-' . $md5 . '.json' ), $locale . ': the catalog is named after build/admin/index.js' );
	}
	$expected = array();
	foreach ( array( 'ro_RO', 'ru_RU' ) as $locale ) {
		$pair = array(
			DEVORBA_PATH . 'languages/devorba-' . $locale . '-' . md5( 'build/admin/index.js' ) . '.json',
			DEVORBA_PATH . 'languages/devorba-' . $locale . '-' . md5( 'blocks/switcher/editor.js' ) . '.json',
		);
		sort( $pair );
		$expected = array_merge( $expected, $pair );
	}
	devorba_assert_eq( glob( DEVORBA_PATH . 'languages/*.json' ), $expected, 'per locale: the admin app catalog and the switcher block one, no stray per-source files' );
	foreach ( array( 'ro_RO' => 'Setarea site-ului', 'ru_RU' => 'Настройка сайта' ) as $locale => $translated ) {
		$filter = static function () use ( $locale ) {
			return $locale;
		};
		add_filter( 'determine_locale', $filter );
		$json = load_script_textdomain( 'devorba-switcher-editor', 'devorba', DEVORBA_PATH . 'languages' );
		remove_filter( 'determine_locale', $filter );
		$data = json_decode( (string) $json, true );
		devorba_assert_eq( $data['locale_data']['messages']['Site setting'][0] ?? ( $data['locale_data']['devorba']['Site setting'][0] ?? null ), $translated, $locale . ': the switcher block editor is translated' );
	}
	devorba_app_forget_assets();
}

/**
 * Ruling P9: the texts of the bundled @wordpress/dataviews package are moved to the devorba domain
 * at build time (webpack.config.js, tools/babel-text-domain.js) and translated in our catalogs, so
 * the lists of the Settings and Strings screens follow the user's language.
 */
function test_dataviews_texts_use_the_plugin_domain_and_are_translated() {
	$chunk = (string) file_get_contents( DEVORBA_PATH . 'build/admin/dataviews.js' );
	devorba_assert( false !== strpos( $chunk, '"Add filter","devorba"' ), 'the built DataViews chunk asks the devorba domain for its texts' );
	// Every call of a wp.i18n function in the minified chunk: `.__)(` and its arguments.
	preg_match_all( '/\.(?:__|_x|_n|_nx)\)\(((?:"(?:[^"\\\\]|\\\\.)*"|[^()"])*)\)/', $chunk, $calls );
	$default = array_filter(
		$calls[1],
		static function ( $args ) {
			return ',"devorba"' !== substr( $args, -10 );
		}
	);
	devorba_assert( count( $calls[1] ) > 50, 'the DataViews chunk has its i18n calls (' . count( $calls[1] ) . ')' );
	devorba_assert_eq( array_values( $default ), array(), 'no DataViews text is left in the default domain' );
	$pot = (string) file_get_contents( DEVORBA_PATH . 'languages/devorba.pot' );
	devorba_assert( false !== strpos( $pot, 'msgid "Add filter"' ), 'the .pot holds the DataViews texts' );
	foreach ( array( 'ro_RO', 'ru_RU' ) as $locale ) {
		$data     = json_decode( (string) file_get_contents( DEVORBA_PATH . 'languages/devorba-' . $locale . '-' . md5( 'build/admin/index.js' ) . '.json' ), true );
		$messages = $data['locale_data']['messages'] ?? array();
		foreach ( array( 'Add filter', 'Actions', 'Items per page' ) as $text ) {
			devorba_assert( '' !== (string) ( $messages[ $text ][0] ?? '' ) && $text !== $messages[ $text ][0], $locale . ' translates the DataViews text "' . $text . '"' );
		}
	}
}
