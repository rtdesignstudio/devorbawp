<?php
/**
 * Language names in the admin language (Settings > Languages, "Add a language").
 */
use DeVorba\Admin\SettingsCatalog;
use DeVorba\Core\Languages;

function test_catalog_has_language_names_in_the_admin_language() {
	$catalog = array_column( SettingsCatalog::catalog()['languages'], null, 'code' );
	devorba_assert_eq( count( $catalog ), count( Languages::known() ), 'every known language is in the catalog' );
	devorba_assert_eq( $catalog['ru']['translated'] ?? null, 'Russian', 'untranslated admin: the English name' );

	$fake = static function ( $translation, $text, $context, $domain ) {
		return 'devorba' === $domain && 'language name' === $context && 'Russian' === $text ? 'Rusă' : $translation;
	};
	add_filter( 'gettext_with_context', $fake, 10, 4 );
	$catalog = array_column( SettingsCatalog::catalog()['languages'], null, 'code' );
	remove_filter( 'gettext_with_context', $fake, 10 );
	devorba_assert_eq( $catalog['ru']['translated'] ?? null, 'Rusă', 'the name in the admin language' );

	foreach ( Languages::known() as $code => $language ) {
		devorba_assert_eq( Languages::translated_name( (string) $code ), $language['name'], 'a translatable name for ' . $code );
	}
}

function test_ro_and_ru_catalogs_translate_language_names() {
	$cases = array(
		'ro_RO' => array( 'ru' => 'Rusă', 'en' => 'Engleză', 'de' => 'Germană' ),
		'ru_RU' => array( 'ro' => 'Румынский', 'en' => 'Английский', 'de' => 'Немецкий' ),
	);
	// Names written the same way in the language.
	$same = array(
		'ro_RO' => array( 'af', 'hi', 'ur', 'te', 'mr', 'sw' ),
		'ru_RU' => array(),
	);
	foreach ( $cases as $locale => $names ) {
		// The shipped catalog, under a test domain the plugin's names are routed to.
		$domain = 'devorba-test-names-' . $locale;
		load_textdomain( $domain, DEVORBA_PATH . 'languages/devorba-' . $locale . '.mo' );
		$route = static function ( $translation, $text, $context, $text_domain ) use ( $domain ) {
			return 'devorba' === $text_domain ? _x( $text, $context, $domain ) : $translation; // phpcs:ignore WordPress.WP.I18n
		};
		add_filter( 'gettext_with_context', $route, 10, 4 );
		try {
			foreach ( $names as $code => $name ) {
				devorba_assert_eq( Languages::translated_name( $code ), $name, $locale . ': ' . $code );
			}
			$missing = array();
			foreach ( Languages::known() as $code => $language ) {
				if ( Languages::translated_name( (string) $code ) === $language['name'] && ! in_array( $code, $same[ $locale ], true ) ) {
					$missing[] = $code;
				}
			}
			devorba_assert_eq( $missing, array(), $locale . ': every language name is translated' );
		} finally {
			remove_filter( 'gettext_with_context', $route, 10 );
			unload_textdomain( $domain );
		}
	}
}
