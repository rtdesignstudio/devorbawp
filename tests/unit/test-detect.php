<?php
require_once __DIR__ . '/../../includes/autoload.php';

use DeVorba\Core\Router;

$c = array( 'ro', 'en', 'ru' );
devorba_assert_eq( Router::detect_from_path( '/en/despre/', $c, 'ro', false ), 'en', 'prefix detected' );
devorba_assert_eq( Router::detect_from_path( '/en', $c, 'ro', false ), 'en', 'bare prefix detected' );
devorba_assert_eq( Router::detect_from_path( '/despre/', $c, 'ro', false ), 'ro', 'no prefix = default' );
devorba_assert_eq( Router::detect_from_path( '/ro/despre/', $c, 'ro', false ), 'ro', 'default code as prefix still ro' );
devorba_assert_eq( Router::detect_from_path( '/english/', $c, 'ro', false ), 'ro', 'test_detect_ignores_non_language_segments: partial match is not a language' );
devorba_assert_eq( Router::detect_from_path( '/wp-json/wp/v2/posts', $c, 'ro', false ), 'ro', 'wp-json is not a language' );
devorba_assert_eq( Router::detect_from_path( '/EN/x', $c, 'ro', false ), 'ro', 'case-sensitive codes' );
devorba_assert_eq( Router::detect_from_path( '/subdir/en/x', $c, 'ro', false ), 'ro', 'path must already be relative to home path' );
devorba_assert_eq( Router::detect_from_path( 'en/x', $c, 'ro', false ), 'en', 'leading slash optional' );
devorba_assert_eq( Router::detect_from_path( '/en?x=1', $c, 'ro', false ), 'en', 'query string ignored' );
devorba_assert_eq( Router::detect_from_path( '', $c, 'ro', false ), 'ro', 'empty path = default' );
devorba_assert_eq( Router::detect_from_path( '/pt-br/x', array( 'ro', 'pt-br' ), 'ro', true ), 'pt-br', 'hyphenated code' );
