<?php
/**
 * Current-language context for the running request.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Context {

	/**
	 * Admin language value meaning "show all languages".
	 */
	const ALL = 'all';

	/**
	 * Language established for the request, or null before establishment.
	 *
	 * @var string|null
	 */
	private static $lang = null;

	/**
	 * Languages saved by switch_to(), restored by switch_to( null ).
	 *
	 * @var array
	 */
	private static $stack = array();

	/**
	 * Establish the request language (plugins_loaded, priority 1) and hook new-element tagging.
	 */
	public static function init(): void {
		add_filter( 'devorba/new_element_language', array( __CLASS__, 'filter_new_element_language' ) );
		self::establish();
	}

	/**
	 * New elements get the current language; "all" (admin) falls back to the default.
	 *
	 * @param mixed $default
	 * @return mixed
	 */
	public static function filter_new_element_language( $default ) {
		$lang = self::current();
		return self::ALL === $lang ? $default : $lang;
	}

	/**
	 * Current language code, or "all" in admin when the admin language is "all".
	 */
	public static function current(): string {
		if ( null === self::$lang ) {
			self::establish();
		}
		$lang = apply_filters( 'devorba/current_language', self::$lang );
		return self::is_valid( $lang, true ) ? $lang : devorba_default_language();
	}

	/**
	 * Switch to a language, or restore the previous one with null.
	 *
	 * @param string|null $lang
	 */
	public static function switch_to( ?string $lang ): void {
		if ( null === self::$lang ) {
			self::establish();
		}
		if ( null === $lang ) {
			if ( array() !== self::$stack ) {
				self::$lang = (string) array_pop( self::$stack );
				do_action( 'devorba/language_switched', self::$lang );
			}
			return;
		}
		self::$stack[] = self::$lang;
		if ( self::is_valid( $lang, false ) ) {
			self::$lang = $lang;
			do_action( 'devorba/language_switched', self::$lang );
		}
	}

	/**
	 * Forget the switch stack and re-establish the language from the current request state.
	 */
	public static function reset(): void {
		self::$lang  = null;
		self::$stack = array();
		self::establish();
	}

	/**
	 * Whether the admin is showing all languages.
	 */
	public static function is_all(): bool {
		return self::ALL === self::current();
	}

	private static function is_valid( $lang, bool $allow_all ): bool {
		if ( ! is_string( $lang ) ) {
			return false;
		}
		if ( $allow_all && self::ALL === $lang ) {
			return true;
		}
		return in_array( $lang, Settings::get()['languages'], true );
	}

	private static function establish(): void {
		self::$stack = array();
		self::$lang  = self::resolve();
		do_action( 'devorba/language_ready', self::$lang );
	}

	private static function resolve(): string {
		$settings = Settings::get();
		$default  = $settings['default_language'];
		$codes    = $settings['languages'];

		if ( self::is_rest_request() || wp_doing_ajax() ) {
			$param = self::request_lang_param();
			if ( null !== $param && in_array( $param, $codes, true ) ) {
				return $param;
			}
			// Sent by the block editor (assets/editor-lang.js) and by the WooCommerce Cart and Checkout
			// blocks to the Store API (assets/woo-store-api.js).
			$header = self::request_lang_header();
			if ( null !== $header && in_array( $header, $codes, true ) ) {
				return $header;
			}
			// An explicit language prefix in the request path (/en/wp-json/...).
			$prefixed = self::path_prefix_language( self::request_path(), $codes );
			if ( null !== $prefixed ) {
				return $prefixed;
			}
			$edited = self::ajax_element_language( $codes );
			if ( null !== $edited ) {
				return $edited;
			}
			$referer = self::referer_language( $codes, $default, $settings );
			if ( null !== $referer ) {
				return $referer;
			}
			return self::detect_from_request( $codes, $default, $settings );
		}
		if ( is_admin() ) {
			$edited = self::edited_element_language( $codes );
			if ( null !== $edited ) {
				return $edited;
			}
			return self::working_language( $codes, $default );
		}
		$commented = self::commented_post_language( $codes );
		if ( null !== $commented ) {
			return $commented;
		}
		return self::detect_from_request( $codes, $default, $settings );
	}

	/**
	 * wp-comments-post.php has no language prefix: the language of the post being commented on
	 * (WPML sends it in a hidden comment form field), so the redirect after commenting
	 * (get_comment_link()) and the notification links stay in that language. Null elsewhere,
	 * or without an existing post.
	 *
	 * @param string[] $codes
	 */
	private static function commented_post_language( array $codes ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- read-only language selection.
		if ( ! isset( $GLOBALS['pagenow'] ) || 'wp-comments-post.php' !== $GLOBALS['pagenow'] || ! isset( $_POST['comment_post_ID'] ) || ! is_scalar( $_POST['comment_post_ID'] ) ) {
			return null;
		}
		$raw = (string) $_POST['comment_post_ID'];
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! ctype_digit( $raw ) || ! get_post( (int) $raw ) instanceof \WP_Post ) {
			return null;
		}
		return self::post_language( (int) $raw, $codes );
	}

	/**
	 * The admin working language of the current user ('all' or a code), or the default.
	 *
	 * @param string[] $codes
	 */
	private static function working_language( array $codes, string $default ): string {
		$user = get_current_user_id();
		$meta = $user ? get_user_meta( $user, 'devorba_admin_lang', true ) : '';
		if ( self::ALL === $meta || ( is_string( $meta ) && in_array( $meta, $codes, true ) ) ) {
			return $meta;
		}
		return $default;
	}

	/**
	 * Active language code that starts a path (relative to the home path), or null.
	 *
	 * @param string[] $codes
	 */
	private static function path_prefix_language( string $path, array $codes ): ?string {
		$path     = ltrim( (string) preg_replace( '/[?#].*$/s', '', $path ), '/' );
		$segments = explode( '/', $path, 2 );
		return in_array( $segments[0], $codes, true ) ? $segments[0] : null;
	}

	/**
	 * Quick Edit saves (admin-ajax inline-save / inline-save-tax): the edited element's language.
	 *
	 * @param string[] $codes
	 */
	private static function ajax_element_language( array $codes ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- read-only language selection.
		$action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? $_POST['action'] : '';
		if ( 'inline-save' === $action && isset( $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ) {
			return self::post_language( absint( $_POST['post_ID'] ), $codes );
		}
		if ( 'inline-save-tax' === $action && isset( $_POST['tax_ID'], $_POST['taxonomy'] ) && is_scalar( $_POST['tax_ID'] ) && is_string( $_POST['taxonomy'] ) ) {
			return self::term_language( absint( $_POST['tax_ID'] ), sanitize_key( $_POST['taxonomy'] ), $codes );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return null;
	}

	/**
	 * Language of the page that issued a REST or AJAX request, from its HTTP referer:
	 * - an admin screen: the edited element (post.php?post=, post-new.php?lang=, term.php),
	 *   else the user's working language;
	 * - a front-end page: detected from its path, relative to the home path.
	 * Null without a referer from this site.
	 *
	 * @param string[] $codes
	 */
	private static function referer_language( array $codes, string $default, array $settings ): ?string {
		$referer = wp_get_raw_referer();
		if ( ! is_string( $referer ) || '' === $referer ) {
			return null;
		}
		$parts = wp_parse_url( $referer );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$home_host = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
		$site_host = (string) wp_parse_url( (string) get_option( 'siteurl' ), PHP_URL_HOST );
		$host      = strtolower( (string) $parts['host'] );
		if ( strtolower( $home_host ) !== $host && strtolower( $site_host ) !== $host ) {
			return null;
		}
		$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$query = array();
		if ( isset( $parts['query'] ) ) {
			wp_parse_str( (string) $parts['query'], $query );
		}
		$admin = rtrim( (string) wp_parse_url( (string) get_option( 'siteurl' ), PHP_URL_PATH ), '/' ) . '/wp-admin/';
		if ( 0 === strpos( $path, $admin ) ) {
			$page = substr( $path, strlen( $admin ) );
			$lang = null;
			if ( 'post.php' === $page && isset( $query['post'] ) && is_scalar( $query['post'] ) ) {
				$lang = self::post_language( absint( $query['post'] ), $codes );
			} elseif ( 'post-new.php' === $page && isset( $query['lang'] ) && is_string( $query['lang'] ) && in_array( $query['lang'], $codes, true ) ) {
				$lang = $query['lang'];
			} elseif ( 'term.php' === $page && isset( $query['tag_ID'], $query['taxonomy'] ) && is_scalar( $query['tag_ID'] ) && is_string( $query['taxonomy'] ) ) {
				$lang = self::term_language( absint( $query['tag_ID'] ), sanitize_key( $query['taxonomy'] ), $codes );
			}
			return null !== $lang ? $lang : self::working_language( $codes, $default );
		}
		return Router::detect_from_path( self::relative_path( $path ), $codes, $default, ! empty( $settings['url']['prefix_default'] ) );
	}

	/**
	 * Language of the element edited on this admin screen (or saved by this request), or null.
	 *
	 * post.php (?post= / post_ID), post-new.php?lang=, term.php (?tag_ID=&taxonomy=) and the
	 * term save (edit-tags.php, action=editedtag): the language follows the element, so the
	 * parent dropdown, the term checklists and the other language-filtered lists show the
	 * element's own language, whatever the user's working language.
	 *
	 * @param string[] $codes Active language codes.
	 */
	private static function edited_element_language( array $codes ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only language selection.
		$page = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		if ( 'post.php' === $page ) {
			$id = 0;
			if ( isset( $_GET['post'] ) && is_scalar( $_GET['post'] ) ) {
				$id = absint( $_GET['post'] );
			} elseif ( isset( $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ) {
				$id = absint( $_POST['post_ID'] );
			} elseif ( isset( $_POST['post'] ) && is_scalar( $_POST['post'] ) ) {
				$id = absint( $_POST['post'] );
			}
			return self::post_language( $id, $codes );
		}
		if ( 'post-new.php' === $page ) {
			$param = self::request_lang_param();
			return null !== $param && in_array( $param, $codes, true ) ? $param : null;
		}
		if ( 'term.php' === $page || 'edit-tags.php' === $page ) {
			$src = 'term.php' === $page ? $_GET : $_POST;
			if ( 'edit-tags.php' === $page && ( ! isset( $_POST['action'] ) || 'editedtag' !== $_POST['action'] ) ) {
				return null;
			}
			$id  = isset( $src['tag_ID'] ) && is_scalar( $src['tag_ID'] ) ? absint( $src['tag_ID'] ) : 0;
			$tax = isset( $src['taxonomy'] ) && is_string( $src['taxonomy'] ) ? sanitize_key( $src['taxonomy'] ) : '';
			return self::term_language( $id, $tax, $codes );
		}
		// phpcs:enable WordPress.Security.NonceVerification
		return null;
	}

	/**
	 * Language of a post, or null when it has no language record.
	 *
	 * @param string[] $codes
	 */
	public static function post_language( int $id, array $codes ): ?string {
		if ( $id <= 0 ) {
			return null;
		}
		$type = get_post_type( $id );
		if ( ! $type ) {
			return null;
		}
		$row = Translations::row( 'post_' . $type, $id );
		return $row && in_array( $row['lang'], $codes, true ) ? $row['lang'] : null;
	}

	/**
	 * Language of a term (by term_id and taxonomy), or null. Reads term_taxonomy directly:
	 * custom taxonomies are not registered yet when the language is established.
	 *
	 * @param string[] $codes
	 */
	public static function term_language( int $term_id, string $taxonomy, array $codes ): ?string {
		global $wpdb;
		if ( $term_id <= 0 || '' === $taxonomy ) {
			return null;
		}
		$tt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s", $term_id, $taxonomy ) );
		if ( $tt <= 0 ) {
			return null;
		}
		$row = Translations::row( 'tax_' . $taxonomy, $tt );
		return $row && in_array( $row['lang'], $codes, true ) ? $row['lang'] : null;
	}

	private static function detect_from_request( array $codes, string $default, array $settings ): string {
		return Router::detect_from_path( self::request_path(), $codes, $default, ! empty( $settings['url']['prefix_default'] ) );
	}

	/**
	 * The `lang` request parameter, or null.
	 */
	private static function request_lang_param(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only language selection.
		$raw = isset( $_GET['lang'] ) ? $_GET['lang'] : ( isset( $_POST['lang'] ) ? $_POST['lang'] : null );
		return is_string( $raw ) ? sanitize_text_field( wp_unslash( $raw ) ) : null;
	}

	/**
	 * HTTP header carrying the language of the content edited in the block editor, or of the page
	 * that sent a Store API request (WooCommerce Cart and Checkout blocks).
	 */
	const HEADER = 'X-DeVorba-Lang';

	/**
	 * The X-DeVorba-Lang request header, or null.
	 */
	private static function request_lang_header(): ?string {
		$raw = isset( $_SERVER['HTTP_X_DEVORBA_LANG'] ) ? $_SERVER['HTTP_X_DEVORBA_LANG'] : null;
		return is_string( $raw ) ? sanitize_text_field( wp_unslash( $raw ) ) : null;
	}

	/**
	 * REST requests are recognised from the URL because REST_REQUEST is defined only after plugins_loaded.
	 */
	public static function is_rest_request(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		if ( isset( $_GET['rest_route'] ) ) {
			return true;
		}
		// A REST path may follow an active language prefix (/en/wp-json/...).
		return Router::is_rest_path( self::request_path(), rest_get_url_prefix(), Settings::get()['languages'] );
	}

	/**
	 * Request path relative to the home path (sites may live in a subdirectory).
	 */
	private static function request_path(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		return self::relative_path( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
	}

	/**
	 * A URL path made relative to the home path.
	 */
	private static function relative_path( string $path ): string {
		// Read the option directly: home_url() is filtered by DeVorba itself.
		$home = rtrim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home ) {
			if ( $path === $home ) {
				return '/';
			}
			if ( 0 === strpos( $path, $home . '/' ) ) {
				return substr( $path, strlen( $home ) );
			}
		}
		// Outside the home path no language prefix can apply.
		return '' === $home ? $path : '/';
	}
}
