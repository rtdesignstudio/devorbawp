<?php
/**
 * The SEO plugin warning (Import\SeoPlugins): a non-blocking preflight check and a line of the
 * import report when an SEO plugin whose WPML integration fed it the site's languages is active.
 */

use DeVorba\Import\Checks;
use DeVorba\Import\SeoPlugins;
use DeVorba\Import\Verify;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';
require_once __DIR__ . '/lib-import.php';

/**
 * Run $fn with $plugins as the active plugins, then restore the option.
 */
function devorba_seo_with_plugins( array $plugins, callable $fn ) {
	$before = get_option( 'active_plugins', array() );
	update_option( 'active_plugins', $plugins );
	try {
		return $fn();
	} finally {
		update_option( 'active_plugins', $before );
	}
}

function test_no_seo_plugin_check_ok() {
	$check = devorba_seo_with_plugins(
		array(),
		static function () {
			return SeoPlugins::check();
		}
	);
	devorba_assert_eq( $check['id'], 'seo_plugins', 'id' );
	devorba_assert( $check['ok'], 'ok without an SEO plugin' );
	devorba_assert( ! $check['blocking'], 'never blocking' );
	devorba_assert_eq( $check['message'], 'No SEO plugin with a WPML integration is active.', 'the OK message' );
	devorba_assert_eq( $check['details'], array(), 'no names' );
}

function test_aioseo_active_warns_non_blocking() {
	$check = devorba_seo_with_plugins(
		array( 'all-in-one-seo-pack/all_in_one_seo_pack.php' ),
		static function () {
			return SeoPlugins::check();
		}
	);
	devorba_assert( ! $check['ok'], 'warns' );
	devorba_assert( ! $check['blocking'], 'does not block' );
	devorba_assert( false !== strpos( $check['message'], 'All in One SEO' ), 'names the plugin' );
	devorba_assert( false !== strpos( $check['message'], '/wp-sitemap.xml' ), 'points to the WordPress sitemap' );
	devorba_assert( false === strpos( $check['message'], '109' ), 'no pilot figures' );
	devorba_assert( false === strpos( $check['message'], 'received the site' ), 'does not assert what WPML fed the plugin' );
	devorba_assert( false !== strpos( $check['message'], 'may have relied on WPML' ), 'says it may have relied on WPML' );
	devorba_assert( false !== strpos( $check['message'], 'check its sitemap' ), 'one plugin: its sitemap' );
	devorba_assert( false !== strpos( $check['message'], 'hidden languages' ) && false !== strpos( $check['message'], 'only the WordPress sitemap leaves them out' ), 'says the SEO sitemap may list hidden languages' );
	devorba_assert_eq( $check['details'], array( 'All in One SEO' ), 'details are the names' );
	devorba_assert( ! Checks::has_blocking( array( $check ) ), 'has_blocking is false' );
}

function test_each_listed_plugin_detected() {
	foreach ( SeoPlugins::PLUGINS as $file => $name ) {
		$active = devorba_seo_with_plugins(
			array( 'hello/hello.php', $file ),
			static function () {
				return SeoPlugins::active();
			}
		);
		devorba_assert_eq( $active, array( $name ), 'detected: ' . $name );
	}
	devorba_assert_eq( count( SeoPlugins::PLUGINS ), 6, 'six plugins listed' );
	$two = devorba_seo_with_plugins(
		array( 'all-in-one-seo-pack/all_in_one_seo_pack.php', 'wp-seopress/seopress.php', 'wordpress-seo/wp-seo.php' ),
		static function () {
			return SeoPlugins::check();
		}
	);
	devorba_assert_eq( $two['details'], array( 'All in One SEO', 'SEOPress' ), 'two plugins, both named; Yoast SEO is supported' );
	devorba_assert( false !== strpos( $two['message'], 'All in One SEO, SEOPress' ), 'the message lists both' );
	devorba_assert( false !== strpos( $two['message'], 'check their sitemaps' ) && false === strpos( $two['message'], 'its sitemap' ), 'two plugins: their sitemaps' );
}

function test_supported_seo_plugins_need_no_check() {
	foreach ( array( 'wordpress-seo/wp-seo.php', 'seo-by-rank-math/rank-math.php' ) as $file ) {
		$check = devorba_seo_with_plugins(
			array( $file ),
			static function () {
				return SeoPlugins::check();
			}
		);
		devorba_assert( $check['ok'] && array() === $check['details'], 'no warning: ' . $file );
		devorba_assert( false !== strpos( $check['message'], 'is supported' ), 'says why' );
	}
}

function test_dry_run_includes_seo_check() {
	Seed::site( array( 'ro', 'en' ) );
	devorba_test_langs( array( 'ro', 'en' ) );
	$dry = devorba_seo_with_plugins(
		array( 'wp-seopress/seopress.php' ),
		static function () {
			return ( new \DeVorba\Cli\ImportCommand() )->run_dry_run();
		}
	);
	$found = null;
	foreach ( $dry['checks'] as $check ) {
		if ( 'seo_plugins' === $check['id'] ) {
			$found = $check;
		}
	}
	devorba_assert( null !== $found, 'the dry run lists the SEO check' );
	devorba_assert( ! $found['ok'] && ! $found['blocking'], 'a warning, not a block' );
}

function test_report_mentions_seo_plugin() {
	$report = array(
		'ok'       => true,
		'started'  => 1,
		'finished' => 2,
		'steps'    => array(),
		'log'      => array(),
	);
	$text   = devorba_seo_with_plugins(
		array( 'wp-seopress/seopress.php' ),
		static function () use ( $report ) {
			return Verify::text( $report );
		}
	);
	devorba_assert( false !== strpos( $text, 'SEOPress' ), 'the report names the plugin: ' . $text );
	devorba_assert( false !== strpos( $text, '/wp-sitemap.xml' ), 'and the sitemap to use' );
	$clean = devorba_seo_with_plugins(
		array(),
		static function () use ( $report ) {
			return Verify::text( $report );
		}
	);
	devorba_assert( false === strpos( $clean, 'wp-sitemap' ), 'no line without an SEO plugin' );
}
