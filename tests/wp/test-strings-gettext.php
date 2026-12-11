<?php
use DeVorba\Strings\Gettext;
use DeVorba\Strings\Store;

function devorba_gt_add( string $domain, string $text, string $lang, string $value, string $context = '' ): void {
	$id = Store::register( $domain, md5( $text ), $text, $context );
	Store::set_translation( $id, $lang, $value );
}

function devorba_gt_front( string $path = '/en/' ): void {
	Gettext::reset();
	devorba_test_request( $path );
}

function test_gettext_translated_on_front() {
	devorba_test_langs();
	devorba_gt_add( 'my-theme', 'Read more', 'en', 'Read more EN' );
	devorba_gt_add( 'my-theme', 'Read more', 'ru', 'Podrobnee' );
	devorba_gt_front( '/en/' );
	devorba_assert_eq( __( 'Read more', 'my-theme' ), 'Read more EN', 'translated in the request language' );
	devorba_assert_eq( __( 'Unknown text', 'my-theme' ), 'Unknown text', 'untranslated text unchanged' );
	devorba_assert_eq( esc_html__( 'Read more', 'my-theme' ), 'Read more EN', 'esc_html__ goes through the filter' );
	// Switching the language inside the request uses that language's map.
	devorba_switch_language( 'ru' );
	devorba_assert_eq( __( 'Read more', 'my-theme' ), 'Podrobnee', 'switched language uses its own map' );
	devorba_switch_language( null );
	devorba_assert_eq( __( 'Read more', 'my-theme' ), 'Read more EN', 'language restored' );
}

function test_same_text_different_domain_and_context() {
	devorba_test_langs();
	devorba_gt_add( 'a', 'Post', 'en', 'A-post' );
	devorba_gt_add( 'b', 'Post', 'en', 'B-post' );
	devorba_gt_add( 'a', 'Post', 'en', 'A-verb', 'verb' );
	devorba_gt_front();
	devorba_assert_eq( __( 'Post', 'a' ), 'A-post', 'domain a' );
	devorba_assert_eq( __( 'Post', 'b' ), 'B-post', 'domain b' );
	devorba_assert_eq( _x( 'Post', 'verb', 'a' ), 'A-verb', 'context verb' );
	devorba_assert_eq( _x( 'Post', 'noun', 'a' ), 'Post', 'other context untouched' );
	devorba_assert_eq( __( 'Post', 'c' ), 'Post', 'other domain untouched' );
}

function test_ngettext_plural() {
	devorba_test_langs();
	devorba_gt_add( 'd', '%d comment', 'en', '%d komment' );
	devorba_gt_add( 'd', '%d comments', 'en', '%d komments' );
	devorba_gt_add( 'd', '%d item', 'en', 'ITEM-CTX', 'ctx' );
	devorba_gt_front();
	devorba_assert_eq( _n( '%d comment', '%d comments', 1, 'd' ), '%d komment', 'singular for 1' );
	devorba_assert_eq( _n( '%d comment', '%d comments', 5, 'd' ), '%d komments', 'plural for 5' );
	devorba_assert_eq( _n( '%d comment', '%d comments', 0, 'd' ), '%d komments', 'plural for 0' );
	devorba_assert_eq( _nx( '%d item', '%d items', 1, 'ctx', 'd' ), 'ITEM-CTX', 'ngettext with context' );
}

function test_mo_translation_overridden() {
	devorba_test_langs();
	devorba_gt_add( 'd', 'Hello', 'en', 'DB hello' );
	$mo = static function ( $t, $text, $domain ) {
		return 'd' === $domain && 'Hello' === $text ? 'MO hello' : $t;
	};
	add_filter( 'gettext', $mo, 10, 3 );
	devorba_gt_front();
	devorba_assert_eq( __( 'Hello', 'd' ), 'DB hello', 'database translation beats the .mo' );
	devorba_assert_eq( __( 'Nope', 'd' ), 'Nope', 'other strings keep the .mo result' );
	remove_filter( 'gettext', $mo, 10 );
}

function test_gettext_not_applied_in_admin() {
	devorba_test_langs();
	devorba_gt_add( 'd', 'Hello', 'en', 'DB hello' );
	devorba_gt_add( 'd', 'Hello', 'ro', 'DB salut' );
	devorba_test_request( '/en/' );
	set_current_screen( 'dashboard' );
	Gettext::reset();
	\DeVorba\Core\Context::reset();
	devorba_assert_eq( __( 'Hello', 'd' ), 'Hello', 'admin screen keeps the original' );
	unset( $GLOBALS['current_screen'] );
	// CLI: no request URI.
	$_SERVER['REQUEST_URI'] = '';
	Gettext::reset();
	\DeVorba\Core\Context::reset();
	devorba_assert_eq( __( 'Hello', 'd' ), 'Hello', 'CLI keeps the original' );
	// Front request in the same process works again.
	devorba_gt_front( '/en/' );
	devorba_assert_eq( __( 'Hello', 'd' ), 'DB hello', 'front request translated' );
}

function test_gettext_rest_origin() {
	devorba_test_langs();
	devorba_gt_add( 'd', 'Hello', 'en', 'DB hello' );
	Gettext::reset();
	$_SERVER['HTTP_REFERER'] = home_url_raw( '/en/some-page/' );
	devorba_test_request( '/?rest_route=/wp/v2/posts&lang=en' );
	devorba_assert_eq( __( 'Hello', 'd' ), 'DB hello', 'REST request from a front page is translated' );
	Gettext::reset();
	$_SERVER['HTTP_REFERER'] = admin_url( 'post.php' );
	devorba_test_request( '/?rest_route=/wp/v2/posts&lang=en' );
	devorba_assert_eq( __( 'Hello', 'd' ), 'Hello', 'REST request from an admin screen is not translated' );
}

function test_no_queries_per_string() {
	global $wpdb;
	devorba_test_langs();
	devorba_gt_add( 'd', 'Hello', 'en', 'DB hello' );
	wp_cache_flush();
	devorba_gt_front();
	$before = $wpdb->num_queries;
	__( 'Hello', 'd' );
	$first = $wpdb->num_queries - $before;
	devorba_assert( $first <= 2, 'first call loads the map with at most 2 queries (map + option), got ' . $first );
	$before = $wpdb->num_queries;
	for ( $i = 0; $i < 100; $i++ ) {
		__( 'Hello', 'd' );
		__( 'Other ' . $i, 'd' );
	}
	devorba_assert_eq( $wpdb->num_queries - $before, 0, '200 calls run 0 queries' );
	// A language without translations: filters are removed, still no queries.
	devorba_gt_front( '/ru/' );
	$before = $wpdb->num_queries;
	for ( $i = 0; $i < 100; $i++ ) {
		__( 'Hello', 'd' );
	}
	devorba_assert( $wpdb->num_queries - $before <= 1, 'empty map costs at most one query for the whole request' );
	devorba_assert( ! has_filter( 'gettext', array( Gettext::class, 'gettext' ) ), 'filters removed when the map is empty' );
	devorba_switch_language( 'en' );
	devorba_assert_eq( __( 'Hello', 'd' ), 'DB hello', 'switch re-enables the filters' );
	devorba_switch_language( null );
}

function test_autoregister_only_selected_domains_when_enabled() {
	devorba_test_langs();
	// Disabled by default.
	devorba_gt_front();
	__( 'Off text', 'wanted' );
	Gettext::flush();
	devorba_assert_eq( Store::find( 'wanted', md5( 'Off text' ) ), null, 'nothing registered while disabled' );

	devorba_test_settings( array( 'strings_autoregister' => 1, 'strings_autoregister_domains' => array( 'wanted' ) ) );
	devorba_gt_front();
	__( 'Seen once', 'wanted' );
	__( 'Seen once', 'wanted' );
	_x( 'Seen once', 'ctx', 'wanted' );
	_n( 'One apple', '%d apples', 2, 'wanted' );
	__( 'Other domain', 'unwanted' );
	__( '', 'wanted' );
	Gettext::flush();
	$row = Store::find( 'wanted', md5( 'Seen once' ) );
	devorba_assert_eq( $row['value'] ?? null, 'Seen once', 'selected domain registered with the original text' );
	devorba_assert( null !== Store::find( 'wanted', md5( 'Seen once' ), 'ctx' ), 'context variant registered separately' );
	devorba_assert( null !== Store::find( 'wanted', md5( 'One apple' ) ) && null !== Store::find( 'wanted', md5( '%d apples' ) ), 'both plural forms registered' );
	devorba_assert_eq( Store::find( 'unwanted', md5( 'Other domain' ) ), null, 'other domains ignored' );
	devorba_assert_eq( Store::find( 'wanted', md5( '' ) ), null, 'empty text never registered' );
	devorba_assert_eq( $row['lang'], 'ro', 'source language is the default language' );
}

function test_autoregister_cap_and_batches() {
	global $wpdb;
	devorba_test_langs();
	devorba_test_settings( array( 'strings_autoregister' => 1, 'strings_autoregister_domains' => array( 'wanted' ) ) );
	devorba_gt_front();
	for ( $i = 0; $i < 520; $i++ ) {
		__( 'Bulk ' . $i, 'wanted' );
	}
	$before = $wpdb->num_queries;
	Gettext::flush();
	devorba_assert( $wpdb->num_queries - $before <= 12, 'batched writes, not one query per string' );
	devorba_assert( null !== Store::find( 'wanted', md5( 'Bulk 499' ) ), 'string 500 registered' );
	devorba_assert_eq( Store::find( 'wanted', md5( 'Bulk 500' ) ), null, 'capped at 500 per request' );
	devorba_assert_eq( Store::register_many( array( array( 'domain' => 'wanted', 'context' => '', 'name' => md5( 'Bulk 1' ), 'value' => 'Bulk 1' ) ) ), 0, 'register_many leaves existing strings alone' );
}

function test_settings_strings_autoregister_sanitized() {
	$s = \DeVorba\Core\Settings::sanitize( array( 'strings_autoregister' => '1', 'strings_autoregister_domains' => array( 'my-theme', 'My_Plugin', 'bad domain!', '', 'my-theme', array() ) ) );
	devorba_assert_eq( $s['strings_autoregister'], 1, 'flag kept' );
	devorba_assert_eq( $s['strings_autoregister_domains'], array( 'my-theme', 'My_Plugin', 'baddomain' ), 'domains sanitized and unique' );
	$d = \DeVorba\Core\Settings::sanitize( array() );
	devorba_assert_eq( array( $d['strings_autoregister'], $d['strings_autoregister_domains'] ), array( 0, array() ), 'defaults off' );
}

function test_gettext_not_applied_in_cli_with_request_uri() {
	devorba_test_langs();
	devorba_gt_add( 'd', 'Hello', 'en', 'DB hello' );
	remove_filter( 'devorba/gettext_in_cli', '__return_true' );
	devorba_gt_front( '/en/' ); // REQUEST_URI is set, as with wp --url.
	devorba_assert_eq( __( 'Hello', 'd' ), 'Hello', 'WP-CLI with a REQUEST_URI is not translated' );
	devorba_test_settings( array( 'strings_autoregister' => 1, 'strings_autoregister_domains' => array( 'd' ) ) );
	devorba_gt_front( '/en/' );
	__( 'Cli text', 'd' );
	Gettext::flush();
	devorba_assert_eq( Store::find( 'd', md5( 'Cli text' ) ), null, 'WP-CLI never auto-registers' );
	add_filter( 'devorba/gettext_in_cli', '__return_true' );
}

function test_gettext_ajax_and_editor_origin() {
	devorba_test_langs();
	devorba_gt_add( 'd', 'Hello', 'en', 'DB hello' );
	add_filter( 'wp_doing_ajax', '__return_true' );
	Gettext::reset();
	$_SERVER['HTTP_REFERER'] = home_url_raw( '/en/some-page/' );
	devorba_test_request( '/wp-admin/admin-ajax.php' );
	devorba_assert_eq( __( 'Hello', 'd' ), 'DB hello', 'admin-ajax from a front page is translated' );
	Gettext::reset();
	$_SERVER['HTTP_REFERER'] = admin_url( 'post.php?post=1' );
	devorba_test_request( '/wp-admin/admin-ajax.php?lang=en' );
	devorba_assert_eq( __( 'Hello', 'd' ), 'Hello', 'admin-ajax from an admin screen is not translated' );
	Gettext::reset();
	$_SERVER['HTTP_REFERER'] = preg_replace( '#^https?:#', 'http:', admin_url( 'post.php' ) );
	devorba_test_request( '/wp-admin/admin-ajax.php?lang=en' );
	devorba_assert_eq( __( 'Hello', 'd' ), 'Hello', 'admin referer match ignores the scheme' );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	Gettext::reset();
	$_SERVER['HTTP_REFERER'] = home_url_raw( '/en/' );
	$_REQUEST['_locale']     = 'user';
	devorba_test_request( '/?rest_route=/wp/v2/posts&lang=en&_locale=user' );
	devorba_assert_eq( __( 'Hello', 'd' ), 'Hello', 'REST with _locale=user (block editor) is not translated' );
	unset( $_REQUEST['_locale'] );
}

function test_autoregister_second_request_writes_nothing() {
	devorba_test_langs();
	devorba_test_settings( array( 'strings_autoregister' => 1, 'strings_autoregister_domains' => array( 'wanted' ) ) );
	$writes = 0;
	$spy    = static function ( $q ) use ( &$writes ) {
		if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $q ) ) {
			$writes++;
		}
		return $q;
	};
	devorba_gt_front();
	__( 'Persisted', 'wanted' );
	Gettext::flush();
	devorba_assert( null !== Store::find( 'wanted', md5( 'Persisted' ) ), 'first request registers the string' );
	devorba_gt_front(); // Next request: the same untranslated string.
	add_filter( 'query', $spy );
	__( 'Persisted', 'wanted' );
	Gettext::flush();
	remove_filter( 'query', $spy );
	devorba_assert_eq( $writes, 0, 'second request with the same strings issues 0 write queries' );
}

function test_gettext_flush_runs_before_store_final_bump() {
	$prio = has_action( 'shutdown', array( Gettext::class, 'flush' ) );
	devorba_assert( false !== $prio && $prio < 0, 'Gettext::flush runs before Store::flush_pending (priority 0)' );
}

function test_gettext_all_language_removes_filters() {
	devorba_test_langs();
	$user = wp_insert_user( array( 'user_login' => 'gt_admin', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	update_user_meta( $user, 'devorba_admin_lang', 'all' );
	wp_set_current_user( $user );
	set_current_screen( 'dashboard' );
	\DeVorba\Core\Context::reset();
	devorba_assert( ! has_filter( 'gettext', array( Gettext::class, 'gettext' ) ), 'filters removed when the language is "all"' );
	unset( $GLOBALS['current_screen'] );
}
