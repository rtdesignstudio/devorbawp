<?php
/**
 * Setting adjust_ids (WPML's "Adjust IDs for multilingual functionality", auto_adjust_ids):
 * links that themes and plugins build to an element in another language point at its
 * translation in the current language; DeVorbaWP's own callers keep each element's own URL.
 * Found by a pilot migration.
 */
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Import\Steps\SettingsStep;
use DeVorba\Import\Engine;
use DeVorba\Tests\Wpml\Seed;

require_once __DIR__ . '/../fixtures/wpml/class-seed.php';

function devorba_adjust_on( bool $on = true ): void {
	Settings::update( array_merge( Settings::get(), array( 'adjust_ids' => $on ? 1 : 0 ) ) );
}

/**
 * Pages and categories in ro with en translations (one draft), one ro page without.
 *
 * @return array<string,int>
 */
function devorba_adjust_fixture(): array {
	devorba_test_langs();
	$f             = array();
	$f['priv_ro']  = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'confidentialitate', 'post_title' => 'Confidențialitate' ), 'ro' );
	$f['priv_en']  = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'privacy', 'post_title' => 'Privacy' ), 'en' );
	Translations::set( 'post_page', $f['priv_en'], 'en', (int) Translations::row( 'post_page', $f['priv_ro'] )['group_id'], 'ro' );
	$f['only_ro']  = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'doar-ro', 'post_title' => 'Doar RO' ), 'ro' );
	$f['draft_ro'] = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'ciorna', 'post_title' => 'Ciornă' ), 'ro' );
	$f['draft_en'] = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'draft-en', 'post_title' => 'Draft', 'post_status' => 'draft' ), 'en' );
	Translations::set( 'post_page', $f['draft_en'], 'en', (int) Translations::row( 'post_page', $f['draft_ro'] )['group_id'], 'ro' );
	$ro           = wp_insert_term( 'Anunturi', 'category', array( 'slug' => 'anunturi' ) );
	$en           = wp_insert_term( 'Announcements', 'category', array( 'slug' => 'announcements' ) );
	$f['cat_ro']  = (int) $ro['term_id'];
	$f['cat_en']  = (int) $en['term_id'];
	Translations::set( 'tax_category', devorba_test_tt( $f['cat_ro'], 'category' ), 'ro' );
	Translations::set( 'tax_category', devorba_test_tt( $f['cat_en'], 'category' ), 'en', (int) Translations::row( 'tax_category', devorba_test_tt( $f['cat_ro'], 'category' ) )['group_id'], 'ro' );
	return $f;
}

function test_adjust_ids_setting_default_and_sanitized() {
	devorba_assert_eq( Settings::defaults()['adjust_ids'], 0, 'off by default (sites that never imported from WPML)' );
	Settings::update( array_merge( Settings::get(), array( 'adjust_ids' => 'yes' ) ) );
	devorba_assert_eq( Settings::get()['adjust_ids'], 1, 'stored as 1' );
	Settings::update( array_merge( Settings::get(), array( 'adjust_ids' => '' ) ) );
	devorba_assert_eq( Settings::get()['adjust_ids'], 0, 'stored as 0' );
}

function test_adjust_ids_imported_from_wpml() {
	Seed::site( array( 'ro', 'en' ), array( 'auto_adjust_ids' => 1 ) );
	SettingsStep::run( Engine::defaults(), 200 );
	devorba_assert_eq( Settings::get()['adjust_ids'], 1, 'auto_adjust_ids 1 -> adjust_ids 1' );
	// The icl_languages rows are already seeded (inserting them again is a duplicate key):
	// only the WPML settings change.
	Seed::options( array( 'auto_adjust_ids' => 0 ) );
	SettingsStep::run( Engine::defaults(), 200 );
	devorba_assert_eq( Settings::get()['adjust_ids'], 0, 'auto_adjust_ids 0 -> adjust_ids 0' );
}

function test_adjust_ids_off_keeps_own_permalinks() {
	$f = devorba_adjust_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_permalink( $f['priv_ro'] ), home_url_raw( '/confidentialitate/' ), 'off: a ro post keeps its own permalink on /en/' );
}

function test_adjust_ids_post_links_on_front_end() {
	$f = devorba_adjust_fixture();
	devorba_adjust_on();
	wp_set_current_user( 0 );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_permalink( $f['priv_ro'] ), home_url_raw( '/en/privacy/' ), 'ro post on /en/ links to its en translation' );
	devorba_assert_eq( get_page_link( $f['priv_ro'] ), home_url_raw( '/en/privacy/' ), 'get_page_link too' );
	devorba_assert_eq( get_permalink( $f['only_ro'] ), home_url_raw( '/doar-ro/' ), 'no en translation: the ro permalink' );
	devorba_assert_eq( get_permalink( $f['draft_ro'] ), home_url_raw( '/ciorna/' ), 'an unpublished translation is not linked for visitors' );
	devorba_assert_eq( get_permalink( $f['priv_en'] ), home_url_raw( '/en/privacy/' ), 'a post in the current language is unchanged' );
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( get_permalink( $f['priv_en'] ), home_url_raw( '/confidentialitate/' ), 'en post in the default language links to its ro translation' );
}

function test_adjust_ids_term_links_on_front_end() {
	$f = devorba_adjust_fixture();
	devorba_adjust_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_term_link( $f['cat_ro'], 'category' ), get_term_link( get_term( $f['cat_en'] ) ), 'ro category on /en/ links to its en translation' );
	devorba_assert( false !== strpos( (string) get_term_link( $f['cat_ro'], 'category' ), '/en/' ), 'the en term link is under /en/' );
}

function test_adjust_ids_not_in_admin_or_rest() {
	$f = devorba_adjust_fixture();
	devorba_adjust_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	set_current_screen( 'edit-page' );
	devorba_assert_eq( get_permalink( $f['priv_ro'] ), home_url_raw( '/confidentialitate/' ), 'admin: own permalink' );
	unset( $GLOBALS['current_screen'] );
	devorba_test_request( home_url_raw( '/en/?rest_route=/wp/v2/pages' ) );
	devorba_assert_eq( get_permalink( $f['priv_ro'] ), home_url_raw( '/confidentialitate/' ), 'REST: own permalink' );
}

function test_adjust_ids_internal_callers_keep_own_urls() {
	$f = devorba_adjust_fixture();
	devorba_adjust_on();
	devorba_test_go( home_url_raw( '/en/privacy/' ) );
	devorba_assert( is_page( $f['priv_en'] ), 'setup: the en page is queried' );

	$urls = \DeVorba\Core\Front::element_urls( get_post( $f['priv_en'] ) );
	devorba_assert_eq( $urls['ro'] ?? null, home_url_raw( '/confidentialitate/' ), 'hreflang/switcher URLs: ro stays ro' );
	devorba_assert_eq( $urls['en'] ?? null, home_url_raw( '/en/privacy/' ), 'hreflang/switcher URLs: en' );
	$items = array();
	foreach ( devorba_get_switcher_items() as $item ) {
		$items[ $item['code'] ] = $item['url'];
	}
	devorba_assert_eq( $items['ro'] ?? null, home_url_raw( '/confidentialitate/' ), 'switcher: ro item' );
	$langs = icl_get_languages( 'skip_missing=0' );
	devorba_assert_eq( $langs['ro']['url'] ?? null, home_url_raw( '/confidentialitate/' ), 'icl_get_languages: ro url' );
	devorba_assert_eq( devorba_translate_url( home_url_raw( '/en/privacy/' ), 'ro' ), home_url_raw( '/confidentialitate/' ), 'devorba_translate_url to ro' );
	devorba_assert_eq( \DeVorba\Core\Links::post_translation( $f['priv_en'], 'ro' ), home_url_raw( '/confidentialitate/' ), 'Links::post_translation to ro' );
	devorba_assert_eq( apply_filters( 'wpml_permalink', home_url_raw( '/en/privacy/' ), 'ro', true ), home_url_raw( '/confidentialitate/' ), 'wpml_permalink (full) to ro' );
	$cat_urls = \DeVorba\Core\Front::element_urls( get_term( $f['cat_en'] ) );
	devorba_assert( false === strpos( (string) ( $cat_urls['ro'] ?? '' ), '/en/' ), 'term hreflang URL: ro stays ro' );

	$GLOBALS['wp_query']->set( 'sitemap', 'posts' );
	devorba_assert_eq( get_permalink( $f['priv_ro'] ), home_url_raw( '/confidentialitate/' ), 'core sitemap: each element at its own URL' );
	$GLOBALS['wp_query']->set( 'sitemap', '' );

	$sample = new ReflectionMethod( \DeVorba\Import\Verify::class, 'sample' );
	$sample->setAccessible( true );
	foreach ( (array) $sample->invoke( null, 'ro' ) as $url ) {
		devorba_assert( false === strpos( (string) $url, '/en/' ), 'import verify samples ro elements at their ro URL: ' . $url );
	}
}

/**
 * ACF fields of every link kind on the en translation of a ro post.
 *
 * @return array<string,int>
 */
function devorba_adjust_acf_fixture(): array {
	$f = devorba_adjust_fixture();
	devorba_acf_test_group(
		'group_devorba_adj',
		array(
			array( 'key' => 'field_adj_url', 'label' => 'u', 'name' => 'adj_url', 'type' => 'url' ),
			array( 'key' => 'field_adj_link', 'label' => 'l', 'name' => 'adj_link', 'type' => 'link', 'return_format' => 'array' ),
			array( 'key' => 'field_adj_text', 'label' => 'w', 'name' => 'adj_text', 'type' => 'wysiwyg' ),
			array( 'key' => 'field_adj_area', 'label' => 't', 'name' => 'adj_area', 'type' => 'textarea', 'new_lines' => '' ),
			array( 'key' => 'field_adj_page', 'label' => 'p', 'name' => 'adj_page', 'type' => 'page_link', 'allow_null' => 1 ),
		)
	);
	$host = devorba_test_post( array( 'post_title' => 'Host EN' ), 'en' );
	$ro   = home_url_raw( '/confidentialitate/' );
	$meta = array(
		'adj_url'  => $ro,
		'adj_link' => array( 'url' => $ro . '#cookies', 'title' => 'Privacy', 'target' => '' ),
		'adj_text' => '<p>See <a href="' . $ro . '#cups">our page</a>, <a href="/doar-ro/">only ro</a>, <a href="https://example.org/confidentialitate/">elsewhere</a>, <a href="#top">top</a> and <a href="' . home_url_raw( '/wp-content/uploads/a.pdf' ) . '">a file</a>.</p>',
		'adj_area' => 'Read <a href="' . $ro . '">this</a>.',
		'adj_page' => (string) $f['priv_ro'],
	);
	foreach ( $meta as $key => $value ) {
		update_post_meta( $host, $key, $value );
		update_post_meta( $host, '_' . $key, 'field_' . str_replace( 'adj_', 'adj_', $key ) );
	}
	$f['host'] = $host;
	return $f;
}

function test_adjust_ids_acf_field_links() {
	$f = devorba_adjust_acf_fixture();
	devorba_adjust_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	$en = home_url_raw( '/en/privacy/' );
	devorba_assert_eq( get_field( 'adj_url', $f['host'] ), $en, 'url field: the translation in the holder\'s language' );
	$link = get_field( 'adj_link', $f['host'] );
	devorba_assert_eq( $link['url'] ?? null, $en . '#cookies', 'link field: translated, fragment kept' );
	devorba_assert_eq( $link['title'] ?? null, 'Privacy', 'link field: title kept' );
	$text = (string) get_field( 'adj_text', $f['host'], false );
	devorba_assert( false !== strpos( $text, 'href="' . $en . '#cups"' ), 'wysiwyg: internal link translated, fragment kept' );
	devorba_assert( false !== strpos( $text, 'href="/doar-ro/"' ), 'wysiwyg: a link without translation is kept' );
	devorba_assert( false !== strpos( $text, 'href="https://example.org/confidentialitate/"' ), 'wysiwyg: external link kept' );
	devorba_assert( false !== strpos( $text, 'href="#top"' ), 'wysiwyg: anchor kept' );
	devorba_assert( false !== strpos( $text, '/wp-content/uploads/a.pdf"' ), 'wysiwyg: media link kept' );
	devorba_assert( false !== strpos( (string) get_field( 'adj_area', $f['host'] ), 'href="' . $en . '"' ), 'textarea: internal link translated' );
	devorba_assert_eq( get_field( 'adj_page', $f['host'] ), $en, 'page_link: get_permalink adjusted' );
	devorba_assert_eq( get_post_meta( $f['host'], 'adj_url', true ), home_url_raw( '/confidentialitate/' ), 'the stored value is unchanged' );
}

function test_adjust_ids_acf_untouched_when_off_or_in_admin() {
	$f = devorba_adjust_acf_fixture();
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_field( 'adj_url', $f['host'] ), home_url_raw( '/confidentialitate/' ), 'setting off: url field as stored' );
	devorba_adjust_on();
	acf_flush_value_cache( $f['host'] );
	set_current_screen( 'post' );
	devorba_assert_eq( get_field( 'adj_url', $f['host'] ), home_url_raw( '/confidentialitate/' ), 'admin: url field as stored' );
	unset( $GLOBALS['current_screen'] );
}

/* ---------------------------------------------------------------- review fixes */

function test_adjust_ids_comment_post_follows_the_commented_post() {
	$f = devorba_adjust_fixture();
	devorba_adjust_on();
	$post_en = devorba_test_post( array( 'post_name' => 'news-en', 'post_title' => 'News EN' ), 'en' );
	$post_ro = devorba_test_post( array( 'post_name' => 'stiri-ro', 'post_title' => 'Stiri RO' ), 'ro' );
	Translations::set( 'post_post', $post_en, 'en', (int) Translations::row( 'post_post', $post_ro )['group_id'], 'ro' );
	$comment = (int) wp_insert_comment( array( 'comment_post_ID' => $post_en, 'comment_content' => 'Hi', 'comment_approved' => 1, 'comment_author_email' => 'a@example.org' ) );

	$pagenow             = $GLOBALS['pagenow'] ?? 'index.php';
	$GLOBALS['pagenow']  = 'wp-comments-post.php';
	devorba_test_request( home_url_raw( '/wp-comments-post.php' ) );
	$_POST['comment_post_ID'] = (string) $post_en;
	\DeVorba\Core\Context::reset();
	devorba_assert_eq( \DeVorba\Core\Context::current(), 'en', 'wp-comments-post.php: the language of the commented post' );
	devorba_assert_eq( get_comment_link( $comment ), get_permalink( $post_en ) . '#comment-' . $comment, 'redirect after commenting: the en post' );
	devorba_assert( 0 === strpos( get_comment_link( $comment ), home_url_raw( '/en/' ) ), 'the comment link is under /en/' );

	$text = '';
	$grab = static function ( $t ) use ( &$text ) {
		$text = (string) $t;
		return $t;
	};
	add_filter( 'comment_notification_text', $grab );
	add_filter( 'pre_wp_mail', '__return_true' );
	add_filter( 'comment_notification_recipients', static function () { return array( 'author@example.org' ); } );
	wp_notify_postauthor( $comment );
	devorba_assert( false !== strpos( $text, home_url_raw( '/en/news-en/' ) ), 'notification links the en post' );

	$_POST['comment_post_ID'] = 'abc';
	\DeVorba\Core\Context::reset();
	devorba_assert_eq( \DeVorba\Core\Context::current(), 'ro', 'an invalid comment_post_ID falls back to the request language' );
	$_POST['comment_post_ID'] = '99999999';
	\DeVorba\Core\Context::reset();
	devorba_assert_eq( \DeVorba\Core\Context::current(), 'ro', 'a missing post falls back to the request language' );
	$GLOBALS['pagenow'] = $pagenow;
}

function test_adjust_ids_never_in_cron_or_cli() {
	$f = devorba_adjust_acf_fixture();
	devorba_adjust_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	add_filter( 'wp_doing_cron', '__return_true' );
	devorba_assert_eq( get_permalink( $f['priv_ro'] ), home_url_raw( '/confidentialitate/' ), 'cron: own permalink' );
	devorba_assert_eq( get_field( 'adj_url', $f['host'] ), home_url_raw( '/confidentialitate/' ), 'cron: ACF url as stored' );
	remove_filter( 'wp_doing_cron', '__return_true' );
	acf_flush_value_cache( $f['host'] );

	$uri                    = $_SERVER['REQUEST_URI'];
	$_SERVER['REQUEST_URI'] = '';
	devorba_assert_eq( get_permalink( $f['priv_ro'] ), home_url_raw( '/confidentialitate/' ), 'CLI (empty REQUEST_URI): own permalink' );
	devorba_assert_eq( get_field( 'adj_url', $f['host'] ), home_url_raw( '/confidentialitate/' ), 'CLI: ACF url as stored' );
	$_SERVER['REQUEST_URI'] = $uri;
	acf_flush_value_cache( $f['host'] );

	add_filter( 'wp_doing_ajax', '__return_true' );
	devorba_assert_eq( get_permalink( $f['priv_ro'] ), home_url_raw( '/en/privacy/' ), 'AJAX: adjusted, as WPML does' );
	devorba_assert_eq( get_field( 'adj_url', $f['host'] ), home_url_raw( '/confidentialitate/' ), 'AJAX: ACF url as stored (a loaded value may be saved back)' );
	remove_filter( 'wp_doing_ajax', '__return_true' );
}

function test_adjust_ids_sample_permalink_keeps_placeholder() {
	devorba_adjust_fixture();
	devorba_adjust_on();
	$ro = devorba_test_post( array( 'post_name' => 'articol', 'post_title' => 'Articol' ), 'ro' );
	$en = devorba_test_post( array( 'post_name' => 'article', 'post_title' => 'Article' ), 'en' );
	Translations::set( 'post_post', $en, 'en', (int) Translations::row( 'post_post', $ro )['group_id'], 'ro' );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( get_permalink( $ro ), home_url_raw( '/en/article/' ), 'setup: adjusted' );
	devorba_assert_eq( get_permalink( $ro, true ), home_url_raw( '/en/%postname%/' ), 'leavename passed through: %postname% kept' );
}

function test_acf_links_already_in_the_language_skip_resolution() {
	$f = devorba_adjust_acf_fixture();
	devorba_adjust_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	global $wpdb;
	$before = $wpdb->num_queries;
	$text   = \DeVorba\Integrations\Acf\LoadLinks::convert_text( '<a href="' . home_url_raw( '/en/privacy/' ) . '">x</a><a href="' . home_url_raw( '/en/nowhere-at-all/' ) . '">y</a>', 'en' );
	devorba_assert_eq( $wpdb->num_queries - $before, 0, 'URLs already under /en/ are not resolved (no query)' );
	devorba_assert( false !== strpos( $text, home_url_raw( '/en/nowhere-at-all/' ) ), 'and are kept' );
}

/**
 * Review of the fast path: a query-ID link (?p=, ?page_id=) carries no language prefix, so
 * the path alone does not tell its language; it must still be resolved.
 */
function test_acf_query_id_links_are_still_resolved() {
	$f = devorba_adjust_acf_fixture();
	devorba_adjust_on();
	devorba_test_go( home_url_raw( '/en/' ) );
	$text = \DeVorba\Integrations\Acf\LoadLinks::convert_text( '<a href="' . home_url_raw( '/en/?page_id=' . $f['priv_ro'] ) . '">x</a>', 'en' );
	devorba_assert( false !== strpos( $text, 'href="' . home_url_raw( '/en/privacy/' ) . '"' ), '/en/?page_id=<ro id> on an en page becomes the en translation' );
	devorba_test_go( home_url_raw( '/' ) );
	$text  = \DeVorba\Integrations\Acf\LoadLinks::convert_text( '<a href="' . home_url_raw( '/?page_id=' . $f['priv_en'] ) . '">y</a>', 'ro' );
	devorba_assert( false !== strpos( $text, 'href="' . home_url_raw( '/confidentialitate/' ) . '"' ), '/?page_id=<en id> on a ro page becomes the ro translation' );
}
