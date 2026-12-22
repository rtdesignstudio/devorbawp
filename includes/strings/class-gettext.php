<?php
/**
 * Gettext translation from the database.
 *
 * Filters gettext, gettext_with_context, ngettext and ngettext_with_context (priority 20, after
 * the .mo files) and looks the original up in the language map of the current language:
 * map[ domain ][ context ][ md5( original ) ]. The lookup is plain isset() on an array; the map
 * is loaded lazily on the first call (one query, none when cached) and kept per language, so a
 * language switch uses the right map.
 *
 * Applies on the front end and in REST/AJAX requests that come from it (decision T3); never on
 * admin screens, in WP-CLI or cron, unless forced (force(), e.g. a WooCommerce email sent from
 * the admin). Before the language is known nothing is translated.
 *
 * Plural rule: the original is the singular when $number == 1, else the plural (the rule WP
 * uses for the default English plural); the map is looked up with the md5 of that original.
 *
 * A translation that would make the caller's sprintf() throw is not in the map (Store::maps()): the
 * lookup finds nothing and the text stays as gettext gave it.
 *
 * Optional auto-registration (T4): texts of the chosen domains met while rendering are collected
 * in memory and inserted in batches on shutdown (max 500 per request).
 *
 * @package DeVorba
 */

namespace DeVorba\Strings;

use DeVorba\Core\Context;
use DeVorba\Core\Front;
use DeVorba\Core\Settings;

defined( 'ABSPATH' ) || exit;

class Gettext {

	const PRIORITY  = 20;
	const MAX_QUEUE = 500;

	/**
	 * Language of the request, set by the context events; null until it is known.
	 *
	 * @var string|null
	 */
	private static $lang = null;

	/**
	 * Maps already loaded in this request: lang => Store::maps().
	 *
	 * @var array
	 */
	private static $maps = array();

	/**
	 * Map of the current language; null = not resolved yet.
	 *
	 * @var array|null
	 */
	private static $map = null;

	/**
	 * Translations of the current language that only the singular and the plural together can
	 * judge (Store::maps(), 'plural'); set with $map.
	 *
	 * @var array
	 */
	private static $plural = array();

	/**
	 * Domains collected for auto-registration, as domain => true (empty when off).
	 *
	 * @var array
	 */
	private static $domains = array();

	/**
	 * Strings waiting for shutdown: key_hash => [ domain, context, name, value ].
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * Re-entrancy guard: resolving the language may call translation functions itself.
	 *
	 * @var bool
	 */
	private static $resolving = false;

	/**
	 * key_hash => true of the strings already registered in the selected domains; null = not loaded.
	 *
	 * @var array|null
	 */
	private static $known = null;

	/**
	 * Open force() calls: translations apply whatever the request (e.g. an email rendered in the
	 * admin, in cron or in WP-CLI).
	 *
	 * @var int
	 */
	private static $forced = 0;

	public static function init(): void {
		add_action( 'devorba/language_ready', array( __CLASS__, 'on_language_ready' ), 10, 0 );
		add_action( 'devorba/language_switched', array( __CLASS__, 'on_language_switched' ), 10, 0 );
		// Before Store::flush_pending (priority 0): its final version bump must not be skipped.
		add_action( 'shutdown', array( __CLASS__, 'flush' ), -1 );
		self::add_filters();
	}

	/**
	 * Forget all in-memory state and hook the filters again (tests, long-running processes).
	 */
	public static function reset(): void {
		self::$lang      = null;
		self::$maps      = array();
		self::$map       = null;
		self::$plural    = array();
		self::$domains   = array();
		self::$pending   = array();
		self::$resolving = false;
		self::$known     = null;
		self::$forced    = 0;
		self::add_filters();
	}

	/**
	 * Make translations apply (true) whatever the request, or end that (false); calls nest. Used
	 * while something meant for the front end is rendered elsewhere, e.g. a WooCommerce email
	 * sent from the admin. The map is picked again on the next lookup.
	 */
	public static function force( bool $on ): void {
		self::$forced = $on ? self::$forced + 1 : max( 0, self::$forced - 1 );
		self::on_language_switched();
	}

	private static function add_filters(): void {
		add_filter( 'gettext', array( __CLASS__, 'gettext' ), self::PRIORITY, 3 );
		add_filter( 'gettext_with_context', array( __CLASS__, 'gettext_with_context' ), self::PRIORITY, 4 );
		add_filter( 'ngettext', array( __CLASS__, 'ngettext' ), self::PRIORITY, 5 );
		add_filter( 'ngettext_with_context', array( __CLASS__, 'ngettext_with_context' ), self::PRIORITY, 6 );
	}

	private static function remove_filters(): void {
		remove_filter( 'gettext', array( __CLASS__, 'gettext' ), self::PRIORITY );
		remove_filter( 'gettext_with_context', array( __CLASS__, 'gettext_with_context' ), self::PRIORITY );
		remove_filter( 'ngettext', array( __CLASS__, 'ngettext' ), self::PRIORITY );
		remove_filter( 'ngettext_with_context', array( __CLASS__, 'ngettext_with_context' ), self::PRIORITY );
	}

	/**
	 * The language of the request was established (or re-established): start over.
	 */
	public static function on_language_ready(): void {
		self::$maps  = array();
		self::$known = null;
		self::on_language_switched();
	}

	/**
	 * The language changed inside the request: pick its map on the next call.
	 */
	public static function on_language_switched(): void {
		if ( self::$resolving ) {
			return;
		}
		$lang       = Context::current();
		self::$lang = Context::ALL === $lang ? null : $lang;
		self::$map  = null;
		self::$plural = array();
		if ( null === self::$lang ) {
			self::remove_filters();
			return;
		}
		self::add_filters();
	}

	/**
	 * Translations of the current language for this request: [domain][context][name] => value.
	 * Empty on requests where translations do not apply (T3) and before the language is known.
	 * Shared with the option, site title and widget filters, so the decision lives in one place.
	 */
	public static function current_map(): array {
		return null === self::$map ? self::resolve() : self::$map;
	}

	/**
	 * Whether content translations apply to this request (T3).
	 */
	public static function applies(): bool {
		if ( self::$forced > 0 ) {
			return true;
		}
		// WP-CLI (also with --url, which sets a REQUEST_URI) and cron keep the site locale.
		if ( defined( 'WP_CLI' ) && WP_CLI && ! apply_filters( 'devorba/gettext_in_cli', false ) ) {
			return false;
		}
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || '' === (string) $_SERVER['REQUEST_URI'] || wp_doing_cron() ) {
			return false;
		}
		if ( wp_doing_ajax() || Context::is_rest_request() ) {
			// Front-originated only: the block editor (_locale=user) and requests that come from an
			// admin screen keep the user's locale. wp.apiFetch adds _locale=user to every request,
			// front ones included: an integration claims those of its front-end endpoints that
			// keep it (the Cart and Checkout blocks of WooCommerce 8.9 call the Store API with
			// _locale=user; newer versions send _locale=site); the referer check below still
			// applies to them.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
			if ( isset( $_REQUEST['_locale'] ) && 'user' === $_REQUEST['_locale'] && ! apply_filters( 'devorba/strings/front_rest_request', false ) ) {
				return false;
			}
			$referer = wp_get_raw_referer();
			if ( ! is_string( $referer ) || '' === $referer ) {
				return true;
			}
			$strip = static function ( string $url ): string {
				return (string) preg_replace( '#^https?:#i', '', $url );
			};
			return 0 !== strpos( $strip( $referer ), $strip( admin_url() ) );
		}
		return Front::is_front_request();
	}

	/**
	 * Resolve the map of the current language on the first call. Returns the map (possibly
	 * empty). Removes the filters when nothing can be done for the rest of the request.
	 */
	private static function resolve(): array {
		if ( null === self::$lang || self::$resolving ) {
			return array(); // Language not known yet: do not translate, do not remember.
		}
		self::$resolving = true;
		$map             = array();
		$plural          = array();
		$collect         = false;
		if ( self::applies() ) {
			if ( ! isset( self::$maps[ self::$lang ] ) ) {
				self::$maps[ self::$lang ] = Store::maps( self::$lang );
			}
			$map      = self::$maps[ self::$lang ]['map'];
			$plural   = self::$maps[ self::$lang ]['plural'];
			$settings = Settings::get();
			$domains  = ! empty( $settings['strings_autoregister'] ) ? $settings['strings_autoregister_domains'] : array();
			self::$domains = array_fill_keys( $domains, true );
			$collect       = array() !== self::$domains;
		}
		self::$map       = $map;
		self::$plural    = $plural;
		self::$resolving = false;
		if ( array() === $map && array() === $plural && ! $collect ) {
			// Nothing to translate or collect: the filters have no work for the rest of the request
			// (they come back on the next language event).
			self::remove_filters();
		}
		return $map;
	}

	/**
	 * @param string $translation
	 * @param string $text
	 * @param string $domain
	 * @return string
	 */
	public static function gettext( $translation, $text, $domain ) {
		return self::lookup( $translation, $text, '', $domain );
	}

	/**
	 * @param string $translation
	 * @param string $text
	 * @param string $context
	 * @param string $domain
	 * @return string
	 */
	public static function gettext_with_context( $translation, $text, $context, $domain ) {
		return self::lookup( $translation, $text, $context, $domain );
	}

	/**
	 * @param string $translation
	 * @param string $single
	 * @param string $plural
	 * @param int    $number
	 * @param string $domain
	 * @return string
	 */
	public static function ngettext( $translation, $single, $plural, $number, $domain ) {
		return self::lookup_plural( $translation, $single, $plural, $number, '', $domain );
	}

	/**
	 * @param string $translation
	 * @param string $single
	 * @param string $plural
	 * @param int    $number
	 * @param string $context
	 * @param string $domain
	 * @return string
	 */
	public static function ngettext_with_context( $translation, $single, $plural, $number, $context, $domain ) {
		return self::lookup_plural( $translation, $single, $plural, $number, $context, $domain );
	}

	/**
	 * The caller passes the same arguments whichever form is shown, so a translation listed in
	 * $plural is safe or not by the form that takes more of them.
	 *
	 * @param mixed $translation
	 * @param mixed $number
	 * @return mixed
	 */
	private static function lookup_plural( $translation, $single, $plural, $number, $context, $domain ) {
		$singular = 1 == $number; // phpcs:ignore Universal.Operators.StrictComparisons -- WP's own rule.
		$text     = $singular ? $single : $plural;
		$other    = $singular ? $plural : $single;
		self::current_map();
		$pairs = isset( self::$plural[ $domain ][ $context ] ) && is_string( $text ) && is_string( $other ) ? self::$plural[ $domain ][ $context ] : array();
		if ( $pairs && isset( $pairs[ md5( $text ) ] ) ) {
			$value = $pairs[ md5( $text ) ];
			$out   = Format::UNSAFE === Format::compare( $text, $value, $other ) ? $translation : $value;
		} else {
			$out = self::lookup( $translation, $text, $context, $domain );
		}
		if ( $out === $translation && array() !== self::$domains ) {
			self::collect( $domain, $context, $other );
		}
		return $out;
	}

	/**
	 * @param mixed $translation
	 * @param mixed $text
	 * @param mixed $context
	 * @param mixed $domain
	 * @return mixed
	 */
	private static function lookup( $translation, $text, $context, $domain ) {
		$map = self::current_map();
		if ( isset( $map[ $domain ][ $context ] ) && is_string( $text ) ) {
			$name = md5( $text );
			if ( isset( $map[ $domain ][ $context ][ $name ] ) ) {
				return $map[ $domain ][ $context ][ $name ];
			}
		}
		if ( isset( self::$domains[ $domain ] ) ) {
			self::collect( $domain, $context, $text );
		}
		return $translation;
	}

	/**
	 * Queue an original text for auto-registration.
	 *
	 * @param mixed $domain
	 * @param mixed $context
	 * @param mixed $text
	 */
	private static function collect( $domain, $context, $text ): void {
		if ( ! isset( self::$domains[ $domain ] ) || ! is_string( $text ) || '' === $text || count( self::$pending ) >= self::MAX_QUEUE ) {
			return;
		}
		$name = md5( $text );
		$key  = Store::key_hash( (string) $domain, (string) $context, $name );
		if ( null === self::$known ) {
			self::$known = Store::known_hashes( array_keys( self::$domains ) );
		}
		if ( ! isset( self::$pending[ $key ] ) && ! isset( self::$known[ $key ] ) ) {
			self::$pending[ $key ] = array(
				'domain'  => (string) $domain,
				'context' => (string) $context,
				'name'    => $name,
				'value'   => $text,
			);
		}
	}

	/**
	 * Shutdown: write the collected strings in batches. Strings are only collected where
	 * translations apply (front end), so admin and CLI never get here with a queue.
	 */
	public static function flush(): void {
		if ( array() === self::$pending ) {
			return;
		}
		$rows          = array_values( self::$pending );
		self::$pending = array();
		Store::register_many( $rows );
	}
}
