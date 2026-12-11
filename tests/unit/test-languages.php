<?php
require_once __DIR__ . '/../../includes/autoload.php';

$known = \DeVorba\Core\Languages::known();
devorba_assert( count( $known ) >= 60, 'at least 60 languages' );
foreach ( array( 'ro', 'en', 'ru', 'uk', 'fr', 'de', 'it', 'es', 'pt-br', 'pl', 'tr', 'zh-hans' ) as $code ) {
	devorba_assert( isset( $known[ $code ] ), "known language {$code}" );
}
devorba_assert_eq( $known['ro']['native'], 'Română', 'ro native name' );
devorba_assert_eq( $known['en']['native'], 'English', 'en native name' );
devorba_assert_eq( $known['ru']['native'], 'Русский', 'ru native name' );
devorba_assert_eq( array_keys( $known['ro'] ), array( 'code', 'name', 'native', 'locale', 'rtl', 'country' ), 'language array shape' );
devorba_assert_eq( $known['ar']['rtl'], true, 'ar is rtl' );
devorba_assert_eq( $known['en']['rtl'], false, 'en is not rtl' );
devorba_assert_eq( \DeVorba\Core\Languages::get( 'zz' ), null, 'unknown code returns null' );
devorba_assert_eq( \DeVorba\Core\Languages::get( 'ru' )['locale'], 'ru_RU', 'get returns the language' );
