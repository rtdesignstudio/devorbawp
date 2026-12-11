<?php
use DeVorba\Core\Languages;
use DeVorba\Core\Switcher;

function test_every_known_language_has_a_flag_file() {
	foreach ( Languages::known() as $code => $language ) {
		devorba_assert( ! empty( $language['country'] ), $code . ' has a country' );
		devorba_assert( 1 === preg_match( '/^[a-z]{2}(-[a-z]{2,3})?$/', (string) $language['country'] ), $code . ' country is a lower-case flag code' );
		devorba_assert( is_readable( DEVORBA_PATH . 'assets/flags/' . $language['country'] . '.svg' ), $code . ' flag file ' . $language['country'] . '.svg exists' );
	}
}

function test_flag_url_maps_language_to_country() {
	devorba_assert_eq( substr( Switcher::flag_url( 'en' ), -13 ), '/flags/gb.svg', 'en uses the gb flag' );
	devorba_assert_eq( substr( Switcher::flag_url( 'pt-br' ), -13 ), '/flags/br.svg', 'pt-br uses the br flag' );
	devorba_assert_eq( Switcher::flag_url( 'xx' ), '', 'an unknown language has no flag' );
	devorba_assert_eq( Switcher::flag_url( '../x' ), '', 'a malformed code has no flag' );
}

function test_flag_filter_still_wins() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_go( home_url_raw( '/' ) );
	$replace = function ( $items ) {
		foreach ( $items as $i => $item ) {
			$items[ $i ]['flag_url'] = 'https://cdn.example.test/' . $item['code'] . '.png';
		}
		return $items;
	};
	add_filter( 'devorba/switcher_items', $replace );
	$by = array_column( devorba_get_switcher_items(), null, 'code' );
	remove_filter( 'devorba/switcher_items', $replace );
	devorba_assert_eq( $by['en']['flag_url'], 'https://cdn.example.test/en.png', 'the filter replaces the flag URL' );
}

function test_flags_are_plain_svg_and_licensed() {
	devorba_assert( is_readable( DEVORBA_PATH . 'assets/flags/LICENSE' ), 'flag-icons license shipped' );
	foreach ( glob( DEVORBA_PATH . 'assets/flags/*.svg' ) as $file ) {
		$svg = (string) file_get_contents( $file );
		devorba_assert( false === stripos( $svg, '<script' ) && false === stripos( $svg, ' onload' ), basename( $file ) . ' has no script' );
	}
}
