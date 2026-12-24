<?php
/**
 * Plugin settings stored in the `devorba_settings` option.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION = 'devorba_settings';

	/**
	 * Valid custom-field handling modes.
	 */
	const FIELD_MODES = array( 'ignore', 'copy', 'copy_once', 'translate' );

	/**
	 * Supported URL modes. Only language directories are implemented; other values are
	 * stored as 'directory' rather than accepted and silently half-working.
	 */
	const URL_MODES = array( 'directory' );

	/**
	 * Templates of the compat language selector ('' keeps the list markup).
	 */
	const SWITCHER_TEMPLATES = array( '', 'list', 'list_vertical', 'dropdown', 'dropdown_click' );

	/**
	 * Language names shown by the compat language selector: native, translated (in the current
	 * language), both, or none (flags only).
	 */
	const SWITCHER_NAMES = array( 'native', 'current', 'both', 'none' );

	/**
	 * Layouts of the DeVorbaWP switcher (block, shortcode, PHP function, menu item).
	 */
	const SWITCHER_LAYOUTS = array( 'list', 'dropdown' );

	/**
	 * Language names of the DeVorbaWP switcher: native, in the language of the page, both, or
	 * the short code ("Ro", "En"; the native name stays the accessible name).
	 */
	const SWITCHER_NAME_MODES = array( 'native', 'current', 'both', 'code' );

	/**
	 * How the dropdown of the DeVorbaWP switcher opens: on click (a plain <details>), or on hover
	 * too (and on focus and tap).
	 */
	const SWITCHER_DROPDOWN_OPEN = array( 'click', 'hover' );

	/**
	 * What a request under the prefix of a non-default language gets when the content is not
	 * translated into that language (0.9.1): a 404, as in earlier versions, or a 301 redirect to
	 * the translation under its own slug, else to the default-language item (Untranslated).
	 */
	const UNTRANSLATED_MODES = array( '404', 'redirect' );

	/**
	 * Maximum length (characters) of a custom language name.
	 */
	const LANGUAGE_NAME_MAX = 50;

	public static function defaults(): array {
		return array(
			'languages'        => array( 'ro' ),
			'default_language' => 'ro',
			// Active languages visitors do not see (0.9.0): sent to the default language, out of the
			// switcher, hreflang and sitemaps. Users who can edit still see them (HiddenLanguages).
			'hidden_languages' => array(),
			'url'              => array(
				'mode'           => 'directory',
				'prefix_default' => 0,
			),
			'post_types'       => array(
				'post'               => 1,
				'page'               => 1,
				'attachment'         => 1,
				'wp_block'           => 1,
				'wp_navigation'      => 1,
				'wp_template'        => 1,
				'wp_template_part'   => 1,
				'wpcf7_contact_form' => 1,
			),
			'taxonomies'       => array(
				'category' => 1,
				'post_tag' => 1,
				'nav_menu' => 1,
			),
			'slugs'            => array(
				'post_type' => array(),
				'taxonomy'  => array(),
			),
			'sync'             => array(
				'parent'         => 1,
				'template'       => 1,
				'menu_order'     => 1,
				'date'           => 1,
				'format'         => 1,
				'sticky'         => 1,
				'comment_status' => 1,
				'taxonomies'     => 1,
				'delete'         => 0,
			),
			'fields'           => array(),
			// Translations share the attachment (one file, one media item). Sites with settings
			// stored before 0.5.1 keep copies on (Plugin::keep_previous_defaults()).
			'media_duplicate'  => 0,
			// ACF/SCF options pages: an empty field of another language shows the default
			// language's value on the site (Integrations\Acf\Options). Kept off on sites upgraded
			// with per-language values (Plugin::keep_previous_defaults()).
			'acf_options_fallback' => 1,
			// ACF/SCF options pages (0.9.1): every language reads and saves its own options_{lang}
			// values, whatever the field's Copy/Don't translate mode, as ACFML does. Off: those
			// fields share the default language's value. The WPML import turns it on with ACFML.
			'acf_options_per_language' => 0,
			// With the fallback off (0.9.4): a text, text area or editor field set to Translate that
			// was never saved in a language still shows the default language's value, as ACFML does
			// since it has that module. Set by the WPML import only.
			'acf_options_fallback_text' => 0,
			'hreflang'         => 1,
			// New Cyrillic slugs get Latin letters (0.9.7, LatinSlugs). Stored ones never change by it.
			'latin_slugs'      => 1,
			// Untranslated content under a language prefix (0.9.1): '404' keeps the behaviour of
			// earlier versions; the WPML import sets 'redirect' (what WPML does).
			'untranslated'     => '404',
			'adjust_ids'       => 0,
			'compat_wpml'      => 1,
			// The DeVorbaWP switcher: the defaults of the block, shortcode, PHP function and menu
			// item. They are the look it had before these settings existed.
			'switcher_layout'       => 'list',
			'switcher_dropdown_open' => 'click',
			'switcher_flags'        => 1,
			'switcher_names'        => 'native',
			'switcher_current'      => 1,
			'switcher_skip_missing' => 0,
			'compat_switcher_template' => '',
			'compat_switcher_current'  => 1,
			'compat_switcher_names'    => 'native',
			'compat_switcher_flags'    => 0,
			'compat_skip_missing'      => 1,
			'language_names'   => array(),
			'language_display_names' => array(),
			'widget_languages' => array(),
			'strings_autoregister'         => 0,
			'strings_autoregister_domains' => array(),
			// Integrations turned on by hand (0.8.0): off, none of their code runs, even when their
			// plugin is active (Integrations\Loader::detect()). Only the keys listed here exist.
			'integrations'                 => array(
				'woocommerce' => 0,
			),
		);
	}

	/**
	 * Normalise a key used in settings maps (post type, taxonomy, field slug...).
	 */
	private static function key( $key ): string {
		return strtolower( preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $key ) );
	}

	/**
	 * Keep only known, unique, lowercased language codes.
	 *
	 * @param mixed $codes
	 */
	private static function codes( $codes ): array {
		$out = array();
		foreach ( is_array( $codes ) ? $codes : array() as $code ) {
			$code = strtolower( trim( (string) $code ) );
			if ( null !== Languages::get( $code ) && ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * Map of key => 0/1 flags. Keys missing from $in are not carried over.
	 *
	 * @param mixed $in
	 */
	private static function flags( $in ): array {
		$out = array();
		foreach ( is_array( $in ) ? $in : array() as $k => $v ) {
			$k = self::key( $k );
			if ( '' !== $k ) {
				$out[ $k ] = empty( $v ) ? 0 : 1;
			}
		}
		return $out;
	}

	/**
	 * Slug translations: [ type => [ lang => slug ] ].
	 *
	 * @param mixed $in
	 */
	private static function slug_map( $in ): array {
		$out = array();
		foreach ( is_array( $in ) ? $in : array() as $type => $langs ) {
			$type = self::key( $type );
			if ( '' === $type || ! is_array( $langs ) ) {
				continue;
			}
			foreach ( $langs as $lang => $slug ) {
				$lang = strtolower( (string) $lang );
				$slug = (string) $slug;
				if ( false !== strpos( $slug, '%' ) && 1 === preg_match( '//u', rawurldecode( $slug ) ) ) {
					$slug = rawurldecode( $slug ); // As sanitize_title() gives other alphabets.
				}
				$slug = trim( (string) preg_replace( '/[^\p{L}\p{N}_\-]+/u', '-', strtolower( trim( $slug ) ) ), '-' );
				if ( null !== Languages::get( $lang ) && '' !== $slug ) {
					$out[ $type ][ $lang ] = $slug;
				}
			}
		}
		return $out;
	}

	/**
	 * Custom names of languages: [ code => name ] for known codes. Tags and control characters
	 * are removed, whitespace is collapsed, names are cut to LANGUAGE_NAME_MAX characters; empty names
	 * are dropped, and with $drop_native names equal to the built-in native name too (the built-in
	 * one applies).
	 *
	 * @param array $in
	 * @param bool  $drop_native Drop names equal to the built-in native name.
	 */
	private static function language_names( array $in, bool $drop_native = true ): array {
		$out = array();
		foreach ( $in as $code => $name ) {
			$code     = strtolower( trim( (string) $code ) );
			$language = Languages::get( $code );
			if ( null === $language || ! is_scalar( $name ) ) {
				continue;
			}
			$name = strip_tags( (string) $name );
			$name = trim( (string) preg_replace( '/[\p{Cc}\s]+/u', ' ', $name ) );
			if ( function_exists( 'mb_substr' ) ) {
				$name = trim( mb_substr( $name, 0, self::LANGUAGE_NAME_MAX, 'UTF-8' ) );
			} else {
				$name = trim( (string) preg_replace( '/^(.{' . self::LANGUAGE_NAME_MAX . '}).*$/us', '$1', $name ) );
			}
			if ( '' !== $name && ( ! $drop_native || $name !== $language['native'] ) ) {
				$out[ $code ] = $name;
			}
		}
		return $out;
	}

	/**
	 * Sanitize raw input into a complete, valid settings array.
	 * Keys absent from $in take their default value. Pure PHP (no WordPress calls).
	 */
	public static function sanitize( array $in ): array {
		$d   = self::defaults();
		$out = $d;

		$languages = self::codes( isset( $in['languages'] ) ? $in['languages'] : null );
		if ( ! $languages ) {
			$languages = $d['languages'];
		}
		$out['languages'] = $languages;

		$default = isset( $in['default_language'] ) ? strtolower( (string) $in['default_language'] ) : '';
		$out['default_language'] = in_array( $default, $languages, true ) ? $default : $languages[0];

		// Hidden languages: active ones only, never the default, in the order of the languages.
		$hidden = self::codes( isset( $in['hidden_languages'] ) ? $in['hidden_languages'] : null );
		$out['hidden_languages'] = array();
		foreach ( $languages as $code ) {
			if ( $code !== $out['default_language'] && in_array( $code, $hidden, true ) ) {
				$out['hidden_languages'][] = $code;
			}
		}

		if ( isset( $in['url'] ) && is_array( $in['url'] ) ) {
			$mode                     = isset( $in['url']['mode'] ) ? (string) $in['url']['mode'] : '';
			$out['url']['mode']       = in_array( $mode, self::URL_MODES, true ) ? $mode : $d['url']['mode'];
			$out['url']['prefix_default'] = empty( $in['url']['prefix_default'] ) ? 0 : 1;
		}

		foreach ( array( 'post_types', 'taxonomies' ) as $k ) {
			if ( isset( $in[ $k ] ) && is_array( $in[ $k ] ) ) {
				$out[ $k ] = self::flags( $in[ $k ] );
			}
		}

		if ( isset( $in['slugs'] ) && is_array( $in['slugs'] ) ) {
			foreach ( array( 'post_type', 'taxonomy' ) as $k ) {
				$out['slugs'][ $k ] = self::slug_map( isset( $in['slugs'][ $k ] ) ? $in['slugs'][ $k ] : array() );
			}
		}

		if ( isset( $in['sync'] ) && is_array( $in['sync'] ) ) {
			foreach ( $d['sync'] as $flag => $default_value ) {
				if ( array_key_exists( $flag, $in['sync'] ) ) {
					$out['sync'][ $flag ] = empty( $in['sync'][ $flag ] ) ? 0 : 1;
				}
			}
		}

		if ( isset( $in['fields'] ) && is_array( $in['fields'] ) ) {
			$out['fields'] = array();
			foreach ( $in['fields'] as $meta_key => $mode ) {
				$meta_key = trim( preg_replace( '/[^A-Za-z0-9_\-\.:*]/', '', (string) $meta_key ) );
				if ( '' !== $meta_key && in_array( $mode, self::FIELD_MODES, true ) ) {
					$out['fields'][ $meta_key ] = $mode;
				}
			}
		}

		foreach ( array( 'media_duplicate', 'acf_options_fallback', 'acf_options_fallback_text', 'acf_options_per_language', 'hreflang', 'latin_slugs', 'adjust_ids', 'compat_wpml', 'compat_skip_missing', 'compat_switcher_current', 'compat_switcher_flags', 'strings_autoregister', 'switcher_flags', 'switcher_current', 'switcher_skip_missing' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
			}
		}

		if ( isset( $in['untranslated'] ) && is_scalar( $in['untranslated'] ) && in_array( (string) $in['untranslated'], self::UNTRANSLATED_MODES, true ) ) {
			$out['untranslated'] = (string) $in['untranslated'];
		}

		if ( isset( $in['compat_switcher_template'] ) && is_string( $in['compat_switcher_template'] ) && in_array( $in['compat_switcher_template'], self::SWITCHER_TEMPLATES, true ) ) {
			$out['compat_switcher_template'] = $in['compat_switcher_template'];
		}

		if ( isset( $in['compat_switcher_names'] ) && is_string( $in['compat_switcher_names'] ) && in_array( $in['compat_switcher_names'], self::SWITCHER_NAMES, true ) ) {
			$out['compat_switcher_names'] = $in['compat_switcher_names'];
		}

		if ( isset( $in['switcher_layout'] ) && is_string( $in['switcher_layout'] ) && in_array( $in['switcher_layout'], self::SWITCHER_LAYOUTS, true ) ) {
			$out['switcher_layout'] = $in['switcher_layout'];
		}

		if ( isset( $in['switcher_dropdown_open'] ) && is_string( $in['switcher_dropdown_open'] ) && in_array( $in['switcher_dropdown_open'], self::SWITCHER_DROPDOWN_OPEN, true ) ) {
			$out['switcher_dropdown_open'] = $in['switcher_dropdown_open'];
		}

		if ( isset( $in['switcher_names'] ) && is_string( $in['switcher_names'] ) && in_array( $in['switcher_names'], self::SWITCHER_NAME_MODES, true ) ) {
			$out['switcher_names'] = $in['switcher_names'];
		}

		if ( isset( $in['language_names'] ) && is_array( $in['language_names'] ) ) {
			$out['language_names'] = self::language_names( $in['language_names'] );
		}

		if ( isset( $in['language_display_names'] ) && is_array( $in['language_display_names'] ) ) {
			$out['language_display_names'] = array();
			foreach ( $in['language_display_names'] as $display => $names ) {
				$display = strtolower( trim( (string) $display ) );
				if ( null === Languages::get( $display ) || ! is_array( $names ) ) {
					continue;
				}
				unset( $names[ $display ] ); // A language's own name lives in language_names.
				$names = self::language_names( $names, false );
				unset( $names[ $display ] );
				if ( $names ) {
					$out['language_display_names'][ $display ] = $names;
				}
			}
		}

		if ( isset( $in['widget_languages'] ) && is_array( $in['widget_languages'] ) ) {
			$out['widget_languages'] = array();
			foreach ( $in['widget_languages'] as $widget => $codes ) {
				$widget = self::key( $widget );
				$codes  = self::codes( $codes );
				if ( '' !== $widget && $codes ) {
					$out['widget_languages'][ $widget ] = $codes;
				}
			}
		}

		if ( isset( $in['strings_autoregister_domains'] ) && is_array( $in['strings_autoregister_domains'] ) ) {
			$out['strings_autoregister_domains'] = array();
			foreach ( $in['strings_autoregister_domains'] as $domain ) {
				// Text domains are case-sensitive slugs: keep the case, drop everything else.
				$domain = is_scalar( $domain ) ? preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $domain ) : '';
				if ( '' !== $domain && ! in_array( $domain, $out['strings_autoregister_domains'], true ) ) {
					$out['strings_autoregister_domains'][] = $domain;
				}
			}
		}

		if ( isset( $in['integrations'] ) && is_array( $in['integrations'] ) ) {
			foreach ( $d['integrations'] as $integration => $default_value ) {
				if ( array_key_exists( $integration, $in['integrations'] ) ) {
					$out['integrations'][ $integration ] = empty( $in['integrations'][ $integration ] ) ? 0 : 1;
				}
			}
		}

		return $out;
	}

	/**
	 * Per-request memo of get(): the sanitized settings, or null when not computed yet.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Incremented whenever the memoised settings are recomputed (dependent caches key on it).
	 *
	 * @var int
	 */
	private static $generation = 0;

	/**
	 * Drop the memo whenever the option is written or deleted.
	 */
	public static function init(): void {
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook ) {
			add_action( $hook . self::OPTION, array( __CLASS__, 'flush_cache' ) );
		}
		// Multisite: another site's options.
		add_action( 'switch_blog', array( __CLASS__, 'flush_cache' ) );
	}

	/**
	 * Forget the memo. Called by the option hooks and Settings::update(); also for writes that
	 * bypass the hooks (a rolled-back transaction in tests, a direct SQL write).
	 */
	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * Changes whenever get() recomputes its result.
	 */
	public static function generation(): int {
		return self::$generation;
	}

	/**
	 * Current settings, always complete and valid. Memoised for the request: the option is read
	 * and sanitized once, then again only after a write (option hooks, update()) or flush_cache().
	 */
	public static function get(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$stored      = get_option( self::OPTION, array() );
		self::$cache = self::sanitize( is_array( $stored ) ? $stored : array() );
		self::$generation++;
		return self::$cache;
	}

	/**
	 * Whether a post type ('post_types') or taxonomy ('taxonomies') is translatable.
	 * Settings win; types missing from the settings fall back to the XML config.
	 */
	public static function translatable( string $group, string $name ): bool {
		$settings = self::get();
		if ( isset( $settings[ $group ][ $name ] ) ) {
			return ! empty( $settings[ $group ][ $name ] );
		}
		$config = \DeVorba\Config\Reader::get();
		return ! empty( $config[ $group ][ $name ] );
	}

	/**
	 * Registered post types and taxonomies that are translatable now (filters included, so the
	 * types that follow another one, such as WooCommerce variations, are listed too):
	 * [ 'post_types' => names, 'taxonomies' => names ].
	 *
	 * @return array<string,string[]>
	 */
	public static function translatable_names(): array {
		$out = array(
			'post_types' => array(),
			'taxonomies' => array(),
		);
		foreach ( get_post_types() as $name ) {
			if ( devorba_is_translatable_post_type( (string) $name ) ) {
				$out['post_types'][] = (string) $name;
			}
		}
		foreach ( get_taxonomies() as $name ) {
			if ( devorba_is_translatable_taxonomy( (string) $name ) ) {
				$out['taxonomies'][] = (string) $name;
			}
		}
		return $out;
	}

	/**
	 * Give the default language to the existing items of the types that became translatable
	 * since $before (a translatable_names() result). Returns the number of items completed.
	 *
	 * @param array<string,string[]> $before translatable_names() before the change.
	 */
	public static function backfill_enabled( array $before ): int {
		$done = 0;
		foreach ( self::translatable_names() as $group => $names ) {
			$was = isset( $before[ $group ] ) ? (array) $before[ $group ] : array();
			foreach ( array_diff( $names, $was ) as $name ) {
				$done += self::backfill_language( $group, (string) $name );
			}
		}
		return $done;
	}

	/**
	 * Give the default language to the items of a post type ('post_types') or taxonomy
	 * ('taxonomies') that have no language row, in batches of 500 (filter devorba/backfill_batch),
	 * each item in a group of its own, as an import does. Until then such items only count as
	 * the default language. Auto-drafts are left alone (they get a language when saved).
	 * Returns the number of items completed.
	 */
	public static function backfill_language( string $group, string $name ): int {
		global $wpdb;
		$table = \DeVorba\Installer::table();
		if ( 'post_types' === $group ) {
			$type   = 'post_' . $name;
			$select = "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$table} t ON t.element_type = %s AND t.element_id = p.ID WHERE p.post_type = %s AND p.post_status <> 'auto-draft' AND t.id IS NULL ORDER BY p.ID LIMIT %d";
		} elseif ( 'taxonomies' === $group ) {
			$type   = 'tax_' . $name;
			$select = "SELECT tt.term_taxonomy_id FROM {$wpdb->term_taxonomy} tt LEFT JOIN {$table} t ON t.element_type = %s AND t.element_id = tt.term_taxonomy_id WHERE tt.taxonomy = %s AND t.id IS NULL ORDER BY tt.term_taxonomy_id LIMIT %d";
		} else {
			return 0;
		}
		$lang  = (string) self::get()['default_language'];
		$batch = max( 1, (int) apply_filters( 'devorba/backfill_batch', 500 ) );
		$done  = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $select, $type, $name, $batch ) ) );
			if ( ! $ids ) {
				break;
			}
			$values = array();
			foreach ( $ids as $id ) {
				$values[] = $wpdb->prepare( '(0, %s, %d, %s)', $type, $id, $lang );
			}
			$in = implode( ',', $ids );
			// IGNORE: an item given a language by another request since the SELECT keeps it, and
			// does not make the rest of the batch fail with it.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$result = $wpdb->query( "INSERT IGNORE INTO {$table} (group_id, element_type, element_id, lang) VALUES " . implode( ',', $values ) );
			if ( false === $result ) {
				break;
			}
			$inserted = (int) $result;
			// Each item starts its own group: group_id = the id of its row.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET group_id = id WHERE group_id = 0 AND element_type = %s AND element_id IN ({$in})", $type ) );
			Translations::forget( $type, $ids );
			$done += $inserted;
			// A full batch may have more after it, even when every one of its items was taken
			// meanwhile (they all have a row now, so the next SELECT moves on).
		} while ( count( $ids ) === $batch );
		return $done;
	}

	/**
	 * Settings that shape the rewrite rules and generated links (integrations: the WooCommerce one
	 * gives the Shop, Cart and Checkout pages their per-language routes).
	 */
	const ROUTING_KEYS = array( 'languages', 'default_language', 'url', 'slugs', 'post_types', 'taxonomies', 'integrations' );

	/**
	 * Sanitize and persist (autoloaded). Returns what was stored.
	 *
	 * Flushes the rewrite rules when routing settings change (drops them when an integration switch
	 * changes, for the next request to rebuild) and re-establishes
	 * the current language for the running request.
	 */
	public static function update( array $in ): array {
		$old   = self::get();
		$clean = self::sanitize( $in );
		update_option( self::OPTION, $clean, true );
		self::flush_cache();
		if ( $old['integrations'] !== $clean['integrations'] ) {
			// An integration is loaded (or not) at boot: rules rebuilt now would miss its routes (or
			// keep them). Dropped instead, so the next request builds them with the right code.
			delete_option( 'rewrite_rules' );
		} else {
			foreach ( self::ROUTING_KEYS as $key ) {
				if ( $old[ $key ] !== $clean[ $key ] ) {
					Router::flush();
					break;
				}
			}
		}
		Context::reset();
		return $clean;
	}
}
