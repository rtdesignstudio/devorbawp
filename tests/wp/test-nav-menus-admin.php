<?php
/**
 * A pilot migration: Appearance > Menus listed the pages of every language, with no hint that menus
 * are translated automatically.
 */
use DeVorba\Admin\NavMenus;

function devorba_navmenus_box( string $post_type ): string {
	require_once ABSPATH . 'wp-admin/includes/nav-menu.php';
	$object = apply_filters( 'nav_menu_meta_box_object', get_post_type_object( $post_type ) );
	ob_start();
	wp_nav_menu_item_post_type_meta_box( null, array( 'args' => $object ) );
	return (string) ob_get_clean();
}

function test_menu_boxes_list_the_admin_language_only() {
	global $pagenow;
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Zzm Despre' ), 'ro' );
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Zzm About' ), 'en' );
	devorba_test_post( array( 'post_title' => 'Zzm Articol' ), 'ro' );
	devorba_test_post( array( 'post_title' => 'Zzm Article' ), 'en' );
	$saved = $pagenow;
	$pagenow = 'nav-menus.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	set_current_screen( 'nav-menus' );
	try {
		devorba_admin_user( 'administrator', 'en' );
		\DeVorba\Core\Context::reset();
		$pages = devorba_navmenus_box( 'page' );
		devorba_assert( false !== strpos( $pages, 'Zzm About' ), 'en admin: the en page is listed' );
		devorba_assert( false === strpos( $pages, 'Zzm Despre' ), 'en admin: the ro page is not' );
		$posts = devorba_navmenus_box( 'post' );
		devorba_assert( false !== strpos( $posts, 'Zzm Article' ) && false === strpos( $posts, 'Zzm Articol' ), 'posts box too' );

		devorba_admin_user( 'administrator', 'all' );
		\DeVorba\Core\Context::reset();
		$pages = devorba_navmenus_box( 'page' );
		devorba_assert( false !== strpos( $pages, 'Zzm About' ) && false !== strpos( $pages, 'Zzm Despre' ), 'all languages: everything' );

		// The notice.
		devorba_admin_user( 'administrator', 'en' );
		\DeVorba\Core\Context::reset();
		ob_start();
		NavMenus::notice();
		$notice = (string) ob_get_clean();
		devorba_assert( false !== strpos( $notice, 'translated automatically' ), 'the notice explains the automatic translation' );
		devorba_assert( false !== strpos( $notice, 'English' ), 'and names the admin language' );
	} finally {
		$pagenow = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		unset( $GLOBALS['current_screen'] );
	}
	devorba_assert_eq( get_post( $ro )->post_title, 'Zzm Despre', 'untouched' );
	devorba_assert( $en > 0, 'setup' );
}
