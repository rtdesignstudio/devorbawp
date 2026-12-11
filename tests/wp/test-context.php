<?php
use DeVorba\Core\Context;
use DeVorba\Core\Translations;

function devorba_test_admin_user( string $lang ): int {
	$id = wp_insert_user( array( 'user_login' => 'ctx' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	update_user_meta( $id, 'devorba_admin_lang', $lang );
	wp_set_current_user( $id );
	set_current_screen( 'dashboard' );
	return (int) $id;
}

function test_switch_and_restore() {
	devorba_test_langs();
	devorba_switch_language( 'ru' );
	devorba_assert_eq( devorba_current_language(), 'ru', 'switched' );
	devorba_switch_language( 'en' );
	devorba_assert_eq( devorba_current_language(), 'en', 'nested switch' );
	devorba_switch_language( null );
	devorba_assert_eq( devorba_current_language(), 'ru', 'restored one level' );
	devorba_switch_language( null );
	devorba_assert_eq( devorba_current_language(), 'ro', 'restored' );
	devorba_switch_language( null );
	devorba_assert_eq( devorba_current_language(), 'ro', 'extra restore is a no-op' );
	devorba_switch_language( 'xx' );
	devorba_assert_eq( devorba_current_language(), 'ro', 'unknown language ignored' );
	devorba_switch_language( null );
}

function test_front_end_detects_from_path() {
	devorba_test_langs();
	devorba_test_go( home_url_raw( '/en/about/' ) );
	devorba_assert_eq( devorba_current_language(), 'en', 'prefix gives en' );
	devorba_test_go( home_url_raw( '/about/' ) );
	devorba_assert_eq( devorba_current_language(), 'ro', 'no prefix gives default' );
	devorba_test_go( home_url_raw( '/xx/about/' ) );
	devorba_assert_eq( devorba_current_language(), 'ro', 'inactive code gives default' );
}

function test_path_is_relative_to_home_subdirectory() {
	devorba_test_langs();
	update_option( 'home', 'http://example.test/sub' );
	devorba_test_go( 'http://example.test/sub/en/about/' );
	devorba_assert_eq( devorba_current_language(), 'en', 'prefix after home path' );
	devorba_test_go( 'http://example.test/sub/about/' );
	devorba_assert_eq( devorba_current_language(), 'ro', 'no prefix after home path' );
	devorba_test_go( 'http://example.test/en/about/' );
	devorba_assert_eq( devorba_current_language(), 'ro', 'segment outside home path is not a language' );
	devorba_test_go( 'http://example.test/suben/x/' );
	devorba_assert_eq( devorba_current_language(), 'ro', 'home path matches on segment boundary only' );
}

function test_rest_lang_param() {
	devorba_test_langs();
	devorba_test_request( home_url_raw( '/wp-json/wp/v2/posts?lang=en' ) );
	devorba_assert_eq( devorba_current_language(), 'en', 'rest ?lang=en' );
	devorba_test_request( home_url_raw( '/wp-json/wp/v2/posts?lang=xx' ) );
	devorba_assert_eq( devorba_current_language(), 'ro', 'rest ?lang=xx falls back to default' );
	devorba_test_request( home_url_raw( '/en/wp-json/wp/v2/posts' ) );
	devorba_assert_eq( devorba_current_language(), 'en', 'rest without param uses path detection' );
	devorba_test_request( home_url_raw( '/wp-json/wp/v2/posts' ) );
	devorba_assert_eq( devorba_current_language(), 'ro', 'rest without anything is default' );
	devorba_test_request( home_url_raw( '/?rest_route=/wp/v2/posts&lang=ru' ) );
	devorba_assert_eq( devorba_current_language(), 'ru', 'plain-permalink rest route honours lang' );
}

function test_ajax_lang_param() {
	devorba_test_langs();
	add_filter( 'wp_doing_ajax', '__return_true' );
	devorba_test_request( home_url_raw( '/wp-admin/admin-ajax.php?action=x&lang=ru' ) );
	devorba_assert_eq( devorba_current_language(), 'ru', 'ajax lang=ru' );
	devorba_test_request( home_url_raw( '/wp-admin/admin-ajax.php?action=x&lang=xx' ) );
	devorba_assert_eq( devorba_current_language(), 'ro', 'ajax invalid lang = default' );
	remove_filter( 'wp_doing_ajax', '__return_true' );
}

function test_admin_language_from_user_meta() {
	devorba_test_langs();
	devorba_test_admin_user( 'en' );
	Context::reset();
	devorba_assert_eq( devorba_current_language(), 'en', 'admin language from user meta' );
	update_user_meta( get_current_user_id(), 'devorba_admin_lang', 'all' );
	Context::reset();
	devorba_assert_eq( devorba_current_language(), 'all', 'admin language all' );
	update_user_meta( get_current_user_id(), 'devorba_admin_lang', 'xx' );
	Context::reset();
	devorba_assert_eq( devorba_current_language(), 'ro', 'invalid admin language = default' );
	delete_user_meta( get_current_user_id(), 'devorba_admin_lang' );
	Context::reset();
	devorba_assert_eq( devorba_current_language(), 'ro', 'no meta = default' );
}

function test_new_post_gets_current_admin_language() {
	devorba_test_langs();
	devorba_test_admin_user( 'en' );
	Context::reset();
	$id = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'x' ) );
	devorba_assert_eq( devorba_get_element_language( $id, 'post_post' ), 'en', 'new post gets admin language' );
	update_user_meta( get_current_user_id(), 'devorba_admin_lang', 'all' );
	Context::reset();
	$id = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'y' ) );
	devorba_assert_eq( devorba_get_element_language( $id, 'post_post' ), 'ro', 'admin language all falls back to default' );
	devorba_switch_language( 'ru' );
	$id = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'z' ) );
	devorba_switch_language( null );
	devorba_assert_eq( devorba_get_element_language( $id, 'post_post' ), 'ru', 'switch_language drives new element language' );
}

function test_current_language_filter_and_ready_action() {
	devorba_test_langs();
	$seen = array();
	$cb   = function ( $lang ) use ( &$seen ) {
		$seen[] = $lang;
	};
	add_action( 'devorba/language_ready', $cb );
	devorba_test_go( home_url_raw( '/en/' ) );
	remove_action( 'devorba/language_ready', $cb );
	devorba_assert_eq( $seen, array( 'en' ), 'language_ready fires with the established language' );
	$f = function () {
		return 'ru';
	};
	add_filter( 'devorba/current_language', $f );
	try {
		devorba_assert_eq( devorba_current_language(), 'ru', 'devorba/current_language filter' );
	} finally {
		remove_filter( 'devorba/current_language', $f );
	}
	$bad = function () {
		return 'zz';
	};
	add_filter( 'devorba/current_language', $bad );
	try {
		devorba_assert_eq( devorba_current_language(), 'ro', 'invalid filtered language falls back to default' );
	} finally {
		remove_filter( 'devorba/current_language', $bad );
	}
}

function test_rest_and_ajax_follow_the_issuing_page() {
	devorba_test_langs();
	$user = devorba_test_admin_user( 'ru' );
	unset( $GLOBALS['current_screen'] );
	$en_post = devorba_test_post( array(), 'en' );
	$admin   = rtrim( (string) get_option( 'siteurl' ), '/' ) . '/wp-admin/';
	$rest    = home_url_raw( '/wp-json/wp/v2/categories' );
	try {
		$_SERVER['HTTP_REFERER'] = home_url_raw( '/en/despre/' );
		devorba_test_request( $rest );
		devorba_assert_eq( devorba_current_language(), 'en', 'REST from a front-end en page is en' );

		$_SERVER['HTTP_REFERER'] = home_url_raw( '/despre/' );
		devorba_test_request( $rest );
		devorba_assert_eq( devorba_current_language(), 'ro', 'REST from a default-language page is the default' );

		$_SERVER['HTTP_REFERER'] = $admin . 'post.php?post=' . $en_post . '&action=edit';
		devorba_test_request( $rest );
		devorba_assert_eq( devorba_current_language(), 'en', 'REST from post.php is the edited post language' );

		$_SERVER['HTTP_REFERER'] = $admin . 'post-new.php?post_type=page&lang=en';
		devorba_test_request( $rest );
		devorba_assert_eq( devorba_current_language(), 'en', 'REST from post-new.php?lang= is that language' );

		$_SERVER['HTTP_REFERER'] = $admin . 'edit-tags.php?taxonomy=category';
		devorba_test_request( $rest );
		devorba_assert_eq( devorba_current_language(), 'ru', 'REST from another admin screen is the working language' );

		$_SERVER['HTTP_REFERER'] = home_url_raw( '/en/despre/' );
		devorba_test_request( $rest . '?lang=ru' );
		devorba_assert_eq( devorba_current_language(), 'ru', 'the lang parameter wins over the referer' );
		devorba_test_request( home_url_raw( '/ru/wp-json/wp/v2/categories' ) );
		devorba_assert_eq( devorba_current_language(), 'ru', 'a path prefix wins over the referer' );

		$_SERVER['HTTP_X_DEVORBA_LANG'] = 'ru';
		devorba_test_request( $rest );
		devorba_assert_eq( devorba_current_language(), 'ru', 'the block editor header wins over the referer' );
		unset( $_SERVER['HTTP_X_DEVORBA_LANG'] );

		$_SERVER['HTTP_REFERER'] = 'http://elsewhere.invalid/en/x/';
		devorba_test_request( $rest );
		devorba_assert_eq( devorba_current_language(), 'ro', 'a referer from another site is ignored' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$_SERVER['HTTP_REFERER'] = home_url_raw( '/ru/' );
		devorba_test_request( $admin . 'admin-ajax.php?action=x' );
		devorba_assert_eq( devorba_current_language(), 'ru', 'front-end AJAX follows the page language' );
		$_SERVER['HTTP_REFERER'] = $admin . 'edit-tags.php?taxonomy=category';
		devorba_test_request( $admin . 'admin-ajax.php' );
		$_POST = array( 'action' => 'add-tag' );
		\DeVorba\Core\Context::reset();
		devorba_assert_eq( devorba_current_language(), 'ru', 'admin AJAX (Add category) uses the working language' );
		$term = wp_insert_term( 'Ajax-cat', 'category' );
		devorba_assert_eq( devorba_get_element_language( devorba_test_tt( (int) $term['term_id'], 'category' ), 'tax_category' ), 'ru', 'a term added via AJAX gets the working language' );
		$_POST = array( 'action' => 'inline-save', 'post_ID' => (string) $en_post );
		\DeVorba\Core\Context::reset();
		devorba_assert_eq( devorba_current_language(), 'en', 'Quick Edit save uses the edited post language' );
	} finally {
		remove_filter( 'wp_doing_ajax', '__return_true' );
		unset( $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_X_DEVORBA_LANG'] );
		$_POST = array();
	}
	unset( $user );
}

function test_block_editor_sends_the_edited_language() {
	devorba_test_langs();
	devorba_test_admin_user( 'ro' );
	$en_post = devorba_test_post( array(), 'en' );
	$before  = $GLOBALS['pagenow'] ?? null;
	$GLOBALS['pagenow'] = 'post.php';
	$_GET = array( 'post' => (string) $en_post, 'action' => 'edit' );
	\DeVorba\Core\Context::reset();
	try {
		\DeVorba\Admin\Admin::enqueue_editor_lang();
		devorba_assert( wp_script_is( 'devorba-editor-lang', 'enqueued' ), 'editor language middleware enqueued' );
		$inline = (string) implode( '', (array) wp_scripts()->get_data( 'devorba-editor-lang', 'before' ) );
		devorba_assert( false !== strpos( $inline, '"lang":"en"' ), 'middleware carries the edited post language' );
		devorba_assert( false !== strpos( $inline, 'X-DeVorba-Lang' ), 'middleware uses the DeVorba header' );
		devorba_assert( file_exists( DEVORBA_PATH . 'assets/editor-lang.js' ), 'middleware script ships' );
	} finally {
		$GLOBALS['pagenow'] = $before;
		wp_dequeue_script( 'devorba-editor-lang' );
		wp_deregister_script( 'devorba-editor-lang' );
	}
}
