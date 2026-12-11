<?php
/**
 * C1 regression: the admin language follows the edited element (post.php, post-new.php?lang=,
 * term.php and their save requests), and saving a translation never changes the original.
 */
use DeVorba\Core\Context;
use DeVorba\Core\Translations;

function devorba_edit_lang_user( string $working ): int {
	$id = wp_insert_user( array( 'user_login' => 'el' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	update_user_meta( $id, 'devorba_admin_lang', $working );
	wp_set_current_user( $id );
	set_current_screen( 'post' );
	return (int) $id;
}

/**
 * Run $fn with $pagenow set, restoring it afterwards.
 */
function devorba_edit_lang_on( string $page, callable $fn ): void {
	$before             = $GLOBALS['pagenow'] ?? null;
	$GLOBALS['pagenow'] = $page;
	try {
		$fn();
	} finally {
		$GLOBALS['pagenow'] = $before;
	}
}

function devorba_edit_lang_require_admin(): void {
	require_once ABSPATH . 'wp-admin/includes/post.php';
	require_once ABSPATH . 'wp-admin/includes/template.php';
	require_once ABSPATH . 'wp-admin/includes/taxonomy.php';
}

function test_admin_language_follows_edited_post() {
	devorba_test_langs();
	devorba_edit_lang_require_admin();
	devorba_edit_lang_user( 'ro' );
	$parent_ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Parinte' ), 'ro' );
	$parent_en = devorba_duplicate_post( $parent_ro, 'en' );
	wp_update_post( array( 'ID' => $parent_en, 'post_status' => 'publish' ) );
	$child_ro  = devorba_test_post( array( 'post_type' => 'page', 'post_parent' => $parent_ro ), 'ro' );
	$child_en  = devorba_duplicate_post( $child_ro, 'en' );

	devorba_edit_lang_on(
		'post.php',
		static function () use ( $child_en, $parent_en, $parent_ro ) {
			$_GET = array( 'post' => (string) $child_en, 'action' => 'edit' );
			Context::reset();
			devorba_assert_eq( devorba_current_language(), 'en', 'post.php?post= uses the edited post language, not the working language' );
			$html = (string) wp_dropdown_pages( array( 'post_type' => 'page', 'name' => 'parent_id', 'echo' => 0, 'show_option_none' => '(no parent)' ) );
			devorba_assert( false !== strpos( $html, 'value="' . $parent_en . '"' ), 'parent dropdown lists the en parent' );
			devorba_assert( false === strpos( $html, 'value="' . $parent_ro . '"' ), 'parent dropdown hides the ro parent' );

			$_GET  = array();
			$_POST = array( 'post_ID' => (string) $child_en, 'action' => 'editpost' );
			Context::reset();
			devorba_assert_eq( devorba_current_language(), 'en', 'the save request (post_ID) uses the edited post language' );
		}
	);

	devorba_edit_lang_on(
		'post-new.php',
		static function () {
			$_POST = array();
			$_GET  = array( 'post_type' => 'page', 'lang' => 'ru' );
			Context::reset();
			devorba_assert_eq( devorba_current_language(), 'ru', 'post-new.php?lang= uses that language' );
			$_GET = array( 'post_type' => 'page', 'lang' => 'xx' );
			Context::reset();
			devorba_assert_eq( devorba_current_language(), 'ro', 'post-new.php with an invalid lang keeps the working language' );
		}
	);

	devorba_edit_lang_on(
		'edit.php',
		static function () use ( $child_en ) {
			$_POST = array();
			$_GET  = array( 'post' => (string) $child_en );
			Context::reset();
			devorba_assert_eq( devorba_current_language(), 'ro', 'other admin screens keep the working language' );
		}
	);
}

function test_admin_language_follows_edited_term() {
	devorba_test_langs();
	devorba_edit_lang_require_admin();
	devorba_edit_lang_user( 'ro' );
	set_current_screen( 'edit-category' );
	$ro = wp_insert_term( 'Stiri', 'category' )['term_id'];
	$en = wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) )['term_id'];
	Translations::set( 'tax_category', devorba_test_tt( $en, 'category' ), 'en', Translations::row( 'tax_category', devorba_test_tt( $ro, 'category' ) )['group_id'], 'ro' );

	devorba_edit_lang_on(
		'term.php',
		static function () use ( $en ) {
			$_GET = array( 'taxonomy' => 'category', 'tag_ID' => (string) $en );
			Context::reset();
			devorba_assert_eq( devorba_current_language(), 'en', 'term.php uses the edited term language' );
		}
	);
	devorba_edit_lang_on(
		'edit-tags.php',
		static function () use ( $en ) {
			$_GET  = array();
			$_POST = array( 'action' => 'editedtag', 'taxonomy' => 'category', 'tag_ID' => (string) $en );
			Context::reset();
			devorba_assert_eq( devorba_current_language(), 'en', 'the term save request uses the edited term language' );
		}
	);
}

/**
 * The classic-editor save of an en child page and an en post, with $_POST as the form sends it.
 */
function test_classic_save_of_translation_keeps_original_parent_and_categories() {
	devorba_test_langs();
	devorba_edit_lang_require_admin();
	devorba_edit_lang_user( 'ro' );
	$parent_ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Parinte' ), 'ro' );
	$parent_en = devorba_duplicate_post( $parent_ro, 'en' );
	$child_ro  = devorba_test_post( array( 'post_type' => 'page', 'post_parent' => $parent_ro, 'post_title' => 'Copil' ), 'ro' );
	$child_en  = devorba_duplicate_post( $child_ro, 'en' );
	devorba_assert_eq( get_post( $child_en )->post_parent, $parent_en, 'setup: en child under en parent' );

	$cat_ro = wp_insert_term( 'Stiri', 'category' )['term_id'];
	$cat_en = wp_insert_term( 'News', 'category', array( 'slug' => 'news' ) )['term_id'];
	Translations::set( 'tax_category', devorba_test_tt( $cat_en, 'category' ), 'en', Translations::row( 'tax_category', devorba_test_tt( $cat_ro, 'category' ) )['group_id'], 'ro' );
	$post_ro = devorba_test_post( array( 'post_category' => array( $cat_ro ) ), 'ro' );
	$post_en = devorba_duplicate_post( $post_ro, 'en' );
	devorba_assert_eq( wp_get_object_terms( $post_en, 'category', array( 'fields' => 'ids' ) ), array( $cat_en ), 'setup: en post in the en category' );

	devorba_edit_lang_on(
		'post.php',
		static function () use ( $child_en, $parent_en, $child_ro, $parent_ro, $post_en, $post_ro, $cat_en, $cat_ro ) {
			// Page: the form posts the parent selected in the (language-filtered) dropdown.
			$_GET  = array();
			$_POST = array(
				'post_ID'     => (string) $child_en,
				'action'      => 'editpost',
				'post_type'   => 'page',
				'post_title'  => 'Child',
				'content'     => 'text',
				'parent_id'   => (string) $parent_en,
				'post_status' => 'draft',
			);
			$_REQUEST = $_POST;
			Context::reset();
			edit_post();
			devorba_assert_eq( get_post( $child_en )->post_parent, $parent_en, 'en child keeps its en parent' );
			devorba_assert_eq( get_post( $child_ro )->post_parent, $parent_ro, 'ro child keeps its ro parent' );

			// Even a translation saved without a parent never changes the original (one-directional sync).
			$_POST['parent_id'] = '';
			$_REQUEST           = $_POST;
			edit_post();
			devorba_assert_eq( get_post( $child_ro )->post_parent, $parent_ro, 'saving a translation without a parent leaves the original parent' );

			// Post: the category checklist of the en post lists the en category.
			$_POST = array( 'post_ID' => (string) $post_en, 'action' => 'editpost' );
			Context::reset();
			ob_start();
			wp_terms_checklist( $post_en, array( 'taxonomy' => 'category' ) );
			$checklist = (string) ob_get_clean();
			devorba_assert( false !== strpos( $checklist, 'value="' . $cat_en . '"' ), 'category checklist lists the en category' );

			$_POST = array(
				'post_ID'       => (string) $post_en,
				'action'        => 'editpost',
				'post_type'     => 'post',
				'post_title'    => 'Post en',
				'content'       => 'text',
				'post_category' => array( '0' ),
				'post_status'   => 'draft',
			);
			$_REQUEST = $_POST;
			edit_post();
			devorba_assert_eq( array_map( 'intval', wp_get_object_terms( $post_ro, 'category', array( 'fields' => 'ids' ) ) ), array( $cat_ro ), 'saving the en post leaves the ro original categories' );
		}
	);
}

function test_sync_is_one_directional_from_the_original() {
	devorba_test_langs();
	$parent_ro = devorba_test_post( array( 'post_type' => 'page' ), 'ro' );
	$parent_en = devorba_duplicate_post( $parent_ro, 'en' );
	$ro        = devorba_test_post( array( 'post_type' => 'page', 'post_parent' => $parent_ro, 'menu_order' => 1 ), 'ro' );
	$en        = devorba_duplicate_post( $ro, 'en' );
	$ru        = devorba_duplicate_post( $ro, 'ru' );
	wp_update_post( array( 'ID' => $en, 'menu_order' => 7, 'post_parent' => 0 ) );
	devorba_assert_eq( get_post( $ro )->menu_order, 1, 'translation save does not change the original order' );
	devorba_assert_eq( get_post( $ro )->post_parent, $parent_ro, 'translation save does not change the original parent' );
	devorba_assert_eq( get_post( $ru )->menu_order, 1, 'translation save does not reach sibling translations' );
	$post_ro = devorba_test_post( array(), 'ro' );
	$post_en = devorba_duplicate_post( $post_ro, 'en' );
	stick_post( $post_en );
	devorba_assert_eq( is_sticky( $post_ro ), false, 'sticking a translation does not stick the original' );
	stick_post( $post_ro );
	devorba_assert_eq( is_sticky( $post_en ), true, 'sticking the original sticks the translation' );
	wp_update_post( array( 'ID' => $ro, 'menu_order' => 4 ) );
	devorba_assert_eq( get_post( $en )->menu_order, 4, 'original save reaches en' );
	devorba_assert_eq( get_post( $ru )->menu_order, 4, 'original save reaches ru' );
	unset( $parent_en );
}
