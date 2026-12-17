<?php
/**
 * Compatibility layer for themes and plugins written against the WPML public API:
 * constants, filters, actions and the legacy icl_* functions, all answered by DeVorbaWP.
 *
 * It never claims to be WPML itself (no ICL_SITEPRESS_VERSION, SitePress class or
 * $sitepress global), so code that checks for WPML keeps treating it as absent.
 *
 * @package DeVorba
 */

namespace DeVorba\Compat\Wpml;

use DeVorba\Core\Context;
use DeVorba\Core\Languages;
use DeVorba\Core\Links;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class Module {

	/**
	 * Number of language switches made through wpml_switch_language that a null switch undoes.
	 *
	 * @var int
	 */
	private static $switch_depth = 0;

	/**
	 * Language before the first switch made through wpml_switch_language, or null.
	 *
	 * @var string|null
	 */
	private static $switch_original = null;

	/**
	 * One entry per switch made through wpml_switch_language: whether it switched the WordPress
	 * locale too (switch_to_locale()), so unwinding it restores exactly that many.
	 *
	 * @var bool[]
	 */
	private static $locale_switches = array();

	/**
	 * String maps used by translate_string() in this request: lang => [ strings version, map ].
	 *
	 * @var array
	 */
	private static $string_maps = array();

	/**
	 * Registered source texts looked up by translate_string() (false original): the strings
	 * version they were read under and key_hash => value (null: not registered).
	 *
	 * @var array
	 */
	private static $sources = array(
		'version' => '',
		'values'  => array(),
	);

	/**
	 * Whether the module is enabled: the compat_wpml setting is on and DEVORBA_WPML_COMPAT is not false.
	 */
	public static function enabled(): bool {
		if ( defined( 'DEVORBA_WPML_COMPAT' ) && ! DEVORBA_WPML_COMPAT ) {
			return false;
		}
		return ! empty( Settings::get()['compat_wpml'] );
	}

	/**
	 * Load the module when enabled. Must run before the language context is established
	 * so the language constants are defined at devorba/language_ready.
	 */
	public static function maybe_init(): void {
		if ( self::enabled() ) {
			self::init();
		}
	}

	public static function init(): void {
		require_once __DIR__ . '/functions.php';
		AcfPreferences::init();

		foreach ( array( 'ICL_TM_NOT_TRANSLATED' => 0, 'ICL_TM_NEEDS_UPDATE' => 3, 'ICL_TM_COMPLETE' => 10 ) as $name => $value ) {
			if ( ! defined( $name ) ) {
				define( $name, $value );
			}
		}
		add_action( 'devorba/language_ready', array( __CLASS__, 'define_language_constants' ), 10, 0 );
		// A re-established context drops its switch stack, so forget our switches too.
		add_action( 'devorba/language_ready', array( __CLASS__, 'reset_switches' ), 10, 0 );

		$c = __CLASS__;
		// Languages.
		add_filter( 'wpml_current_language', array( $c, 'current_language' ), 10, 0 );
		add_filter( 'wpml_default_language', array( $c, 'default_language' ), 10, 0 );
		add_filter( 'wpml_get_default_language', array( $c, 'default_language' ), 10, 0 );
		add_filter( 'wpml_active_languages', array( $c, 'active_languages_filter' ), 10, 2 );
		add_filter( 'wpml_home_url', array( $c, 'home_url' ), 10, 0 );
		add_action( 'wpml_switch_language', array( $c, 'switch_language' ), 10, 1 );
		add_action( 'wpml_add_language_selector', array( $c, 'language_selector' ), 10, 0 );
		// Elements.
		add_filter( 'wpml_object_id', array( $c, 'object_id' ), 10, 4 );
		add_filter( 'translate_object_id', array( $c, 'object_id' ), 10, 4 );
		add_filter( 'wpml_element_type', array( $c, 'element_type' ), 10, 1 );
		add_filter( 'wpml_post_language_details', array( $c, 'post_language_details' ), 10, 2 );
		add_filter( 'wpml_permalink', array( $c, 'permalink' ), 10, 3 );
		add_filter( 'wpml_element_has_translations', array( $c, 'element_has_translations' ), 10, 3 );
		add_filter( 'wpml_element_language_code', array( $c, 'element_language_code' ), 10, 2 );
		add_filter( 'wpml_element_trid', array( $c, 'element_trid' ), 10, 3 );
		add_filter( 'wpml_get_element_translations', array( $c, 'element_translations' ), 10, 3 );
		add_action( 'wpml_set_element_language_details', array( $c, 'set_element_language_details' ), 10, 1 );
		// Strings.
		add_filter( 'wpml_translate_single_string', array( $c, 'translate_string_filter' ), 10, 5 );
		add_filter( 'wpml_string_id', array( $c, 'string_id_filter' ), 10, 2 );
		add_action( 'wpml_register_single_string', array( $c, 'register_string_action' ), 10, 5 );
		add_action( 'wpml_add_string_translation', array( $c, 'add_string_translation_action' ), 10, 4 );
		// Term slugs of the default language in queries (migrated sites only).
		TermSlugs::maybe_init();
	}

	/**
	 * Define ICL_LANGUAGE_CODE, ICL_LANGUAGE_NAME (native) and ICL_LANGUAGE_NAME_EN once per request.
	 */
	public static function define_language_constants(): void {
		if ( defined( 'ICL_LANGUAGE_CODE' ) ) {
			return;
		}
		$code     = devorba_current_language();
		$language = devorba_get_language( $code );
		define( 'ICL_LANGUAGE_CODE', $code );
		define( 'ICL_LANGUAGE_NAME', $language ? $language['native'] : null );
		define( 'ICL_LANGUAGE_NAME_EN', $language ? $language['name'] : null );
	}

	public static function current_language(): string {
		return devorba_current_language();
	}

	public static function default_language(): string {
		return devorba_default_language();
	}

	/**
	 * Current language for links: "all" (admin) falls back to the default language.
	 */
	private static function link_language(): string {
		$lang = devorba_current_language();
		return Context::ALL === $lang ? devorba_default_language() : $lang;
	}

	public static function home_url(): string {
		return devorba_home_url( self::link_language() );
	}

	/**
	 * Switch the language; null restores the language from before the first switch.
	 *
	 * @param mixed $lang
	 */
	public static function switch_language( $lang = null ): void {
		if ( null !== $lang && ! is_scalar( $lang ) ) {
			return;
		}
		$lang = null === $lang ? null : (string) $lang;
		// Null, the original language or "all" (which the context cannot switch to) unwind every
		// switch, so `$previous = current; switch( x ); switch( $previous )` restores "all" too.
		if ( null === $lang || ( self::$switch_depth > 0 && ( $lang === self::$switch_original || Context::ALL === $lang ) ) ) {
			while ( self::$switch_depth > 0 ) {
				devorba_switch_language( null );
				if ( array_pop( self::$locale_switches ) ) {
					restore_previous_locale();
				}
				self::$switch_depth--;
			}
			self::$switch_original = null;
			return;
		}
		if ( 0 === self::$switch_depth ) {
			self::$switch_original = devorba_current_language();
		}
		// The locale first: determine_locale() still gives the locale in force before the switch.
		self::$locale_switches[] = self::switch_locale( $lang );
		devorba_switch_language( $lang );
		self::$switch_depth++;
	}

	/**
	 * Switch the WordPress locale to the one of $lang, as WPML does (dates, core and theme
	 * texts printed inside the switch follow it). Only for an active language whose locale
	 * differs from the locale in force and is installed. Whether it switched.
	 */
	private static function switch_locale( string $lang ): bool {
		if ( ! function_exists( 'switch_to_locale' ) || ! isset( $GLOBALS['wp_locale_switcher'] ) ) {
			return false;
		}
		$active = devorba_active_languages();
		$locale = isset( $active[ $lang ]['locale'] ) ? (string) $active[ $lang ]['locale'] : '';
		if ( '' === $locale || determine_locale() === $locale ) {
			return false;
		}
		return switch_to_locale( $locale );
	}

	public static function reset_switches(): void {
		self::$switch_depth    = 0;
		self::$switch_original = null;
		while ( array() !== self::$locale_switches ) {
			if ( array_pop( self::$locale_switches ) ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * wpml_add_language_selector: prints the legacy switcher markup of the original plugin
	 * (shortcode_actions slot), which themes style and script by its class names. The variant
	 * (list or dropdown) comes from the compat_switcher_template setting. Languages without a
	 * translation are skipped by default (compat_skip_missing).
	 */
	public static function language_selector(): void {
		SwitcherLegacy::render( self::languages() );
	}

	/**
	 * Legacy list markup (see SwitcherLegacy::list_html()).
	 *
	 * @param array $languages Output of languages().
	 */
	public static function legacy_list_html( array $languages ): string {
		return SwitcherLegacy::list_html( $languages );
	}

	/**
	 * @param mixed $empty Unused.
	 * @param mixed $args  Array or query string: skip_missing, link_empty_to, orderby, order.
	 */
	public static function active_languages_filter( $empty = null, $args = '' ): array {
		return self::languages( $args );
	}

	/**
	 * Languages for a custom switcher, keyed by code: id, active ('1' or 0), native_name,
	 * missing (0|1), translated_name, language_code, country_flag_url, url, default_locale, tag, code.
	 *
	 * @param mixed $args Array or query string (skip_missing, link_empty_to, orderby id|code|name|custom, order asc|desc).
	 */
	public static function languages( $args = '' ): array {
		$args = ( is_array( $args ) || is_string( $args ) ) ? wp_parse_args( $args ) : array();
		if ( isset( $args['skip_missing'] ) ) {
			$skip = ! empty( $args['skip_missing'] );
		} else {
			/**
			 * Whether languages without a translation are left out when skip_missing is not given.
			 *
			 * @param bool $skip The compat_skip_missing setting (true unless an import turned it off).
			 */
			$skip = (bool) apply_filters( 'devorba/compat/skip_missing_default', ! empty( Settings::get()['compat_skip_missing'] ) );
		}
		$link_empty_to = isset( $args['link_empty_to'] ) && is_string( $args['link_empty_to'] ) ? $args['link_empty_to'] : '';

		$ids     = array_flip( array_keys( Languages::known() ) );
		$current = self::link_language();
		$out     = array();
		foreach ( devorba_get_switcher_items( array( 'skip_missing' => $skip ) ) as $item ) {
			$code = (string) $item['code'];
			$url  = (string) $item['url'];
			if ( $item['missing'] && '' !== $link_empty_to ) {
				$url = str_replace( '{%lang}', $code, $link_empty_to );
			}
			$out[ $code ] = array(
				'id'               => isset( $ids[ $code ] ) ? $ids[ $code ] + 1 : 0,
				'active'           => $item['active'] ? '1' : 0,
				'native_name'      => (string) $item['native'],
				'missing'          => $item['missing'] ? 1 : 0,
				'translated_name'  => devorba_language_name_in( $code, $current ),
				'language_code'    => $code,
				'country_flag_url' => (string) $item['flag_url'],
				'url'              => $url,
				'default_locale'   => (string) $item['locale'],
				'tag'              => $code,
				'code'             => $code,
			);
		}
		return self::sort_languages( $out, $args );
	}

	/**
	 * Order like the original API: "code" and "id" sort descending before "order" is applied,
	 * "name" sorts by translated name, anything else keeps the settings order.
	 */
	private static function sort_languages( array $languages, array $args ): array {
		$orderby = isset( $args['orderby'] ) ? (string) $args['orderby'] : 'custom';
		if ( 'code' === $orderby ) {
			krsort( $languages );
		} elseif ( 'id' === $orderby ) {
			uasort(
				$languages,
				static function ( $a, $b ) {
					return $b['id'] <=> $a['id'];
				}
			);
		} elseif ( 'name' === $orderby ) {
			uasort(
				$languages,
				static function ( $a, $b ) {
					return strcmp( $a['translated_name'], $b['translated_name'] );
				}
			);
		}
		$order = isset( $args['order'] ) ? (string) $args['order'] : 'asc';
		return 'asc' !== $order ? array_reverse( $languages, true ) : $languages;
	}

	/**
	 * Element type from a post type or taxonomy name (page -> post_page, category -> tax_category);
	 * other values (already prefixed types) are returned unchanged.
	 *
	 * @param mixed $type
	 */
	public static function element_type( $type ): string {
		if ( ! is_scalar( $type ) ) {
			return '';
		}
		$type = (string) $type;
		if ( taxonomy_exists( $type ) ) {
			return 'tax_' . $type;
		}
		if ( post_type_exists( $type ) ) {
			return 'post_' . $type;
		}
		return $type;
	}

	/**
	 * Id of an element's translation. Posts use post ids, taxonomies use term ids.
	 * Null when missing (or the original id with $return_original); untranslatable and
	 * unknown types return the id unchanged.
	 *
	 * @param mixed       $id
	 * @param mixed       $type            Post type, taxonomy or "any".
	 * @param mixed       $return_original
	 * @param string|null $lang            Defaults to the current language.
	 */
	public static function object_id( $id, $type = 'post', $return_original = false, $lang = null ): ?int {
		$id = is_numeric( $id ) ? (int) $id : 0;
		if ( $id <= 0 ) {
			return null;
		}
		if ( ! is_scalar( $type ) ) {
			return $id; // Unknown type: the id is returned unchanged.
		}
		$lang = is_string( $lang ) && '' !== $lang ? $lang : devorba_current_language();
		$type = (string) $type;
		if ( 'any' === $type ) {
			$type = (string) get_post_type( $id );
			if ( '' === $type ) {
				return null;
			}
		}

		if ( post_type_exists( $type ) ) {
			if ( ! devorba_is_translatable_post_type( $type ) ) {
				return $id;
			}
			$post_type = get_post_type( $id );
			$found     = $post_type ? self::translation_of( $id, 'post_' . $post_type, $lang ) : null;
		} elseif ( taxonomy_exists( $type ) ) {
			if ( ! devorba_is_translatable_taxonomy( $type ) ) {
				return $id;
			}
			$tt    = self::term_taxonomy_id( $id, $type );
			$found = $tt ? self::translation_of( $tt, 'tax_' . $type, $lang ) : null;
			$found = $found ? self::term_id( $found, $type ) : null;
		} else {
			return $id;
		}

		if ( $found ) {
			return $found;
		}
		return $return_original ? $id : null;
	}

	/**
	 * Translation of an element; an untagged element counts as default-language content.
	 */
	private static function translation_of( int $id, string $element_type, string $lang ): ?int {
		$found = devorba_get_translation( $id, $lang, $element_type );
		if ( null === $found && $lang === devorba_default_language() && null === devorba_get_element_language( $id, $element_type ) ) {
			return $id;
		}
		return $found;
	}

	/**
	 * term_taxonomy_id of a term id in a taxonomy, or 0.
	 */
	public static function term_taxonomy_id( int $term_id, string $taxonomy ): int {
		// This very term, never its translation (AdjustIds): the WPML API names elements exactly.
		$term = Links::without_adjust(
			static function () use ( $term_id, $taxonomy ) {
				return get_term( $term_id, $taxonomy );
			}
		);
		return $term instanceof \WP_Term ? (int) $term->term_taxonomy_id : 0;
	}

	/**
	 * Term id of a term_taxonomy_id in a taxonomy, or null. Reads the table directly because
	 * term queries are filtered by language.
	 */
	public static function term_id( int $tt_id, string $taxonomy ): ?int {
		global $wpdb;
		$key   = 'compat_tt:' . $tt_id;
		$found = false;
		$value = wp_cache_get( $key, Translations::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			$row   = $wpdb->get_row( $wpdb->prepare( "SELECT term_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $tt_id ), ARRAY_A );
			$value = $row ? array( (int) $row['term_id'], (string) $row['taxonomy'] ) : 0;
			wp_cache_set( $key, $value, Translations::CACHE_GROUP );
		}
		return is_array( $value ) && $value[1] === $taxonomy ? $value[0] : null;
	}

	/**
	 * Language details of a post: language_code, locale, text_direction (true for RTL),
	 * display_name (in the current language), native_name, different_language.
	 *
	 * @param mixed $empty   Unused.
	 * @param mixed $post_id Defaults to the current post.
	 * @return array|\WP_Error
	 */
	public static function post_language_details( $empty = null, $post_id = null ) {
		if ( null === $post_id ) {
			$post_id = get_the_ID();
		}
		if ( empty( $post_id ) || ! is_numeric( $post_id ) ) {
			return new \WP_Error( 'missing_id', __( 'Missing post ID.', 'devorba' ) );
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post ) {
			/* translators: %d: post ID. */
			return new \WP_Error( 'missing_post', sprintf( __( 'No post with ID %d.', 'devorba' ), (int) $post_id ) );
		}
		$code     = devorba_get_element_language( (int) $post->ID, 'post_' . $post->post_type );
		$language = null === $code ? null : devorba_get_language( $code );
		$current  = devorba_current_language();
		return array(
			'language_code'      => $code,
			'locale'             => $language ? $language['locale'] : '',
			'text_direction'     => $language ? (bool) $language['rtl'] : false,
			'display_name'       => $language ? devorba_language_name_in( (string) $code, $current ) : '',
			'native_name'        => $language ? $language['native'] : '',
			'different_language' => $code !== $current,
		);
	}

	/**
	 * URL in another language. By default the URL of a post or term with a published translation
	 * in $lang becomes that translation's URL (a suffix after the element, such as page/2/ or
	 * feed/, is kept; Links::resolved_translation()) and any other URL only changes its prefix;
	 * with $full the object behind the URL is resolved and its translation's URL is returned (the
	 * language home when it has none).
	 *
	 * @param mixed       $url
	 * @param string|null $lang Defaults to the current language.
	 * @param mixed       $full
	 * @return mixed The URL, or the input unchanged when it is not a string.
	 */
	public static function permalink( $url, $lang = null, $full = false ) {
		if ( ! is_scalar( $url ) ) {
			return $url;
		}
		$url  = (string) $url;
		$lang = is_string( $lang ) && '' !== $lang ? $lang : self::link_language();
		if ( isset( devorba_active_languages()[ $lang ] ) ) {
			if ( $full ) {
				$url = devorba_translate_url( $url, $lang );
			} elseif ( Links::directory_mode() ) {
				// A post or term with a published translation in $lang gives that translation's URL,
				// as WPML does; any other URL only changes its prefix.
				$resolved = Links::resolved_translation( $url, $lang, true );
				$url      = null !== $resolved ? $resolved : Links::localize( $url, $lang );
			}
		}
		return esc_url_raw( $url );
	}

	/**
	 * Whether an element has at least one translation. Taxonomies take a term id.
	 *
	 * @param mixed $empty Unused.
	 * @param mixed $id
	 * @param mixed $type  Post type, taxonomy or element type.
	 */
	public static function element_has_translations( $empty, $id, $type = 'post' ): bool {
		$element_type = self::element_type( $type );
		$id           = is_numeric( $id ) ? (int) $id : 0;
		if ( 0 === strpos( $element_type, 'tax_' ) ) {
			$id = self::term_taxonomy_id( $id, substr( $element_type, 4 ) );
		}
		return $id > 0 && count( devorba_get_translations( $id, $element_type ) ) > 1;
	}

	/**
	 * Language code of an element (term_taxonomy_id for terms), or null.
	 *
	 * @param mixed $empty Returned when the arguments are unusable.
	 * @param mixed $args  element_id, element_type.
	 * @return mixed
	 */
	public static function element_language_code( $empty, $args = array() ) {
		if ( ! is_array( $args ) || empty( $args['element_id'] ) || ! is_numeric( $args['element_id'] ) ) {
			return $empty;
		}
		$type = self::element_type( isset( $args['element_type'] ) ? $args['element_type'] : 'post_post' );
		return devorba_get_element_language( (int) $args['element_id'], $type );
	}

	/**
	 * Translation group id of an element (term_taxonomy_id for terms), or null.
	 *
	 * @param mixed $empty Unused.
	 * @param mixed $id
	 * @param mixed $type
	 */
	public static function element_trid( $empty, $id, $type = 'post_post' ): ?int {
		if ( ! is_numeric( $id ) ) {
			return null;
		}
		$row = Translations::row( self::element_type( $type ), (int) $id );
		return $row ? (int) $row['group_id'] : null;
	}

	/**
	 * Members of a translation group, keyed by language: objects with translation_id,
	 * language_code, element_id, source_language_code, element_type, original, trid
	 * (plus post_title/post_status for posts, name/term_id for terms). Numbers are strings,
	 * as database rows are.
	 *
	 * @param mixed $empty Unused.
	 * @param mixed $trid
	 * @param mixed $type
	 */
	public static function element_translations( $empty, $trid, $type = 'post_post' ): array {
		$trid = is_numeric( $trid ) ? (int) $trid : 0;
		if ( $trid <= 0 ) {
			return array();
		}
		$element_type = self::element_type( $type );
		$out          = array();
		foreach ( Translations::group( $trid ) as $lang => $member ) {
			if ( $member['type'] !== $element_type ) {
				continue;
			}
			$row = Translations::row( $element_type, (int) $member['id'] );
			$obj = (object) array(
				'translation_id'       => $row ? (string) $row['id'] : '0',
				'language_code'        => (string) $lang,
				'element_id'           => (string) $member['id'],
				'source_language_code' => $member['source'],
				'element_type'         => $element_type,
				'original'             => null === $member['source'] ? '1' : '0',
				'trid'                 => (string) $trid,
			);
			if ( 0 === strpos( $element_type, 'post_' ) ) {
				$post             = get_post( (int) $member['id'] );
				$obj->post_title  = $post ? $post->post_title : '';
				$obj->post_status = $post ? $post->post_status : '';
			} elseif ( 0 === strpos( $element_type, 'tax_' ) ) {
				$term_id      = self::term_id( (int) $member['id'], substr( $element_type, 4 ) );
				$term         = $term_id ? Links::without_adjust(
					static function () use ( $term_id, $element_type ) {
						return get_term( $term_id, substr( $element_type, 4 ) );
					}
				) : null;
				$obj->term_id = null === $term_id ? '0' : (string) $term_id;
				$obj->name    = $term instanceof \WP_Term ? $term->name : '';
			}
			$out[ $lang ] = $obj;
		}
		return $out;
	}

	/**
	 * Set the language and translation group of an element.
	 *
	 * @param mixed $args element_id, element_type (default post_post), trid (group id or null),
	 *                    language_code, source_language_code.
	 */
	public static function set_element_language_details( $args ): void {
		if ( ! is_array( $args ) || empty( $args['element_id'] ) || ! is_numeric( $args['element_id'] ) || empty( $args['language_code'] ) || ! is_string( $args['language_code'] ) ) {
			return;
		}
		$type   = self::element_type( isset( $args['element_type'] ) ? $args['element_type'] : 'post_post' );
		$group  = ! empty( $args['trid'] ) && is_numeric( $args['trid'] ) ? (int) $args['trid'] : null;
		if ( null !== $group && array() === Translations::group( $group ) ) {
			$group = null; // An unknown group id starts a new group instead of being stored verbatim.
		}
		$source = empty( $args['source_language_code'] ) || ! is_string( $args['source_language_code'] ) ? null : $args['source_language_code'];
		Translations::set( $type, (int) $args['element_id'], $args['language_code'], $group, $source );
	}

	/**
	 * Split a string "context" argument: a text domain, or [ 'domain' => ..., 'context' => ... ]
	 * where context is the gettext context. Returns [ domain, gettext context ].
	 *
	 * @param mixed $context
	 */
	private static function split_context( $context ): array {
		if ( is_array( $context ) ) {
			$domain  = isset( $context['domain'] ) && is_scalar( $context['domain'] ) ? (string) $context['domain'] : '';
			$gettext = isset( $context['context'] ) && is_scalar( $context['context'] ) ? (string) $context['context'] : '';
			return array( $domain, $gettext );
		}
		return array( is_scalar( $context ) ? (string) $context : '', '' );
	}

	/**
	 * Register a string; returns its id, or false when the arguments are unusable. An empty
	 * name becomes md5( value ), like the original. The source language defaults to the
	 * default language.
	 *
	 * @param mixed $context Text domain or [ 'domain' => ..., 'context' => ... ].
	 * @param mixed $name
	 * @param mixed $value   String (an array is stored as JSON).
	 * @param mixed $allow_empty_value Unused.
	 * @param mixed $source_lang
	 * @return int|false
	 */
	public static function register_string( $context, $name, $value, $allow_empty_value = false, $source_lang = '' ) {
		if ( is_array( $value ) ) {
			$value = (string) wp_json_encode( $value );
		}
		if ( ! is_scalar( $value ) || ! is_scalar( $name ) ) {
			return false;
		}
		$value = (string) $value;
		$name  = (string) $name;
		if ( '' === $name ) {
			$name = md5( $value );
		}
		list( $domain, $gettext ) = self::split_context( $context );
		// Only an active language is stored as the source language; anything else means the default.
		$lang = is_string( $source_lang ) ? strtolower( trim( $source_lang ) ) : '';
		if ( '' !== $lang && ! in_array( $lang, Settings::get()['languages'], true ) ) {
			$lang = '';
		}
		$id = Store::register( $domain, $name, $value, $gettext, $lang );
		return $id > 0 ? $id : false;
	}

	/**
	 * Action wpml_register_single_string.
	 *
	 * @param mixed $context
	 * @param mixed $name
	 * @param mixed $value
	 * @param mixed $allow_empty_value
	 * @param mixed $source_lang
	 */
	public static function register_string_action( $context, $name = '', $value = '', $allow_empty_value = false, $source_lang = '' ): void {
		self::register_string( $context, $name, $value, $allow_empty_value, $source_lang );
	}

	/**
	 * Translation of a string in a language (default: the current one), else $value. With a
	 * false $value the registered source text is returned. An empty name means md5( $value ).
	 * $has_translation is set to whether a translation was found.
	 *
	 * Like the original (icl_t, wpml_translate_single_string), this is not limited to front-end
	 * requests (decision T3 gates only the gettext filters): an explicit or current language is
	 * honoured in admin, WP-CLI and cron as well. The language map and the registered source
	 * texts are memoised for the request (keyed by the strings version, so a write is seen).
	 *
	 * @param mixed  $context Text domain or [ 'domain' => ..., 'context' => ... ].
	 * @param mixed  $name
	 * @param mixed  $value
	 * @param mixed  $has_translation Output.
	 * @param mixed  $lang
	 * @return mixed
	 */
	public static function translate_string( $context, $name, $value = false, &$has_translation = null, $lang = null ) {
		$has_translation = false;
		if ( ! is_string( $name ) ) {
			return $value;
		}
		// Like the original, a blank name (after trim) means "look up by md5( value )".
		if ( '' === trim( $name ) ) {
			if ( ! is_string( $value ) ) {
				return $value;
			}
			$name = md5( $value );
		}
		list( $domain, $gettext ) = self::split_context( $context );
		if ( '' === $domain ) {
			return $value;
		}
		$lang = is_string( $lang ) && '' !== $lang ? $lang : devorba_current_language();
		if ( Context::ALL === $lang ) {
			$lang = devorba_default_language();
		}
		$map = self::string_map( $lang );
		// Name first, then md5( name ) and md5( value ): gettext strings are stored under the md5
		// of their text (WPML MO-path parity).
		$candidates = array( $name, md5( $name ) );
		if ( is_string( $value ) && '' !== $value ) {
			$candidates[] = md5( $value );
		}
		foreach ( $candidates as $candidate ) {
			if ( isset( $map[ $domain ][ $gettext ][ $candidate ] ) ) {
				$has_translation = true;
				return $map[ $domain ][ $gettext ][ $candidate ];
			}
		}
		if ( false === $value ) {
			$source = self::source_value( $domain, $name, $gettext );
			if ( null !== $source ) {
				return $source;
			}
		}
		return $value;
	}

	/**
	 * Store::map() memoised for the request, per language and strings version.
	 */
	private static function string_map( string $lang ): array {
		$lang    = strtolower( $lang );
		$version = Store::version();
		if ( ! isset( self::$string_maps[ $lang ] ) || self::$string_maps[ $lang ][0] !== $version ) {
			self::$string_maps[ $lang ] = array( $version, Store::map( $lang ) );
		}
		return self::$string_maps[ $lang ][1];
	}

	/**
	 * Registered source text of a string, or null; memoised for the request (misses too).
	 */
	private static function source_value( string $domain, string $name, string $gettext ): ?string {
		$version = Store::version();
		if ( self::$sources['version'] !== $version ) {
			self::$sources = array(
				'version' => $version,
				'values'  => array(),
			);
		}
		$hash = Store::key_hash( $domain, $gettext, $name );
		if ( ! array_key_exists( $hash, self::$sources['values'] ) ) {
			$row                             = Store::find( $domain, $name, $gettext );
			self::$sources['values'][ $hash ] = $row ? (string) $row['value'] : null;
		}
		return self::$sources['values'][ $hash ];
	}

	/**
	 * Filter wpml_translate_single_string( $original, $context, $name, $language_code ).
	 *
	 * @param mixed $original
	 * @param mixed $context
	 * @param mixed $name
	 * @param mixed $lang
	 * @param mixed $has_translation Unused.
	 * @return mixed
	 */
	public static function translate_string_filter( $original, $context = '', $name = '', $lang = null, $has_translation = null ) {
		return self::translate_string( $context, $name, $original, $unused, $lang );
	}

	/**
	 * Store a translation; only the complete status (ICL_TM_COMPLETE) is applied, like a
	 * finished translation of the original; anything else is not shown to visitors.
	 *
	 * @param mixed $string_id
	 * @param mixed $language
	 * @param mixed $value
	 * @param mixed $status
	 */
	public static function add_string_translation( $string_id, $language, $value = null, $status = false ): bool {
		if ( ! is_numeric( $string_id ) || ! is_string( $language ) || ! is_string( $value ) || ! is_numeric( $status ) || 10 !== (int) $status ) {
			return false;
		}
		return Store::set_translation( (int) $string_id, $language, $value );
	}

	/**
	 * Action wpml_add_string_translation.
	 *
	 * @param mixed $string_id
	 * @param mixed $language
	 * @param mixed $value
	 * @param mixed $status
	 */
	public static function add_string_translation_action( $string_id, $language = '', $value = null, $status = false ): void {
		self::add_string_translation( $string_id, $language, $value, $status );
	}

	/**
	 * Filter wpml_string_id( $default, [ 'context' => ..., 'name' => ... ] ): the id of a
	 * registered string, or $default.
	 *
	 * @param mixed $default
	 * @param mixed $args
	 * @return mixed
	 */
	public static function string_id_filter( $default = null, $args = array() ) {
		if ( ! is_array( $args ) || empty( $args['context'] ) || empty( $args['name'] ) || ! is_scalar( $args['name'] ) ) {
			return $default;
		}
		list( $domain, $gettext ) = self::split_context( $args['context'] );
		$row                      = '' === $domain ? null : Store::find( $domain, (string) $args['name'], $gettext );
		return $row ? (int) $row['id'] : $default;
	}
}
