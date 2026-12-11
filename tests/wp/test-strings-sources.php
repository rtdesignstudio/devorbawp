<?php
/**
 * String sources: text domains grouped into the active theme, WordPress, plugins and other.
 */

use DeVorba\Strings\Sources;
use DeVorba\Strings\Store;

/**
 * The source $id from Sources::all(), with its group: [ 'group' => ..., 'source' => ... ] or null.
 */
function devorba_sources_find( array $groups, string $id ): ?array {
	foreach ( $groups as $group ) {
		foreach ( $group['sources'] as $source ) {
			if ( $id === $source['id'] ) {
				return array(
					'group'  => $group['group'],
					'source' => $source,
				);
			}
		}
	}
	return null;
}

/**
 * Count the queries that read the strings tables while $fn runs.
 */
function devorba_sources_count_string_queries( callable $fn ): int {
	global $wpdb;
	$count   = 0;
	$strings = Store::strings_table();
	$watch   = static function ( $sql ) use ( &$count, $strings ) {
		// The table name, not the devorba_strings_* options (the version, the stats transient).
		if ( 0 === stripos( ltrim( (string) $sql ), 'SELECT' ) && preg_match( '/\b' . preg_quote( $strings, '/' ) . '\b/', (string) $sql ) ) {
			$count++;
		}
		return $sql;
	};
	add_filter( 'query', $watch );
	$fn();
	remove_filter( 'query', $watch );
	return $count;
}

function test_sources_group_theme_core_site_plugins() {
	devorba_test_langs();
	$theme        = wp_get_theme();
	$theme_domain = (string) $theme->get( 'TextDomain' );
	$theme_domain = '' !== $theme_domain ? $theme_domain : get_stylesheet();
	Store::register( 'default', md5( 'Zz core' ), 'Zz core' );
	Store::register( 'admin_texts_blogname', 'blogname', 'Zz site' );
	Store::register( $theme_domain, md5( 'Zz theme' ), 'Zz theme' );
	Store::register( 'contact-form-7', md5( 'Zz plugin' ), 'Zz plugin' );

	$groups = Sources::all();
	devorba_assert_eq( array_column( $groups, 'group' ), array( 'theme', 'wordpress', 'plugins', 'other' ), 'groups in order: theme, WordPress, plugins, other' );
	devorba_assert_eq( array_column( $groups, 'label' ), array( 'Theme', 'WordPress', 'Plugins', 'Other' ), 'group labels' );

	$core = devorba_sources_find( $groups, 'wordpress:core' );
	devorba_assert_eq( $core['group'] ?? null, 'wordpress', 'core is in the WordPress group' );
	devorba_assert_eq( $core['source']['label'] ?? null, 'WordPress core', 'core label' );
	devorba_assert_eq( $core['source']['domains'] ?? null, array( 'default' ), 'core is the default domain' );

	$site = devorba_sources_find( $groups, 'wordpress:site' );
	devorba_assert_eq( $site['group'] ?? null, 'wordpress', 'site settings are in the WordPress group' );
	devorba_assert_eq( $site['source']['label'] ?? null, 'Site settings', 'site settings label' );
	devorba_assert( in_array( 'admin_texts_blogname', $site['source']['domains'] ?? array(), true ), 'admin texts are site settings' );
	foreach ( array( 'WP', 'WordPress', 'Widgets' ) as $domain ) {
		devorba_assert( in_array( $domain, Sources::domains_of( 'wordpress:site' ), true ), $domain . ' is a site settings domain' );
	}

	$own = devorba_sources_find( $groups, 'theme:' . get_stylesheet() );
	devorba_assert_eq( $own['group'] ?? null, 'theme', 'the active theme is in the theme group' );
	devorba_assert_eq( $own['source']['label'] ?? null, $theme->get( 'Name' ), 'theme label is its name' );
	devorba_assert_eq( $own['source']['domains'] ?? null, array( $theme_domain ), 'theme domain from its header' );

	$plugin = devorba_sources_find( $groups, 'plugin:contact-form-7/wp-contact-form-7.php' );
	devorba_assert_eq( $plugin['group'] ?? null, 'plugins', 'an active plugin is in the plugins group' );
	devorba_assert_eq( $plugin['source']['label'] ?? null, 'Contact Form 7', 'plugin label is its name' );
	devorba_assert_eq( $plugin['source']['domains'] ?? null, array( 'contact-form-7', 'wp-contact-form-7' ), 'no Text Domain header: the plugin folder, then the main file name' );
	devorba_assert_eq( Sources::domains_of( 'plugin:contact-form-7/wp-contact-form-7.php' ), array( 'contact-form-7', 'wp-contact-form-7' ), 'domains_of a plugin' );
	devorba_assert_eq( Sources::domains_of( 'wordpress:core' ), array( 'default' ), 'domains_of core' );
	devorba_assert_eq( Sources::domains_of( 'plugin:no-such/plugin.php' ), array(), 'unknown source: no domains' );
	devorba_assert_eq( Sources::domains_of( 'nonsense' ), array(), 'malformed source id: no domains' );

	// The labels are translated in the shipped catalogs.
	foreach ( array( 'ro_RO' => array( 'Nucleul WordPress', 'Setările site-ului' ), 'ru_RU' => array( 'Ядро WordPress', 'Настройки сайта' ) ) as $locale => $expected ) {
		$domain = 'devorba-test-sources-' . $locale;
		load_textdomain( $domain, DEVORBA_PATH . 'languages/devorba-' . $locale . '.mo' );
		devorba_assert_eq( array( __( 'WordPress core', $domain ), __( 'Site settings', $domain ) ), $expected, $locale . ' labels' ); // phpcs:ignore WordPress.WP.I18n
		unload_textdomain( $domain );
	}
}

function test_unknown_domain_goes_to_other() {
	devorba_test_langs();
	$gone     = Store::register( 'zz-deleted-plugin', md5( 'Zz gone' ), 'Zz gone' );
	$inactive = Store::register( 'akismet', md5( 'Zz inactive' ), 'Zz inactive' );
	$groups   = Sources::all();

	$other = devorba_sources_find( $groups, 'other:zz-deleted-plugin' );
	devorba_assert_eq( $other['group'] ?? null, 'other', 'a domain matching nothing installed goes to other' );
	devorba_assert_eq( $other['source']['label'] ?? null, 'zz-deleted-plugin', 'labelled with its technical name' );
	devorba_assert_eq( $other['source']['count'] ?? null, 1, 'with its count' );
	devorba_assert_eq( devorba_sources_find( $groups, 'other:akismet' ), null, 'an installed but inactive plugin is not other' );

	devorba_assert_eq( Sources::domains_of( 'other:zz-deleted-plugin' ), array( 'zz-deleted-plugin' ), 'domains_of other' );
	devorba_assert_eq( Sources::domains_of( 'other:zz-never-registered' ), array(), 'an other domain without strings is unknown' );
	devorba_assert_eq( Sources::domains_of( 'other:default' ), array(), 'a domain of another source is not other' );

	// It can be translated like any other string.
	$page = Store::query( array( 'domains' => Sources::domains_of( 'other:zz-deleted-plugin' ) ) );
	devorba_assert_eq( array_map( 'intval', array_column( $page['rows'], 'id' ) ), array( $gone ), 'its strings are listed by source' );
	devorba_assert( Store::set_translation( $gone, 'en', 'Gone' ), 'and translated' );
	devorba_assert_eq( Store::map( 'en' )['zz-deleted-plugin']['']['' . md5( 'Zz gone' )] ?? null, 'Gone', 'the translation applies' );
	devorba_assert_eq( devorba_sources_find( Sources::all(), 'other:zz-deleted-plugin' )['source']['translated']['en'] ?? null, 1, 'and counts' );
	devorba_assert( $inactive > 0, 'setup: inactive plugin string registered' );
}

/**
 * Write $files (path relative to $base => contents); returns the created paths, deepest first.
 */
function devorba_sources_write_files( string $base, array $files ): array {
	$made = array();
	foreach ( $files as $relative => $contents ) {
		$path = $base . '/' . $relative;
		if ( ! is_dir( dirname( $path ) ) ) {
			wp_mkdir_p( dirname( $path ) );
			$made[] = dirname( $path );
		}
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		array_unshift( $made, $path );
	}
	wp_cache_delete( 'plugins', 'plugins' );
	Sources::flush_installed();
	return $made;
}

function test_installed_inactive_and_mu_plugins_are_plugins() {
	devorba_test_langs();
	$made = array_merge(
		devorba_sources_write_files( WP_PLUGIN_DIR, array( 'zz-folder/zz-main.php' => "<?php\n/**\n * Plugin Name: Zz Folder Plugin\n */\n" ) ),
		devorba_sources_write_files( WPMU_PLUGIN_DIR, array( 'zz-mu.php' => "<?php\n/**\n * Plugin Name: Zz Must Use\n * Text Domain: zz-mu-domain\n */\n" ) )
	);
	try {
		Store::register( 'contact-form-7', md5( 'Zz active' ), 'Zz active' );
		Store::register( 'akismet', md5( 'Zz inactive' ), 'Zz inactive' );
		Store::register( 'hello-dolly', md5( 'Zz hello' ), 'Zz hello' );
		Store::register( 'zz-main', md5( 'Zz main' ), 'Zz main' );
		Store::register( 'zz-mu-domain', md5( 'Zz mu' ), 'Zz mu' );
		$groups  = Sources::all();
		$plugins = array();
		foreach ( $groups as $group ) {
			if ( 'plugins' === $group['group'] ) {
				$plugins = $group['sources'];
			}
		}
		$labels = array_column( $plugins, 'label', 'id' );
		devorba_assert_eq( $labels['plugin:akismet/akismet.php'] ?? null, 'Akismet Anti-spam: Spam Protection (inactive)', 'an inactive plugin is a plugin, marked inactive' );
		devorba_assert_eq( $labels['plugin:hello.php'] ?? null, 'Hello Dolly (inactive)', 'an inactive single-file plugin' );
		devorba_assert_eq( $labels['mu-plugin:zz-mu.php'] ?? null, 'Zz Must Use', 'a must-use plugin, by name' );
		devorba_assert_eq( Sources::domains_of( 'mu-plugin:zz-mu.php' ), array( 'zz-mu-domain' ), 'its Text Domain header' );
		devorba_assert_eq( $labels['plugin:zz-folder/zz-main.php'] ?? null, 'Zz Folder Plugin (inactive)', 'no Text Domain header' );
		devorba_assert_eq( Sources::domains_of( 'plugin:zz-folder/zz-main.php' ), array( 'zz-folder', 'zz-main' ), 'no Text Domain header: the folder, then the main file name' );
		devorba_assert_eq( devorba_sources_find( $groups, 'other:zz-main' ), null, 'the main file name matches (WPML: sitepress-multilingual-cms/sitepress.php)' );

		$ids      = array_keys( $labels );
		$position = array_flip( $ids );
		devorba_assert( $position['plugin:contact-form-7/wp-contact-form-7.php'] < $position['plugin:akismet/akismet.php'], 'active plugins first' );
		devorba_assert( $position['mu-plugin:zz-mu.php'] < $position['plugin:akismet/akismet.php'], 'must-use plugins with the active ones' );
		devorba_assert( $position['plugin:akismet/akismet.php'] < $position['plugin:hello.php'] && $position['plugin:hello.php'] < $position['plugin:zz-folder/zz-main.php'], 'inactive plugins after, by name' );

		// The inactive label is translated.
		$domain = 'devorba-test-sources-inactive';
		load_textdomain( $domain, DEVORBA_PATH . 'languages/devorba-ro_RO.mo' );
		devorba_assert_eq( sprintf( __( '%s (inactive)', $domain ), 'X' ), 'X (inactiv)', 'ro_RO inactive label' ); // phpcs:ignore WordPress.WP.I18n
		unload_textdomain( $domain );
	} finally {
		foreach ( $made as $path ) {
			is_dir( $path ) ? rmdir( $path ) : unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		wp_cache_delete( 'plugins', 'plugins' );
		Sources::flush_installed();
	}
}

function test_source_counts_per_language() {
	global $wpdb;
	devorba_test_langs();
	$ids = array();
	foreach ( array( 'One', 'Two', 'Three' ) as $text ) {
		$ids[] = Store::register( 'zz-count', md5( $text ), $text );
	}
	Store::set_translation( $ids[0], 'en', 'One en' );
	Store::set_translation( $ids[1], 'en', 'Two en' );
	Store::set_translation( $ids[0], 'ru', 'One ru' );
	Store::register( 'zz-count-b', md5( 'Other' ), 'Other' );

	// An admin request, as the Strings screen: the front-end string translation does not apply.
	set_current_screen( 'dashboard' );
	delete_transient( Store::STATS_TRANSIENT );
	Store::reset_state();
	// The maps of the plugins' own translation files are computed once per language and cached
	// (OwnFiles): warm them, so what is counted is the numbers query.
	foreach ( array( 'en', 'ru' ) as $lang ) {
		\DeVorba\Strings\OwnFiles::map( $lang );
	}
	$groups  = array();
	$queries = devorba_sources_count_string_queries(
		static function () use ( &$groups ) {
			$groups = Sources::all();
		}
	);
	$source = devorba_sources_find( $groups, 'other:zz-count' )['source'] ?? array();
	devorba_assert_eq( $source['count'] ?? null, 3, 'count of strings' );
	devorba_assert_eq( $source['translated']['en'] ?? null, 2, 'translated in en' );
	devorba_assert_eq( $source['translated']['ru'] ?? null, 1, 'translated in ru' );
	devorba_assert_eq( devorba_sources_find( $groups, 'other:zz-count-b' )['source']['translated'] ?? null, array(), 'nothing translated: empty map' );
	devorba_assert_eq( $queries, 1, 'all the numbers come from one query' );

	$before = $wpdb->num_queries;
	Sources::stats( true );
	devorba_assert_eq( $wpdb->num_queries - $before, 1, 'the uncached stats are one query (num_queries)' );
	$before = $wpdb->num_queries;
	$again  = Sources::all();
	devorba_assert_eq( $wpdb->num_queries - $before, 0, 'cached in the transient: no query (num_queries)' );
	devorba_assert_eq( $again, $groups, 'cached result is the same' );

	// A write in the same request clears the cache.
	Store::set_translation( $ids[2], 'en', 'Three en' );
	devorba_assert_eq( devorba_sources_find( Sources::all(), 'other:zz-count' )['source']['translated']['en'] ?? null, 3, 'a new translation is counted' );
	Store::delete( $ids[2] );
	$source = devorba_sources_find( Sources::all(), 'other:zz-count' )['source'] ?? array();
	devorba_assert_eq( array( $source['count'] ?? null, $source['translated']['en'] ?? null ), array( 2, 2 ), 'a deleted string is no longer counted' );
}

function test_stats_cache_cleared_on_every_write() {
	devorba_test_langs();
	set_current_screen( 'dashboard' ); // Admin: register() updates a changed value.
	$id     = Store::register( 'zz-inv', md5( 'Inv' ), 'Inv' );
	$writes = array(
		'register (new)'        => static function () {
			Store::register( 'zz-inv', md5( 'Inv 2' ), 'Inv 2' );
		},
		'register (new value)'  => static function () {
			Store::register( 'zz-inv', md5( 'Inv' ), 'Inv changed' );
		},
		'register_many'         => static function () {
			Store::register_many( array( array( 'domain' => 'zz-inv', 'name' => md5( 'Inv 3' ), 'value' => 'Inv 3' ) ) );
		},
		'set_translation'       => static function () use ( $id ) {
			Store::set_translation( $id, 'en', 'Inv en' );
		},
		'set_translation empty' => static function () use ( $id ) {
			Store::set_translation( $id, 'en', '' );
		},
		'invalidate (import)'   => static function () {
			Store::invalidate();
		},
		'scan'                  => static function () {
			\DeVorba\Strings\Scanner::register( array( array( 'domain' => 'zz-inv', 'context' => '', 'text' => 'Inv', 'file' => 'a.php', 'line' => 1 ) ) );
		},
		'delete'                => static function () use ( $id ) {
			Store::delete( $id );
		},
	);
	foreach ( $writes as $label => $write ) {
		// Cached by another request.
		Store::reset_state();
		set_transient( Store::STATS_TRANSIENT, array( 'stale' => true ), DAY_IN_SECONDS );
		$write();
		devorba_assert_eq( get_transient( Store::STATS_TRANSIENT ), false, $label . ' clears the stats cache' );
	}

	// Within a request, writes after the first are coalesced and cleared again at shutdown.
	Store::reset_state();
	Store::register( 'zz-inv', md5( 'Inv 4' ), 'Inv 4' );
	set_transient( Store::STATS_TRANSIENT, array( 'stale' => true ), DAY_IN_SECONDS );
	Store::register( 'zz-inv', md5( 'Inv 5' ), 'Inv 5' );
	Store::flush_stats();
	devorba_assert_eq( get_transient( Store::STATS_TRANSIENT ), false, 'a coalesced write clears the cache at shutdown' );

	// No write, no clearing.
	Store::reset_state();
	set_transient( Store::STATS_TRANSIENT, array( 'kept' => true ), DAY_IN_SECONDS );
	Store::register( 'zz-inv', md5( 'Inv 5' ), 'Inv 5' );
	Store::set_translation( 999999999, 'en', 'x' );
	Store::flush_stats();
	devorba_assert_eq( get_transient( Store::STATS_TRANSIENT ), array( 'kept' => true ), 'an unchanged string keeps the cache' );
}

function test_query_filters_by_domains() {
	devorba_test_langs();
	$a = Store::register( 'zz-qa', md5( 'A' ), 'A' );
	$b = Store::register( 'zz-qb', md5( 'B' ), 'B' );
	Store::register( 'zz-qc', md5( 'C' ), 'C' );
	$page = Store::query( array( 'domains' => array( 'zz-qa', 'zz-qb' ) ) );
	devorba_assert_eq( $page['total'], 2, 'domains: total of the listed domains' );
	devorba_assert_eq( array_map( 'intval', array_column( $page['rows'], 'id' ) ), array( $a, $b ), 'domains: their strings' );
	devorba_assert_eq( Store::query( array( 'domain' => 'zz-qc' ) )['total'], 1, 'the domain argument still works' );
	devorba_assert_eq( Store::query( array( 'domains' => array( "zz-qa' OR 1=1 -- " ) ) )['total'], 0, 'domains are prepared' );
	devorba_assert_eq( Store::query( array( 'domains' => array( 'zz-qa' ), 'domain' => 'zz-qb' ) )['total'], 0, 'domain and domains combine (AND)' );
	devorba_assert_eq( Store::query( array( 'domains' => array() ) )['total'], 0, 'an empty list (unknown source) matches nothing' );
}

function test_child_theme_lists_the_parent_too() {
	devorba_test_langs();
	$child  = static function () {
		return 'twentytwentyfour';
	};
	$parent = static function () {
		return 'twentytwentythree';
	};
	add_filter( 'stylesheet', $child );
	add_filter( 'template', $parent );
	try {
		Store::register( 'twentytwentythree', md5( 'Zz parent' ), 'Zz parent' );
		$groups = Sources::all();
		$theme  = $groups[0];
		devorba_assert_eq( $theme['group'], 'theme', 'theme group first' );
		devorba_assert_eq( array_column( $theme['sources'], 'id' ), array( 'theme:twentytwentyfour', 'theme:twentytwentythree' ), 'the child theme, then its parent' );
		devorba_assert_eq( array_column( $theme['sources'], 'label' ), array( 'Twenty Twenty-Four', 'Twenty Twenty-Three' ), 'by their names' );
		devorba_assert_eq( Sources::domains_of( 'theme:twentytwentythree' ), array( 'twentytwentythree' ), 'domains_of the parent theme' );
		devorba_assert_eq( devorba_sources_find( $groups, 'theme:twentytwentythree' )['source']['count'] ?? null, 1, 'parent theme strings counted' );
		devorba_assert_eq( devorba_sources_find( $groups, 'other:twentytwentythree' ), null, 'and not in other' );
	} finally {
		remove_filter( 'stylesheet', $child );
		remove_filter( 'template', $parent );
	}
}

function test_plugins_with_the_same_name_are_ordered_by_id() {
	devorba_test_langs();
	$header = "<?php\n/**\n * Plugin Name: Zz Same Name\n */\n";
	$made   = devorba_sources_write_files(
		WP_PLUGIN_DIR,
		array(
			'zz-same-c/zz-same-c.php' => $header,
			'zz-same-a/zz-same-a.php' => $header,
			'zz-same-b/zz-same-b.php' => $header,
		)
	);
	try {
		foreach ( array( 'a', 'b', 'c' ) as $x ) {
			Store::register( 'zz-same-' . $x, md5( 'Zz same ' . $x ), 'Zz same ' . $x );
		}
		$ids = array();
		foreach ( Sources::all() as $group ) {
			foreach ( $group['sources'] as $source ) {
				if ( 0 === strpos( $source['id'], 'plugin:zz-same-' ) ) {
					$ids[] = $source['id'];
				}
			}
		}
		devorba_assert_eq( $ids, array( 'plugin:zz-same-a/zz-same-a.php', 'plugin:zz-same-b/zz-same-b.php', 'plugin:zz-same-c/zz-same-c.php' ), 'equal names are ordered by id (usort is not stable on PHP 7.4)' );
	} finally {
		foreach ( $made as $path ) {
			is_dir( $path ) ? rmdir( $path ) : unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		wp_cache_delete( 'plugins', 'plugins' );
		Sources::flush_installed();
	}
}

/**
 * A pilot migration: BiscuitWP (folder consent-manager-pro-public, Text Domain: biscuitwp, code
 * domain consent-manager-pro) was listed under "Other". A plugin claims its header domain, its
 * folder and every main-file name of its folder; a domain found by scanning a plugin belongs to
 * that plugin when nothing installed claims it.
 */
function test_plugin_claims_main_file_names_and_scanned_domains() {
	devorba_test_langs();
	$made = devorba_sources_write_files(
		WP_PLUGIN_DIR,
		array(
			'zz-cmp-public/zz-biscuit.php' => "<?php\n/**\n * Plugin Name: Zz Biscuit\n * Text Domain: zz-biscuit\n */\n",
			'zz-cmp-public/zz-cmp.php'     => "<?php\n/**\n * Plugin Name: Zz Biscuit loader\n * Text Domain: zz-biscuit\n */\n__( 'Zz consent', 'zz-cmp' );\n",
			'zz-cmp-public/banner.php'     => "<?php\n__( 'Zz accept all', 'zz-code-domain' );\n__( 'Zz header', 'zz-biscuit' );\n",
		)
	);
	try {
		Store::register( 'zz-cmp', md5( 'Zz consent' ), 'Zz consent' );
		$owner = Sources::source_of( 'zz-cmp' );
		devorba_assert( in_array( $owner, array( 'plugin:zz-cmp-public/zz-biscuit.php', 'plugin:zz-cmp-public/zz-cmp.php' ), true ), 'a main-file name of the folder is the plugin\'s: ' . $owner );
		devorba_assert_eq( Sources::source_of( 'zz-cmp-public' ), 'plugin:zz-cmp-public/zz-biscuit.php', 'the folder too, with a Text Domain header' );
		devorba_assert_eq( Sources::source_of( 'zz-code-domain' ), 'other:zz-code-domain', 'setup: an unknown domain is other before a scan' );

		$result = ( new \DeVorba\Cli\StringsCommand() )->run( array( 'plugin' => 'zz-cmp-public' ) );
		devorba_assert( isset( $result['summary']['zz-code-domain'] ), 'the scan finds the code domain' );
		Sources::forget_request_cache();
		devorba_assert_eq( Sources::source_of( 'zz-code-domain' ), 'plugin:zz-cmp-public/zz-biscuit.php', 'after the scan the code domain is the plugin\'s' );
		$found = devorba_sources_find( Sources::all(), 'plugin:zz-cmp-public/zz-biscuit.php' );
		devorba_assert( in_array( 'zz-code-domain', $found['source']['domains'] ?? array(), true ), 'listed under the plugin on the Strings screen' );
		devorba_assert_eq( devorba_sources_find( Sources::all(), 'other:zz-code-domain' ), null, 'no longer under Other' );
		devorba_assert( in_array( 'zz-code-domain', Sources::domains_of( 'plugin:zz-cmp-public/zz-biscuit.php' ), true ), 'domains_of() agrees' );

		// A domain an installed source claims stays with it, whatever a scan finds.
		Store::register( 'contact-form-7', md5( 'Zz cf7' ), 'Zz cf7' );
		update_option( \DeVorba\Strings\Scanner::OWNERS_OPTION, array( 'contact-form-7' => 'plugin:zz-cmp-public/zz-biscuit.php' ), false );
		devorba_assert_eq( Sources::source_of( 'contact-form-7' ), 'plugin:contact-form-7/wp-contact-form-7.php', 'a scan never takes a domain from the plugin that owns it' );
	} finally {
		foreach ( $made as $path ) {
			is_dir( $path ) ? rmdir( $path ) : unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		wp_cache_delete( 'plugins', 'plugins' );
		Sources::flush_installed();
	}
}
