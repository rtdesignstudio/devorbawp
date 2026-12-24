<?php
/**
 * Validation and catalogs of the settings sections, behind the settings REST routes.
 *
 * The save_* methods take the current settings and form-shaped input (the fields of the retired
 * Settings screen, whose rules they keep) and return the new settings, or a refusal code:
 * no_language, confirm_default, slug_duplicate. apply() maps the input of POST
 * /settings/{section} (settings-shaped: the keys of Settings::get() listed by section_keys())
 * onto them; Settings::update() sanitizes what they return.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Config\Reader;
use DeVorba\Core\FieldModes;
use DeVorba\Core\Languages;
use DeVorba\Core\Settings;
use DeVorba\Core\Switcher;

defined( 'ABSPATH' ) || exit;

class SettingsCatalog {

	/**
	 * Maximum number of distinct meta keys listed on the Fields section.
	 */
	const META_KEY_LIMIT = 500;

	const KEYS_TRANSIENT = 'devorba_meta_keys';

	/**
	 * Flags of the `sync` setting shown in the Synchronization section (`delete` is in Advanced).
	 */
	const SYNC_FLAGS = array( 'parent', 'template', 'menu_order', 'date', 'format', 'sticky', 'comment_status', 'taxonomies' );

	/**
	 * The settings each section owns: section => paths (a top-level key, or key.subkey). Every
	 * setting is in one section, except widget_languages (each widget's form).
	 */
	public static function section_keys(): array {
		$sync = array();
		foreach ( self::SYNC_FLAGS as $flag ) {
			$sync[] = 'sync.' . $flag;
		}
		$sync[] = 'media_duplicate';
		return array(
			'languages' => array( 'languages', 'default_language', 'hidden_languages', 'url', 'language_names', 'language_display_names' ),
			'content'   => array( 'post_types', 'taxonomies', 'slugs' ),
			'fields'    => array( 'fields' ),
			'sync'      => $sync,
			// Shown only when WooCommerce is active (App::config()); the key is saved either way.
			'integrations' => array( 'integrations.woocommerce' ),
			'switcher'  => array( 'switcher_layout', 'switcher_dropdown_open', 'switcher_flags', 'switcher_names', 'switcher_current', 'switcher_skip_missing', 'compat_switcher_template', 'compat_switcher_current', 'compat_switcher_names', 'compat_switcher_flags', 'compat_skip_missing' ),
			'advanced'  => array( 'hreflang', 'latin_slugs', 'untranslated', 'adjust_ids', 'compat_wpml', 'acf_options_fallback', 'acf_options_per_language', 'sync.delete', 'strings_autoregister', 'strings_autoregister_domains' ),
		);
	}

	/* ------------------------------------------------------------ REST input */

	/**
	 * New settings from the input of POST /settings/{section}, or a refusal code (no_language,
	 * confirm_default, slug_duplicate, invalid_value). Only the section's keys are read; a key
	 * that is absent keeps its value. Maps: post_types and taxonomies (public types; an absent one
	 * follows the XML config) are replaced as a whole; language_names, language_display_names,
	 * fields and slugs are merged per key ('' removes a key, a key not sent is kept).
	 *
	 * @param string $section One of section_keys().
	 * @param array  $settings Current settings.
	 * @param array  $in      Settings-shaped input.
	 * @return array|string
	 */
	public static function apply( string $section, array $settings, array $in ) {
		switch ( $section ) {
			case 'languages':
				return self::apply_languages( $settings, $in );
			case 'content':
				return self::apply_content( $settings, $in );
			case 'fields':
				return isset( $in['fields'] ) && is_array( $in['fields'] ) ? self::save_fields( $settings, array( 'fields' => $in['fields'] ) ) : $settings;
			case 'sync':
				$posted = $settings['sync'];
				foreach ( self::SYNC_FLAGS as $flag ) {
					if ( isset( $in['sync'] ) && is_array( $in['sync'] ) && array_key_exists( $flag, $in['sync'] ) ) {
						$posted[ $flag ] = self::flag( $in['sync'][ $flag ] );
					}
				}
				return self::save_sync(
					$settings,
					array(
						'sync'            => $posted,
						'media_duplicate' => array_key_exists( 'media_duplicate', $in ) ? self::flag( $in['media_duplicate'] ) : $settings['media_duplicate'],
					)
				);
			case 'integrations':
				if ( isset( $in['integrations'] ) && is_array( $in['integrations'] ) && array_key_exists( 'woocommerce', $in['integrations'] ) ) {
					$settings['integrations']['woocommerce'] = self::flag( $in['integrations']['woocommerce'] );
				}
				return $settings;
			case 'switcher':
				return self::apply_switcher( $settings, $in );
			case 'advanced':
				return self::apply_advanced( $settings, $in );
		}
		return 'invalid_section';
	}

	/**
	 * 0/1 from a JSON boolean, 0/1 or "0"/"1".
	 *
	 * @param mixed $value
	 */
	private static function flag( $value ): int {
		return empty( $value ) || 'false' === $value ? 0 : 1;
	}

	/**
	 * @return array|string
	 */
	private static function apply_languages( array $settings, array $in ) {
		$codes = isset( $in['languages'] ) ? ( is_array( $in['languages'] ) ? array_values( $in['languages'] ) : array() ) : $settings['languages'];
		$order = array();
		foreach ( $codes as $i => $code ) {
			$code = is_scalar( $code ) ? strtolower( trim( (string) $code ) ) : '';
			// A language sent twice keeps its first place.
			if ( '' !== $code && ! isset( $order[ $code ] ) ) {
				$order[ $code ] = (string) ( $i + 1 );
			}
		}
		$post = array(
			'languages'        => $codes,
			'order'            => $order,
			'default_language' => isset( $in['default_language'] ) ? $in['default_language'] : $settings['default_language'],
			'confirm_default'  => ! empty( $in['confirm_default'] ) ? 1 : 0,
			'prefix_default'   => isset( $in['url'] ) && is_array( $in['url'] ) && array_key_exists( 'prefix_default', $in['url'] ) ? self::flag( $in['url']['prefix_default'] ) : $settings['url']['prefix_default'],
		);
		if ( isset( $in['language_names'] ) && is_array( $in['language_names'] ) ) {
			// Merged by save_languages(): a name sent empty is removed, the names not sent are kept.
			$post['language_names'] = $in['language_names'];
		}
		$result = self::save_languages( $settings, $post );
		if ( is_array( $result ) && isset( $in['hidden_languages'] ) && is_array( $in['hidden_languages'] ) ) {
			// The list sent becomes the hidden languages; Settings::sanitize() keeps active codes only, never the default.
			$result['hidden_languages'] = array_values( $in['hidden_languages'] );
		}
		if ( is_array( $result ) && isset( $in['language_display_names'] ) && is_array( $in['language_display_names'] ) ) {
			$result['language_display_names'] = self::merge_display_names( (array) $result['language_display_names'], $in['language_display_names'] );
		}
		return $result;
	}

	/**
	 * language_display_names[display][code] merged with the posted ones: a name sent empty is
	 * removed, the names not sent are kept (Settings::update() sanitizes the result).
	 */
	private static function merge_display_names( array $stored, array $posted ): array {
		foreach ( $posted as $display => $names ) {
			if ( ! is_array( $names ) ) {
				continue;
			}
			$display = strtolower( trim( (string) $display ) );
			$current = isset( $stored[ $display ] ) && is_array( $stored[ $display ] ) ? $stored[ $display ] : array();
			foreach ( $names as $code => $name ) {
				$code = strtolower( trim( (string) $code ) );
				if ( ! is_scalar( $name ) || '' === trim( (string) $name ) ) {
					unset( $current[ $code ] );
				} else {
					$current[ $code ] = (string) $name;
				}
			}
			if ( $current ) {
				$stored[ $display ] = $current;
			} else {
				unset( $stored[ $display ] );
			}
		}
		return $stored;
	}

	/**
	 * @return array|string
	 */
	private static function apply_content( array $settings, array $in ) {
		$objects = self::content_objects();
		$post    = array();
		foreach ( array( 'post_types', 'taxonomies' ) as $group ) {
			if ( ! isset( $in[ $group ] ) || ! is_array( $in[ $group ] ) ) {
				continue;
			}
			foreach ( array_keys( $objects[ $group ] ) as $name ) {
				$name = (string) $name;
				if ( array_key_exists( $name, $in[ $group ] ) ) {
					$post[ $group ][ $name ] = self::flag( $in[ $group ][ $name ] ) ? 'translated' : 'not_translated';
				} else {
					$post[ $group ][ $name ] = 'config';
				}
			}
		}
		if ( isset( $in['slugs'] ) && is_array( $in['slugs'] ) ) {
			$post['slugs'] = $in['slugs'];
		}
		return self::save_content( $settings, $post );
	}

	/**
	 * @return array|string
	 */
	private static function apply_switcher( array $settings, array $in ) {
		$choices = array(
			'switcher_layout'          => Settings::SWITCHER_LAYOUTS,
			'switcher_dropdown_open'   => Settings::SWITCHER_DROPDOWN_OPEN,
			'switcher_names'           => Settings::SWITCHER_NAME_MODES,
			'compat_switcher_template' => Settings::SWITCHER_TEMPLATES,
			'compat_switcher_names'    => Settings::SWITCHER_NAMES,
		);
		foreach ( $choices as $key => $allowed ) {
			if ( ! array_key_exists( $key, $in ) ) {
				continue;
			}
			if ( ! is_string( $in[ $key ] ) || ! in_array( $in[ $key ], $allowed, true ) ) {
				return 'invalid_value';
			}
			$settings[ $key ] = $in[ $key ];
		}
		foreach ( array( 'switcher_flags', 'switcher_current', 'switcher_skip_missing', 'compat_switcher_current', 'compat_switcher_flags', 'compat_skip_missing' ) as $key ) {
			if ( array_key_exists( $key, $in ) ) {
				$settings[ $key ] = self::flag( $in[ $key ] );
			}
		}
		return $settings;
	}

	/**
	 * @return array|string
	 */
	private static function apply_advanced( array $settings, array $in ) {
		if ( array_key_exists( 'untranslated', $in ) ) {
			if ( ! is_string( $in['untranslated'] ) || ! in_array( $in['untranslated'], Settings::UNTRANSLATED_MODES, true ) ) {
				return 'invalid_value';
			}
			$settings['untranslated'] = $in['untranslated'];
		}
		$post = array();
		foreach ( array( 'hreflang', 'adjust_ids', 'compat_wpml' ) as $key ) {
			$post[ $key ] = array_key_exists( $key, $in ) ? self::flag( $in[ $key ] ) : $settings[ $key ];
		}
		$settings = self::save_advanced( $settings, $post );
		if ( isset( $in['sync'] ) && is_array( $in['sync'] ) && array_key_exists( 'delete', $in['sync'] ) ) {
			$settings['sync']['delete'] = self::flag( $in['sync']['delete'] );
		}
		if ( array_key_exists( 'latin_slugs', $in ) ) {
			$settings['latin_slugs'] = self::flag( $in['latin_slugs'] );
		}
		if ( array_key_exists( 'strings_autoregister', $in ) ) {
			$settings['strings_autoregister'] = self::flag( $in['strings_autoregister'] );
		}
		if ( array_key_exists( 'acf_options_fallback', $in ) ) {
			$settings['acf_options_fallback'] = self::flag( $in['acf_options_fallback'] );
		}
		if ( array_key_exists( 'acf_options_per_language', $in ) ) {
			$settings['acf_options_per_language'] = self::flag( $in['acf_options_per_language'] );
		}
		if ( array_key_exists( 'strings_autoregister_domains', $in ) ) {
			$domains = $in['strings_autoregister_domains'];
			if ( is_string( $domains ) ) {
				// One text, domains separated by spaces, commas or lines.
				$domains = preg_split( '/[\s,]+/', sanitize_textarea_field( $domains ), -1, PREG_SPLIT_NO_EMPTY );
			}
			// Markup is stripped, not kept as letters ("<b>x</b>" is the domain x), as in a text.
			$list = array();
			foreach ( is_array( $domains ) ? $domains : array() as $domain ) {
				if ( is_scalar( $domain ) ) {
					$list = array_merge( $list, preg_split( '/[\s,]+/', sanitize_text_field( (string) $domain ), -1, PREG_SPLIT_NO_EMPTY ) );
				}
			}
			$settings['strings_autoregister_domains'] = $list;
		}
		return $settings;
	}

	/* ------------------------------------------------------- form validation */

	/**
	 * Read a map of scalar strings from a posted array.
	 *
	 * @param mixed $value
	 */
	public static function posted_map( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$out[ (string) $k ] = (string) $v;
			}
		}
		return $out;
	}

	/**
	 * Languages section: languages[], order[code], default_language, confirm_default,
	 * prefix_default, language_names[code] (posted names only; '' removes one).
	 *
	 * @return array|string New settings, or a notice code when the save is refused.
	 */
	public static function save_languages( array $settings, array $post ) {
		$known = Languages::known();
		$order = self::posted_map( isset( $post['order'] ) ? $post['order'] : null );
		$codes = array();
		foreach ( isset( $post['languages'] ) && is_array( $post['languages'] ) ? $post['languages'] : array() as $code ) {
			$code = is_scalar( $code ) ? strtolower( trim( (string) $code ) ) : '';
			if ( isset( $known[ $code ] ) && ! in_array( $code, $codes, true ) ) {
				$codes[] = $code;
			}
		}
		if ( ! $codes ) {
			return 'no_language';
		}
		$position = array_flip( $codes );
		usort(
			$codes,
			static function ( $a, $b ) use ( $order, $position ) {
				$oa = isset( $order[ $a ] ) && '' !== $order[ $a ] ? max( 1, min( 999, (int) $order[ $a ] ) ) : 1000;
				$ob = isset( $order[ $b ] ) && '' !== $order[ $b ] ? max( 1, min( 999, (int) $order[ $b ] ) ) : 1000;
				return $oa === $ob ? $position[ $a ] <=> $position[ $b ] : $oa <=> $ob;
			}
		);

		$old     = $settings['default_language'];
		$default = isset( $post['default_language'] ) && is_scalar( $post['default_language'] ) ? strtolower( (string) $post['default_language'] ) : '';
		if ( ! in_array( $default, $codes, true ) ) {
			$default = in_array( $old, $codes, true ) ? $old : $codes[0];
		}
		if ( $default !== $old && empty( $post['confirm_default'] ) ) {
			return 'confirm_default';
		}

		$settings['languages']             = $codes;
		$settings['default_language']      = $default;
		$settings['url']['prefix_default'] = empty( $post['prefix_default'] ) ? 0 : 1;
		// Custom names, merged: a name posted empty is removed; the names not posted are kept.
		foreach ( self::posted_map( isset( $post['language_names'] ) ? $post['language_names'] : null ) as $code => $name ) {
			$code = strtolower( $code );
			if ( ! isset( $known[ $code ] ) ) {
				continue;
			}
			if ( '' === trim( $name ) ) {
				unset( $settings['language_names'][ $code ] );
			} else {
				$settings['language_names'][ $code ] = $name;
			}
		}
		return $settings;
	}

	/**
	 * Public post types and taxonomies handled on the Content section: [ kind => [ name => object ] ].
	 */
	public static function content_objects(): array {
		$objects = array(
			'post_types' => get_post_types( array( 'public' => true ), 'objects' ),
			'taxonomies' => get_taxonomies( array( 'public' => true ), 'objects' ),
		);
		/**
		 * The post types and taxonomies of the Content section: integrations add types that are
		 * not public (WooCommerce attributes) or drop types that stay shared.
		 *
		 * @param array $objects [ 'post_types' => name => WP_Post_Type, 'taxonomies' => name => WP_Taxonomy ].
		 */
		$filtered = apply_filters( 'devorba/content_objects', $objects );
		$objects  = is_array( $filtered ) && isset( $filtered['post_types'], $filtered['taxonomies'] ) ? $filtered : $objects;
		// The shop types are not offered while the WooCommerce switch is off: a Content save then
		// leaves their stored flags as they are.
		if ( \DeVorba\Integrations\Woocommerce\Toggle::shop_off() ) {
			foreach ( array( 'post_types', 'taxonomies' ) as $group ) {
				foreach ( array_keys( $objects[ $group ] ) as $name ) {
					if ( \DeVorba\Integrations\Woocommerce\Toggle::shop_type_off( $group, (string) $name ) ) {
						unset( $objects[ $group ][ $name ] );
					}
				}
			}
		}
		return $objects;
	}

	/**
	 * The URL base of a post type or taxonomy as visitors see it (product_cat: product-category),
	 * or its name when it has none.
	 *
	 * @param \WP_Post_Type|\WP_Taxonomy $object
	 */
	public static function url_base( $object ): string {
		$rewrite = isset( $object->rewrite ) ? $object->rewrite : false;
		if ( is_array( $rewrite ) && isset( $rewrite['slug'] ) && '' !== trim( (string) $rewrite['slug'], '/ ' ) ) {
			return trim( (string) $rewrite['slug'], '/ ' );
		}
		return (string) $object->name;
	}

	/**
	 * Content section: post_types[name] / taxonomies[name] = translated | not_translated | config,
	 * slugs[post_type|taxonomy][name][lang]. A slug equal to the stored one is kept as stored (it
	 * was sanitized when saved; sanitize_title() would percent-encode a non-Latin one again).
	 *
	 * @return array|string
	 */
	public static function save_content( array $settings, array $post ) {
		$objects = self::content_objects();
		foreach ( array( 'post_types', 'taxonomies' ) as $group ) {
			$posted = self::posted_map( isset( $post[ $group ] ) ? $post[ $group ] : null );
			foreach ( $posted as $name => $choice ) {
				if ( ! isset( $objects[ $group ][ $name ] ) ) {
					continue;
				}
				if ( 'translated' === $choice ) {
					$settings[ $group ][ $name ] = 1;
				} elseif ( 'not_translated' === $choice ) {
					$settings[ $group ][ $name ] = 0;
				} else {
					unset( $settings[ $group ][ $name ] );
				}
			}
		}

		$langs = array_diff( $settings['languages'], array( $settings['default_language'] ) );
		$seen  = array();
		$kinds = array(
			'post_type' => 'post_types',
			'taxonomy'  => 'taxonomies',
		);
		// Slugs of post types / taxonomies that are not registered now, or of languages that are not
		// active now (or are the default), are stale: kept for when they come back, but ignored by the
		// collision check (Links ignores them too).
		$exists = array(
			'post_type' => 'post_type_exists',
			'taxonomy'  => 'taxonomy_exists',
		);
		foreach ( $kinds as $kind => $group ) {
			$posted = isset( $post['slugs'][ $kind ] ) && is_array( $post['slugs'][ $kind ] ) ? $post['slugs'][ $kind ] : array();
			foreach ( $posted as $name => $by_lang ) {
				$name = (string) $name;
				if ( ! isset( $objects[ $group ][ $name ] ) || empty( $objects[ $group ][ $name ]->rewrite ) || ! is_array( $by_lang ) ) {
					continue;
				}
				$clean = array();
				foreach ( $langs as $lang ) {
					$raw    = isset( $by_lang[ $lang ] ) && is_scalar( $by_lang[ $lang ] ) ? (string) $by_lang[ $lang ] : '';
					$stored = isset( $settings['slugs'][ $kind ][ $name ][ $lang ] ) ? (string) $settings['slugs'][ $kind ][ $name ][ $lang ] : null;
					$slug   = '' !== $raw && $raw === $stored ? $stored : \DeVorba\Core\LatinSlugs::from_title( $raw, (string) $lang );
					if ( '' === $slug ) {
						continue;
					}
					if ( isset( $seen[ $lang ][ $slug ] ) ) {
						return 'slug_duplicate';
					}
					$seen[ $lang ][ $slug ] = true;
					$clean[ $lang ]         = $slug;
				}
				$stale = array_diff_key( isset( $settings['slugs'][ $kind ][ $name ] ) ? (array) $settings['slugs'][ $kind ][ $name ] : array(), array_flip( $langs ) );
				$clean = $stale + $clean;
				if ( $clean ) {
					$settings['slugs'][ $kind ][ $name ] = $clean;
				} else {
					unset( $settings['slugs'][ $kind ][ $name ] );
				}
			}
		}
		// Slugs kept from other objects must not collide either.
		foreach ( $kinds as $kind => $group ) {
			foreach ( $settings['slugs'][ $kind ] as $name => $by_lang ) {
				if ( isset( $post['slugs'][ $kind ][ $name ] ) || ! call_user_func( $exists[ $kind ], (string) $name ) ) {
					continue;
				}
				foreach ( $by_lang as $lang => $slug ) {
					if ( ! in_array( $lang, $langs, true ) ) {
						continue;
					}
					if ( isset( $seen[ $lang ][ $slug ] ) ) {
						return 'slug_duplicate';
					}
					$seen[ $lang ][ $slug ] = true;
				}
			}
		}
		return $settings;
	}

	/**
	 * Synchronization section: sync[flag] (absent = off), media_duplicate.
	 */
	public static function save_sync( array $settings, array $post ): array {
		$posted = isset( $post['sync'] ) && is_array( $post['sync'] ) ? $post['sync'] : array();
		foreach ( array_keys( $settings['sync'] ) as $flag ) {
			$settings['sync'][ $flag ] = empty( $posted[ $flag ] ) ? 0 : 1;
		}
		$settings['media_duplicate'] = empty( $post['media_duplicate'] ) ? 0 : 1;
		return $settings;
	}

	/**
	 * Fields section: fields[key] = mode ('' removes the key; other keys are kept).
	 */
	public static function save_fields( array $settings, array $post ): array {
		foreach ( self::posted_map( isset( $post['fields'] ) ? $post['fields'] : null ) as $key => $mode ) {
			$key = preg_replace( '/[^A-Za-z0-9_\-\.:*]/', '', $key );
			if ( '' === $key || in_array( $key, FieldModes::INTERNAL, true ) ) {
				continue;
			}
			if ( in_array( $mode, Settings::FIELD_MODES, true ) ) {
				$settings['fields'][ $key ] = $mode;
			} elseif ( '' === $mode ) {
				unset( $settings['fields'][ $key ] );
			}
		}
		return $settings;
	}

	/**
	 * Advanced section (form-shaped input): hreflang, adjust_ids, compat_wpml (absent = off).
	 */
	public static function save_advanced( array $settings, array $post ): array {
		$settings['hreflang']    = empty( $post['hreflang'] ) ? 0 : 1;
		$settings['adjust_ids']  = empty( $post['adjust_ids'] ) ? 0 : 1;
		$settings['compat_wpml'] = empty( $post['compat_wpml'] ) ? 0 : 1;
		return $settings;
	}

	/* ---------------------------------------------------------------- fields */

	/**
	 * Custom field keys to list: distinct post meta keys (bounded), minus protected ones
	 * unless they have a configured mode, plus every configured key. Never internal keys.
	 *
	 * @return string[]
	 */
	public static function meta_keys(): array {
		$keys = array_merge(
			self::scanned_keys()['keys'],
			array_keys( Settings::get()['fields'] ),
			array_keys( Reader::get()['custom_fields'] )
		);
		$out  = array();
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( '' !== $key && ! in_array( $key, FieldModes::INTERNAL, true ) && 1 === preg_match( '/^[A-Za-z0-9_\-\.:*]+$/', $key ) ) {
				$out[ $key ] = true;
			}
		}
		$out = array_keys( $out );
		sort( $out );
		return $out;
	}

	/**
	 * Distinct non-protected meta keys from the database, cached for an hour:
	 * [ 'keys' => string[], 'truncated' => bool ].
	 */
	private static function scanned_keys(): array {
		global $wpdb;
		$cached = get_transient( self::KEYS_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['keys'], $cached['truncated'] ) ) {
			return $cached;
		}
		$found  = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key <> '' AND meta_key NOT LIKE %s ORDER BY meta_key LIMIT %d",
				$wpdb->esc_like( '_' ) . '%',
				self::META_KEY_LIMIT + 1
			)
		);
		$found  = is_array( $found ) ? $found : array();
		$result = array(
			'keys'      => array_slice( $found, 0, self::META_KEY_LIMIT ),
			'truncated' => count( $found ) > self::META_KEY_LIMIT,
		);
		set_transient( self::KEYS_TRANSIENT, $result, HOUR_IN_SECONDS );
		return $result;
	}

	/**
	 * Whether the listed meta keys were cut at the limit.
	 */
	public static function keys_truncated(): bool {
		return self::scanned_keys()['truncated'];
	}

	/**
	 * Where the mode of a key comes from: 'setting', 'config' or 'default'.
	 */
	public static function field_source( string $key ): string {
		if ( null !== self::map_hit( Settings::get()['fields'], $key ) ) {
			return 'setting';
		}
		if ( null !== self::map_hit( Reader::get()['custom_fields'], $key ) ) {
			return 'config';
		}
		return 'default';
	}

	/**
	 * The mode $map gives $key (exact key first, then `*` patterns), or null.
	 */
	public static function map_hit( array $map, string $key ): ?string {
		if ( isset( $map[ $key ] ) ) {
			return (string) $map[ $key ];
		}
		foreach ( $map as $pattern => $mode ) {
			if ( false !== strpos( (string) $pattern, '*' ) && fnmatch( (string) $pattern, $key ) ) {
				return (string) $mode;
			}
		}
		return null;
	}

	/**
	 * The Fields section's view of $keys: where the mode of each comes from and what it is, as
	 * FieldModes::mode() resolves it on a post (settings, then integrations such as ACF, then the
	 * XML config, then the default), and the same without any setting made here (baseSource,
	 * baseMode: what a key falls back to when its setting is removed and no pattern matches it).
	 * Sources: 'setting', 'config', 'default', or the integration's own ('acf').
	 *
	 * @param string[] $keys Meta keys (meta_keys()).
	 * @return array[] [ key, source, mode, baseSource, baseMode ] per key.
	 */
	public static function field_entries( array $keys ): array {
		$settings = Settings::get()['fields'];
		$config   = Reader::get()['custom_fields'];
		/**
		 * Modes integrations give to the listed custom field keys, for the Fields section (the
		 * catalog has no post at hand, so devorba/field_mode cannot answer).
		 *
		 * @param array    $modes key => [ 'mode' => one of Settings::FIELD_MODES, 'source' => slug ].
		 * @param string[] $keys  The listed keys.
		 */
		$integrations = (array) apply_filters( 'devorba/field_catalog_modes', array(), $keys );
		$out          = array();
		foreach ( $keys as $key ) {
			$key   = (string) $key;
			$given = isset( $integrations[ $key ] ) && is_array( $integrations[ $key ] ) ? $integrations[ $key ] : array();
			if ( isset( $given['mode'], $given['source'] ) && in_array( $given['mode'], Settings::FIELD_MODES, true ) && is_string( $given['source'] ) && '' !== $given['source'] ) {
				$base = array( sanitize_key( $given['source'] ), (string) $given['mode'] );
			} else {
				$hit  = self::map_hit( $config, $key );
				$base = null !== $hit ? array( 'config', $hit ) : array( 'default', FieldModes::DEFAULT_MODE );
			}
			$own   = self::map_hit( $settings, $key );
			$out[] = array(
				'key'        => $key,
				'source'     => null !== $own ? 'setting' : $base[0],
				'mode'       => null !== $own ? $own : $base[1],
				'baseSource' => $base[0],
				'baseMode'   => $base[1],
			);
		}
		return $out;
	}

	/* --------------------------------------------------------------- catalog */

	/**
	 * What the settings screens choose from: every known language (with its flag), the public
	 * post types and taxonomies (label, whether they have URLs, the XML config value), and the
	 * custom field keys with the source and effective mode of each.
	 */
	public static function catalog(): array {
		$languages = array();
		foreach ( Languages::known() as $code => $language ) {
			$languages[] = array(
				'code'   => (string) $code,
				'name'   => $language['name'],
				'native' => $language['native'],
				// In the admin language, so "Add a language" finds "Rusă" on a Romanian admin.
				'translated' => Languages::translated_name( (string) $code ),
				'locale' => $language['locale'],
				'rtl'    => $language['rtl'],
				'flag'   => Switcher::flag_url( (string) $code ),
			);
		}
		$config  = Reader::get();
		$objects = self::content_objects();
		$lists   = array();
		foreach ( array( 'post_types', 'taxonomies' ) as $group ) {
			$lists[ $group ] = array();
			foreach ( $objects[ $group ] as $name => $object ) {
				$name  = (string) $name;
				$entry = array(
					'name'    => $name,
					'label'   => (string) $object->labels->name,
					'rewrite' => ! empty( $object->rewrite ),
					'config'  => isset( $config[ $group ][ $name ] ) ? ( empty( $config[ $group ][ $name ] ) ? 0 : 1 ) : null,
					// What the screen shows next to the label: the URL base, not the type name.
					'slug'    => self::url_base( $object ),
					// A heading of its own on the screen ('' = the post types or taxonomies list).
					'group'   => '',
				);
				/**
				 * A type of the Content section: integrations set its group ('woocommerce') and
				 * the post type it follows while it has no setting of its own ('follows').
				 *
				 * @param array  $entry  name, label, rewrite, config, slug, group.
				 * @param string $group  post_types or taxonomies.
				 * @param string $name   Type name.
				 */
				$entry             = apply_filters( 'devorba/content_entry', $entry, $group, $name );
				$lists[ $group ][] = $entry;
			}
		}
		$fields      = self::field_entries( self::meta_keys() );
		$woocommerce = \DeVorba\Integrations\Loader::woocommerce_class_exists() && \DeVorba\Integrations\Woocommerce\Toggle::enabled();
		return array(
			// Where the switcher goes in a menu: Appearance > Menus (classic) or the navigation block.
			'theme'      => array(
				'blockTheme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
				'menus'      => current_theme_supports( 'menus' ),
				'menusUrl'   => admin_url( 'nav-menus.php' ),
			),
			'languages'  => $languages,
			'postTypes'  => $lists['post_types'],
			'taxonomies' => $lists['taxonomies'],
			// Settings → Advanced shows "Resync products" (DeVorba\Integrations\Woocommerce\Upgrade),
			// whose route is registered by the module: only while the integration switch is on.
			'woocommerce' => $woocommerce,
			// A resync stopped before the end: the button offers to continue it.
			'woocommerceResume' => $woocommerce && \DeVorba\Integrations\Woocommerce\Upgrade::resync_unfinished(),
			// WooCommerce active, switch off: Content shows a note instead of the shop types.
			'shopOff'    => \DeVorba\Integrations\Woocommerce\Toggle::shop_off(),
			'fields'     => array(
				'keys'      => $fields,
				'truncated' => self::keys_truncated(),
				'limit'     => self::META_KEY_LIMIT,
			),
		);
	}
}
