<?php
/**
 * The plugin's row on the Plugins screen (Admin\PluginRow): the Settings action link, the
 * "View details" row link and the plugin-information window built from bundled data only.
 */

use DeVorba\Admin\PluginRow;

require_once __DIR__ . '/test-admin.php';

function devorba_plugin_row_api( $action, $slug ) {
	return PluginRow::plugins_api( false, $action, (object) array( 'slug' => $slug ) );
}

function test_plugin_row_settings_link_first_for_administrators() {
	devorba_admin_user( 'administrator' );
	$links = PluginRow::action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );
	devorba_assert_eq( count( $links ), 2, 'admin: one link added' );
	$first = reset( $links );
	devorba_assert( false !== strpos( $first, 'admin.php?page=devorba-settings' ), 'admin: first link opens DeVorbaWP Settings' );
	devorba_assert( false !== strpos( $first, '>Settings</a>' ), 'admin: first link is "Settings"' );
	devorba_assert_eq( array_key_last( $links ), 'deactivate', 'admin: core links kept after it' );
	devorba_assert( has_filter( 'plugin_action_links_' . plugin_basename( DEVORBA_FILE ), array( PluginRow::class, 'action_links' ) ) !== false, 'action links filter registered for the plugin file' );
}

function test_plugin_row_no_settings_link_for_editors() {
	devorba_admin_user( 'editor' );
	$in = array( 'deactivate' => '<a href="#">Deactivate</a>' );
	devorba_assert_eq( PluginRow::action_links( $in ), $in, 'editor: no Settings link' );
}

function test_plugin_row_view_details_link() {
	devorba_admin_user( 'administrator' );
	$meta = PluginRow::row_meta( array( 'Version 1' ), plugin_basename( DEVORBA_FILE ) );
	devorba_assert_eq( count( $meta ), 2, 'details link added' );
	$link = end( $meta );
	devorba_assert( false !== strpos( $link, 'class="thickbox open-plugin-details-modal"' ), 'thickbox classes as core' );
	devorba_assert( false !== strpos( $link, '>View details</a>' ), 'core "View details" label' );
	devorba_assert( false !== strpos( $link, 'aria-label="More information about DeVorbaWP"' ), 'core aria-label' );
	$args = devorba_admin_args( (string) preg_replace( '/^.*href="([^"]*)".*$/s', '$1', $link ) );
	devorba_assert_eq( $args['tab'] ?? '', 'plugin-information', 'opens plugin-information' );
	devorba_assert_eq( $args['plugin'] ?? '', 'devorbawp', 'for the devorbawp slug' );
	devorba_assert_eq( $args['TB_iframe'] ?? '', 'true', 'in a thickbox iframe' );

	$other = array( 'Version 2' );
	devorba_assert_eq( PluginRow::row_meta( $other, 'hello.php' ), $other, 'other plugins untouched' );
}

function test_plugin_row_no_second_details_link_when_core_adds_one() {
	devorba_admin_user( 'administrator' );
	$file = plugin_basename( DEVORBA_FILE );
	// Core adds its own "View details" once the update transient knows the plugin (slug set).
	$meta = array( 'Version 1', '<a href="x" class="thickbox open-plugin-details-modal">View details</a>' );
	devorba_assert_eq( PluginRow::row_meta( $meta, $file, array( 'slug' => 'devorbawp' ) ), $meta, 'slug known: core link kept, none added' );
	devorba_assert_eq( PluginRow::row_meta( $meta, $file, array() ), $meta, 'core link already present: none added' );
	devorba_assert_eq( count( PluginRow::row_meta( array( 'Version 1' ), $file, array( 'Name' => 'DeVorbaWP' ) ) ), 2, 'no slug: ours added' );
}

/**
 * The real Plugins screen row: the number of "View details" links, with the update transient
 * as given (null: no entry for the plugin; 'response' or 'no_update': entry filed there).
 */
function devorba_plugin_row_details_count( $where ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-plugins-list-table.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$file      = plugin_basename( DEVORBA_FILE );
	$transient = (object) array(
		'last_checked' => time(),
		'checked'      => array(),
		'response'     => array(),
		'no_update'    => array(),
		'translations' => array(),
	);
	if ( null !== $where ) {
		$transient->{$where}[ $file ] = (object) array(
			'id'          => 'devorba.rt.md/devorbawp',
			'slug'        => 'devorbawp',
			'plugin'      => $file,
			'new_version' => 'response' === $where ? '99.0.0' : DEVORBA_VERSION,
			'url'         => 'https://devorba.rt.md/',
			'package'     => '',
		);
	}
	$pre = static function () use ( $transient ) {
		return $transient;
	};
	add_filter( 'pre_site_transient_update_plugins', $pre );
	set_current_screen( 'plugins' );
	$GLOBALS['status'] = 'all';
	$GLOBALS['page']   = 1;
	try {
		$table = new WP_Plugins_List_Table( array( 'screen' => 'plugins' ) );
		$table->prepare_items();
		$row = null;
		foreach ( $table->items as $plugin_file => $plugin_data ) {
			if ( $file === $plugin_file ) {
				$row = array( $plugin_file, $plugin_data );
			}
		}
		devorba_assert( null !== $row, 'DeVorbaWP row listed' );
		ob_start();
		$table->single_row( $row );
		$html = (string) ob_get_clean();
	} finally {
		remove_filter( 'pre_site_transient_update_plugins', $pre );
		set_current_screen( 'front' );
	}
	return substr_count( $html, '>View details</a>' );
}

function test_plugin_row_exactly_one_details_link_in_every_state() {
	devorba_admin_user( 'administrator' );
	devorba_assert_eq( devorba_plugin_row_details_count( null ), 1, 'no update entry (e.g. right after an update): one link (ours)' );
	devorba_assert_eq( devorba_plugin_row_details_count( 'response' ), 1, 'update available: one link (core)' );
	devorba_assert_eq( devorba_plugin_row_details_count( 'no_update' ), 1, 'up to date, entry known: one link (core)' );
}

function test_plugin_row_no_details_link_without_install_plugins() {
	devorba_admin_user( 'editor' );
	$meta = array( 'Version 1' );
	devorba_assert_eq( PluginRow::row_meta( $meta, plugin_basename( DEVORBA_FILE ) ), $meta, 'editor: no details link' );
}

function test_plugins_api_leaves_other_slugs_and_actions_alone() {
	devorba_assert_eq( devorba_plugin_row_api( 'plugin_information', 'akismet' ), false, 'other slug untouched' );
	devorba_assert_eq( devorba_plugin_row_api( 'query_plugins', 'devorbawp' ), false, 'other action untouched' );
	devorba_assert_eq( PluginRow::plugins_api( false, 'plugin_information', array( 'slug' => 'devorbawp' ) ), false, 'non-object args untouched' );
	devorba_assert( false !== has_filter( 'plugins_api', array( PluginRow::class, 'plugins_api' ) ), 'plugins_api filter registered' );
}

function test_plugins_api_builds_the_details_without_network() {
	// Offline, the window is built from the bundled data. The only request allowed is the signed
	// manifest (made only once the release keys are in the plugin); never wordpress.org.
	$requests = 0;
	$block    = static function ( $pre, $args, $url ) use ( &$requests ) {
		if ( 0 !== strpos( (string) $url, 'https://devorba.rt.md/manifest-' ) ) {
			++$requests;
		}
		return new WP_Error( 'blocked', 'no network in this test' );
	};
	delete_site_transient( \DeVorba\Updater::cache_key() );
	if ( ! function_exists( 'plugins_api' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
	}
	add_filter( 'pre_http_request', $block, 1, 3 );
	try {
		$info = plugins_api( 'plugin_information', array( 'slug' => 'devorbawp' ) );
	} finally {
		remove_filter( 'pre_http_request', $block, 1 );
	}
	devorba_assert_eq( $requests, 0, 'no HTTP request but the signed manifest' );
	devorba_assert( is_object( $info ) && ! is_wp_error( $info ), 'plugins_api returns an object' );
	devorba_assert_eq( $info->name, 'DeVorbaWP', 'name' );
	devorba_assert_eq( $info->slug, 'devorbawp', 'slug' );
	devorba_assert_eq( $info->version, DEVORBA_VERSION, 'version' );
	devorba_assert_eq( $info->requires, '6.5', 'requires' );
	devorba_assert_eq( $info->requires_php, '7.4', 'requires_php' );
	devorba_assert_eq( $info->tested, PluginRow::tested( get_bloginfo( 'version' ) ), 'tested' );
	// A checkout has no release stamp (release.json is written into the release zip only): only the
	// changelog date is known, so the window shows no "Last updated" rather than a wrong time.
	if ( is_readable( DEVORBA_PATH . PluginRow::RELEASE_FILE ) ) {
		devorba_assert( (bool) preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} GMT$/', (string) ( $info->last_updated ?? '' ) ), 'last_updated is the release time' );
	} else {
		devorba_assert( ! isset( $info->last_updated ), 'no release time: no last_updated' );
	}
	devorba_assert_eq( $info->homepage, 'https://devorba.rt.md/', 'homepage' );
	devorba_assert( false !== strpos( $info->author, 'https://rt.md' ) && false !== strpos( $info->author, 'RT.md' ), 'author links RT.md' );
	devorba_assert_eq( $info->external, true, 'external' );
	devorba_assert_eq( array_keys( $info->sections ), array( 'description', 'installation', 'faq', 'screenshots', 'changelog' ), 'sections' );
	devorba_assert( false !== strpos( $info->sections['description'], 'WPML' ), 'description mentions WPML import' );
	devorba_assert( false !== strpos( $info->sections['faq'], 'WooCommerce' ), 'faq answers WooCommerce' );
	devorba_assert( false !== strpos( $info->sections['faq'], 'Yes, WooCommerce 8.9' ) && false === stripos( $info->sections['faq'], 'not yet' ), 'faq: WooCommerce supported since 0.7' );
	devorba_assert( false !== strpos( $info->sections['description'], 'WooCommerce products' ), 'description lists WooCommerce' );
	devorba_assert( false !== strpos( $info->sections['changelog'], '<h4>' . DEVORBA_VERSION ), 'changelog starts with the current version' );
	foreach ( $info->sections as $key => $html ) {
		devorba_assert_eq( wp_kses_post( $html ), $html, "section $key holds allowed HTML only" );
	}
}

function test_plugin_row_tested_covers_minor_releases() {
	$major = PluginRow::TESTED;
	devorba_assert_eq( PluginRow::tested( $major ), $major, 'same major' );
	devorba_assert_eq( PluginRow::tested( $major . '.5' ), $major . '.5', 'minor release of the tested major' );
	devorba_assert_eq( PluginRow::tested( $major . '.5-RC1' ), $major . '.5', 'pre-release suffix dropped' );
	devorba_assert_eq( PluginRow::tested( '99.0.1' ), $major, 'newer major: the tested one (WordPress warns)' );
	devorba_assert_eq( PluginRow::tested( '6.5.15' ), $major, 'older site: the tested one' );
	devorba_assert_eq( PluginRow::tested( $major . '0.1' ), $major, 'no prefix confusion (7.10 is not 7.1)' );
}

function test_plugin_row_changelog_parse_and_escape() {
	$readme  = "# X\n\n## Changelog\n\n### 1.2.0 (2026-01-02, things)\n\n**Note:** a <script>alert(1)</script> & `code`, see [docs](#docs) and [site](https://example.com/).\n\n- **Bold** item\n- other `x`\n\n### 1.1.0\n\n- old\n\n## After\n\n- not changelog\n";
	$entries = PluginRow::parse_changelog( $readme );
	devorba_assert_eq( count( $entries ), 2, 'two versions' );
	devorba_assert_eq( $entries[0]['version'], '1.2.0', 'version' );
	devorba_assert_eq( $entries[0]['date'], '2026-01-02', 'date from the heading' );
	devorba_assert_eq( $entries[1]['date'], '', 'no date' );
	devorba_assert_eq( PluginRow::release_date( $entries, '1.2.0' ), '2026-01-02', 'release date of a version' );
	devorba_assert_eq( PluginRow::release_date( $entries, '9.9' ), '', 'unknown version: no date' );
	$html = PluginRow::changelog_html( $entries );
	devorba_assert( false === strpos( $html, '<script' ), 'script escaped' );
	devorba_assert( false !== strpos( $html, '&lt;script&gt;' ), 'shown as text' );
	devorba_assert( false !== strpos( $html, '<h4>1.2.0 – 2026-01-02</h4>' ), 'heading with date' );
	devorba_assert( false !== strpos( $html, '<li><strong>Bold</strong> item</li>' ), 'bold in a list item' );
	devorba_assert( false !== strpos( $html, '<code>code</code>' ), 'inline code' );
	devorba_assert( false !== strpos( $html, 'see docs and' ), 'README anchor links become text' );
	devorba_assert( false !== strpos( $html, '<a href="https://example.com/">site</a>' ), 'web links kept' );
	devorba_assert( false === strpos( $html, 'not changelog' ), 'stops at the next section' );
	devorba_assert_eq( PluginRow::parse_changelog( "# no changelog\n" ), array(), 'no section: nothing' );
}

function test_plugin_readme_has_the_current_version_with_a_date() {
	$entries = PluginRow::parse_changelog( (string) file_get_contents( DEVORBA_PATH . 'README.md' ) );
	devorba_assert( ! empty( $entries ), 'README has a changelog' );
	devorba_assert_eq( $entries[0]['version'] ?? '', DEVORBA_VERSION, 'first changelog entry is DEVORBA_VERSION' );
	devorba_assert( '' !== PluginRow::release_date( $entries, DEVORBA_VERSION ), 'current version has a release date' );
}

function test_plugin_header_description_and_uri() {
	if ( ! function_exists( 'get_plugin_data' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$data = get_plugin_data( DEVORBA_FILE, false, false );
	devorba_assert_eq( $data['PluginURI'], 'https://devorba.rt.md/', 'Plugin URI' );
	devorba_assert_eq( $data['UpdateURI'], 'https://devorba.rt.md/', 'Update URI kept' );
	devorba_assert( false !== strpos( $data['Description'], 'WPML' ) && strlen( $data['Description'] ) <= 300, 'Description mentions WPML, at most 300 characters' );
	devorba_assert_eq( $data['Version'], DEVORBA_VERSION, 'header version = DEVORBA_VERSION' );
}

function test_plugin_row_screenshots_section() {
	$info = PluginRow::info( array( 'version' => DEVORBA_VERSION, 'changelog' => array() ) );
	devorba_assert( isset( $info->sections['screenshots'] ), 'screenshots section' );
	$html = $info->sections['screenshots'];
	devorba_assert_eq( substr_count( $html, '<li>' ), 7, 'seven screenshots' );
	$base = 'https://devorba.rt.md/assets/shots/';
	devorba_assert_eq( preg_match_all( '#<img [^>]*src="(https://devorba\.rt\.md/assets/shots/[a-z-]+\.webp)"#', $html, $m ), 7, 'https images under the shots folder' );
	foreach ( array( 'overview', 'strings', 'settings-languages', 'settings-switcher', 'editor-metabox', 'posts-list', 'front-en' ) as $name ) {
		devorba_assert( false !== strpos( $html, '<a href="' . $base . $name . '.webp"><img ' ) && false !== strpos( $html, 'src="' . $base . $name . '.webp"' ), "$name is a linked image" );
	}
	devorba_assert_eq( substr_count( $html, '<p>' ), 7, 'a caption for each' );
	devorba_assert( false !== strpos( $html, '<p>Overview. How much is translated in each language and what you still have to do.</p>' ), 'caption text' );
	devorba_assert( 0 === strpos( $html, '<ol>' ), 'ordered list' );
	// Core filters the sections again with its own list (img: src, class, alt only).
	$core = wp_kses(
		$html,
		array(
			'a'   => array( 'href' => array(), 'title' => array(), 'target' => array() ),
			'p'   => array(),
			'ol'  => array(),
			'li'  => array(),
			'img' => array( 'src' => array(), 'class' => array(), 'alt' => array() ),
		)
	);
	devorba_assert_eq( substr_count( $core, ' src="' . $base ), 7, 'core keeps the images' );
	devorba_assert_eq( substr_count( $core, '<a href="' . $base ), 7, 'core keeps the links' );
	devorba_assert( false !== strpos( $core, 'alt="' ), 'core keeps alt' );
	devorba_assert_eq( substr_count( wp_kses_post( $html ), ' src="' . $base ), 7, 'wp_kses_post keeps the images' );
}

function test_plugin_header_description_translated() {
	if ( ! function_exists( 'get_plugin_data' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$data = get_plugin_data( DEVORBA_FILE, false, false );
	foreach ( array( 'ro_RO', 'ru_RU' ) as $locale ) {
		$domain = 'devorba-test-desc-' . $locale;
		load_textdomain( $domain, DEVORBA_PATH . 'languages/devorba-' . $locale . '.mo' );
		$translated = translate( $data['Description'], $domain ); // phpcs:ignore WordPress.WP.I18n
		unload_textdomain( $domain );
		devorba_assert( $translated !== $data['Description'] && '' !== $translated, "$locale translates the header Description" );
	}
}

function devorba_plugin_row_stamp( string $json ): string {
	$file = get_temp_dir() . 'devorba-release-' . wp_generate_password( 8, false ) . '.json';
	file_put_contents( $file, $json );
	return $file;
}

function test_plugin_row_bundled_release_time() {
	$ok = devorba_plugin_row_stamp( '{"version":"1.2.3","released":"2026-12-14T13:42:11Z"}' );
	try {
		devorba_assert_eq( PluginRow::bundled_release( $ok, '1.2.3' ), '2026-12-14 13:42:11 GMT', 'the release time of the stamp, in GMT' );
		devorba_assert_eq( strtotime( PluginRow::bundled_release( $ok, '1.2.3' ) ), gmmktime( 13, 42, 11, 12, 14, 2026 ), 'core reads the exact time' );
		devorba_assert_eq( PluginRow::bundled_release( $ok, '1.2.4' ), '', 'a stamp of another version is ignored' );
	} finally {
		unlink( $ok );
	}
	foreach ( array( '{"version":"1.2.3","released":"2026-12-14"}', '{"version":"1.2.3"}', 'junk', '["1.2.3"]', '{"version":"1.2.3","released":"tomorrow"}' ) as $json ) {
		$file = devorba_plugin_row_stamp( $json );
		try {
			devorba_assert_eq( PluginRow::bundled_release( $file, '1.2.3' ), '', 'no usable time: ' . $json );
		} finally {
			unlink( $file );
		}
	}
	devorba_assert_eq( PluginRow::bundled_release( '/nonexistent/release.json', '1.2.3' ), '', 'no stamp' );
}

function test_plugin_row_window_omits_a_date_without_time() {
	$base = array( 'version' => '1.2.3', 'changelog' => array(), 'requires' => '6.5', 'requires_php' => '7.4', 'tested' => PluginRow::TESTED );
	$info = PluginRow::info( $base + array( 'released' => '2026-12-14' ) );
	devorba_assert( ! isset( $info->last_updated ), 'a date alone (midnight UTC): no last_updated' );
	$info = PluginRow::info( $base + array( 'released' => '' ) );
	devorba_assert( ! isset( $info->last_updated ), 'no date: no last_updated' );
	$info = PluginRow::info( $base + array( 'released' => '2026-12-14 13:42:11 GMT' ) );
	devorba_assert_eq( $info->last_updated ?? null, '2026-12-14 13:42:11 GMT', 'a date and time: last_updated' );
}

function test_plugin_row_details_without_offer_use_the_bundled_time() {
	$file = DEVORBA_PATH . PluginRow::RELEASE_FILE;
	if ( file_exists( $file ) ) {
		devorba_assert( false, 'release.json must not be in the checkout (it is written into the release zip)' );
		return;
	}
	$block = static function () {
		return new WP_Error( 'blocked', 'no network in this test' );
	};
	delete_site_transient( \DeVorba\Updater::cache_key() );
	add_filter( 'pre_http_request', $block, 1, 3 );
	try {
		devorba_assert( ! isset( PluginRow::info( PluginRow::details() )->last_updated ), 'no stamp: no last_updated' );
		file_put_contents( $file, wp_json_encode( array( 'version' => DEVORBA_VERSION, 'released' => '2026-12-14T13:42:11Z' ) ) );
		$details = PluginRow::details();
		devorba_assert_eq( $details['released'], '2026-12-14 13:42:11 GMT', 'no offer: the bundled release time' );
		devorba_assert_eq( PluginRow::info( $details )->last_updated ?? null, '2026-12-14 13:42:11 GMT', 'the window shows it' );
	} finally {
		remove_filter( 'pre_http_request', $block, 1 );
		if ( file_exists( $file ) ) {
			unlink( $file );
		}
	}
}
