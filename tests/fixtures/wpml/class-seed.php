<?php
/**
 * Test fixture: writes WPML-format data (icl_* rows and WPML options) for the import tests.
 *
 * Only inserts rows: the icl_* tables themselves are created empty by bin/dev-setup.sh, because
 * CREATE TABLE commits the test transaction. Everything written here is rolled back after
 * each test.
 */

namespace DeVorba\Tests\Wpml;

class Seed {

	/**
	 * English names for the seeded languages (icl_languages.english_name is unique).
	 */
	const NAMES = array(
		'ro'      => 'Romanian',
		'en'      => 'English',
		'ru'      => 'Russian',
		'fr'      => 'French',
		'de'      => 'German',
		'pt-br'   => 'Portuguese, Brazil',
		'zh-hans' => 'Chinese (Simplified)',
	);

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'icl_' . $name;
	}

	/**
	 * Insert icl_languages rows: $active codes with active = 1, $inactive with active = 0.
	 */
	public static function languages( array $active, array $inactive = array() ): void {
		global $wpdb;
		foreach ( array( 1 => $active, 0 => $inactive ) as $flag => $codes ) {
			foreach ( $codes as $code ) {
				$wpdb->insert(
					self::table( 'languages' ),
					array(
						'code'           => $code,
						'english_name'   => isset( self::NAMES[ $code ] ) ? self::NAMES[ $code ] : 'Lang ' . $code,
						'major'          => 1,
						'active'         => $flag,
						'default_locale' => $code,
						'tag'            => $code,
					)
				);
			}
		}
	}

	/**
	 * Default icl_sitepress_settings (the keys the importer reads), merged with $patch.
	 */
	public static function settings_array( array $patch = array() ): array {
		return array_replace_recursive(
			array(
				'default_language'          => 'ro',
				'active_languages'          => array( 'ro', 'en' ),
				'languages_order'           => array( 'ro', 'en' ),
				'language_negotiation_type' => '1',
				'urls'                      => array( 'directory_for_default_language' => 0 ),
				'icl_lso_link_empty'        => 0,
				'custom_posts_sync_option'  => array( 'post' => '1', 'page' => '1' ),
				'taxonomies_sync_option'    => array( 'category' => '1' ),
				'sync_page_parent'          => 1,
				'sync_delete'               => 0,
				'seo'                       => array( 'head_langs' => 1 ),
				'posts_slug_translation'    => array( 'on' => 1 ),
				'translation-management'    => array( 'custom_fields_translation' => array() ),
			),
			$patch
		);
	}

	/**
	 * Write icl_sitepress_version and icl_sitepress_settings.
	 */
	public static function options( array $patch = array(), string $version = '4.8.1' ): void {
		update_option( 'icl_sitepress_version', $version );
		update_option( 'icl_sitepress_settings', self::settings_array( $patch ) );
	}

	/**
	 * A complete, importable setup: languages, options.
	 */
	public static function site( array $languages = array( 'ro', 'en' ), array $patch = array() ): void {
		self::languages( $languages );
		self::options(
			array_replace(
				array(
					'default_language' => $languages[0],
					'active_languages' => $languages,
					'languages_order'  => $languages,
				),
				$patch
			)
		);
	}

	/**
	 * Insert one icl_translations row; returns its translation_id.
	 */
	public static function translation( string $type, ?int $element_id, int $trid, string $lang, ?string $source = null ): int {
		global $wpdb;
		$wpdb->insert(
			self::table( 'translations' ),
			array(
				'element_type'         => $type,
				'element_id'           => $element_id,
				'trid'                 => $trid,
				'language_code'        => $lang,
				'source_language_code' => $source,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Insert a translation group: $members = [ lang => element_id ], $original = the language with
	 * a NULL source (the others point to it). Returns the trid.
	 */
	public static function group( string $type, array $members, ?string $original = null ): int {
		global $wpdb;
		$trid     = 1 + (int) $wpdb->get_var( 'SELECT MAX(trid) FROM ' . self::table( 'translations' ) );
		$original = null === $original ? (string) array_keys( $members )[0] : $original;
		foreach ( $members as $lang => $element_id ) {
			self::translation( $type, $element_id, $trid, (string) $lang, $lang === $original ? null : $original );
		}
		return $trid;
	}

	/**
	 * Insert a string and its translations: $translations = [ lang => value ] (status 10) or
	 * [ lang => [ value, status ] ]. Returns the string id.
	 */
	public static function string( string $domain, string $name, string $value, array $translations = array(), array $extra = array() ): int {
		global $wpdb;
		$row = array_merge(
			array(
				'language'                => 'ro',
				'context'                 => $domain,
				'name'                    => $name,
				'value'                   => $value,
				'string_package_id'       => null,
				'gettext_context'         => '',
				'domain_name_context_md5' => md5( $domain . $name ),
				'status'                  => 0,
			),
			$extra
		);
		$wpdb->insert( self::table( 'strings' ), $row );
		$id = (int) $wpdb->insert_id;
		foreach ( $translations as $lang => $t ) {
			$t = is_array( $t ) ? $t : array( $t, 10 );
			$wpdb->insert(
				self::table( 'string_translations' ),
				array(
					'string_id' => $id,
					'language'  => $lang,
					'status'    => (int) $t[1],
					'value'     => $t[0],
				)
			);
		}
		return $id;
	}

	/**
	 * Store wpml_language_switcher exactly as WPML does: serialized objects of WPML classes
	 * (with the NUL bytes of private property names), written raw so it is not re-serialized.
	 */
	public static function switcher( string $shortcode_template, string $footer_template = 'wpml-legacy-horizontal-list', array $shortcode_flags = array(), array $footer_flags = array() ): void {
		global $wpdb;
		$slot = static function ( string $class, string $slug, string $template, array $flags ): string {
			$props = 's:9:"slot_slug";s:' . strlen( $slug ) . ':"' . $slug . '";s:4:"show";i:1;s:8:"template";s:' . strlen( $template ) . ':"' . $template . '";';
			foreach ( $flags as $flag => $value ) {
				$props .= 's:' . strlen( $flag ) . ':"' . $flag . '";i:' . (int) $value . ';';
			}
			$props     = 'a:' . ( 3 + count( $flags ) ) . ':{' . $props . '}';
			$key       = "\0WPML_LS_Slot\0properties";
			$protected = "\0WPML_LS_Slot\0protected_properties";
			return 'O:' . strlen( $class ) . ':"' . $class . '":2:{s:' . strlen( $key ) . ':"' . $key . '";' . $props
				. 's:' . strlen( $protected ) . ':"' . $protected . '";a:1:{i:0;s:9:"slot_slug";}}';
		};
		$raw = 'a:2:{s:10:"link_empty";i:0;s:7:"statics";a:2:{'
			. 's:6:"footer";' . $slot( 'WPML_LS_Footer_Slot', 'footer', $footer_template, $footer_flags )
			. 's:17:"shortcode_actions";' . $slot( 'WPML_LS_Shortcode_Actions_Slot', 'shortcode_actions', $shortcode_template, $shortcode_flags )
			. '}}';
		$wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => 'wpml_language_switcher',
				'option_value' => $raw,
				'autoload'     => 'no',
			)
		);
		wp_cache_delete( 'wpml_language_switcher', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Store wpml_language_switcher with menu slots ([ menu term_id => properties ]), widget area
	 * slots ([ sidebar id => properties ]) and, with $footer, a shown footer slot: serialized
	 * objects of WPML classes (WPML_LS_Menu_Slot, WPML_LS_Sidebar_Slot, WPML_LS_Footer_Slot), written
	 * raw as by switcher(). Properties default to a shown slot; menu slots also to position_in_menu
	 * 'after', not hierarchical, flags off, native names on, current language on. The shortcode
	 * slot uses $shortcode_template.
	 */
	public static function switcher_menus( array $menus, array $sidebars = array(), bool $footer = false, string $shortcode_template = 'wpml-legacy-horizontal-list' ): void {
		global $wpdb;
		$slot = static function ( string $class, array $props ): string {
			$key       = "\0WPML_LS_Slot\0properties";
			$protected = "\0WPML_LS_Slot\0protected_properties";
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- fixture.
			return 'O:' . strlen( $class ) . ':"' . $class . '":2:{s:' . strlen( $key ) . ':"' . $key . '";' . serialize( $props )
				. 's:' . strlen( $protected ) . ':"' . $protected . '";a:1:{i:0;s:9:"slot_slug";}}';
		};
		$base  = array(
			'show'     => 1,
			'template' => 'wpml-legacy-horizontal-list',
		);
		$menu  = array_merge(
			$base,
			array(
				'slot_group'                    => 'menus',
				'position_in_menu'              => 'after',
				'is_hierarchical'               => 0,
				'display_flags'                 => 0,
				'display_names_in_native_lang'  => 1,
				'display_names_in_current_lang' => 0,
				'display_link_for_current_lang' => 1,
			)
		);
		$part = static function ( array $slots, string $class, array $defaults, bool $int_keys ) use ( $slot ): string {
			$out = 'a:' . count( $slots ) . ':{';
			foreach ( $slots as $key => $props ) {
				$props = array_merge( $defaults, array( 'slot_slug' => (string) $key ), (array) $props );
				$out  .= ( $int_keys ? 'i:' . (int) $key . ';' : 's:' . strlen( (string) $key ) . ':"' . $key . '";' ) . $slot( $class, $props );
			}
			return $out . '}';
		};
		$raw = 'a:4:{s:10:"link_empty";i:0;'
			. 's:5:"menus";' . $part( $menus, 'WPML_LS_Menu_Slot', $menu, true )
			. 's:8:"sidebars";' . $part( $sidebars, 'WPML_LS_Sidebar_Slot', array_merge( $base, array( 'slot_group' => 'sidebars' ) ), false )
			. 's:7:"statics";a:3:{'
			. 's:6:"footer";' . $slot( 'WPML_LS_Footer_Slot', array_merge( $base, array( 'slot_slug' => 'footer', 'show' => $footer ? 1 : 0 ) ) )
			. 's:17:"post_translations";' . $slot( 'WPML_LS_Post_Translations_Slot', array_merge( $base, array( 'slot_slug' => 'post_translations', 'show' => 0 ) ) )
			. 's:17:"shortcode_actions";' . $slot( 'WPML_LS_Shortcode_Actions_Slot', array_merge( $base, array( 'slot_slug' => 'shortcode_actions', 'template' => $shortcode_template ) ) )
			. '}}';
		$wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => 'wpml_language_switcher',
				'option_value' => $raw,
				'autoload'     => 'no',
			)
		);
		wp_cache_delete( 'wpml_language_switcher', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Insert one row in icl_translate_job (a translation job, not imported).
	 */
	/**
	 * Insert an icl_languages_translations row: the name of $code shown in $display.
	 */
	public static function language_name( string $code, string $display, string $name ): void {
		global $wpdb;
		$wpdb->insert(
			self::table( 'languages_translations' ),
			array(
				'language_code'         => $code,
				'display_language_code' => $display,
				'name'                  => $name,
			)
		);
	}

	public static function job(): int {
		global $wpdb;
		$wpdb->insert(
			self::table( 'translate_job' ),
			array(
				'rid'           => 1,
				'translator_id' => 1,
				'manager_id'    => 1,
			)
		);
		return (int) $wpdb->insert_id;
	}
}
