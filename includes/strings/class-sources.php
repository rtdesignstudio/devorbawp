<?php
/**
 * String sources: the text domains of the registered strings, grouped the way a person thinks
 * of them (the Strings screen lists strings by source, not by domain).
 *
 * Groups and source ids:
 * - theme:     theme:{stylesheet}, and theme:{template} for a child theme's parent. Domain: the
 *              theme's TextDomain header, else its slug.
 * - wordpress: wordpress:core (the `default` domain) and wordpress:site (site settings: the
 *              admin_texts_* domains, WP for the title and tagline, Widgets for the widget
 *              titles, and WordPress, the WPML context of the same kind).
 * - plugins:   plugin:{basename} for every installed plugin (get_plugins()) and
 *              mu-plugin:{file} for every must-use plugin, by name: the active ones (must-use
 *              included) first, then the inactive ones, labelled "{name} (inactive)". Domain: the
 *              Text Domain header, the plugin folder and the main file names of that folder
 *              (unless generic, GENERIC_FILE_NAMES), or the file name of a single-file plugin.
 *              Plus the domains a scan of the plugin (or theme) found that nothing installed
 *              claims (Scanner::OWNERS_OPTION).
 * - other:     other:{domain} for every domain that matches nothing installed (a deleted plugin,
 *              a context imported from WPML), labelled with the domain itself.
 * Integrations add sources of their own through the devorba/strings/sources filter (the
 * WooCommerce settings texts: woocommerce:settings, in the plugins group, right after
 * WooCommerce).
 *
 * A domain belongs to the first source that claims it, in this order: the sources added by
 * integrations, WordPress, the theme, its parent, the active plugins (by name), the inactive
 * plugins (by name). The numbers come from one query grouped by domain and language,
 * cached in the Store::STATS_TRANSIENT transient, which every Store write clears.
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

defined( 'ABSPATH' ) || exit;

class Sources {

	/**
	 * Prefix of the admin text domains (Options), all of them site settings.
	 */
	const ADMIN_TEXTS_PREFIX = 'admin_texts_';

	/**
	 * Other site settings domains: the title and tagline (Options::SITE_DOMAIN), the widget
	 * titles (Widgets::DOMAIN) and WPML's context for the same kind of texts.
	 */
	const SITE_DOMAINS = array( Options::SITE_DOMAIN, Widgets::DOMAIN, 'WordPress' );

	/**
	 * Main file names too generic to be a text domain (a plugin without a Text Domain header is
	 * matched by its folder and, unless listed here, its main file name).
	 */
	const GENERIC_FILE_NAMES = array( 'plugin', 'index', 'main', 'init', 'load', 'loader', 'functions' );

	/**
	 * Separator of several source ids in one string (Scanner::register(), the last scan).
	 */
	const SEPARATOR = ',';

	/**
	 * Transient of the plugin headers (get_plugins(), get_mu_plugins()): [ 'sig', 'plugins', 'mu' ].
	 */
	const PLUGINS_TRANSIENT = 'devorba_plugin_headers';

	/**
	 * The plugin headers read in this request, or null.
	 *
	 * @var array|null
	 */
	private static $headers = null;

	/**
	 * Drop the cached plugin headers when plugins or the theme change. A plugin added or removed
	 * another way (files copied) is seen through the signature (the entries of the plugin
	 * folders); a header edited in place, within an hour (the transient's lifetime).
	 */
	public static function init(): void {
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'deleted_plugin', 'upgrader_process_complete', 'switch_theme' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush_installed' ), 10, 0 );
		}
	}

	/**
	 * Forget the cached plugin headers (request cache and transient).
	 */
	public static function flush_installed(): void {
		self::$headers = null;
		delete_transient( self::PLUGINS_TRANSIENT );
		// Translation files come and go with plugins, themes and language packs.
		OwnFiles::flush();
		Store::forget_stats();
	}

	/**
	 * Forget the request cache only (tests: the next call is a new request).
	 *
	 * @internal
	 */
	public static function forget_request_cache(): void {
		self::$headers = null;
	}

	/**
	 * The groups with their sources, in display order (theme, wordpress, plugins, other; every
	 * group is present, maybe with no sources):
	 * [ [ 'group', 'label', 'sources' => [ [ 'id', 'label', 'domains', 'count', 'translated' => [ lang => int ] ] ] ] ].
	 *
	 * The theme sources are always listed; the others only when they have strings.
	 */
	public static function all(): array {
		$stats   = self::stats();
		$sources = self::installed( array_keys( $stats ) );
		$groups  = array(
			'theme'     => __( 'Theme', 'devorba' ),
			'wordpress' => __( 'WordPress', 'devorba' ),
			'plugins'   => __( 'Plugins', 'devorba' ),
			'other'     => __( 'Other', 'devorba' ),
		);
		$owned = array();
		foreach ( $sources as $source ) {
			foreach ( $source['domains'] as $domain ) {
				$owned[ $domain ] = true;
			}
		}
		$others = array_diff( array_keys( $stats ), array_keys( $owned ) );
		sort( $others, SORT_STRING );
		foreach ( $others as $domain ) {
			$sources[] = array(
				'group'   => 'other',
				'id'      => 'other:' . $domain,
				'label'   => (string) $domain,
				'domains' => array( (string) $domain ),
			);
		}

		$out = array();
		foreach ( $groups as $group => $label ) {
			$out[ $group ] = array(
				'group'   => $group,
				'label'   => $label,
				'sources' => array(),
			);
		}
		foreach ( $sources as $source ) {
			$count      = 0;
			$admin      = 0;
			$translated = array();
			foreach ( $source['domains'] as $domain ) {
				if ( ! isset( $stats[ $domain ] ) ) {
					continue;
				}
				$count += $stats[ $domain ]['count'];
				$admin += isset( $stats[ $domain ]['admin'] ) ? (int) $stats[ $domain ]['admin'] : 0;
				foreach ( $stats[ $domain ]['translated'] as $lang => $n ) {
					$translated[ $lang ] = ( isset( $translated[ $lang ] ) ? $translated[ $lang ] : 0 ) + $n;
				}
			}
			if ( 0 === $count + $admin && 'theme' !== $source['group'] ) {
				continue;
			}
			ksort( $translated );
			$out[ $source['group'] ]['sources'][] = array(
				'id'         => $source['id'],
				'label'      => $source['label'],
				'domains'    => $source['domains'],
				'count'      => $count,
				'admin'      => $admin,
				'translated' => $translated,
			);
		}
		return array_values( $out );
	}

	/**
	 * Domains of a source, empty when the source is unknown (also an other:{domain} whose domain
	 * has no strings or belongs to another source).
	 */
	public static function domains_of( string $source_id ): array {
		$stats = self::stats();
		foreach ( self::installed( array_keys( $stats ) ) as $source ) {
			if ( $source_id === $source['id'] ) {
				return $source['domains'];
			}
		}
		if ( 0 === strpos( $source_id, 'other:' ) ) {
			$domain = substr( $source_id, 6 );
			if ( isset( $stats[ $domain ] ) && 0 === strpos( self::source_of( $domain ), 'other:' ) ) {
				return array( $domain );
			}
		}
		return array();
	}

	/**
	 * An installed source by id (WordPress, a theme, a plugin or must-use plugin; with or without
	 * strings), as [ group, id, label, domains ], or null. Never an other:{domain} source.
	 */
	public static function find( string $source_id ): ?array {
		foreach ( self::installed( array_keys( self::stats() ) ) as $source ) {
			if ( $source_id === $source['id'] ) {
				return $source;
			}
		}
		return null;
	}

	/**
	 * Id of the source a domain belongs to (other:{domain} when nothing installed claims it).
	 */
	public static function source_of( string $domain ): string {
		foreach ( self::installed( array( $domain ) ) as $source ) {
			if ( in_array( $domain, $source['domains'], true ) ) {
				return $source['id'];
			}
		}
		return 'other:' . $domain;
	}

	/**
	 * Per-domain numbers: domain => [ 'count' => strings shown on the site, 'admin' => admin-only
	 * strings (left out of count and translated), 'translated' => [ lang => translated strings ] ].
	 * One query grouped by domain and language, cached in the stats transient.
	 *
	 * @param bool $fresh Query the database and cache nothing.
	 */
	public static function stats( bool $fresh = false ): array {
		if ( ! $fresh ) {
			$cached = get_transient( Store::STATS_TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		global $wpdb;
		$strings = Store::strings_table();
		$trans   = Store::translations_table();
		// A string has at most one translation per language (UNIQUE string_lang): COUNT(*) per
		// (domain, lang) is the number of translated strings. The first half counts the strings.
		// Admin-only strings (Store::ADMIN_ONLY_SQL) are left out: they are not shown on the site.
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT s.domain, '' AS lang, COUNT(*) AS n FROM {$strings} s WHERE NOT " . Store::ADMIN_ONLY_SQL . " GROUP BY s.domain
			UNION ALL
			SELECT s.domain, '*' AS lang, COUNT(*) AS n FROM {$strings} s WHERE " . Store::ADMIN_ONLY_SQL . " GROUP BY s.domain
			UNION ALL
			SELECT s.domain, t.lang, COUNT(*) AS n FROM {$trans} t INNER JOIN {$strings} s ON s.id = t.string_id WHERE NOT " . Store::ADMIN_ONLY_SQL . ' GROUP BY s.domain, t.lang', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$stats = array();
		foreach ( (array) $rows as $row ) {
			$domain = (string) $row['domain'];
			if ( ! isset( $stats[ $domain ] ) ) {
				$stats[ $domain ] = array(
					'count'      => 0,
					'admin'      => 0,
					'translated' => array(),
				);
			}
			if ( '' === (string) $row['lang'] ) {
				$stats[ $domain ]['count'] = (int) $row['n'];
			} elseif ( '*' === (string) $row['lang'] ) {
				$stats[ $domain ]['admin'] = (int) $row['n'];
			} else {
				$stats[ $domain ]['translated'][ (string) $row['lang'] ] = (int) $row['n'];
			}
		}
		// Strings their plugin's or theme's own file translates count as translated (OwnFiles).
		foreach ( array_keys( devorba_active_languages() ) as $lang ) {
			$ids = array_keys( OwnFiles::map( (string) $lang ) );
			if ( ! $ids ) {
				continue;
			}
			foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
				$in    = implode( ',', array_map( 'intval', $chunk ) );
				$extra = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare( "SELECT s.domain, COUNT(*) AS n FROM {$strings} s WHERE s.id IN ({$in}) AND NOT EXISTS (SELECT 1 FROM {$trans} t WHERE t.string_id = s.id AND t.lang = %s) GROUP BY s.domain", (string) $lang ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					ARRAY_A
				);
				foreach ( (array) $extra as $row ) {
					$domain = (string) $row['domain'];
					if ( isset( $stats[ $domain ] ) ) {
						$stats[ $domain ]['translated'][ (string) $lang ] = ( isset( $stats[ $domain ]['translated'][ (string) $lang ] ) ? $stats[ $domain ]['translated'][ (string) $lang ] : 0 ) + (int) $row['n'];
					}
				}
			}
		}
		if ( ! $fresh ) {
			set_transient( Store::STATS_TRANSIENT, $stats, DAY_IN_SECONDS );
			Store::stats_cached();
		}
		return $stats;
	}

	/**
	 * The sources of what is installed, in claim order (WordPress, theme, parent theme, plugins by
	 * name), each [ group, id, label, domains ] with the domains it owns ($known: the registered
	 * domains, for the admin_texts_* ones).
	 *
	 * @param string[] $known
	 */
	private static function installed( array $known ): array {
		$site = self::SITE_DOMAINS;
		foreach ( $known as $domain ) {
			if ( 0 === strpos( (string) $domain, self::ADMIN_TEXTS_PREFIX ) ) {
				$site[] = (string) $domain;
			}
		}
		$sources = array(
			array(
				'group'   => 'wordpress',
				'id'      => 'wordpress:core',
				'label'   => __( 'WordPress core', 'devorba' ),
				'domains' => array( 'default' ),
			),
			array(
				'group'   => 'wordpress',
				'id'      => 'wordpress:site',
				'label'   => __( 'Site settings', 'devorba' ),
				'domains' => $site,
			),
		);

		$themes = array( get_stylesheet() );
		if ( get_template() !== get_stylesheet() ) {
			$themes[] = get_template();
		}
		foreach ( $themes as $slug ) {
			$theme     = wp_get_theme( $slug );
			$domain    = (string) $theme->get( 'TextDomain' );
			$name      = (string) $theme->get( 'Name' );
			$sources[] = array(
				'group'   => 'theme',
				'id'      => 'theme:' . $slug,
				'label'   => '' !== $name ? $name : $slug,
				'domains' => array( '' !== $domain ? $domain : $slug ),
			);
		}

		$plugins_list = self::plugins();
		// Main files per plugin folder: a folder may hold several (BiscuitWP ships biscuitwp.php
		// and consent-manager-pro.php, and its code uses the domain consent-manager-pro).
		$main_files = array();
		foreach ( $plugins_list as $plugin ) {
			$dir = dirname( $plugin['file'] );
			if ( '.' !== $dir ) {
				$main_files[ $dir ][] = basename( $plugin['file'], '.php' );
			}
		}
		$active   = array();
		$inactive = array();
		foreach ( $plugins_list as $id => $plugin ) {
			$domains = array();
			if ( '' !== $plugin['domain'] ) {
				$domains[] = $plugin['domain'];
			}
			// Then the folder and the main file names of the folder (WPML's
			// sitepress-multilingual-cms/sitepress.php uses the domain "sitepress"), generic
			// names aside.
			$dir  = dirname( $plugin['file'] );
			$file = basename( $plugin['file'], '.php' );
			if ( '.' !== $dir ) {
				$domains[] = $dir;
				foreach ( array_merge( array( $file ), $main_files[ $dir ] ) as $name ) {
					if ( ! in_array( $name, self::GENERIC_FILE_NAMES, true ) ) {
						$domains[] = $name;
					}
				}
			} elseif ( '' === $plugin['domain'] ) {
				$domains[] = $file;
			}
			$domains = array_values( array_unique( $domains ) );
			$name   = '' !== $plugin['name'] ? $plugin['name'] : $plugin['file'];
			$source = array(
				'group'   => 'plugins',
				'id'      => $id,
				'label'   => $name,
				'domains' => $domains,
			);
			if ( $plugin['active'] ) {
				$active[] = $source;
			} else {
				/* translators: %s: plugin name. */
				$source['label'] = sprintf( __( '%s (inactive)', 'devorba' ), $name );
				$source['name']  = $name;
				$inactive[]      = $source;
			}
		}
		// Equal names are ordered by id: usort() is not stable before PHP 8.
		$by_name = static function ( array $a, array $b ): int {
			$order = strnatcasecmp( isset( $a['name'] ) ? $a['name'] : $a['label'], isset( $b['name'] ) ? $b['name'] : $b['label'] );
			return 0 !== $order ? $order : strcmp( $a['id'], $b['id'] );
		};
		usort( $active, $by_name );
		usort( $inactive, $by_name );
		foreach ( $inactive as $i => $source ) {
			unset( $inactive[ $i ]['name'] );
		}
		$plugins = array_merge( $active, $inactive );
		$sources = array_merge( $sources, $plugins );

		$extra = self::extra_sources( $known );

		// A domain belongs to the first source that claims it; the sources of the integrations
		// claim first (they are more specific than the site settings).
		$sources = array_merge( $extra, $sources );
		$owned   = array();
		foreach ( $sources as $i => $source ) {
			$mine = array();
			foreach ( $source['domains'] as $domain ) {
				if ( ! isset( $owned[ $domain ] ) ) {
					$owned[ $domain ] = true;
					$mine[]           = $domain;
				}
			}
			$sources[ $i ]['domains'] = $mine;
		}
		// Then each source of an integration is listed after the source it names (`after`), else
		// last.
		$added   = array_slice( $sources, 0, count( $extra ) );
		$sources = array_slice( $sources, count( $extra ) );
		foreach ( $added as $source ) {
			$after = $source['after'];
			unset( $source['after'] );
			$at = '' !== $after ? array_search( $after, array_column( $sources, 'id' ), true ) : false;
			if ( false === $at ) {
				$sources[] = $source;
			} else {
				array_splice( $sources, (int) $at + 1, 0, array( $source ) );
			}
		}
		// A domain nothing claims, found by scanning a theme or plugin, belongs to it
		// (Scanner::OWNERS_OPTION): its code uses a domain other than its header's.
		$owners = get_option( Scanner::OWNERS_OPTION, array() );
		if ( is_array( $owners ) && $owners ) {
			$index = array_flip( array_column( $sources, 'id' ) );
			foreach ( $known as $domain ) {
				$domain = (string) $domain;
				if ( isset( $owned[ $domain ], $owners[ $domain ] ) ) {
					continue;
				}
				if ( isset( $owners[ $domain ] ) && isset( $index[ (string) $owners[ $domain ] ] ) ) {
					$sources[ $index[ (string) $owners[ $domain ] ] ]['domains'][] = $domain;
					$owned[ $domain ] = true;
				}
			}
		}
		return $sources;
	}

	/**
	 * Sources added by integrations (devorba/strings/sources), checked: each
	 * [ group, id, label, domains, after ]. Ids already used by the core sources are dropped.
	 *
	 * @param string[] $known The registered domains.
	 */
	private static function extra_sources( array $known ): array {
		/**
		 * Filters the string sources added by integrations, e.g. the WooCommerce settings texts.
		 *
		 * Each source: [ 'group' => theme|wordpress|plugins|other, 'id' => unique id, 'label',
		 * 'domains' => text domains it claims (before the core sources do), 'after' => optional
		 * id of the source it is listed after ].
		 *
		 * @param array    $sources
		 * @param string[] $known   The registered domains.
		 */
		$list   = apply_filters( 'devorba/strings/sources', array(), $known );
		$groups = array( 'theme', 'wordpress', 'plugins', 'other' );
		$out    = array();
		$ids    = array();
		foreach ( is_array( $list ) ? $list : array() as $source ) {
			if ( ! is_array( $source ) || ! isset( $source['group'], $source['id'], $source['label'], $source['domains'] ) || ! in_array( $source['group'], $groups, true ) || ! is_array( $source['domains'] ) ) {
				continue;
			}
			$id = (string) $source['id'];
			if ( '' === $id || isset( $ids[ $id ] ) || preg_match( '/^(theme|wordpress|plugin|mu-plugin|other):/', $id ) ) {
				continue;
			}
			$ids[ $id ] = true;
			$out[]      = array(
				'group'   => (string) $source['group'],
				'id'      => $id,
				'label'   => (string) $source['label'],
				'domains' => array_values( array_unique( array_map( 'strval', $source['domains'] ) ) ),
				'after'   => isset( $source['after'] ) ? (string) $source['after'] : '',
			);
		}
		return $out;
	}

	/**
	 * Every installed plugin (get_plugins()) and must-use plugin (get_mu_plugins()): source id =>
	 * [ file, name, domain (Text Domain header, maybe empty), active ]. Ids: plugin:{basename},
	 * mu-plugin:{file}. Must-use plugins are always active; network-active plugins count as active.
	 */
	private static function plugins(): array {
		$headers = self::headers();
		$active = array_fill_keys( array_map( 'strval', (array) get_option( 'active_plugins', array() ) ), true );
		if ( is_multisite() ) {
			$active += array_fill_keys( array_map( 'strval', array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ), true );
		}
		$out = array();
		foreach ( array( 'plugin:' => $headers['plugins'], 'mu-plugin:' => $headers['mu'] ) as $prefix => $list ) {
			foreach ( (array) $list as $file => $data ) {
				$out[ $prefix . $file ] = array(
					'file'   => (string) $file,
					'name'   => isset( $data['Name'] ) ? (string) $data['Name'] : '',
					'domain' => isset( $data['TextDomain'] ) ? (string) $data['TextDomain'] : '',
					'active' => 'mu-plugin:' === $prefix || isset( $active[ $file ] ),
				);
			}
		}
		return $out;
	}

	/**
	 * Name and Text Domain headers of the installed plugins and must-use plugins:
	 * [ 'plugins' => [ basename => [ Name, TextDomain ] ], 'mu' => [ file => ... ] ]. Read from
	 * the files once, then from the request cache and the PLUGINS_TRANSIENT transient while the
	 * signature (the entries of the plugin folders) is unchanged.
	 */
	private static function headers(): array {
		if ( null !== self::$headers ) {
			return self::$headers;
		}
		$sig    = self::signature();
		$cached = get_transient( self::PLUGINS_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['sig'], $cached['plugins'], $cached['mu'] ) && $sig === $cached['sig'] && is_array( $cached['plugins'] ) && is_array( $cached['mu'] ) ) {
			self::$headers = $cached;
			return $cached;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$keep    = static function ( $list ): array {
			$out = array();
			foreach ( (array) $list as $file => $data ) {
				$out[ (string) $file ] = array(
					'Name'       => isset( $data['Name'] ) ? (string) $data['Name'] : '',
					'TextDomain' => isset( $data['TextDomain'] ) ? (string) $data['TextDomain'] : '',
				);
			}
			return $out;
		};
		self::$headers = array(
			'sig'     => $sig,
			'plugins' => $keep( get_plugins() ),
			'mu'      => $keep( get_mu_plugins() ),
		);
		set_transient( self::PLUGINS_TRANSIENT, self::$headers, HOUR_IN_SECONDS );
		return self::$headers;
	}

	/**
	 * What the plugin folders hold (their entries, not read further): a plugin added or removed
	 * changes it.
	 */
	private static function signature(): string {
		$entries = array();
		foreach ( array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR ) as $dir ) {
			$list      = is_dir( $dir ) ? scandir( $dir ) : false;
			$entries[] = is_array( $list ) ? implode( '/', $list ) : '-';
		}
		return md5( implode( "\n", $entries ) );
	}
}
