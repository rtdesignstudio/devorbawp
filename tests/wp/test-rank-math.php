<?php
/**
 * Rank Math SEO (not installed here): its sitemaps and its settings, read again in the language of the page.
 */

use DeVorba\Integrations\Loader;
use DeVorba\Integrations\RankMath\Module;

if ( ! function_exists( 'rank_math' ) ) {
	function rank_math() {
		static $plugin = null;
		if ( null === $plugin ) {
			$plugin           = new \stdClass();
			$plugin->settings = new class() {
				public $resets = 0;
				public function reset() {
					++$this->resets;
				}
			};
		}
		return $plugin;
	}
}

function test_rank_math_loaded_only_when_active() {
	$n = Module::$inits;
	devorba_assert_eq( Loader::load( array( 'rankmath' => false ) ), array(), 'not loaded without Rank Math' );
	devorba_assert_eq( Module::$inits, $n, 'not initialised' );
	devorba_assert_eq( Loader::load( array( 'rankmath' => true ) ), array( 'rankmath' ), 'loaded with it' );
	devorba_assert_eq( Module::$inits, $n + 1, 'initialised' );
}

function test_rank_math_settings_read_again_in_the_language() {
	Module::init();
	$n = rank_math()->settings->resets;
	Module::read_settings_again();
	devorba_assert_eq( rank_math()->settings->resets, $n + 1, 'its settings are read again once the language is known' );
}

function test_rank_math_sitemap_lists_the_archives_of_every_language() {
	devorba_test_langs();
	register_post_type( 'rm_tour', array( 'public' => true, 'has_archive' => true, 'rewrite' => array( 'slug' => 'rm-tururi' ) ) );
	devorba_test_settings( array( 'post_types' => array( 'rm_tour' => 1 ) ) );
	devorba_test_post( array( 'post_type' => 'rm_tour' ), 'ro' );
	devorba_test_post( array( 'post_type' => 'rm_tour' ), 'en' );
	flush_rewrite_rules( false );
	Module::init();
	devorba_test_go( home_url_raw( '/' ) );
	set_query_var( 'sitemap', 'rm_tour' );
	apply_filters( 'rank_math/sitemap/exclude_post_type', false, 'rm_tour' );
	$xml = apply_filters( 'rank_math/sitemap/rm_tour_content', '' );
	devorba_assert_eq( preg_match_all( '#<loc>([^<]+)</loc>#', $xml, $m ), 1, 'one archive is added: en, not ru' );
	devorba_assert_eq( $m[1][0], devorba_translate_url( get_post_type_archive_link( 'rm_tour' ), 'en' ), 'its address' );
	apply_filters( 'rank_math/sitemap/exclude_post_type', true, 'rm_other' );
	devorba_assert_eq( apply_filters( 'rank_math/sitemap/rm_other_content', '' ), '', 'an excluded type gets nothing' );
	unregister_post_type( 'rm_tour' );
}

function test_rank_math_stored_sitemaps_emptied_after_a_change() {
	devorba_test_langs();
	Module::empty_old_sitemaps();
	$stamp = get_option( Module::STAMP );
	Module::empty_old_sitemaps();
	devorba_assert_eq( get_option( Module::STAMP ), $stamp, 'nothing changed' );
	devorba_test_langs( array( 'ro', 'en' ) );
	Module::empty_old_sitemaps();
	devorba_assert( get_option( Module::STAMP ) !== $stamp, 'another list of languages: emptied' );
	delete_option( Module::STAMP );
}
