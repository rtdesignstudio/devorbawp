<?php
/**
 * Helpers for WordPress integration tests. Later tasks extend this file.
 */
require_once __DIR__ . '/../lib.php';

/**
 * Base URL without any DeVorba filters applied.
 */
function home_url_raw( string $path = '/' ): string {
	return rtrim( (string) get_option( 'home' ), '/' ) . '/' . ltrim( $path, '/' );
}

/**
 * Return the data from tests/fixtures/$file.
 *
 * @return mixed
 */
function devorba_fixture( string $file ) {
	return require __DIR__ . '/../fixtures/' . $file;
}

/**
 * Configure the active languages (first code is the default) through Settings::update().
 */
function devorba_test_langs( array $codes = array( 'ro', 'en', 'ru' ) ): void {
	$codes = array_values( $codes );
	\DeVorba\Core\Settings::update(
		array_merge(
			\DeVorba\Core\Settings::get(),
			array(
				'languages'        => $codes,
				'default_language' => $codes[0],
			)
		)
	);
	\DeVorba\Core\Context::reset();
}

/**
 * Insert a post and tag it with $lang (new translation group).
 * Tagging uses DeVorba\Core\Translations::set() once that class exists (Task 2);
 * a missing/renamed method then fails loudly.
 */
function devorba_test_post( array $args, string $lang ): int {
	$args = array_merge( array( 'post_status' => 'publish', 'post_type' => 'post', 'post_title' => 'Test' ), $args );
	$id   = wp_insert_post( $args, true );
	if ( is_wp_error( $id ) || ! $id ) {
		throw new \Exception( 'devorba_test_post: wp_insert_post failed: ' . ( is_wp_error( $id ) ? $id->get_error_message() : 'returned 0' ) );
	}
	if ( class_exists( '\\DeVorba\\Core\\Translations' ) ) {
		\DeVorba\Core\Translations::set( 'post_' . $args['post_type'], (int) $id, $lang );
	}
	return (int) $id;
}

/**
 * Simulate the request globals for $url and re-establish the language context,
 * without running the main WP query (use for REST/AJAX style requests).
 */
function devorba_test_request( string $url ): void {
	$parts = wp_parse_url( $url );
	$path  = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	\DeVorba\Core\AdjustIds::reset();
	$_SERVER['REQUEST_URI'] = $path;
	$_SERVER['QUERY_STRING'] = $parts['query'] ?? '';
	$_GET = array();
	if ( ! empty( $parts['query'] ) ) {
		parse_str( $parts['query'], $_GET );
	}
	\DeVorba\Core\Context::reset();
}

/**
 * Simulate a front-end request for $url and run the main WP query.
 */
function devorba_test_go( string $url ): void {
	devorba_test_request( $url );
	global $wp, $wp_query, $wp_the_query, $post;
	$post         = null;
	$wp_the_query = new WP_Query();
	$wp_query     = $wp_the_query;
	$wp->query_vars = array();
	$wp->matched_rule = $wp->matched_query = null;
	// A new request: the `wp` action has not fired yet (AdjustIds and the cart read it).
	unset( $GLOBALS['wp_actions']['wp'] );
	$wp->main();
}

/**
 * Reset request-scoped state (request globals, screen, current user, language context).
 */
function devorba_test_reset_request(): void {
	$_GET                   = array();
	$_POST                  = array();
	$_REQUEST               = array();
	$_SERVER['REQUEST_URI'] = '/';
	unset( $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_X_DEVORBA_LANG'] );
	unset( $GLOBALS['current_screen'] );
	wp_set_current_user( 0 );
	\DeVorba\Strings\Store::reset_state();
	\DeVorba\Strings\Sources::forget_request_cache();
	\DeVorba\Core\Context::reset();
	\DeVorba\Core\AdjustIds::reset();
	\DeVorba\Strings\Gettext::reset();
	\DeVorba\Config\Reader::reset_request();
}

/**
 * Snapshot the callbacks registered on DeVorba's own hooks (devorba/...).
 */
function devorba_test_snapshot_hooks(): array {
	global $wp_filter;
	$snap = array();
	foreach ( $wp_filter as $name => $hook ) {
		if ( 0 === strpos( (string) $name, 'devorba/' ) ) {
			$snap[ $name ] = clone $hook;
		}
	}
	return $snap;
}

/**
 * Restore DeVorba's hooks to a snapshot, so a test that forgets cleanup cannot leak into later tests.
 */
function devorba_test_restore_hooks( array $snap ): void {
	global $wp_filter;
	foreach ( array_keys( $wp_filter ) as $name ) {
		if ( 0 === strpos( (string) $name, 'devorba/' ) && ! isset( $snap[ $name ] ) ) {
			unset( $wp_filter[ $name ] );
		}
	}
	foreach ( $snap as $name => $hook ) {
		$wp_filter[ $name ] = clone $hook;
	}
}

/**
 * Merge $patch into the current settings (recursively) and save them through Settings::update().
 */
function devorba_test_settings( array $patch ): void {
	\DeVorba\Core\Settings::update( array_replace_recursive( \DeVorba\Core\Settings::get(), $patch ) );
}

/**
 * term_taxonomy_id of a term id.
 */
function devorba_test_tt( int $term_id, string $taxonomy ): int {
	$term = get_term( $term_id, $taxonomy );
	return $term instanceof \WP_Term ? (int) $term->term_taxonomy_id : 0;
}

/**
 * Term by term_taxonomy_id, whatever its language.
 */
function devorba_test_term_by_tt( int $tt_id ): ?\WP_Term {
	$terms = get_terms( array( 'term_taxonomy_id' => $tt_id, 'hide_empty' => false, 'devorba_lang' => 'all' ) );
	return is_array( $terms ) && $terms ? $terms[0] : null;
}

/**
 * Run PHP code with `wp eval` in a fresh WordPress process and return its output.
 * $boot: settings (merged over the stored option) and consts (defined before boot);
 * $url: request URL (sets REQUEST_URI). Uncommitted test data is not visible there.
 */
function devorba_test_subprocess( string $code, array $boot = array(), string $url = '' ): string {
	$cmd = 'DEVORBA_TEST_BOOT=' . escapeshellarg( (string) wp_json_encode( $boot ) )
		. ' wp --path=' . escapeshellarg( rtrim( ABSPATH, '/' ) )
		. ' --require=' . escapeshellarg( __DIR__ . '/subprocess-boot.php' )
		. ( '' !== $url ? ' --url=' . escapeshellarg( $url ) : '' )
		. ' eval ' . escapeshellarg( $code ) . ' 2>&1';
	$out = array();
	exec( $cmd, $out );
	return implode( "\n", $out );
}

/**
 * Switcher fixtures: a page in ro with its en translation (ru missing), languages ro, en, ru.
 */
function devorba_switcher_fixture(): array {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'despre', 'post_title' => 'Despre' ), 'ro' );
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'about', 'post_title' => 'About' ), 'en' );
	\DeVorba\Core\Translations::set( 'post_page', $en, 'en', (int) \DeVorba\Core\Translations::row( 'post_page', $ro )['group_id'], 'ro' );
	return array( 'ro' => $ro, 'en' => $en );
}

function devorba_switcher_by_code( array $items ): array {
	$out = array();
	foreach ( $items as $item ) {
		$out[ $item['code'] ] = $item;
	}
	return $out;
}

/**
 * Turn the WooCommerce integration on (off by default since 0.8.0). bin/test.sh turns it on in the
 * test database before the run, so the site boots with the module loaded; tests call this when
 * they need it on again after changing the settings.
 */
function devorba_test_enable_woo(): void {
	\DeVorba\Integrations\Woocommerce\Toggle::set( true );
}

/**
 * Mark these WPML string domains as present on the site for the import (made-up fixture
 * domains standing for installed plugins and themes). The runner removes the filter after
 * each test.
 */
function devorba_test_present_domains( array $domains ): void {
	add_filter(
		'devorba/import/present_string_domains',
		static function ( array $present ) use ( $domains ): array {
			return $present + array_fill_keys( $domains, true );
		}
	);
}
