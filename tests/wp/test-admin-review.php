<?php
/**
 * Fixes of the final review of the new admin: the runtime WordPress version guard, the list of
 * what is missing in a language, plain-text translations kept as typed, the cached plugin
 * headers, the last scan (to-do, REST payload, deletes), the POST alias of the delete route, the
 * sources an editor sees and the merged language names.
 */

use DeVorba\Admin\App;
use DeVorba\Admin\ListScreens;
use DeVorba\Admin\Stats;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Strings\Scanner;
use DeVorba\Strings\Sources;
use DeVorba\Strings\Store;

require_once __DIR__ . '/test-admin-rest.php';
require_once __DIR__ . '/test-admin-app.php';

/* ------------------------------------------------- Important 1: WP guard */

function test_app_does_not_mount_on_an_old_wordpress() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	devorba_app_forget_assets();
	$old = static function () {
		return '6.4.3';
	};
	add_filter( 'devorba/wp_version', $old );
	try {
		$out = devorba_app_mount( 'strings' );
		devorba_assert( false !== strpos( $out, 'notice-error' ), 'an old WordPress prints an error notice' );
		devorba_assert( false !== strpos( $out, 'needs WordPress 6.5 or newer' ) && false !== strpos( $out, '6.4.3' ), 'with the version message' );
		devorba_assert( false === strpos( $out, 'id="devorba-admin"' ), 'no app root' );
		devorba_assert( ! wp_script_is( 'devorba-admin', 'enqueued' ), 'the bundle is not enqueued' );
		devorba_assert( ! wp_style_is( 'devorba-admin-app', 'enqueued' ), 'nor its stylesheet' );

		devorba_assert( false !== has_action( 'admin_notices', array( App::class, 'version_notice' ) ), 'an admin notice is hooked' );
		ob_start();
		App::version_notice();
		$notice = (string) ob_get_clean();
		devorba_assert( false !== strpos( $notice, 'notice-error' ) && false !== strpos( $notice, 'needs WordPress 6.5 or newer' ), 'the admin notice says why' );

		devorba_admin_user( 'author' );
		ob_start();
		App::version_notice();
		devorba_assert_eq( (string) ob_get_clean(), '', 'not for a user who cannot open the DeVorbaWP screens' );
	} finally {
		remove_filter( 'devorba/wp_version', $old );
		devorba_app_forget_assets();
	}
	devorba_admin_user( 'administrator' );
	ob_start();
	App::version_notice();
	devorba_assert_eq( (string) ob_get_clean(), '', 'no notice on a supported WordPress' );
	$out = devorba_app_mount( 'strings' );
	devorba_assert( false !== strpos( $out, 'id="devorba-admin"' ), 'and the app mounts' );
	devorba_app_forget_assets();
}

/* ----------------------------------------- Important 2: what is missing */

/**
 * Posts for the missing filter (default ro): [ name => id ].
 */
function devorba_final_missing_posts(): array {
	$ids              = array();
	$ids['done']      = devorba_test_post( array( 'post_title' => 'Zzfin done' ), 'ro' );
	$ids['done_en']   = devorba_test_post( array( 'post_title' => 'Zzfin done en' ), 'en' );
	Translations::set( 'post_post', $ids['done_en'], 'en', (int) Translations::row( 'post_post', $ids['done'] )['group_id'] );
	$ids['missing']   = devorba_test_post( array( 'post_title' => 'Zzfin missing' ), 'ro' );
	$ids['ru_only']   = devorba_test_post( array( 'post_title' => 'Zzfin ru only' ), 'ro' );
	$ids['ru_only_r'] = devorba_test_post( array( 'post_title' => 'Zzfin ru only ru' ), 'ru' );
	Translations::set( 'post_post', $ids['ru_only_r'], 'ru', (int) Translations::row( 'post_post', $ids['ru_only'] )['group_id'] );
	$ids['trashed']   = devorba_test_post( array( 'post_title' => 'Zzfin trashed' ), 'ro' );
	$ids['trashed_t'] = devorba_test_post( array( 'post_title' => 'Zzfin trashed en' ), 'en' );
	Translations::set( 'post_post', $ids['trashed_t'], 'en', (int) Translations::row( 'post_post', $ids['trashed'] )['group_id'] );
	wp_trash_post( $ids['trashed_t'] );
	$ids['untagged']  = (int) wp_insert_post( array( 'post_title' => 'Zzfin untagged', 'post_status' => 'publish' ) );
	Translations::remove( 'post_post', $ids['untagged'] );
	$ids['en_only']   = devorba_test_post( array( 'post_title' => 'Zzfin en only' ), 'en' );
	return $ids;
}

/**
 * Ids found by a WP_Query with $args (get_posts() would suppress the filters).
 */
function devorba_review_ids( array $args ): array {
	return array_map( 'intval', ( new \WP_Query( $args ) )->posts );
}

function test_missing_filter_lists_originals_without_a_translation() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$ids   = devorba_final_missing_posts();
	$found = devorba_review_ids(
		array(
			'post_type'       => 'post',
			'post_status'     => 'any',
			'fields'          => 'ids',
			'posts_per_page'  => -1,
			'devorba_lang'    => 'ro',
			'devorba_missing' => 'en',
			's'               => 'Zzfin',
		)
	);
	sort( $found );
	$expected = array( $ids['missing'], $ids['ru_only'], $ids['trashed'], $ids['untagged'] );
	sort( $expected );
	devorba_assert_eq( $found, $expected, 'originals (default language or untagged) without a live translation in en' );

	// Same numbers as the Overview to-do.
	delete_transient( Stats::TRANSIENT );
	$posts = null;
	foreach ( Stats::get()['content'] as $row ) {
		if ( 'post_type' === $row['kind'] && 'post' === $row['name'] ) {
			$posts = $row;
		}
	}
	$all = devorba_review_ids(
		array(
			'post_type'       => 'post',
			'post_status'     => Stats::POST_STATUSES,
			'fields'          => 'ids',
			'posts_per_page'  => -1,
			'devorba_lang'    => 'ro',
			'devorba_missing' => 'en',
		)
	);
	devorba_assert_eq( count( $all ), (int) $posts['total'] - (int) $posts['translated']['en'], 'the list holds as many posts as the Overview counts missing in en' );

	foreach ( array( 'ro', 'de', 'x\' OR 1=1 -- ', array( 'en' ) ) as $bad ) {
		$found = devorba_review_ids(
			array(
				'post_type'       => 'post',
				'fields'          => 'ids',
				'posts_per_page'  => -1,
				'devorba_lang'    => 'ro',
				'devorba_missing' => $bad,
				's'               => 'Zzfin',
			)
		);
		devorba_assert( in_array( $ids['done'], $found, true ), 'an invalid language does not filter: ' . wp_json_encode( $bad ) );
	}
}

function test_missing_filter_on_the_post_list_screen() {
	global $pagenow, $wp_the_query, $wp_query;
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$ids = devorba_final_missing_posts();

	$_GET = array( 'devorba_missing' => 'en' );
	devorba_assert_eq( ListScreens::missing_language( 'post' ), 'en', 'an active non-default language is accepted' );
	foreach ( array( 'ro', 'de', 'EN<' ) as $bad ) {
		$_GET = array( 'devorba_missing' => $bad );
		devorba_assert_eq( ListScreens::missing_language( 'post' ), null, 'refused: ' . $bad );
	}
	$_GET = array( 'devorba_missing' => array( 'en' ) );
	devorba_assert_eq( ListScreens::missing_language( 'post' ), null, 'refused: an array' );
	$_GET = array( 'devorba_missing' => 'en' );
	devorba_assert_eq( ListScreens::missing_language( 'revision' ), null, 'refused: a type that is not translated' );
	devorba_admin_user( 'subscriber' );
	devorba_assert_eq( ListScreens::missing_language( 'post' ), null, 'refused: a user who cannot edit the type' );
	devorba_admin_user( 'administrator' );

	$saved_pagenow = $pagenow;
	$saved_the     = $wp_the_query;
	$saved_query   = $wp_query;
	set_current_screen( 'edit-post' );
	$pagenow = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	try {
		ListScreens::on_screen( get_current_screen() );
		devorba_assert( false !== has_action( 'pre_get_posts', array( ListScreens::class, 'missing_main_query' ) ), 'the screen hooks the main query' );
		devorba_assert( false !== has_action( 'admin_notices', array( ListScreens::class, 'missing_notice' ) ), 'and the notice' );

		$wp_the_query = new \WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$wp_query     = $wp_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$wp_the_query->query(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 20,
				's'              => 'Zzfin',
			)
		);
		$found = array_map( 'intval', $wp_the_query->posts );
		sort( $found );
		$expected = array( $ids['missing'], $ids['ru_only'], $ids['trashed'], $ids['untagged'] );
		sort( $expected );
		devorba_assert_eq( $found, $expected, 'the main list query shows only what is missing in en' );

		$other = devorba_review_ids(
			array(
				'post_type' => 'post',
				'fields'    => 'ids',
				's'         => 'Zzfin done',
			)
		);
		devorba_assert( in_array( $ids['done'], $other, true ), 'other queries of the page are not filtered' );

		$_SERVER['REQUEST_URI'] = '/wp-admin/edit.php?devorba_missing=en&post_status=draft';
		ob_start();
		ListScreens::missing_notice();
		$notice = (string) ob_get_clean();
		devorba_assert( false !== strpos( $notice, '4 items have no translation in English.' ), 'the notice names the language and the number' );
		preg_match( '/href="([^"]+)"/', $notice, $m );
		$args = devorba_admin_args( $m[1] ?? '' );
		devorba_assert( ! isset( $args['devorba_missing'] ) && 'draft' === ( $args['post_status'] ?? '' ), 'with a link that clears only the filter' );
	} finally {
		remove_action( 'pre_get_posts', array( ListScreens::class, 'missing_main_query' ) );
		remove_action( 'admin_notices', array( ListScreens::class, 'missing_notice' ) );
		remove_filter( 'the_posts', array( ListScreens::class, 'prime_main_posts' ), 10 );
		remove_all_filters( 'views_edit-post' );
		$pagenow      = $saved_pagenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$wp_the_query = $saved_the; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$wp_query     = $saved_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	}
}

function test_overview_links_to_what_is_missing() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	devorba_final_missing_posts();
	delete_transient( Stats::TRANSIENT );
	$missing = array_filter(
		Stats::get()['todo'],
		static function ( $item ) {
			return 'content_missing' === $item['code'];
		}
	);
	$todo    = array_column( $missing, null, 'lang' );
	foreach ( array( 'en', 'ru' ) as $lang ) {
		$link = (string) ( $todo[ $lang ]['link'] ?? '' );
		$args = devorba_admin_args( $link );
		devorba_assert_eq( $args['devorba_missing'] ?? null, $lang, 'the to-do of ' . $lang . ' links to the list of what is missing in it' );
		devorba_assert( false !== strpos( $link, 'edit.php' ), 'a post list' );
	}
}

/* ------------------------------------------------- Minor 1: plain text */

function test_plain_text_translations_are_kept_as_typed() {
	devorba_test_langs();
	devorba_admin_user( 'editor' );
	$id = devorba_ar_string( 'Zzfin Tom and Jerry' );
	devorba_ar_without_unfiltered_html(
		static function () use ( $id ) {
			devorba_assert_eq( \DeVorba\Strings\SafeText::filter( 'Tom and Jerry', 'Tom & Jerry' ), 'Tom & Jerry', 'SafeText keeps a bare ampersand' );
			$r = devorba_ar_rest( 'POST', '/strings/' . $id, array( 'translations' => array( 'en' => 'Tom & Jerry' ) ) );
			devorba_assert_eq( $r->get_status(), 200, 'saved' );
			devorba_assert_eq( Store::translations_of( array( $id ) )[ $id ]['en'] ?? null, 'Tom & Jerry', 'stored as typed, not as &amp;' );

			$po = "msgid \"Zzfin Tom and Jerry\"\nmsgstr \"Tom & Jerry RU\"\n\nmsgid \"Zzfin Cats & Dogs\"\nmsgstr \"Pisici & câini\"\n";
			$r  = \DeVorba\Admin\PoTransfer::import_content( $po, 'default', 'ru', true );
			devorba_assert_eq( Store::translations_of( array( $id ) )[ $id ]['ru'] ?? null, 'Tom & Jerry RU', 'the .po import keeps it too' );
			$new = Store::find( 'default', md5( 'Zzfin Cats & Dogs' ) );
			devorba_assert_eq( $new['value'] ?? null, 'Zzfin Cats & Dogs', 'a new original registered by the import is kept as written' );
			devorba_assert_eq( Store::translations_of( array( (int) ( $new['id'] ?? 0 ) ) )[ (int) ( $new['id'] ?? 0 ) ]['ru'] ?? null, 'Pisici & câini', 'with its translation' );
		}
	);
}

/* ------------------------------------------ Minor 2: cached plugin list */

/**
 * Write plugin files under WP_PLUGIN_DIR (relative path => contents); returns the created paths,
 * deepest first.
 */
function devorba_review_write_plugin( array $files ): array {
	$made = array();
	foreach ( $files as $relative => $contents ) {
		$path = WP_PLUGIN_DIR . '/' . $relative;
		if ( ! is_dir( dirname( $path ) ) ) {
			wp_mkdir_p( dirname( $path ) );
			$made[] = dirname( $path );
		}
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		array_unshift( $made, $path );
	}
	wp_cache_delete( 'plugins', 'plugins' );
	return $made;
}

function test_plugin_headers_are_cached() {
	devorba_test_langs();
	Sources::flush_installed();
	Store::register( 'zz-cached-domain', md5( 'Zz cached' ), 'Zz cached' );
	devorba_assert_eq( Sources::source_of( 'zz-cached-domain' ), 'other:zz-cached-domain', 'fixture: no plugin claims the domain yet' );
	devorba_assert( is_array( get_transient( Sources::PLUGINS_TRANSIENT ) ), 'the plugin headers are kept in a transient' );

	$made = devorba_review_write_plugin( array( 'zz-cached/zz-cached.php' => "<?php\n/**\n * Plugin Name: Zz Cached\n * Text Domain: zz-cached-domain\n */\n" ) );
	try {
		devorba_assert_eq( Sources::source_of( 'zz-cached-domain' ), 'other:zz-cached-domain', 'read once per request: the headers are not read again' );
		Sources::forget_request_cache();
		devorba_assert_eq( Sources::source_of( 'zz-cached-domain' ), 'plugin:zz-cached/zz-cached.php', 'a new plugin folder changes the plugins directory: the transient is rebuilt' );

		$cached                                          = get_transient( Sources::PLUGINS_TRANSIENT );
		$cached['plugins']['zz-cached/zz-cached.php']['Name'] = 'Zz From The Transient';
		set_transient( Sources::PLUGINS_TRANSIENT, $cached, HOUR_IN_SECONDS );
		Sources::forget_request_cache();
		devorba_assert_eq( Sources::find( 'plugin:zz-cached/zz-cached.php' )['label'] ?? null, 'Zz From The Transient (inactive)', 'the next request reads the transient, not the files' );

		foreach ( array( 'upgrader_process_complete', 'switch_theme' ) as $hook ) {
			devorba_assert( false !== has_action( $hook, array( Sources::class, 'flush_installed' ) ), $hook . ' drops the cache' );
		}
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'deleted_plugin' ) as $hook ) {
			set_transient( Sources::PLUGINS_TRANSIENT, $cached, HOUR_IN_SECONDS );
			Sources::forget_request_cache();
			Sources::find( 'plugin:zz-cached/zz-cached.php' );
			do_action( $hook, 'zz-cached/zz-cached.php', false );
			devorba_assert_eq( get_transient( Sources::PLUGINS_TRANSIENT ), false, $hook . ' drops the transient' );
			devorba_assert_eq( Sources::find( 'plugin:zz-cached/zz-cached.php' )['label'] ?? null, 'Zz Cached (inactive)', $hook . ' drops the request cache' );
		}
		activate_plugin( 'zz-cached/zz-cached.php', '', false, true );
		devorba_assert_eq( Sources::find( 'plugin:zz-cached/zz-cached.php' )['label'] ?? null, 'Zz Cached', 'the active state is read live' );
		deactivate_plugins( 'zz-cached/zz-cached.php', true );
	} finally {
		foreach ( $made as $path ) {
			is_dir( $path ) ? rmdir( $path ) : unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		wp_cache_delete( 'plugins', 'plugins' );
		Sources::flush_installed();
	}
}

/* ----------------------------------- Minor 3, 4, 9: the last scan ids */

function test_new_strings_todo_counts_what_is_still_untranslated() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$a = devorba_ar_string( 'Zzfin new a' );
	$b = devorba_ar_string( 'Zzfin new b' );
	$c = devorba_ar_string( 'Zzfin new c' );
	update_option( Scanner::LAST_SCAN_OPTION, array( 'time' => 5, 'source' => 'theme:x', 'new' => array( $a, $b, $c ) ), false );
	$todo = array_column( Stats::get()['todo'], null, 'code' );
	devorba_assert_eq( $todo['new_strings']['count'] ?? null, 3, 'three new strings, untranslated' );

	Store::set_translation( $a, 'en', 'A' );
	Store::set_translation( $a, 'ru', 'А' );
	Store::set_translation( $b, 'en', 'B' );
	Store::set_translation( $c, 'ro', 'C ro' );
	$todo = array_column( Stats::get()['todo'], null, 'code' );
	devorba_assert_eq( $todo['new_strings']['count'] ?? null, 2, 'a string translated in every active non-default language no longer counts' );
	devorba_assert( false !== strpos( $todo['new_strings']['label'], '2' ), 'nor in the label' );

	Store::set_translation( $b, 'ru', 'Б' );
	Store::set_translation( $c, 'en', 'C' );
	Store::set_translation( $c, 'ru', 'Ц' );
	devorba_assert( ! in_array( 'new_strings', array_column( Stats::get()['todo'], 'code' ), true ), 'the item is gone once they are all translated' );
}

function test_last_scan_payload_is_a_count() {
	devorba_test_langs();
	devorba_admin_user( 'editor' );
	$a = devorba_ar_string( 'Zzfin scan a' );
	$b = devorba_ar_string( 'Zzfin scan b' );
	devorba_ar_string( 'Zzfin scan old' );
	update_option( Scanner::LAST_SCAN_OPTION, array( 'time' => 7, 'source' => 'theme:x', 'new' => array( $a, $b ) ), false );
	devorba_assert_eq( devorba_ar_rest( 'GET', '/strings/sources' )->get_data()['lastScan'] ?? null, array( 'time' => 7, 'source' => 'theme:x', 'count' => 2 ), 'the last scan: time, source and count, no ids' );
	$r   = devorba_ar_rest( 'GET', '/strings', array( 'new' => true, 'per_page' => 100 ) );
	$ids = array_column( $r->get_data()['items'], 'id' );
	sort( $ids );
	devorba_assert_eq( $ids, array( $a, $b ), 'new=1 is still resolved on the server' );
}

function test_deleted_strings_leave_the_last_scan() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$a = devorba_ar_string( 'Zzfin prune a' );
	$b = devorba_ar_string( 'Zzfin prune b' );
	$c = devorba_ar_string( 'Zzfin prune c' );
	update_option( Scanner::LAST_SCAN_OPTION, array( 'time' => 9, 'source' => 'theme:x', 'new' => array( $a, $b, $c ) ), false );
	Store::delete( $a );
	devorba_assert_eq( get_option( Scanner::LAST_SCAN_OPTION )['new'] ?? null, array( $b, $c ), 'Store::delete prunes the id' );
	devorba_assert_eq( get_option( Scanner::LAST_SCAN_OPTION )['time'] ?? null, 9, 'and keeps the rest of the scan' );
	$r = devorba_ar_rest( 'POST', '/strings/delete', array( 'ids' => array( $b ) ) );
	devorba_assert_eq( $r->get_data()['deleted'] ?? null, 1, 'deleted through the route' );
	devorba_assert_eq( get_option( Scanner::LAST_SCAN_OPTION )['new'] ?? null, array( $c ), 'the route prunes them too' );
	devorba_assert_eq( devorba_ar_rest( 'GET', '/strings/sources' )->get_data()['lastScan']['count'] ?? null, 1, 'and the count follows' );
}

/* ------------------------------------------- Minor 5: POST delete alias */

function test_delete_strings_post_alias() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	$a = devorba_ar_string( 'Zzfin alias a' );
	$b = devorba_ar_string( 'Zzfin alias b' );
	$r = devorba_ar_rest( 'POST', '/strings/delete', array( 'ids' => array( $a, 999999999 ) ) );
	devorba_assert_eq( $r->get_status(), 200, 'POST /strings/delete' );
	devorba_assert_eq( $r->get_data()['deleted'] ?? null, 1, 'deletes like DELETE /strings' );
	devorba_assert( null === Store::find( 'default', md5( 'Zzfin alias a' ) ), 'gone' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'POST', '/strings/delete', array( 'ids' => array() ) ) ), 'rest_invalid_param', 'same args: an empty list is refused' );
	devorba_assert_eq( devorba_ar_code( devorba_ar_rest( 'POST', '/strings/delete', array() ) ), 'rest_missing_callback_param', 'same args: ids are required' );
	devorba_admin_user( 'editor' );
	devorba_assert_eq( devorba_ar_rest( 'POST', '/strings/delete', array( 'ids' => array( $b ) ) )->get_status(), 403, 'same permission: an editor is refused' );
	devorba_assert( null !== Store::find( 'default', md5( 'Zzfin alias b' ) ), 'and nothing is deleted' );
}

/* -------------------------------------- Minor 6: sources for an editor */

function test_editor_sees_only_sources_with_strings() {
	devorba_test_langs();
	global $wpdb;
	$wpdb->query( 'DELETE FROM ' . Store::translations_table() );
	$wpdb->query( 'DELETE FROM ' . Store::strings_table() );
	Store::flush_stats();
	delete_transient( Store::STATS_TRANSIENT );
	devorba_ar_string( 'Zzfin cf7', 'contact-form-7' );
	$ids = static function (): array {
		$out = array();
		foreach ( devorba_ar_rest( 'GET', '/strings/sources' )->get_data()['groups'] as $group ) {
			foreach ( $group['sources'] as $source ) {
				$out[ $source['id'] ] = (int) $source['count'];
			}
		}
		return $out;
	};
	devorba_admin_user( 'administrator' );
	$admin = $ids();
	devorba_assert( isset( $admin[ 'theme:' . get_stylesheet() ] ), 'an administrator sees the theme without strings (to scan it)' );
	devorba_admin_user( 'editor' );
	$editor = $ids();
	devorba_assert_eq( $editor, array( 'plugin:contact-form-7/wp-contact-form-7.php' => 1 ), 'an editor sees only the sources that have strings' );
}

/* ----------------------------------------- Minor 8: merged language names */

function test_language_names_are_merged() {
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_admin_user( 'administrator' );
	$settings                           = Settings::get();
	$settings['language_names']         = array( 'en' => 'Engleza', 'ru' => 'Rusa', 'de' => 'Germana' );
	$settings['language_display_names'] = array(
		'en' => array( 'ru' => 'Russian EN' ),
		'ru' => array( 'en' => 'Английский', 'ro' => 'Румынский' ),
	);
	Settings::update( $settings );
	$r = devorba_ar_rest(
		'POST',
		'/settings/languages',
		array(
			'language_names'         => array( 'en' => 'English!', 'ru' => '' ),
			'language_display_names' => array( 'ru' => array( 'en' => 'Англ.', 'ro' => '' ) ),
		)
	);
	devorba_assert_eq( $r->get_status(), 200, 'saved' );
	$saved = Settings::get();
	devorba_assert_eq( $saved['language_names'], array( 'en' => 'English!', 'de' => 'Germana' ), 'a name sent is set, one sent empty is removed, one not sent is kept' );
	devorba_assert_eq( $saved['language_display_names'], array( 'en' => array( 'ru' => 'Russian EN' ), 'ru' => array( 'en' => 'Англ.' ) ), 'display names: merged the same way' );
	$src = (string) file_get_contents( DEVORBA_PATH . 'includes/admin/class-settings-catalog.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	devorba_assert( false === strpos( $src, 'Replaced as a whole' ), 'no comment says the names are replaced as a whole' );
}
