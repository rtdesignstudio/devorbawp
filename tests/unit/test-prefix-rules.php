<?php
require_once __DIR__ . '/../../includes/autoload.php';

use DeVorba\Core\Router;

// prefix_rules: brief example.
$out = Router::prefix_rules(
	array( 'proiect/([^/]+)/?$' => 'index.php?proiect=$matches[1]' ),
	array( 'en', 'ru' ),
	array(
		'en' => array( 'proiect' => 'project' ),
		'ru' => array( 'proiect' => 'proekt' ),
	)
);
devorba_assert_eq( array_keys( $out ), array( '^(en|ru)/?$', '(en)/project/([^/]+)/?$', '(ru)/proekt/([^/]+)/?$', 'proiect/([^/]+)/?$' ), 'per-language translated rules first, original last' );
devorba_assert_eq( $out['(en)/project/([^/]+)/?$'], 'index.php?proiect=$matches[2]&devorba_lang=$matches[1]', 'matches shifted, lang appended' );
devorba_assert_eq( $out['^(en|ru)/?$'], 'index.php?devorba_lang=$matches[1]', 'language home rule' );
devorba_assert_eq( $out['proiect/([^/]+)/?$'], 'index.php?proiect=$matches[1]', 'original rule untouched' );

// Languages without a translated slug are grouped.
$out = Router::prefix_rules(
	array(
		'proiect/([^/]+)/?$' => 'index.php?proiect=$matches[1]',
		'(.?.+?)(?:/([0-9]+))?/?$' => 'index.php?pagename=$matches[1]&page=$matches[2]',
	),
	array( 'en', 'ru' ),
	array( 'en' => array( 'proiect' => 'project' ) )
);
devorba_assert_eq(
	array_keys( $out ),
	array( '^(en|ru)/?$', '(en)/project/([^/]+)/?$', '(ru)/proiect/([^/]+)/?$', '(en|ru)/(.?.+?)(?:/([0-9]+))?/?$', 'proiect/([^/]+)/?$', '(.?.+?)(?:/([0-9]+))?/?$' ),
	'untranslated languages grouped, prefixed rules keep order, originals after all prefixed'
);
devorba_assert_eq( $out['(en|ru)/(.?.+?)(?:/([0-9]+))?/?$'], 'index.php?pagename=$matches[2]&page=$matches[3]&devorba_lang=$matches[1]', 'every match index shifted' );

// Anchored rules (e.g. REST) keep the anchor in front of the language group.
$out = Router::prefix_rules( array( '^wp-json/(.*)?' => 'index.php?rest_route=/$matches[1]' ), array( 'en' ), array() );
devorba_assert_eq( $out['^(en)/wp-json/(.*)?'], 'index.php?rest_route=/$matches[2]&devorba_lang=$matches[1]', 'anchored rule prefixed after the anchor' );

// Slug must be a whole leading segment.
$out = Router::prefix_rules( array( 'proiecte/([^/]+)/?$' => 'index.php?x=$matches[1]', 'proiect/?$' => 'index.php?post_type=proiect' ), array( 'en' ), array( 'en' => array( 'proiect' => 'project' ) ) );
devorba_assert( isset( $out['(en)/proiecte/([^/]+)/?$'] ), 'partial segment not translated' );
devorba_assert_eq( $out['(en)/project/?$'], 'index.php?post_type=proiect&devorba_lang=$matches[1]', 'archive rule translated, query without matches gets lang' );

// Multi-segment slug keys (permalink front) and query without "?".
$out = Router::prefix_rules( array( 'blog/proiect/([^/]+)/?$' => 'index.php?proiect=$matches[1]' ), array( 'en' ), array( 'en' => array( 'blog/proiect' => 'blog/project' ) ) );
devorba_assert( isset( $out['(en)/blog/project/([^/]+)/?$'] ), 'multi-segment slug translated' );
$out = Router::prefix_rules( array( 'x/?$' => 'index.php' ), array( 'en' ), array() );
devorba_assert_eq( $out['(en)/x/?$'], 'index.php?devorba_lang=$matches[1]', 'query without ? gets ?devorba_lang' );

devorba_assert_eq( Router::prefix_rules( array( 'a/?$' => 'index.php?a=1' ), array(), array() ), array( 'a/?$' => 'index.php?a=1' ), 'no prefixed languages: rules unchanged' );

// localize_path.
$codes = array( 'ro', 'en', 'ru' );
$pref  = array( 'en', 'ru' );
$map   = array(
	'en' => array( 'proiect' => 'project' ),
	'ru' => array( 'proiect' => 'proekt' ),
);
devorba_assert_eq( Router::localize_path( '/despre/', 'en', $codes, $pref, $map ), '/en/despre/', 'adds prefix' );
devorba_assert_eq( Router::localize_path( '/en/despre/', 'ro', $codes, $pref, $map ), '/despre/', 'removes prefix for default' );
devorba_assert_eq( Router::localize_path( '/en/despre/', 'ru', $codes, $pref, $map ), '/ru/despre/', 'swaps prefix' );
devorba_assert_eq( Router::localize_path( '/proiect/x/', 'en', $codes, $pref, $map ), '/en/project/x/', 'translates slug' );
devorba_assert_eq( Router::localize_path( '/en/project/x/', 'ru', $codes, $pref, $map ), '/ru/proekt/x/', 'slug translated between languages' );
devorba_assert_eq( Router::localize_path( '/en/project/x/', 'ro', $codes, $pref, $map ), '/proiect/x/', 'slug back to original' );
devorba_assert_eq( Router::localize_path( '/en/project/', 'en', $codes, $pref, $map ), '/en/project/', 'idempotent' );
devorba_assert_eq( Router::localize_path( '/proiecte/', 'en', $codes, $pref, $map ), '/en/proiecte/', 'partial slug left alone' );
devorba_assert_eq( Router::localize_path( '', 'en', $codes, $pref, $map ), '/en', 'empty path' );
devorba_assert_eq( Router::localize_path( '/', 'en', $codes, $pref, $map ), '/en/', 'root' );
devorba_assert_eq( Router::localize_path( '/en/', 'ro', $codes, $pref, $map ), '/', 'language home to default home' );
devorba_assert_eq( Router::localize_path( '', 'ro', $codes, $pref, $map ), '', 'empty stays empty for default' );
devorba_assert_eq( Router::localize_path( '/ru', 'en', $codes, $pref, $map ), '/en', 'no trailing slash kept' );
devorba_assert_eq( Router::localize_path( '/despre/', 'ro', $codes, array( 'ro', 'en', 'ru' ), $map ), '/ro/despre/', 'prefix_default prefixes default' );

// neutral_path.
devorba_assert_eq( Router::neutral_path( '/en/project/x/', $codes, $map ), array( 'en', '/proiect/x/' ), 'neutral path: language and original slug' );
devorba_assert_eq( Router::neutral_path( '/despre/', $codes, $map ), array( null, '/despre/' ), 'neutral path without prefix' );

// is_rest_path.
devorba_assert( Router::is_rest_path( '/wp-json/wp/v2/posts', 'wp-json', $codes ), 'rest path' );
devorba_assert( Router::is_rest_path( '/en/wp-json/wp/v2/posts', 'wp-json', $codes ), 'rest path under language prefix' );
devorba_assert( Router::is_rest_path( '/en/wp-json', 'wp-json', $codes ), 'bare rest root under prefix' );
devorba_assert( ! Router::is_rest_path( '/xx/wp-json/wp/v2/posts', 'wp-json', $codes ), 'inactive code is not a prefix' );
devorba_assert( ! Router::is_rest_path( '/en/about/wp-json/', 'wp-json', $codes ), 'rest prefix must follow the language' );
devorba_assert( ! Router::is_rest_path( '/wp-jsonx/', 'wp-json', $codes ), 'segment boundary' );
devorba_assert( Router::is_rest_path( '/en/api/v1/x', 'api/v1', $codes ), 'multi-segment rest prefix' );

// Two-digit match indexes are shifted as whole numbers.
$out = Router::prefix_rules( array( 'a/(1)/(2)/(3)/(4)/(5)/(6)/(7)/(8)/(9)/(10)/?$' => 'index.php?i=$matches[9]&j=$matches[10]&k=$matches[1]' ), array( 'en' ), array() );
devorba_assert_eq( $out['(en)/a/(1)/(2)/(3)/(4)/(5)/(6)/(7)/(8)/(9)/(10)/?$'], 'index.php?i=$matches[10]&j=$matches[11]&k=$matches[2]&devorba_lang=$matches[1]', '$matches[9] and $matches[10] shifted to [10] and [11]' );
