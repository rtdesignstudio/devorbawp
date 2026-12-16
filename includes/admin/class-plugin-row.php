<?php
/**
 * The plugin's row on the Plugins screen: a "Settings" action link (administrators), a
 * "View details" row link and the plugin-information window behind it.
 *
 * The window is WordPress's own (plugin-install.php?tab=plugin-information in a thickbox). The
 * plugins_api filter answers it for our slug only: the description, installation and FAQ are the
 * texts below; the version, requirements, date and changelog come from the signed update manifest
 * when a valid one is available (DeVorba\Updater::manifest_details()), and otherwise from the
 * plugin's own files (DEVORBA_VERSION, the changelog of README.md and the release time of
 * release.json, all part of the release zip). "Last updated" is shown only with a time: a date
 * alone would read as midnight UTC.
 * wordpress.org is never asked about our slug. details() is the single data source.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Plugin;
use DeVorba\Updater;

defined( 'ABSPATH' ) || exit;

class PluginRow {

	const SLUG       = 'devorbawp';
	const HOMEPAGE   = 'https://devorba.rt.md/';
	const AUTHOR     = 'RT.md';
	const AUTHOR_URI = 'https://rt.md';
	// WordPress major version the release was tested with ("Tested up to", as on WordPress.org).
	const TESTED = '7.2';
	// Changelog entries shown in the window.
	const CHANGELOG_LIMIT = 10;
	// Release stamp written into the release zip by bin/release.sh (bin/release-stamp.sh):
	// {"version":"X.Y.Z","released":"YYYY-MM-DDTHH:MM:SSZ"}. A checkout has none.
	const RELEASE_FILE = 'release.json';

	/**
	 * The details link and window: registered even while WPML keeps the rest of the plugin off.
	 */
	public static function init(): void {
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'plugins_api' ), 20, 3 );
	}

	/**
	 * The Settings link: registered with the admin screens only (not while WPML is active, when
	 * the Settings screen does not exist).
	 */
	public static function init_settings_link(): void {
		add_filter( 'plugin_action_links_' . plugin_basename( DEVORBA_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * plugin_action_links_{file}: "Settings" first, for users who can open the Settings screen.
	 *
	 * @param array $links Action links.
	 */
	public static function action_links( $links ): array {
		$links = (array) $links;
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		$url = add_query_arg( 'page', App::SETTINGS_PAGE, admin_url( 'admin.php' ) );
		return array_merge(
			array( 'settings' => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'devorba' ) . '</a>' ),
			$links
		);
	}

	/**
	 * plugin_row_meta: "View details" for our row, as core prints it for wordpress.org plugins
	 * (same capability, classes, label and aria-label). Core prints its own link once the update
	 * transient has an entry for the plugin (the row data then has a slug, from
	 * Updater::update_check()); the row keeps that one and gets ours only while core has none,
	 * so it always shows exactly one.
	 *
	 * @param array  $meta        Row meta links.
	 * @param string $file        Plugin file of the row.
	 * @param array  $plugin_data Row data (headers merged with the update transient's entry).
	 */
	public static function row_meta( $meta, $file, $plugin_data = array() ): array {
		$meta = (array) $meta;
		if ( plugin_basename( DEVORBA_FILE ) !== $file || ! current_user_can( 'install_plugins' ) ) {
			return $meta;
		}
		if ( ( is_array( $plugin_data ) && isset( $plugin_data['slug'] ) ) || self::has_details_link( $meta ) ) {
			return $meta;
		}
		$url    = add_query_arg(
			array(
				'tab'       => 'plugin-information',
				'plugin'    => self::SLUG,
				'TB_iframe' => 'true',
				'width'     => '772',
				'height'    => '550',
			),
			network_admin_url( 'plugin-install.php' )
		);
		$meta[] = sprintf(
			'<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="%s">%s</a>',
			esc_url( $url ),
			/* translators: %s: Plugin name. */
			esc_attr( sprintf( __( 'More information about %s' ), 'DeVorbaWP' ) ), // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's string.
			esc_attr( 'DeVorbaWP' ),
			esc_html__( 'View details' ) // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's string.
		);
		return $meta;
	}

	/**
	 * Pure: whether the row meta already holds a plugin-information ("View details") link.
	 */
	private static function has_details_link( array $meta ): bool {
		foreach ( $meta as $link ) {
			if ( is_string( $link ) && false !== strpos( $link, 'open-plugin-details-modal' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * plugins_api: the plugin-information window for our slug, built from details(). Other slugs
	 * and actions are returned untouched.
	 *
	 * @param false|object|array $res    Result so far.
	 * @param string             $action API action.
	 * @param object             $args   API arguments.
	 * @return false|object|array
	 */
	public static function plugins_api( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $res;
		}
		return self::info( self::details() );
	}

	/**
	 * The data of the window: what the plugin ships, with the signed manifest's values over it
	 * when a valid manifest is available (a missing or invalid one keeps the bundled data).
	 *
	 * @return array{version:string,released:string,changelog:array,requires:string,requires_php:string,tested:string}
	 */
	public static function details(): array {
		$readme  = DEVORBA_PATH . 'README.md';
		$entries = is_readable( $readme ) ? self::parse_changelog( (string) file_get_contents( $readme ) ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$details = array(
			'version'      => DEVORBA_VERSION,
			'released'     => self::released( $entries ),
			'changelog'    => array_slice( $entries, 0, self::CHANGELOG_LIMIT ),
			'requires'     => Plugin::MIN_WP_VERSION,
			'requires_php' => '7.4',
			'tested'       => self::TESTED,
		);
		$signed = Updater::manifest_details();
		if ( null !== $signed ) {
			$details = array_merge( $details, array_intersect_key( $signed, $details ) );
			$details['changelog'] = array_slice( (array) $details['changelog'], 0, self::CHANGELOG_LIMIT );
		}
		return $details;
	}

	/**
	 * The plugins_api object WordPress's plugin-information window reads.
	 *
	 * @param array $details details().
	 */
	public static function info( array $details ): \stdClass {
		$info               = new \stdClass();
		$info->name         = 'DeVorbaWP';
		$info->slug         = self::SLUG;
		$info->version      = esc_html( (string) $details['version'] );
		$info->author       = '<a href="' . esc_url( self::AUTHOR_URI ) . '">' . esc_html( self::AUTHOR ) . '</a>';
		$info->homepage     = self::HOMEPAGE;
		$info->requires     = esc_html( (string) ( $details['requires'] ?? Plugin::MIN_WP_VERSION ) );
		$info->requires_php = esc_html( (string) ( $details['requires_php'] ?? '7.4' ) );
		$info->tested       = esc_html( self::tested_for( (string) get_bloginfo( 'version' ), (string) ( $details['tested'] ?? self::TESTED ) ) );
		// Core shows it as "x hours ago": only an exact time is right (a date alone is midnight UTC).
		if ( self::has_time( (string) ( $details['released'] ?? '' ) ) ) {
			$info->last_updated = esc_html( (string) $details['released'] );
		}
		$info->external     = true;
		$info->sections     = array(
			'description'  => wp_kses_post( self::description_html() ),
			'installation' => wp_kses_post( self::installation_html() ),
			'faq'          => wp_kses_post( self::faq_html() ),
			'screenshots'  => wp_kses_post( self::screenshots_html() ),
			'changelog'    => wp_kses_post( self::changelog_html( (array) $details['changelog'] ) ),
		);
		return $info;
	}

	/**
	 * Pure: "Compatible up to" for a site on $wp_version. Like WordPress.org's "Tested up to",
	 * TESTED covers its minor releases: a 7.1.5 site gets 7.1.5 (WordPress compares the full
	 * version and would warn on 7.1), other versions get TESTED.
	 */
	public static function tested( string $wp_version ): string {
		return self::tested_for( $wp_version, self::TESTED );
	}

	/**
	 * Pure: tested() for a given "Tested up to" major version (the bundled TESTED or the
	 * manifest's tested_wp).
	 */
	public static function tested_for( string $wp_version, string $tested ): string {
		$wp_version = explode( '-', $wp_version )[0];
		return 0 === strpos( $wp_version . '.', $tested . '.' ) ? $wp_version : $tested;
	}

	private static function description_html(): string {
		$items = array(
			__( 'Pages, posts, custom post types, categories, tags and custom taxonomies, menus and widgets.', 'devorba' ),
			__( 'ACF / SCF fields and options pages, Contact Form 7 forms.', 'devorba' ),
			__( 'WooCommerce products and variations, categories, tags and attributes, the shop pages, cart, checkout and order emails.', 'devorba' ),
			__( 'Theme, plugin and WordPress strings, on the Strings screen, with .po export and import.', 'devorba' ),
			__( 'Language URLs (/en/), translated slugs, hreflang tags and a language switcher: block, menu item, shortcode or PHP.', 'devorba' ),
			__( 'Import of sites translated with WPML: languages, settings, translations and strings, with the same URLs.', 'devorba' ),
		);
		return '<p>' . esc_html__( 'DeVorbaWP makes a WordPress site multilingual. Each page, post, category and menu gets a version in every language, linked to the others, and visitors move between them with a language switcher.', 'devorba' ) . '</p>'
			. '<p>' . esc_html__( 'What it translates:', 'devorba' ) . '</p>'
			. self::list_html( $items, 'ul' )
			. '<p>' . esc_html__( 'The admin is in English, Romanian and Russian. Free software, GPL-2.0-or-later, made by RT.md.', 'devorba' ) . '</p>';
	}

	private static function installation_html(): string {
		$steps = array(
			__( 'In Plugins → Add Plugin → Upload Plugin, upload the devorbawp zip, then activate DeVorbaWP.', 'devorba' ),
			__( 'Open DeVorbaWP → Settings → Languages, add the languages of the site and choose the default one.', 'devorba' ),
			__( 'Translate content from the lists and the editor, and texts of the theme and plugins in DeVorbaWP → Strings.', 'devorba' ),
			__( 'Coming from WPML: back up the site, deactivate WPML, activate DeVorbaWP and follow DeVorbaWP → Import from WPML (or wp devorba import-wpml). The migration guide in the plugin\'s docs folder explains each step.', 'devorba' ),
		);
		return self::list_html( $steps, 'ol' );
	}

	/**
	 * The screenshots published on the plugin's site, as WordPress.org lists them:
	 * <ol><li><a><img></a><p>caption</p></li>…</ol>.
	 */
	private static function screenshots_html(): string {
		$shots = array(
			'overview'           => array(
				__( 'Overview. How much is translated in each language and what you still have to do.', 'devorba' ),
				__( 'The Overview screen: how much is translated in each language and what is left', 'devorba' ),
			),
			'strings'            => array(
				__( 'Strings. Sources on the left, the list in the middle, the translation on the right.', 'devorba' ),
				__( 'The Strings screen: sources on the left, the list in the middle, the translation on the right', 'devorba' ),
			),
			'settings-languages' => array(
				__( 'Languages. The order, address and name of each language.', 'devorba' ),
				__( 'Settings, the Languages section', 'devorba' ),
			),
			'settings-switcher'  => array(
				__( 'The switcher. Four ways to put it on the site, with a preview.', 'devorba' ),
				__( 'Settings, the Language switcher section', 'devorba' ),
			),
			'editor-metabox'     => array(
				__( 'In the editor. The page’s translations, one click away from a duplicate.', 'devorba' ),
				__( 'The page editor with the Translations box', 'devorba' ),
			),
			'posts-list'         => array(
				__( 'The pages list. On each row, the languages the page exists in.', 'devorba' ),
				__( 'The pages list with the language flags on each row', 'devorba' ),
			),
			'front-en'           => array(
				__( 'On the site. The translated menu and the switcher, in English.', 'devorba' ),
				__( 'The demo site’s home page in English, with the language switcher in the menu', 'devorba' ),
			),
		);
		$html  = '';
		foreach ( $shots as $name => $texts ) {
			$url   = esc_url( self::HOMEPAGE . 'assets/shots/' . $name . '.webp' );
			$html .= '<li><a href="' . $url . '"><img src="' . $url . '" alt="' . esc_attr( $texts[1] ) . '" loading="lazy"></a><p>' . esc_html( $texts[0] ) . '</p></li>';
		}
		return '<ol>' . $html . '</ol>';
	}

	private static function faq_html(): string {
		$faq = array(
			array(
				__( 'Does it need WPML?', 'devorba' ),
				__( 'No. DeVorbaWP works on its own and does not run while WPML is active. WPML\'s data is only needed to import a site already translated with it.', 'devorba' ),
			),
			array(
				__( 'Can it import a site from WPML?', 'devorba' ),
				__( 'Yes: languages and settings, translated slugs, the translations of posts, pages, terms, menus and Contact Form 7 forms, ACF field modes and translated strings. URLs stay the same, and WPML\'s data is left untouched until you delete it in a separate step.', 'devorba' ),
			),
			array(
				__( 'Does it translate WooCommerce?', 'devorba' ),
				__( 'Yes, WooCommerce 8.9 or newer: translated products and variations with stock shared by every language, the shop pages per language, the cart and checkout (block ones included), orders that keep their language with their emails, and the texts of the WooCommerce settings on the Strings screen. Multi-currency is not included.', 'devorba' ),
			),
			array(
				__( 'Can editors translate?', 'devorba' ),
				__( 'Yes. Editors translate the content they can edit and the strings on the Strings screen; the settings and the import stay with administrators.', 'devorba' ),
			),
		);
		$html = '';
		foreach ( $faq as $qa ) {
			$html .= '<h4>' . esc_html( $qa[0] ) . '</h4><p>' . esc_html( $qa[1] ) . '</p>';
		}
		return $html;
	}

	/**
	 * @param string[] $items Plain texts.
	 * @param string   $tag   ul or ol.
	 */
	private static function list_html( array $items, string $tag ): string {
		$html = '';
		foreach ( $items as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}
		return '<' . $tag . '>' . $html . '</' . $tag . '>';
	}

	/**
	 * Pure: the entries of the "## Changelog" section of a README, newest first as written.
	 * An entry starts at "### <version> ..."; its date is the first YYYY-MM-DD in that heading.
	 *
	 * @return array<int,array{version:string,date:string,lines:string[]}>
	 */
	public static function parse_changelog( string $readme ): array {
		$entries = array();
		$inside  = false;
		$current = null;
		foreach ( preg_split( '/\r\n|\r|\n/', $readme ) as $line ) {
			if ( preg_match( '/^##\s+(.*)$/', $line, $m ) && 0 !== strpos( $line, '###' ) ) {
				if ( $inside ) {
					break;
				}
				$inside = ( 'changelog' === strtolower( trim( $m[1] ) ) );
				continue;
			}
			if ( ! $inside ) {
				continue;
			}
			if ( preg_match( '/^###\s+v?(\d+(?:\.\d+)+)\b(.*)$/', $line, $m ) ) {
				if ( null !== $current ) {
					$entries[] = $current;
				}
				$current = array(
					'version' => $m[1],
					'date'    => preg_match( '/\b(\d{4}-\d{2}-\d{2})\b/', $m[2], $d ) ? $d[1] : '',
					'lines'   => array(),
				);
				continue;
			}
			if ( null !== $current ) {
				$current['lines'][] = $line;
			}
		}
		if ( null !== $current ) {
			$entries[] = $current;
		}
		return $entries;
	}

	/**
	 * Release time of the running version: the bundled stamp, else the changelog date (shown by
	 * info() only when it has a time).
	 */
	private static function released( array $entries ): string {
		$time = self::bundled_release( DEVORBA_PATH . self::RELEASE_FILE, DEVORBA_VERSION );
		return '' !== $time ? $time : self::release_date( $entries, DEVORBA_VERSION );
	}

	/**
	 * The release time of $version in a release stamp file ("Y-m-d H:i:s GMT", as
	 * Updater::released_for_window()), '' when the file is missing, unreadable, of another
	 * version or holds no time.
	 */
	public static function bundled_release( string $file, string $version ): string {
		if ( ! is_readable( $file ) ) {
			return '';
		}
		$stamp = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		if ( ! is_array( $stamp ) || ! isset( $stamp['version'], $stamp['released'] ) || $version !== $stamp['version'] || ! is_string( $stamp['released'] ) ) {
			return '';
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $stamp['released'] ) ) {
			return '';
		}
		$time = Updater::released_for_window( $stamp['released'] );
		return self::has_time( $time ) ? $time : '';
	}

	/**
	 * Pure: whether a released value holds a time of day, not only a date.
	 */
	private static function has_time( string $released ): bool {
		return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $released );
	}

	/**
	 * Pure: the date of $version among parse_changelog() entries, '' when unknown.
	 */
	public static function release_date( array $entries, string $version ): string {
		foreach ( $entries as $entry ) {
			if ( isset( $entry['version'], $entry['date'] ) && $version === $entry['version'] ) {
				return (string) $entry['date'];
			}
		}
		return '';
	}

	/**
	 * Pure: parse_changelog() entries as HTML. Every text is escaped first; then "- " lines
	 * become list items, other lines paragraphs, and **bold**, `code` and web links are kept
	 * (links to README anchors become their text).
	 */
	public static function changelog_html( array $entries ): string {
		$html = '';
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['version'] ) || ! is_scalar( $entry['version'] ) ) {
				continue;
			}
			$title = esc_html( (string) $entry['version'] );
			if ( ! empty( $entry['date'] ) && is_scalar( $entry['date'] ) ) {
				$title .= ' – ' . esc_html( (string) $entry['date'] );
			}
			$html .= '<h4>' . $title . '</h4>';
			$list  = '';
			foreach ( isset( $entry['lines'] ) && is_array( $entry['lines'] ) ? $entry['lines'] : array() as $line ) {
				$line = trim( (string) $line );
				if ( '' === $line ) {
					continue;
				}
				if ( 0 === strpos( $line, '- ' ) ) {
					$list .= '<li>' . self::inline( substr( $line, 2 ) ) . '</li>';
					continue;
				}
				if ( '' !== $list ) {
					$html .= '<ul>' . $list . '</ul>';
					$list  = '';
				}
				$html .= '<p>' . self::inline( $line ) . '</p>';
			}
			if ( '' !== $list ) {
				$html .= '<ul>' . $list . '</ul>';
			}
		}
		return $html;
	}

	/**
	 * Escaped text with the Markdown inline forms the README uses.
	 */
	private static function inline( string $text ): string {
		$html = esc_html( $text );
		$html = (string) preg_replace( '/`([^`]+)`/', '<code>$1</code>', $html );
		$html = (string) preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $html );
		return (string) preg_replace_callback(
			'/\[([^\]]+)\]\(([^)\s]+)\)/',
			static function ( array $m ): string {
				$url = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' );
				if ( ! preg_match( '#^https?://#i', $url ) ) {
					return $m[1];
				}
				return '<a href="' . esc_url( $url ) . '">' . $m[1] . '</a>';
			},
			$html
		);
	}
}
