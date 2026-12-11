<?php
use DeVorba\Admin\Admin;
use DeVorba\Admin\ListScreens;
use DeVorba\Admin\Metabox;
use DeVorba\Admin\TermForm;
use DeVorba\Core\Translations;

class DevorbaTestRedirect extends \Exception {
}

class DevorbaTestDie extends \Exception {
}

/**
 * Make wp_die() and redirects throw so handlers can be exercised without exiting.
 */
function devorba_admin_trap(): void {
	add_filter(
		'wp_redirect',
		static function ( $location ) {
			throw new DevorbaTestRedirect( (string) $location );
		},
		PHP_INT_MIN
	);
	add_filter(
		'wp_die_handler',
		static function () {
			return static function ( $message ) {
				throw new DevorbaTestDie( is_string( $message ) ? $message : 'die' );
			};
		}
	);
}

/**
 * Run a handler; returns array( 'redirect' => url|null, 'died' => bool ).
 */
function devorba_admin_run( callable $fn ): array {
	try {
		$fn();
	} catch ( DevorbaTestRedirect $e ) {
		return array( 'redirect' => $e->getMessage(), 'died' => false );
	} catch ( DevorbaTestDie $e ) {
		return array( 'redirect' => null, 'died' => true );
	}
	return array( 'redirect' => null, 'died' => false );
}

/**
 * Run $fn and restore the request superglobals afterwards.
 */
function devorba_admin_with_globals( callable $fn ): void {
	$saved = array( $_GET, $_POST, $_REQUEST );
	try {
		$fn();
	} finally {
		list( $_GET, $_POST, $_REQUEST ) = $saved;
	}
}

function devorba_admin_user( string $role, string $lang = 'ro' ): int {
	$id = wp_insert_user( array( 'user_login' => 'adm' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => $role ) );
	update_user_meta( $id, 'devorba_admin_lang', $lang );
	wp_set_current_user( $id );
	return (int) $id;
}

/**
 * Query args of a (possibly html-escaped) URL.
 */
function devorba_admin_args( string $url ): array {
	parse_str( (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY ), $args );
	return $args;
}

function devorba_admin_request( array $args ): void {
	$_GET     = $args;
	$_REQUEST = $args;
}

function devorba_admin_dup_url( int $post, string $lang ): string {
	return html_entity_decode( Admin::duplicate_url( $post, $lang ) );
}

function test_duplicate_action_requires_cap_and_nonce() {
	devorba_admin_with_globals(
		static function () {
		devorba_test_langs();
		devorba_admin_trap();
		$src = devorba_test_post( array( 'post_title' => 'Sursa' ), 'ro' );

		devorba_admin_user( 'subscriber' );
		devorba_admin_request( devorba_admin_args( devorba_admin_dup_url( $src, 'en' ) ) );
		$r = devorba_admin_run( array( Admin::class, 'handle_duplicate' ) );
		devorba_assert( $r['died'], 'subscriber is refused' );
		devorba_assert_eq( devorba_get_translation( $src, 'en', 'post_post' ), null, 'nothing duplicated for subscriber' );

		devorba_admin_user( 'editor' );
		$args             = devorba_admin_args( devorba_admin_dup_url( $src, 'en' ) );
		$args['_wpnonce'] = 'bad';
		devorba_admin_request( $args );
		$r = devorba_admin_run( array( Admin::class, 'handle_duplicate' ) );
		devorba_assert( $r['died'], 'bad nonce is refused' );

		// A nonce made for another language does not work.
		$other            = devorba_admin_args( devorba_admin_dup_url( $src, 'ru' ) );
		$args['_wpnonce'] = $other['_wpnonce'];
		devorba_admin_request( $args );
		$r = devorba_admin_run( array( Admin::class, 'handle_duplicate' ) );
		devorba_assert( $r['died'], 'nonce is bound to the language' );

		devorba_admin_request( devorba_admin_args( devorba_admin_dup_url( $src, 'en' ) ) );
		$r   = devorba_admin_run( array( Admin::class, 'handle_duplicate' ) );
		$new = devorba_get_translation( $src, 'en', 'post_post' );
		devorba_assert( ! $r['died'] && $new && $new !== $src, 'editor with nonce duplicates' );
		devorba_assert( null !== $r['redirect'] && false !== strpos( $r['redirect'], 'post=' . $new ), 'redirects to the editor of the copy' );
		}
	);
}

function test_duplicate_action_reports_error_by_redirect() {
	devorba_admin_with_globals(
		static function () {
		devorba_test_langs();
		devorba_admin_trap();
		$src = devorba_test_post( array(), 'ro' );
		devorba_admin_user( 'editor' );
		devorba_duplicate_post( $src, 'en' );
		devorba_admin_request( devorba_admin_args( devorba_admin_dup_url( $src, 'en' ) ) );
		$r = devorba_admin_run( array( Admin::class, 'handle_duplicate' ) );
		devorba_assert( ! $r['died'] && null !== $r['redirect'], 'duplicate error redirects instead of dying' );
		$args = devorba_admin_args( (string) $r['redirect'] );
		devorba_assert_eq( $args['devorba_notice'] ?? '', 'devorba_exists', 'error code carried in the redirect' );
		ob_start();
		Admin::admin_notices();
		devorba_assert_eq( ob_get_clean(), '', 'no notice without the query arg' );
		$_GET['devorba_notice'] = 'devorba_exists';
		ob_start();
		Admin::admin_notices();
		$html = ob_get_clean();
		devorba_assert( false !== strpos( $html, 'notice-error' ), 'notice rendered from the query arg' );
		}
	);
}

function test_admin_lang_action_sets_user_meta() {
	devorba_admin_with_globals(
		static function () {
		devorba_test_langs();
		devorba_admin_trap();
		$uid = devorba_admin_user( 'editor' );
		set_current_screen( 'edit-post' );
		devorba_admin_request( devorba_admin_args( html_entity_decode( Admin::lang_url( 'en' ) ) ) );
		$r = devorba_admin_run( array( Admin::class, 'handle_admin_lang' ) );
		devorba_assert_eq( get_user_meta( $uid, 'devorba_admin_lang', true ), 'en', 'language saved' );
		devorba_assert( null !== $r['redirect'], 'redirects back' );
		devorba_assert_eq( devorba_current_language(), 'en', 'context follows the new language' );

		devorba_admin_request( devorba_admin_args( html_entity_decode( Admin::lang_url( 'all' ) ) ) );
		devorba_admin_run( array( Admin::class, 'handle_admin_lang' ) );
		devorba_assert_eq( get_user_meta( $uid, 'devorba_admin_lang', true ), 'all', 'all saved' );

		$args = devorba_admin_args( html_entity_decode( Admin::lang_url( 'en' ) ) );
		$args['lang'] = 'zz';
		devorba_admin_request( $args );
		devorba_admin_run( array( Admin::class, 'handle_admin_lang' ) );
		devorba_assert_eq( get_user_meta( $uid, 'devorba_admin_lang', true ), 'all', 'unknown language ignored' );

		$args['lang']     = 'en';
		$args['_wpnonce'] = 'bad';
		devorba_admin_request( $args );
		$r = devorba_admin_run( array( Admin::class, 'handle_admin_lang' ) );
		devorba_assert( $r['died'], 'bad nonce is refused' );
		devorba_assert_eq( get_user_meta( $uid, 'devorba_admin_lang', true ), 'all', 'bad nonce changes nothing' );
		}
	);
}

function devorba_admin_fixture(): array {
	devorba_test_langs();
	foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'numberposts' => -1, 'post_status' => 'any', 'suppress_filters' => true ) ) as $p ) {
		wp_delete_post( $p->ID, true );
	}
	$ro = devorba_test_post( array( 'post_title' => 'Stire' ), 'ro' );
	$en = devorba_test_post( array( 'post_title' => 'News' ), 'en' );
	return array( 'ro' => $ro, 'en' => $en );
}

function test_admin_lang_filters_list() {
	$f   = devorba_admin_fixture();
	devorba_admin_user( 'administrator', 'en' );
	set_current_screen( 'edit-post' );
	\DeVorba\Core\Context::reset();
	$ids = array_map( 'intval', wp_list_pluck( get_posts( array( 'numberposts' => -1, 'suppress_filters' => false ) ), 'ID' ) );
	devorba_assert_eq( $ids, array( $f['en'] ), 'edit.php query returns only en' );
}

function test_admin_lang_all_shows_everything() {
	$f = devorba_admin_fixture();
	devorba_admin_user( 'administrator', 'all' );
	set_current_screen( 'edit-post' );
	\DeVorba\Core\Context::reset();
	$ids = array_map( 'intval', wp_list_pluck( get_posts( array( 'numberposts' => -1, 'suppress_filters' => false, 'orderby' => 'ID', 'order' => 'ASC' ) ), 'ID' ) );
	devorba_assert_eq( $ids, array( $f['ro'], $f['en'] ), 'all languages listed' );
}

function test_column_links() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$ro = devorba_test_post( array( 'post_title' => 'Stire' ), 'ro' );
	$en = devorba_duplicate_post( $ro, 'en' );
	$html = ListScreens::post_column_html( $ro );
	devorba_assert( false !== strpos( $html, esc_url( get_edit_post_link( $en ) ) ), 'edit link to the en translation' );
	devorba_assert( false !== strpos( $html, '+' ), 'plus for the missing language' );
	devorba_assert( false !== strpos( $html, 'devorba_duplicate' ) && false !== strpos( $html, 'lang=ru' ), 'duplicate link for ru' );
	devorba_assert( false === strpos( $html, 'lang=en' ), 'no duplicate link for the existing language' );
	devorba_assert( false !== strpos( $html, 'devorba-own' ), 'own language marker' );

	devorba_admin_user( 'subscriber' );
	$html = ListScreens::post_column_html( $ro );
	devorba_assert( false === strpos( $html, 'devorba_duplicate' ), 'no duplicate link without capability' );

	// Untagged items count as the default language.
	Translations::remove( 'post_post', $ro );
	devorba_admin_user( 'administrator' );
	$html = ListScreens::post_column_html( $ro );
	devorba_assert( false !== strpos( $html, 'lang=en' ) && false !== strpos( $html, 'lang=ru' ), 'untagged post offers both other languages' );
}

function test_views_counts_per_language() {
	devorba_admin_fixture();
	devorba_test_post( array( 'post_title' => 'Stire 2' ), 'ro' );
	devorba_test_post( array( 'post_title' => 'Gone', 'post_status' => 'trash' ), 'ro' );
	devorba_admin_user( 'administrator', 'ro' );
	$counts = ListScreens::post_language_counts( 'post' );
	devorba_assert_eq( $counts, array( 'ro' => 2, 'en' => 1, 'ru' => 0 ), 'counts exclude trash' );
	$views = ListScreens::add_views( array( 'all' => 'x' ), 'post' );
	$all   = implode( '', $views );
	devorba_assert( false !== strpos( $all, '(3)' ) && false !== strpos( $all, '(2)' ), 'views show totals' );
	devorba_assert( false !== strpos( $all, 'devorba_admin_lang' ), 'views link to the language switch' );
}

function test_metabox_registered_only_for_translatable() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	register_post_type( 'act_local', array( 'public' => true ) );
	global $wp_meta_boxes;
	$wp_meta_boxes = array();
	$id = devorba_test_post( array(), 'ro' );
	foreach ( array( 'post', 'act_local' ) as $pt ) {
		Metabox::add( $pt, get_post( $id ) );
	}
	devorba_assert( isset( $wp_meta_boxes['post']['side']['default']['devorba_translations'] ), 'metabox on posts' );
	devorba_assert( ! isset( $wp_meta_boxes['act_local'] ), 'no metabox on a non-translatable type' );
	unregister_post_type( 'act_local' );
}

function test_metabox_html_and_save() {
	devorba_admin_with_globals(
		static function () {
		devorba_test_langs();
		devorba_admin_user( 'administrator' );
		$ro = devorba_test_post( array( 'post_title' => 'Stire' ), 'ro' );
		ob_start();
		Metabox::render( get_post( $ro ) );
		$html = ob_get_clean();
		devorba_assert( false === strpos( $html, 'disabled' ), 'language select editable when alone' );
		devorba_assert( false !== strpos( $html, 'devorba_duplicate' ) && false !== strpos( $html, 'lang=en' ), 'duplicate button for en' );

		// Change the language while alone.
		$_POST = array( 'devorba_lang' => 'ru', Metabox::NONCE_FIELD => wp_create_nonce( Metabox::NONCE_ACTION ) );
		Metabox::save( $ro, get_post( $ro ) );
		devorba_assert_eq( devorba_get_element_language( $ro, 'post_post' ), 'ru', 'language changed when alone' );
		$group = Translations::row( 'post_post', $ro )['group_id'];

		// Bad nonce changes nothing.
		$_POST = array( 'devorba_lang' => 'en', Metabox::NONCE_FIELD => 'bad' );
		Metabox::save( $ro, get_post( $ro ) );
		devorba_assert_eq( devorba_get_element_language( $ro, 'post_post' ), 'ru', 'bad nonce ignored' );

		// Once it has a translation, the language is locked.
		$en = devorba_duplicate_post( $ro, 'en' );
		devorba_assert( is_int( $en ), 'translation created' );
		ob_start();
		Metabox::render( get_post( $ro ) );
		$html = ob_get_clean();
		devorba_assert( false !== strpos( $html, 'disabled' ), 'select disabled inside a group' );
		devorba_assert( false !== strpos( $html, esc_url( get_edit_post_link( $en ) ) ), 'edit link to the translation' );
		$_POST = array( 'devorba_lang' => 'ro', Metabox::NONCE_FIELD => wp_create_nonce( Metabox::NONCE_ACTION ) );
		Metabox::save( $ro, get_post( $ro ) );
		devorba_assert_eq( devorba_get_element_language( $ro, 'post_post' ), 'ru', 'language not changed inside a group' );
		devorba_assert_eq( Translations::row( 'post_post', $ro )['group_id'], $group, 'group intact' );

		// Subscribers cannot change it.
		$solo = devorba_test_post( array(), 'ro' );
		devorba_admin_user( 'subscriber' );
		$_POST = array( 'devorba_lang' => 'en', Metabox::NONCE_FIELD => wp_create_nonce( Metabox::NONCE_ACTION ) );
		Metabox::save( $solo, get_post( $solo ) );
		devorba_assert_eq( devorba_get_element_language( $solo, 'post_post' ), 'ro', 'no capability, no change' );
		}
	);
}

function test_term_form_and_duplicate_term_action() {
	devorba_admin_with_globals(
		static function () {
		devorba_test_langs();
		devorba_admin_trap();
		devorba_admin_user( 'administrator' );
		$term = wp_insert_term( 'Sport', 'category' );
		$tt   = (int) $term['term_taxonomy_id'];
		devorba_assert_eq( devorba_get_element_language( $tt, 'tax_category' ), 'ro', 'term tagged ro' );

		ob_start();
		TermForm::render( get_term( $term['term_id'], 'category' ), 'category' );
		$html = ob_get_clean();
		devorba_assert( false !== strpos( $html, 'devorba_duplicate_term' ) && false !== strpos( $html, 'lang=en' ) && false !== strpos( $html, 'lang=ru' ), 'add-translation links for both missing languages' );

		devorba_admin_request( devorba_admin_args( html_entity_decode( TermForm::duplicate_url( $tt, 'en' ) ) ) );
		$r  = devorba_admin_run( array( TermForm::class, 'handle_duplicate' ) );
		$en = devorba_get_translation( $tt, 'en', 'tax_category' );
		devorba_assert( $en && ! $r['died'], 'term duplicated' );
		devorba_assert( null !== $r['redirect'] && false !== strpos( $r['redirect'], 'term.php' ), 'redirects to the term edit screen' );

		ob_start();
		TermForm::render( get_term( $term['term_id'], 'category' ), 'category' );
		$html = ob_get_clean();
		devorba_assert( false === strpos( $html, 'lang=en' ), 'no add link for the existing translation' );

		$args             = devorba_admin_args( html_entity_decode( TermForm::duplicate_url( $tt, 'ru' ) ) );
		$args['_wpnonce'] = 'bad';
		devorba_admin_request( $args );
		$r = devorba_admin_run( array( TermForm::class, 'handle_duplicate' ) );
		devorba_assert( $r['died'], 'bad nonce refused for terms' );

		devorba_admin_user( 'subscriber' );
		devorba_admin_request( devorba_admin_args( html_entity_decode( TermForm::duplicate_url( $tt, 'ru' ) ) ) );
		$r = devorba_admin_run( array( TermForm::class, 'handle_duplicate' ) );
		devorba_assert( $r['died'], 'subscriber refused for terms' );
		devorba_assert_eq( devorba_get_translation( $tt, 'ru', 'tax_category' ), null, 'nothing created' );
		}
	);
}

function test_admin_bar_language_node() {
	devorba_test_langs();
	devorba_admin_user( 'editor', 'en' );
	set_current_screen( 'edit-post' );
	\DeVorba\Core\Context::reset();
	require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
	$bar = new \WP_Admin_Bar();
	Admin::admin_bar( $bar );
	$root = $bar->get_node( 'devorba-lang' );
	devorba_assert( null !== $root && false !== strpos( $root->title, 'English' ), 'root node shows the working language' );
	devorba_assert( null !== $bar->get_node( 'devorba-lang-all' ) && null !== $bar->get_node( 'devorba-lang-ru' ), 'children for all and each language' );
	update_user_meta( get_current_user_id(), 'devorba_admin_lang', 'all' );
	\DeVorba\Core\Context::reset();
	$bar = new \WP_Admin_Bar();
	Admin::admin_bar( $bar );
	devorba_assert( false !== strpos( $bar->get_node( 'devorba-lang' )->title, 'All languages' ), 'all languages label' );
}

function test_columns_registered_without_current_screen() {
	// AJAX row rendering (quick edit, inline term save, add-tag) never fires current_screen.
	devorba_test_langs();
	unset( $GLOBALS['current_screen'] );
	remove_all_filters( 'manage_post_posts_columns' );
	remove_all_filters( 'manage_edit-category_columns' );
	remove_all_actions( 'manage_post_posts_custom_column' );
	remove_all_filters( 'manage_category_custom_column' );
	devorba_assert( false !== has_action( 'admin_init', array( ListScreens::class, 'register_columns' ) ), 'registered on admin_init' );
	ListScreens::register_columns();
	devorba_assert( isset( apply_filters( 'manage_post_posts_columns', array() )[ ListScreens::COLUMN ] ), 'post column registered' );
	devorba_assert( isset( apply_filters( 'manage_edit-category_columns', array() )[ ListScreens::COLUMN ] ), 'term column registered' );
	devorba_admin_user( 'administrator' );
	$id = devorba_test_post( array(), 'ro' );
	ob_start();
	do_action( 'manage_post_posts_custom_column', ListScreens::COLUMN, $id );
	devorba_assert( false !== strpos( ob_get_clean(), 'devorba-langs' ), 'cell rendered through the hook' );
	$term = wp_insert_term( 'Ajax', 'category' );
	$html = apply_filters( 'manage_category_custom_column', '', ListScreens::COLUMN, $term['term_id'] );
	devorba_assert( false !== strpos( $html, 'devorba-langs' ), 'term cell rendered through the hook' );
}

function devorba_admin_page_queries( array $ids ): int {
	global $wpdb;
	wp_cache_flush();
	$posts  = get_posts( array( 'include' => $ids, 'post_type' => 'post', 'numberposts' => -1, 'suppress_filters' => true ) );
	wp_cache_flush();
	$before = $wpdb->num_queries;
	ListScreens::prime_posts( $posts );
	foreach ( $ids as $id ) {
		ListScreens::post_column_html( $id );
	}
	return $wpdb->num_queries - $before;
}

function test_column_queries_do_not_grow_per_row() {
	devorba_test_langs();
	devorba_admin_user( 'editor' );
	$ids = array();
	for ( $i = 0; $i < 20; $i++ ) {
		$id = devorba_test_post( array( 'post_title' => 'P' . $i ), 'ro' );
		devorba_duplicate_post( $id, 'en' );
		$ids[] = $id;
	}
	$few  = devorba_admin_page_queries( array_slice( $ids, 0, 5 ) );
	$many = devorba_admin_page_queries( $ids );
	devorba_assert( $many <= $few + 2, "20 rows cost no more queries than 5 ({$few} vs {$many})" );
	devorba_assert( $many <= 8, "constant query budget for a page ({$many})" );
}

function test_term_column_queries_do_not_grow_per_row() {
	global $wpdb;
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$measure = static function ( int $n ) use ( $wpdb ): int {
		$terms = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$t = wp_insert_term( 'T' . $n . '-' . $i, 'category' );
			\DeVorba\Core\Duplicator::duplicate_term( (int) $t['term_taxonomy_id'], 'en' );
			$terms[] = get_term( $t['term_id'], 'category' );
		}
		wp_cache_flush();
		// The list query itself loads (and caches) the page's terms.
		$terms = get_terms( array( 'taxonomy' => 'category', 'include' => wp_list_pluck( $terms, 'term_id' ), 'hide_empty' => false ) );
		$before = $wpdb->num_queries;
		ListScreens::prime_terms( $terms );
		foreach ( $terms as $t ) {
			ListScreens::term_column_html( $t );
		}
		return $wpdb->num_queries - $before;
	};
	$few  = $measure( 3 );
	$many = $measure( 12 );
	devorba_assert( $many <= $few + 3, "12 term rows cost about the same as 3 ({$few} vs {$many})" );
}

function test_plain_permalinks_notice() {
	devorba_test_langs();
	$uid = wp_insert_user( array( 'user_login' => 'pl' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	wp_set_current_user( $uid );
	set_current_screen( 'dashboard' );
	$structure = (string) get_option( 'permalink_structure' );
	try {
		update_option( 'permalink_structure', '' );
		ob_start();
		Admin::admin_notices();
		$html = (string) ob_get_clean();
		devorba_assert( false !== strpos( $html, 'notice-warning' ) && false !== strpos( $html, 'options-permalink.php' ), 'plain permalinks: warning with a link to the Permalink settings' );
		update_option( 'permalink_structure', '/%postname%/' );
		ob_start();
		Admin::admin_notices();
		devorba_assert_eq( (string) ob_get_clean(), '', 'pretty permalinks: no notice' );
		update_option( 'permalink_structure', '' );
		wp_set_current_user( 0 );
		ob_start();
		Admin::admin_notices();
		devorba_assert_eq( (string) ob_get_clean(), '', 'notice only for users who can manage options' );
	} finally {
		update_option( 'permalink_structure', $structure );
	}
}

/**
 * A pilot migration: the admin bar resets img sizes (#wpadminbar * { width:auto;
 * height:auto }) and admin.css is not loaded on every screen, so the flag SVG filled the
 * dashboard header. The size is pinned inline.
 */
function test_admin_bar_flag_has_an_inline_size() {
	devorba_test_langs();
	$html = \DeVorba\Admin\Admin::flag_html( 'ro' );
	devorba_assert( false !== strpos( $html, 'style="width:16px;height:12px"' ), 'flag size pinned inline' );
}
