<?php
/**
 * REST API of the new admin (namespace devorba/v1, cookie authentication with the wp_rest nonce).
 *
 * Routes and who may call them:
 * - GET  /settings                  manage_options   settings, the keys of each section, catalogs
 * - POST /settings/{section}        manage_options   save one section (SettingsCatalog::apply())
 * - POST /language-packs            manage_options + install_languages   install the translations of a locale (LanguagePacks)
 * - GET  /stats                     manage_options   Overview numbers (Stats)
 * - GET  /strings/sources           STRINGS_CAP      sources of the strings and the last scan
 * - GET  /strings                   STRINGS_CAP      one page of strings, filtered (after=, at=)
 * - POST /strings/{id}              STRINGS_CAP      save the translations of a string
 * - DELETE /strings                 manage_options   delete strings
 * - POST /strings/delete            manage_options   the same (some hosts strip a DELETE body)
 * - POST /strings/scan              manage_options   scan the theme or a plugin (as the CLI)
 * - POST /strings/where             manage_options   mark strings admin only / front end / auto
 * - GET  /strings/po                manage_options   download a .po file
 * - POST /strings/po                manage_options   import an uploaded .po file
 *
 * STRINGS_CAP (devorba_translate_strings) is a meta capability: map_meta_cap() maps it to the
 * capability returned by the `devorba/strings_capability` filter, edit_others_posts by default
 * (administrators and editors). Every route has a permission_callback and an args schema; errors
 * are WP_Error objects with fixed devorba_* codes. The strings routes keep the behaviour of the
 * retired Strings screen: active languages only (the default one included), line breaks
 * normalised, SafeText without unfiltered_html (ruling P7: no quote or markup the original
 * lacks), the .po checks and limits of PoTransfer.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Cli\StringsCommand;
use DeVorba\Core\Settings;
use DeVorba\Integrations\Woocommerce\Toggle;
use DeVorba\Strings\Format;
use DeVorba\Strings\FormatGuard;
use DeVorba\Strings\SafeText;
use DeVorba\Strings\Scanner;
use DeVorba\Strings\Sources;
use DeVorba\Strings\Store;

defined( 'ABSPATH' ) || exit;

class Rest {

	const NS = 'devorba/v1';

	/**
	 * Meta capability of the Strings screen.
	 */
	const STRINGS_CAP = 'devorba_translate_strings';

	/**
	 * Longest translation accepted (characters): the size of a .po upload (PoTransfer::MAX_UPLOAD).
	 */
	const MAX_TRANSLATION = 2097152;

	const MAX_PER_PAGE = 100;

	/**
	 * Most strings deleted by one request.
	 */
	const MAX_DELETE = 1000;

	/**
	 * Longest source id accepted.
	 */
	const MAX_SOURCE = 400;

	/**
	 * Test seam: callable( string $tmp_name ): bool used instead of is_uploaded_file(); honoured
	 * only under the test runner (DEVORBA_TESTING).
	 *
	 * @internal
	 * @var callable|null
	 */
	public static $uploaded_file_check = null;

	public static function init(): void {
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_raw' ), 10, 4 );
		Stats::init();
	}

	/**
	 * devorba_translate_strings => the capability of the `devorba/strings_capability` filter.
	 *
	 * @param string[] $caps
	 * @param string   $cap
	 * @return string[]
	 */
	public static function map_meta_cap( $caps, $cap ) {
		if ( self::STRINGS_CAP !== $cap ) {
			return $caps;
		}
		$required = apply_filters( 'devorba/strings_capability', 'edit_others_posts' );
		return array( is_string( $required ) && '' !== $required && self::STRINGS_CAP !== $required ? $required : 'do_not_allow' );
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	public static function can_translate(): bool {
		return current_user_can( self::STRINGS_CAP );
	}

	/* -------------------------------------------------------------- routes */

	public static function register_routes(): void {
		$manage    = array( __CLASS__, 'can_manage' );
		$translate = array( __CLASS__, 'can_translate' );
		$string    = array( 'type' => 'string' );
		$flag      = array( 'type' => 'boolean' );
		$object    = array( 'type' => 'object' );

		// Required parameters are checked in the callbacks, not with "required": WordPress checks
		// the parameters before the permission, and a user who may not call a route must get a
		// 403 whatever they send.
		$delete_args = array(
			'ids' => array(
				'type'     => 'array',
				'minItems' => 1,
				'maxItems' => self::MAX_DELETE,
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		);

		register_rest_route(
			self::NS,
			'/settings',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_settings' ),
				'permission_callback' => $manage,
				'args'                => array(),
			)
		);
		register_rest_route(
			self::NS,
			'/settings/(?P<section>[a-z_]+)',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'save_settings' ),
				'permission_callback' => $manage,
				'args'                => array(
					'section'                      => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 32,
					),
					'confirm_default'              => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'languages'                    => array(
						'type'  => 'array',
						'items' => array(
							'type'      => 'string',
							'maxLength' => 20,
						),
					),
					'default_language'             => array(
						'type'      => 'string',
						'maxLength' => 20,
					),
					'hidden_languages'             => array(
						'type'  => 'array',
						'items' => array(
							'type'      => 'string',
							'maxLength' => 20,
						),
					),
					'url'                          => $object,
					'language_names'               => $object,
					'language_display_names'       => $object,
					'post_types'                   => $object,
					'taxonomies'                   => $object,
					'slugs'                        => $object,
					'fields'                       => $object,
					'sync'                         => $object,
					'media_duplicate'              => $flag,
					'integrations'                 => $object,
					'compat_switcher_template'     => $string,
					'compat_switcher_current'      => $flag,
					'compat_switcher_names'        => $string,
					'compat_switcher_flags'        => $flag,
					'compat_skip_missing'          => $flag,
					'hreflang'                     => $flag,
					'untranslated'                 => $string,
					'adjust_ids'                   => $flag,
					'acf_options_fallback'         => $flag,
					'acf_options_per_language'     => $flag,
					'compat_wpml'                  => $flag,
					'strings_autoregister'         => $flag,
					'strings_autoregister_domains' => array(
						'type'  => array( 'array', 'string' ),
						'items' => array( 'type' => 'string' ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/stats',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_stats' ),
				'permission_callback' => $manage,
				'args'                => array(),
			)
		);
		register_rest_route(
			self::NS,
			'/strings/sources',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_sources' ),
				'permission_callback' => $translate,
				'args'                => array(),
			)
		);
		register_rest_route(
			self::NS,
			'/strings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_strings' ),
					'permission_callback' => $translate,
					'args'                => array(
						'source'   => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => self::MAX_SOURCE,
						),
						'status'   => array(
							'type'    => 'string',
							// unsafe: with a translation that is not shown (FormatGuard).
							'enum'    => array( 'all', 'untranslated', 'translated', 'unsafe' ),
							'default' => 'all',
						),
						'lang'     => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => 20,
						),
						'search'   => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => 190,
						),
						'new'      => array(
							'type'    => 'boolean',
							'default' => false,
						),
						// front: shown on the site; admin: admin only (Store::ADMIN_ONLY_SQL).
						'where'    => array(
							'type'    => 'string',
							'enum'    => array( 'all', 'front', 'admin' ),
							'default' => 'all',
						),
						// Only the strings after this one in the list order ("Next untranslated").
						'after'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						// Serve the page that holds this string (and say which page it is).
						'at'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => self::MAX_PER_PAGE,
							'default' => 50,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'delete_strings' ),
					'permission_callback' => $manage,
					'args'                => $delete_args,
				),
			)
		);
		// The client's way to delete: a POST, as some hosts and firewalls block a DELETE or strip its body.
		register_rest_route(
			self::NS,
			'/strings/delete',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'delete_strings' ),
				'permission_callback' => $manage,
				'args'                => $delete_args,
			)
		);
		register_rest_route(
			self::NS,
			'/strings/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'save_string' ),
				'permission_callback' => $translate,
				'args'                => array(
					'id'           => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'translations' => array(
						'type'                 => 'object',
						'required'             => true,
						'additionalProperties' => array(
							'type'      => 'string',
							'maxLength' => self::MAX_TRANSLATION,
						),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/strings/where',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'set_strings_where' ),
				'permission_callback' => $manage,
				'args'                => array(
					'ids'   => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => self::MAX_DELETE,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'where' => array(
						'type' => 'string',
						'enum' => array_keys( Store::SCOPES ),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/language-packs',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'install_language_packs' ),
				'permission_callback' => array( LanguagePacks::class, 'can_install' ),
				'args'                => array(
					'locale' => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 20,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/strings/scan',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'scan' ),
				'permission_callback' => $manage,
				'args'                => array(
					'source' => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => self::MAX_SOURCE,
					),
				),
			)
		);
		$po_target = array(
			'domain' => array(
				'type'      => 'string',
				'default'   => '',
				'maxLength' => Store::MAX_KEY_LENGTH,
			),
			'lang'   => array(
				'type'      => 'string',
				'default'   => '',
				'maxLength' => 20,
			),
		);
		register_rest_route(
			self::NS,
			'/strings/po',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'export_po' ),
					'permission_callback' => $manage,
					'args'                => $po_target,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'import_po' ),
					'permission_callback' => $manage,
					'args'                => array_merge(
						$po_target,
						array(
							'register_unknown' => array(
								'type'    => 'boolean',
								'default' => false,
							),
						)
					),
				),
			)
		);
	}

	private static function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/* ------------------------------------------------------------ settings */

	public static function get_settings(): \WP_REST_Response {
		return rest_ensure_response(
			array(
				'settings' => Settings::get(),
				'schema'   => SettingsCatalog::section_keys(),
				'catalog'  => SettingsCatalog::catalog(),
				// Active languages whose WordPress translation is not installed (LanguagePacks).
				'languagePacks' => LanguagePacks::missing(),
			)
		);
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save_settings( \WP_REST_Request $request ) {
		$section  = (string) $request->get_param( 'section' );
		$sections = SettingsCatalog::section_keys();
		if ( ! isset( $sections[ $section ] ) ) {
			return self::error( 'devorba_invalid_section', __( 'There is no such settings section.', 'devorba' ), 404 );
		}
		$in = array();
		foreach ( $sections[ $section ] as $path ) {
			$key = explode( '.', $path )[0];
			if ( $request->has_param( $key ) ) {
				$in[ $key ] = $request->get_param( $key );
			}
		}
		if ( 'languages' === $section ) {
			$in['confirm_default'] = (bool) $request->get_param( 'confirm_default' );
		}
		$result = SettingsCatalog::apply( $section, Settings::get(), $in );
		if ( is_string( $result ) ) {
			$errors = array(
				'no_language'     => array( 400, __( 'Nothing was saved. Select at least one language.', 'devorba' ) ),
				'confirm_default' => array( 409, __( 'Nothing was saved. To change the default language, confirm it: items without a language will be treated as being in the new default language.', 'devorba' ) ),
				'slug_duplicate'  => array( 400, __( 'Nothing was saved. Two translated slugs in the same language are identical.', 'devorba' ) ),
				'invalid_value'   => array( 400, __( 'Nothing was saved. A value is not one of the allowed choices.', 'devorba' ) ),
			);
			$code = isset( $errors[ $result ] ) ? $result : 'invalid_value';
			return self::error( 'devorba_' . $code, $errors[ $code ][1], $errors[ $code ][0] );
		}
		$before = 'content' === $section ? Settings::translatable_names() : null;
		$shop   = 'integrations' === $section ? Toggle::enabled() : null;
		Settings::update( $result );
		if ( null !== $shop && Toggle::enabled() !== $shop ) {
			// The page reloads after this save: it says what changed.
			Toggle::flash( Toggle::enabled() );
		}
		if ( null !== $before ) {
			// The items of a type turned on get the default language (they had none).
			Settings::backfill_enabled( $before );
		}
		if ( 'fields' === $section ) {
			delete_transient( SettingsCatalog::KEYS_TRANSIENT );
		}
		$out = array( 'settings' => Settings::get() );
		if ( 'languages' === $section ) {
			$out['languagePacks'] = LanguagePacks::missing();
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Install the WordPress, plugin and theme translations of the locale of an active language.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function install_language_packs( \WP_REST_Request $request ) {
		$locale = (string) $request->get_param( 'locale' );
		if ( '' === $locale || ! LanguagePacks::is_active_locale( $locale ) ) {
			return self::error( 'devorba_invalid_locale', __( 'Translations can only be installed for an active language.', 'devorba' ), 400 );
		}
		self::raise_time_limit();
		$result                  = LanguagePacks::install( $locale );
		$result['languagePacks'] = LanguagePacks::missing();
		return rest_ensure_response( $result );
	}

	/* --------------------------------------------------------------- stats */

	public static function get_stats(): \WP_REST_Response {
		return rest_ensure_response( Stats::get() );
	}

	/* ------------------------------------------------------------- strings */

	/**
	 * Languages strings are translated into: every active language, the default one last.
	 *
	 * @return string[]
	 */
	private static function target_languages(): array {
		return PoTransfer::target_languages();
	}

	/**
	 * The last scan: { time, source, count } (the ids of its new strings stay on the server: new=1
	 * of GET /strings), or null before the first scan.
	 */
	private static function last_scan(): ?array {
		$scan = get_option( Scanner::LAST_SCAN_OPTION, false );
		if ( ! is_array( $scan ) ) {
			return null;
		}
		return array(
			'time'   => isset( $scan['time'] ) ? (int) $scan['time'] : 0,
			'source' => isset( $scan['source'] ) ? (string) $scan['source'] : '',
			'count'  => count( self::last_scan_ids() ),
		);
	}

	/**
	 * Ids of the strings the last scan registered (none before the first scan).
	 *
	 * @return int[]
	 */
	private static function last_scan_ids(): array {
		$scan = get_option( Scanner::LAST_SCAN_OPTION, false );
		return is_array( $scan ) && isset( $scan['new'] ) ? array_values( array_map( 'intval', (array) $scan['new'] ) ) : array();
	}

	/**
	 * Domains of a source id (as sent: decoded from the query string, never used as a path), or
	 * an error when no source has that id. Integrations add sources with prefixes of their own
	 * (woocommerce:settings): any {prefix}:{name} is looked up among the known sources.
	 *
	 * @return string[]|\WP_Error
	 */
	private static function source_domains( string $id ) {
		if ( strlen( $id ) <= self::MAX_SOURCE && 1 === preg_match( '/^[a-z0-9_-]+:[^\x00-\x1f]+$/', $id ) ) {
			$domains = Sources::domains_of( $id );
			if ( array() !== $domains || null !== Sources::find( $id ) ) {
				return $domains;
			}
		}
		return self::error( 'devorba_invalid_source', __( 'There is no such source of strings.', 'devorba' ), 400 );
	}

	/**
	 * The sources by group and the last scan. A user without manage_options (who cannot scan)
	 * gets only the sources that have strings.
	 */
	public static function get_sources(): \WP_REST_Response {
		$langs  = Stats::languages();
		$groups = Sources::all();
		$manage = self::can_manage();
		foreach ( $groups as $g => $group ) {
			if ( ! $manage ) {
				$groups[ $g ]['sources'] = array_values(
					array_filter(
						$group['sources'],
						static function ( array $source ): bool {
							return $source['count'] + ( isset( $source['admin'] ) ? (int) $source['admin'] : 0 ) > 0;
						}
					)
				);
			}
			foreach ( $groups[ $g ]['sources'] as $i => $source ) {
				$translated = array();
				foreach ( $langs as $lang ) {
					$translated[ $lang ] = isset( $source['translated'][ $lang ] ) ? (int) $source['translated'][ $lang ] : 0;
				}
				$groups[ $g ]['sources'][ $i ]['translated'] = $translated;
			}
		}
		return rest_ensure_response(
			array(
				'groups'   => $groups,
				'lastScan' => self::last_scan(),
				// Translations that are not shown (FormatGuard), per language; an object even when empty.
				'unsafe'   => (object) array_count_values( array_column( FormatGuard::find( self::target_languages() ), 'lang' ) ),
			)
		);
	}

	/**
	 * Strings rows as returned by the routes: id, domain, context, value, locations, translations
	 * (only the target languages, in their order; an object even when empty).
	 */
	private static function items( array $rows ): array {
		$ids       = array_map( 'intval', array_column( $rows, 'id' ) );
		$trans     = Store::translations_of( $ids );
		$locations = Store::locations_of( $ids );
		$langs     = self::target_languages();
		$items     = array();
		foreach ( $rows as $row ) {
			$id     = (int) $row['id'];
			$values = array();
			$own    = array();
			$format = array();
			foreach ( $langs as $lang ) {
				if ( isset( $trans[ $id ][ $lang ] ) ) {
					$values[ $lang ] = $trans[ $id ][ $lang ];
					$status          = FormatGuard::status( (string) $row['domain'], (string) $row['value'], (string) $trans[ $id ][ $lang ] );
					if ( Format::OK !== $status ) {
						$format[ $lang ] = $status;
					}
				} elseif ( isset( \DeVorba\Strings\OwnFiles::map( $lang )[ $id ] ) ) {
					$own[ $lang ] = \DeVorba\Strings\OwnFiles::map( $lang )[ $id ];
				}
			}
			$items[] = array(
				'id'           => $id,
				'domain'       => (string) $row['domain'],
				'context'      => (string) $row['context'],
				'value'        => (string) $row['value'],
				'locations'    => isset( $locations[ $id ] ) ? $locations[ $id ] : array(),
				// Left out of the untranslated counts; "where" says who decided: the scan or a mark.
				'adminOnly'    => ! empty( $row['admin_only'] ),
				'where'        => (string) ( array_search( (int) ( $row['scope'] ?? 0 ), Store::SCOPES, true ) ?: 'auto' ),
				'translations' => $values ? $values : (object) array(),
				// Translations the plugin's or theme's own file gives where none is saved here.
				'own'          => $own ? $own : (object) array(),
				// lang => 'unsafe' (saved, not shown: sprintf() would throw) or 'fewer' (drops an argument).
				'format'       => $format ? $format : (object) array(),
				'originalLang' => self::original_language( $row ),
				'place'        => self::place( $row ),
			);
		}
		return $items;
	}

	/**
	 * The language the original of a string row is written in ('' when not known).
	 */
	private static function original_language( array $row ): string {
		$lang = isset( $row['lang'] ) && '' !== (string) $row['lang'] ? (string) $row['lang'] : devorba_default_language();
		/**
		 * Filters the language the original text of a string is written in, shown as
		 * "Original (language)" by the Strings screen; '' when it is not known (only "Original").
		 * Settings texts typed in any language (the WooCommerce settings) answer ''.
		 *
		 * @param string $lang    The language the string was registered in.
		 * @param string $domain
		 * @param string $name
		 * @param string $context
		 */
		$lang = apply_filters( 'devorba/strings/original_language', $lang, (string) $row['domain'], (string) ( $row['name'] ?? '' ), (string) $row['context'] );
		return is_string( $lang ) ? $lang : '';
	}

	/**
	 * Where a string is set, for the "Where it appears" of the Strings screen ('' for none).
	 */
	private static function place( array $row ): string {
		/**
		 * Filters where a string is set, shown by the Strings screen with its locations, e.g.
		 * "WooCommerce → Settings → Payments → Cash on delivery" for a settings text.
		 *
		 * @param string $place   '' by default.
		 * @param string $domain
		 * @param string $name
		 * @param string $context
		 */
		$place = apply_filters( 'devorba/strings/place', '', (string) $row['domain'], (string) ( $row['name'] ?? '' ), (string) $row['context'] );
		return is_string( $place ) ? $place : '';
	}

	/**
	 * A request string used only as a prepared SQL value: valid UTF-8, trimmed, at most 190 characters.
	 */
	private static function plain( $value ): string {
		return is_scalar( $value ) ? trim( mb_substr( (string) wp_check_invalid_utf8( (string) $value ), 0, 190 ) ) : '';
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_strings( \WP_REST_Request $request ) {
		$langs  = self::target_languages();
		$status = (string) $request->get_param( 'status' );
		$lang   = strtolower( (string) $request->get_param( 'lang' ) );
		if ( '' !== $lang && ! in_array( $lang, $langs, true ) ) {
			return self::error( 'devorba_invalid_lang', __( 'This language is not active.', 'devorba' ), 400 );
		}
		if ( '' === $lang && $langs ) {
			$lang = $langs[0];
		}
		$args = array(
			'status'   => $status,
			'where'    => (string) $request->get_param( 'where' ),
			'lang'     => $lang,
			'search'   => self::plain( $request->get_param( 'search' ) ),
			'page'     => (int) $request->get_param( 'page' ),
			'per_page' => (int) $request->get_param( 'per_page' ),
		);
		$source = (string) $request->get_param( 'source' );
		if ( '' !== $source ) {
			$domains = self::source_domains( $source );
			if ( is_wp_error( $domains ) ) {
				return $domains;
			}
			$args['domains'] = $domains;
		}
		if ( $request->get_param( 'new' ) ) {
			$args['ids'] = self::last_scan_ids();
		}
		if ( 'unsafe' === $status ) {
			$ids         = array_column( FormatGuard::find( array( $lang ) ), 'id' );
			$args['ids'] = isset( $args['ids'] ) ? array_intersect( $args['ids'], $ids ) : $ids;
		}
		$at = (int) $request->get_param( 'at' );
		if ( $at > 0 ) {
			$position = Store::position( $args, $at );
			if ( null !== $position ) {
				$args['page'] = intdiv( $position, $args['per_page'] ) + 1;
			}
		}
		$after = (int) $request->get_param( 'after' );
		if ( $after > 0 ) {
			$args['after'] = $after;
		}
		$result = Store::query( $args );
		return rest_ensure_response(
			array(
				'items' => self::items( $result['rows'] ),
				'total' => (int) $result['total'],
				'page'  => (int) $args['page'],
			)
		);
	}

	/**
	 * Save translations: { lang: value }. An empty value deletes the translation; unchanged values
	 * are not rewritten. Without unfiltered_html, a translation SafeText refuses fails the whole
	 * request (devorba_unsafe_translation) and nothing is written. A translation that would make
	 * sprintf() throw is saved and not shown; the answer says so ("format"). It is not refused: a
	 * singular is judged here without its plural, which may give the arguments it uses.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save_string( \WP_REST_Request $request ) {
		$id   = (int) $request->get_param( 'id' );
		$rows = Store::query(
			array(
				'ids'      => array( $id ),
				'per_page' => 1,
			)
		)['rows'];
		if ( ! $rows ) {
			return self::error( 'devorba_string_not_found', __( 'This string does not exist (any more).', 'devorba' ), 404 );
		}
		$langs  = self::target_languages();
		$posted = array();
		foreach ( (array) $request->get_param( 'translations' ) as $lang => $value ) {
			if ( ! is_string( $lang ) || ! in_array( $lang, $langs, true ) ) {
				return self::error( 'devorba_invalid_lang', __( 'This language is not active.', 'devorba' ), 400 );
			}
			$posted[ $lang ] = (string) $value;
		}
		// Without unfiltered_html: no quote or markup the original lacks (SafeText); checked for
		// every language before anything is written.
		$safe = SafeText::applies();
		foreach ( $posted as $lang => $value ) {
			$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
			if ( $safe && '' !== $value ) {
				$value = SafeText::filter( (string) $rows[0]['value'], $value );
				if ( null === $value ) {
					return self::error( 'devorba_unsafe_translation', SafeText::message(), 400 );
				}
			}
			$posted[ $lang ] = $value;
		}
		$existing = Store::translations_of( array( $id ) );
		foreach ( $posted as $lang => $value ) {
			$old = isset( $existing[ $id ][ $lang ] ) ? $existing[ $id ][ $lang ] : '';
			if ( $value !== $old ) {
				Store::set_translation( $id, $lang, $value );
			}
		}
		return rest_ensure_response( self::items( $rows )[0] );
	}

	/**
	 * @return \WP_REST_Response
	 */
	public static function delete_strings( \WP_REST_Request $request ) {
		if ( null === $request->get_param( 'ids' ) ) {
			/* translators: %s: parameter name. */
			return self::error( 'rest_missing_callback_param', sprintf( __( 'Missing parameter(s): %s' ), 'ids' ), 400 ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- the core message of the same error.
		}
		$ids  = array_values( array_unique( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ) );
		$rows = Store::query(
			array(
				'ids'      => $ids,
				'per_page' => max( 1, count( $ids ) ),
			)
		)['rows'];
		Store::delete_many( array_map( 'intval', array_column( $rows, 'id' ) ) );
		return rest_ensure_response( array( 'deleted' => count( $rows ) ) );
	}

	/**
	 * Mark strings as admin only, front end, or back to the scan's decision ("auto").
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function set_strings_where( \WP_REST_Request $request ) {
		$ids   = $request->get_param( 'ids' );
		$where = $request->get_param( 'where' );
		if ( ! is_array( $ids ) || ! is_string( $where ) ) {
			/* translators: %s: parameter names. */
			return self::error( 'rest_missing_callback_param', sprintf( __( 'Missing parameter(s): %s' ), 'ids, where' ), 400 ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- the core message of the same error.
		}
		return rest_ensure_response( array( 'updated' => Store::set_scope( array_map( 'intval', $ids ), $where ) ) );
	}

	/**
	 * Allow a long-running request (scan, import) up to five minutes, when the host permits it.
	 */
	private static function raise_time_limit(): void {
		if ( function_exists( 'set_time_limit' ) && false === stripos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions
		}
	}

	/**
	 * Scan the source's code: the active theme (and its parent) for a theme source, the plugin's
	 * folder for a plugin source, through the same service as `wp devorba strings scan`, which
	 * records the scan with its target as the source.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function scan( \WP_REST_Request $request ) {
		$source = (string) $request->get_param( 'source' );
		$args   = null;
		if ( 0 === strpos( $source, 'theme:' ) && in_array( substr( $source, 6 ), array( get_stylesheet(), get_template() ), true ) ) {
			$args = array( 'theme' => true );
		} elseif ( 0 === strpos( $source, 'plugin:' ) && null !== Sources::find( $source ) ) {
			// An installed plugin, by its id from get_plugins(): never a free path.
			$basename = substr( $source, 7 );
			if ( false === strpos( $basename, '/' ) ) {
				return self::error( 'devorba_scan_unsupported', __( 'This plugin is a single file outside a folder and cannot be scanned.', 'devorba' ), 400 );
			}
			$args = array( 'plugin' => dirname( $basename ) );
		}
		if ( null === $args ) {
			return self::error( 'devorba_invalid_source', __( 'Only the active theme or an installed plugin can be scanned.', 'devorba' ), 400 );
		}
		self::raise_time_limit();
		$result = ( new StringsCommand() )->run( $args );
		if ( isset( $result['error'] ) ) {
			return self::error( 'devorba_scan_failed', __( 'The scan failed.', 'devorba' ), 500 );
		}
		$new = 0;
		foreach ( $result['summary'] as $counts ) {
			$new += (int) $counts['new'];
		}
		return rest_ensure_response(
			array(
				'summary'  => $result['summary'],
				'new'      => $new,
				'lastScan' => self::last_scan(),
			)
		);
	}

	/**
	 * Whether a domain with registered strings and an active language were chosen for a .po file.
	 */
	private static function po_target_ok( string $domain, string $lang ): bool {
		return PoTransfer::valid_target( $domain, $lang );
	}

	private static function po_bad_target(): \WP_Error {
		return self::error( 'devorba_po_bad_target', __( 'Choose a domain with registered strings and an active language.', 'devorba' ), 400 );
	}

	/**
	 * The .po file of a domain in one language. The body is the file itself (serve_raw()).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function export_po( \WP_REST_Request $request ) {
		$domain = self::plain( $request->get_param( 'domain' ) );
		$lang   = strtolower( (string) $request->get_param( 'lang' ) );
		if ( ! self::po_target_ok( $domain, $lang ) ) {
			return self::po_bad_target();
		}
		$payload = PoTransfer::export_payload( $domain, $lang );
		if ( null === $payload ) {
			return self::po_bad_target();
		}
		$response = new \WP_REST_Response( $payload['body'], 200 );
		$response->header( 'Content-Type', $payload['content_type'] );
		// The file name is restricted to [A-Za-z0-9._-] by Po::filename().
		$response->header( 'Content-Disposition', 'attachment; filename="' . $payload['filename'] . '"' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		return $response;
	}

	/**
	 * rest_pre_serve_request: send the .po download as is, not JSON-encoded (its headers are
	 * already sent).
	 *
	 * @param bool              $served
	 * @param \WP_HTTP_Response $result
	 * @param \WP_REST_Request  $request
	 * @param \WP_REST_Server   $server
	 */
	public static function serve_raw( $served, $result, $request, $server ): bool {
		unset( $server );
		if ( $served || ! $result instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return (bool) $served;
		}
		if ( 'GET' !== $request->get_method() || '/' . self::NS . '/strings/po' !== $request->get_route() || $result->is_error() || ! is_string( $result->get_data() ) ) {
			return false;
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput -- a plain-text download, not HTML.
		return true;
	}

	private static function is_uploaded( string $tmp_name ): bool {
		if ( null !== self::$uploaded_file_check && defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING ) {
			return (bool) call_user_func( self::$uploaded_file_check, $tmp_name );
		}
		return is_uploaded_file( $tmp_name );
	}

	/**
	 * Import an uploaded .po file (multipart field po_file) into one language of a domain, with
	 * the checks and limits of PoTransfer::read_upload() and import_content().
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function import_po( \WP_REST_Request $request ) {
		$domain = self::plain( $request->get_param( 'domain' ) );
		$lang   = strtolower( (string) $request->get_param( 'lang' ) );
		if ( ! self::po_target_ok( $domain, $lang ) ) {
			return self::po_bad_target();
		}
		$files  = $request->get_file_params();
		$file   = isset( $files['po_file'] ) && is_array( $files['po_file'] ) ? $files['po_file'] : null;
		$errors = array(
			'po_missing'      => array( 400, __( 'Choose a .po file to import.', 'devorba' ) ),
			'po_upload_error' => array( 400, __( 'The file could not be uploaded.', 'devorba' ) ),
			'po_too_large'    => array( 413, __( 'The file is larger than 2 MB.', 'devorba' ) ),
			'po_bad_type'     => array( 400, __( 'Only .po files can be imported.', 'devorba' ) ),
			'po_invalid'      => array( 400, __( 'The file is not a valid PO file.', 'devorba' ) ),
			'po_bad_target'   => array( 400, __( 'Choose a domain with registered strings and an active language.', 'devorba' ) ),
		);
		$fail   = static function ( string $code ) use ( $errors ): \WP_Error {
			$code = isset( $errors[ $code ] ) ? $code : 'po_upload_error';
			return self::error( 'devorba_' . $code, $errors[ $code ][1], $errors[ $code ][0] );
		};
		if ( null === $file ) {
			return $fail( 'po_missing' );
		}
		if ( isset( $file['error'] ) && UPLOAD_ERR_OK === (int) $file['error'] && ( ! isset( $file['tmp_name'] ) || ! is_string( $file['tmp_name'] ) || ! self::is_uploaded( $file['tmp_name'] ) ) ) {
			return $fail( 'po_upload_error' );
		}
		self::raise_time_limit();
		$read = PoTransfer::read_upload( $file );
		if ( isset( $read['error'] ) ) {
			return $fail( (string) $read['error'] );
		}
		$result = PoTransfer::import_content( $read['content'], $domain, $lang, (bool) $request->get_param( 'register_unknown' ) );
		if ( ! empty( $result['error'] ) ) {
			return $fail( (string) $result['error'] );
		}
		return rest_ensure_response(
			array(
				'updated'    => (int) $result['updated'],
				'registered' => (int) $result['registered'],
				'skipped'    => (int) $result['skipped'],
				'unsafe'     => (int) $result['unsafe'],
				'notShown'   => array_values( (array) $result['not_shown'] ),
				'fewer'      => count( (array) $result['fewer'] ),
				'unknown'    => array_values( (array) $result['unknown'] ),
			)
		);
	}
}
