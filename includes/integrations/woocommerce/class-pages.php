<?php
/**
 * The WooCommerce pages per language (Shop, Cart, Checkout, My account, Terms).
 *
 * wc_get_page_id() answers with the page's published translation in the current language, the
 * stored page otherwise; so wc_get_page_permalink(), the cart and checkout links, the account
 * endpoints, is_cart()/is_checkout() and the block settings (wcSettings.storePages) follow the
 * language. The translated Shop page path is the product archive in its language: it goes into
 * the slug map (devorba/slug_map), so the router maps /en/shop/ to the archive rule WooCommerce
 * registered for the original path (/magazin/) and archive links use the translated path.
 * The wc-ajax endpoint of WooCommerce's scripts carries the language prefix too.
 * The Shop URL a language had before its translated Shop page (/en/magazin/: the default path
 * under the prefix, the en shop of 0.6.x) is a 404 now: it moves for good (301) to the
 * translated Shop URL, paging and query kept; never in the default language.
 *
 * Speed: the page ids run on every view. The map ( page => lang => translation, Shop paths ) is
 * rebuilt on writes (a page saved or deleted, a page's language record, a WooCommerce page
 * option) and stored in an autoloaded option, so a view reads it at no SQL cost; it is memoised
 * for the request and checked against the stored page options and the active languages. The
 * language rows of the WooCommerce pages, read when their links are printed, are loaded in one
 * query the first time one of them is linked (prime_rows()).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Admin\Admin;
use DeVorba\Admin\Stats;
use DeVorba\Core\Context;
use DeVorba\Core\Links;
use DeVorba\Core\Router;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;

defined( 'ABSPATH' ) || exit;

class Pages {

	/**
	 * Stored map: [ 'key' => string, 'ids' => [ page => [ lang => id ] ], 'slugs' => [ lang => path,
	 * '' => the stored Shop page path ], 'groups' => translation groups of the pages, 'ancestors' =>
	 * parent pages of the Shop page and its translations (their paths are in the Shop paths) ].
	 */
	const OPTION = 'devorba_woo_pages';

	/**
	 * The WooCommerce pages (wc_get_page_id() names; option woocommerce_{name}_page_id).
	 */
	const KEYS = array( 'shop', 'cart', 'checkout', 'myaccount', 'terms' );

	/**
	 * Memo for the request: [ 'gen' => settings generation, 'state' => stored map ].
	 *
	 * @var array|null
	 */
	private static $memo = null;

	/**
	 * Memo of page_id() for pages outside the map: "id|lang" => id.
	 *
	 * @var int[]
	 */
	private static $other = array();

	/**
	 * True while WooCommerce registers its post types: the product archive is registered at the
	 * stored Shop page path whatever the language of the request.
	 *
	 * @var bool
	 */
	private static $registering = false;

	/**
	 * Language page_id() maps to inside in_language(), whatever the request (the admin included).
	 *
	 * @var string|null
	 */
	private static $forced = null;

	public static function init(): void {
		foreach ( self::KEYS as $key ) {
			add_filter( 'woocommerce_get_' . $key . '_page_id', array( __CLASS__, 'filter_page_id' ) );
			add_action( 'add_option_woocommerce_' . $key . '_page_id', array( __CLASS__, 'refresh' ) );
			add_action( 'update_option_woocommerce_' . $key . '_page_id', array( __CLASS__, 'refresh' ) );
			add_action( 'delete_option_woocommerce_' . $key . '_page_id', array( __CLASS__, 'refresh' ) );
		}
		add_action( 'woocommerce_register_post_type', array( __CLASS__, 'begin_register' ) );
		add_action( 'woocommerce_after_register_post_type', array( __CLASS__, 'end_register' ) );
		add_filter( 'devorba/slug_map', array( __CLASS__, 'slug_map' ), 10, 2 );
		// Before Links (10), which reads the page's language row.
		add_filter( 'page_link', array( __CLASS__, 'prime_rows' ), 1, 2 );
		add_action( 'save_post_page', array( __CLASS__, 'on_saved' ) );
		add_action( 'deleted_post', array( __CLASS__, 'on_deleted' ), 10, 2 );
		add_action( 'devorba/translations/changed', array( __CLASS__, 'on_translation_changed' ), 10, 2 );
		add_filter( 'devorba/overview/todo', array( __CLASS__, 'todo' ) );
		add_filter( 'woocommerce_ajax_get_endpoint', array( __CLASS__, 'ajax_endpoint' ), 10, 1 );
		// Before redirect_canonical (10).
		add_action( 'template_redirect', array( __CLASS__, 'redirect_old_shop' ), 1 );
		// Writes the stored map depends on: the settings (languages, default, page translatability)
		// after Settings drops its memo (priority 10). A plugin update needs no hook: a stored map
		// that does not match (its key, its shape) is rebuilt on the first read.
		foreach ( array( 'add_option_', 'update_option_' ) as $hook ) {
			add_action( $hook . Settings::OPTION, array( __CLASS__, 'refresh' ), 20, 0 );
		}
	}

	/**
	 * woocommerce_ajax_get_endpoint: the wc-ajax URL of WooCommerce's scripts (classic checkout,
	 * cart fragments, add to cart) carries the language of the page, as a link would. WooCommerce
	 * builds it from a relative home URL, which home_url does not localize; without the prefix
	 * the request runs in the default language (the order-received page, the mini-cart and the
	 * checkout errors of /en/ in Romanian).
	 *
	 * @param mixed $url Relative URL with the wc-ajax argument.
	 * @return mixed
	 */
	public static function ajax_endpoint( $url ) {
		if ( ! is_string( $url ) || 0 !== strpos( $url, '/' ) || 0 === strpos( $url, '//' ) || ! Module::active() ) {
			return $url;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return $url;
		}
		$home      = untrailingslashit( (string) get_option( 'home' ) );
		$home_path = untrailingslashit( (string) wp_parse_url( $home, PHP_URL_PATH ) );
		if ( '' !== $home_path && 0 !== strpos( $url, $home_path . '/' ) ) {
			return $url;
		}
		$absolute  = $home . substr( $url, strlen( $home_path ) );
		$localized = Links::localize( $absolute, $lang );
		return $localized === $absolute ? $url : wp_make_link_relative( $localized );
	}

	/**
	 * template_redirect: a 404 at /{lang}/{default Shop path}/ (and its paging) of a language whose
	 * Shop page has another path is sent to the translated Shop URL with a 301.
	 */
	public static function redirect_old_shop(): void {
		if ( ! is_404() || ! Module::active() ) {
			return;
		}
		$lang = Router::requested_language();
		if ( null === $lang || devorba_default_language() === $lang ) {
			return;
		}
		$slugs = self::state()['slugs'];
		if ( ! isset( $slugs[''], $slugs[ $lang ] ) || '' === $slugs[''] || $slugs[ $lang ] === $slugs[''] ) {
			return;
		}
		$uri       = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared only.
		$path      = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query     = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$home_path = trim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
		$path      = trim( rawurldecode( $path ), '/' );
		if ( '' !== $home_path ) {
			if ( 0 !== strpos( $path . '/', $home_path . '/' ) ) {
				return;
			}
			$path = trim( substr( $path, strlen( $home_path ) ), '/' );
		}
		$old = $lang . '/' . self::archive_front() . $slugs[''];
		if ( $path !== $old && ! preg_match( '#^' . preg_quote( $old, '#' ) . '/page/(\d+)$#', $path, $page ) ) {
			return;
		}
		$target = get_post_type_archive_link( 'product' );
		if ( ! is_string( $target ) || '' === $target ) {
			return;
		}
		if ( ! empty( $page[1] ) && (int) $page[1] > 1 ) {
			$target = trailingslashit( $target ) . user_trailingslashit( 'page/' . (int) $page[1], 'paged' );
		}
		// Never to the requested path itself (a loop).
		if ( trim( rawurldecode( (string) wp_parse_url( $target, PHP_URL_PATH ) ), '/' ) === trim( rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) ), '/' ) ) {
			return;
		}
		if ( '' !== $query ) {
			$target .= '?' . $query;
		}
		if ( wp_safe_redirect( $target, 301, 'DeVorbaWP' ) ) {
			exit;
		}
	}

	/**
	 * Whether the rows of the WooCommerce pages were loaded in this request.
	 *
	 * @var bool
	 */
	private static $primed = false;

	/**
	 * page_link (first): the first link to a WooCommerce page (or a translation of one) loads the
	 * language rows of all of them, which the next links read.
	 *
	 * @param mixed $link
	 * @param mixed $post_id
	 * @return mixed
	 */
	public static function prime_rows( $link, $post_id = 0 ) {
		if ( self::$primed || ! Module::active() || ! devorba_is_translatable_post_type( 'page' ) ) {
			return $link;
		}
		$state = self::state();
		$ids   = array();
		foreach ( $state['ids'] as $page => $members ) {
			$ids[] = (int) $page;
			$ids   = array_merge( $ids, array_values( array_map( 'intval', $members ) ) );
		}
		if ( in_array( (int) ( $post_id instanceof \WP_Post ? $post_id->ID : $post_id ), $ids, true ) ) {
			self::$primed = true;
			Translations::prime_rows( 'post_page', $ids );
		}
		return $link;
	}

	public static function begin_register(): void {
		self::$registering = true;
	}

	public static function end_register(): void {
		self::$registering = false;
	}

	/**
	 * woocommerce_get_{page}_page_id.
	 *
	 * @param mixed $value Stored page id.
	 * @return mixed
	 */
	public static function filter_page_id( $value ) {
		$id = (int) $value;
		return $id > 0 ? self::page_id( $id ) : $value;
	}

	/**
	 * The published translation of page $id in the current language, or $id. Not in the admin
	 * screens (the stored pages are edited there), nor with "all languages".
	 */
	public static function page_id( int $id ): int {
		if ( $id <= 0 || self::$registering || ( null === self::$forced && is_admin() && ! wp_doing_ajax() ) || ! Module::active() ) {
			return $id;
		}
		$lang = null === self::$forced ? Context::current() : self::$forced;
		if ( Context::ALL === $lang ) {
			return $id;
		}
		$state = self::state();
		if ( isset( $state['ids'][ $id ] ) ) {
			return isset( $state['ids'][ $id ][ $lang ] ) ? (int) $state['ids'][ $id ][ $lang ] : $id;
		}
		$key = $id . '|' . $lang;
		if ( ! isset( self::$other[ $key ] ) ) {
			$translated          = devorba_is_translatable_post_type( 'page' ) ? Translations::translation( 'post_page', $id, $lang ) : null;
			self::$other[ $key ] = null !== $translated && 'publish' === get_post_status( $translated ) ? (int) $translated : $id;
		}
		return self::$other[ $key ];
	}

	/**
	 * Run $callback with the WooCommerce pages mapped to $lang, in the admin too (links built for
	 * an order in its language, e.g. an email sent from the order screen).
	 *
	 * @return mixed What $callback returns.
	 */
	public static function in_language( string $lang, callable $callback ) {
		$previous     = self::$forced;
		self::$forced = $lang;
		try {
			return $callback();
		} finally {
			self::$forced = $previous;
		}
	}

	/**
	 * devorba/slug_map: the translated Shop page path of each prefixed language, keyed by the
	 * stored Shop page path (the product archive slug).
	 *
	 * @param mixed $map      [ lang => [ original => translated ] ].
	 * @param mixed $prefixed Prefixed languages.
	 * @return mixed
	 */
	public static function slug_map( $map, $prefixed = array() ) {
		if ( ! is_array( $map ) || ! Module::active() ) {
			return $map;
		}
		$slugs = self::state()['slugs'];
		if ( ! isset( $slugs[''] ) || '' === $slugs[''] ) {
			return $map;
		}
		$front = self::archive_front();
		foreach ( $slugs as $lang => $path ) {
			$lang = (string) $lang;
			if ( '' === $lang || $path === $slugs[''] || ! in_array( $lang, (array) $prefixed, true ) ) {
				continue;
			}
			$map[ $lang ][ $front . $slugs[''] ] = $front . $path;
		}
		return $map;
	}

	/**
	 * Permalink front ("blog/") of the product archive rule, or ''.
	 */
	private static function archive_front(): string {
		global $wp_rewrite;
		$type = get_post_type_object( 'product' );
		if ( ! $type || ! is_array( $type->rewrite ) || empty( $type->rewrite['with_front'] ) || ! $wp_rewrite instanceof \WP_Rewrite ) {
			return '';
		}
		$front = trim( (string) $wp_rewrite->front, '/' );
		return '' === $front ? '' : $front . '/';
	}

	/**
	 * save_post_page: a WooCommerce page or one of its translations saved (path, status).
	 *
	 * @param mixed $post_id
	 */
	public static function on_saved( $post_id ): void {
		if ( self::relevant( (int) $post_id ) ) {
			self::refresh();
		}
	}

	/**
	 * deleted_post: a deleted page may be one of the translations.
	 *
	 * @param mixed $post_id
	 * @param mixed $post
	 */
	public static function on_deleted( $post_id, $post = null ): void {
		$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
		if ( 'page' === $type && self::relevant( (int) $post_id ) ) {
			self::refresh();
		}
	}

	/**
	 * devorba/translations/changed: a page joined or left the group of a WooCommerce page.
	 *
	 * @param mixed $type
	 * @param mixed $id
	 */
	public static function on_translation_changed( $type, $id = 0 ): void {
		if ( 'post_page' === $type && self::relevant( (int) $id ) ) {
			self::refresh();
		}
	}

	/**
	 * Whether a page write can change the map: the page is a WooCommerce page, one of their
	 * translations, or in the group of one. Other pages (most saves, a bulk import) cost no rebuild.
	 */
	private static function relevant( int $id ): bool {
		if ( $id <= 0 || ! Module::active() ) {
			return false;
		}
		$state = self::state();
		if ( isset( $state['ids'][ $id ] ) || in_array( $id, $state['ancestors'], true ) ) {
			return true;
		}
		foreach ( $state['ids'] as $members ) {
			if ( in_array( $id, array_map( 'intval', $members ), true ) ) {
				return true;
			}
		}
		$row = devorba_is_translatable_post_type( 'page' ) ? Translations::row( 'post_page', $id ) : null;
		return null !== $row && in_array( (int) $row['group_id'], $state['groups'], true );
	}

	/**
	 * Rebuild the stored map now (a write happened); new Shop paths regenerate the rules.
	 */
	public static function refresh(): void {
		self::$other = array();
		if ( ! Module::active() ) {
			self::$memo = null;
			return;
		}
		self::rebuild( true );
	}

	/**
	 * Forget the request memo (tests: a new request).
	 */
	public static function flush_memo(): void {
		self::$memo   = null;
		self::$other  = array();
		self::$primed = false;
	}

	/**
	 * The map for the request: the stored one when it matches the page options and the
	 * languages, rebuilt otherwise.
	 */
	private static function state(): array {
		Settings::get();
		$gen = Settings::generation();
		if ( null !== self::$memo && self::$memo['gen'] === $gen ) {
			return self::$memo['state'];
		}
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) || ! isset( $stored['key'], $stored['ids'], $stored['slugs'], $stored['groups'], $stored['ancestors'] ) || self::key() !== $stored['key'] ) {
			// A view (or a read before any write hook): build the map, never regenerate the rules here.
			return self::rebuild( false );
		}
		self::$memo = array(
			'gen'   => $gen,
			'state' => $stored,
		);
		return $stored;
	}

	/**
	 * Stored page ids: name => id (0 when not set).
	 *
	 * @return int[]
	 */
	private static function stored_ids(): array {
		$names = array();
		foreach ( self::KEYS as $key ) {
			$names[] = 'woocommerce_' . $key . '_page_id';
		}
		// The page options are not autoloaded: one query for all of them, not one each. WooCommerce
		// primes them (with its coming soon page) later in the request, too late for the first
		// page id; primed here with that one too, its own priming finds them all.
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( array_merge( $names, array( 'woocommerce_coming_soon_page_id' ) ) );
		}
		$out = array();
		foreach ( self::KEYS as $key ) {
			$out[ $key ] = max( 0, (int) get_option( 'woocommerce_' . $key . '_page_id' ) );
		}
		return $out;
	}

	/**
	 * What the stored map depends on besides the pages themselves.
	 */
	private static function key(): string {
		$settings = Settings::get();
		return md5( (string) wp_json_encode( array( self::stored_ids(), array_values( (array) $settings['languages'] ), (string) $settings['default_language'], devorba_is_translatable_post_type( 'page' ) ) ) );
	}

	/**
	 * Build and store the map. When the Shop paths changed: the slug map is rebuilt, and the
	 * rules are regenerated now after a write ($write), or only dropped on a read (WordPress
	 * regenerates them lazily, after wp_loaded, once every post type is registered).
	 */
	private static function rebuild( bool $write ): array {
		$languages = (array) Settings::get()['languages'];
		$ids       = array();
		$slugs     = array();
		$pages     = array_values( array_unique( array_filter( self::stored_ids() ) ) );
		$groups    = array();
		$group_ids = array();
		foreach ( $pages as $page ) {
			$ids[ $page ]    = array();
			$row             = devorba_is_translatable_post_type( 'page' ) ? Translations::row( 'post_page', $page ) : null;
			$groups[ $page ] = $row ? Translations::group( (int) $row['group_id'] ) : array();
			if ( $row ) {
				$group_ids[] = (int) $row['group_id'];
			}
		}
		$members = array();
		foreach ( $groups as $group ) {
			foreach ( $group as $member ) {
				$members[] = (int) $member['id'];
			}
		}
		if ( $members ) {
			_prime_post_caches( $members, false, false );
		}
		foreach ( $groups as $page => $group ) {
			foreach ( $group as $lang => $member ) {
				if ( 'post_page' !== $member['type'] || (int) $member['id'] === $page || ! in_array( (string) $lang, $languages, true ) || 'publish' !== get_post_status( (int) $member['id'] ) ) {
					continue;
				}
				$ids[ $page ][ (string) $lang ] = (int) $member['id'];
			}
		}
		$shop      = (int) get_option( 'woocommerce_shop_page_id' );
		$ancestors = array();
		if ( $shop > 0 && get_post( $shop ) ) {
			$slugs[''] = urldecode( (string) get_page_uri( $shop ) );
			$ancestors = array_map( 'intval', get_post_ancestors( $shop ) );
			foreach ( isset( $ids[ $shop ] ) ? $ids[ $shop ] : array() as $lang => $id ) {
				$ancestors = array_merge( $ancestors, array_map( 'intval', get_post_ancestors( $id ) ) );
				$path = urldecode( (string) get_page_uri( $id ) );
				if ( '' !== $path ) {
					$slugs[ $lang ] = $path;
				}
			}
		}
		$state = array(
			'key'       => self::key(),
			'ids'       => $ids,
			'slugs'     => $slugs,
			'groups'    => array_values( array_unique( $group_ids ) ),
			'ancestors' => array_values( array_unique( $ancestors ) ),
		);
		$old = get_option( self::OPTION );
		if ( $old !== $state ) {
			update_option( self::OPTION, $state, true );
		}
		// Memoised before the flush below: the rules rebuild reads the slug map, which reads this.
		self::$memo = array(
			'gen'   => Settings::generation(),
			'state' => $state,
		);
		if ( ! is_array( $old ) || ! isset( $old['slugs'] ) || $old['slugs'] !== $slugs ) {
			Links::flush_slug_cache();
			// Inside a rules rebuild (the slug map filter asked for a cold map) the new paths are already in.
			if ( doing_filter( 'rewrite_rules_array' ) ) {
				return $state;
			}
			if ( $write ) {
				// A new default Shop path: the product archive of this request was registered with
				// the old one, so the rules rebuilt now keep it. WooCommerce regenerates them on its
				// next request when queued. Recent versions queue it on every Shop page save; 8.9
				// flushes only after a classic-editor save, never after a block editor or code save.
				$old_default = is_array( $old ) && isset( $old['slugs'][''] ) ? $old['slugs'][''] : null;
				if ( isset( $slugs[''] ) && $old_default !== $slugs[''] ) {
					update_option( 'woocommerce_queue_flush_rewrite_rules', 'yes' );
				}
				Router::flush();
			} else {
				delete_option( 'rewrite_rules' );
			}
		}
		return $state;
	}

	/**
	 * devorba/overview/todo: one item per language that misses a translation of a WooCommerce
	 * page, linking to the duplication of the first missing one.
	 *
	 * @param mixed $todo
	 * @return mixed
	 */
	public static function todo( $todo ) {
		if ( ! is_array( $todo ) || ! Module::active() || ! devorba_is_translatable_post_type( 'page' ) ) {
			return $todo;
		}
		$pages = array();
		foreach ( array_unique( array_filter( self::stored_ids() ) ) as $page ) {
			if ( 'publish' === get_post_status( $page ) ) {
				$pages[] = (int) $page;
			}
		}
		foreach ( Stats::languages() as $lang ) {
			$missing = array();
			foreach ( $pages as $page ) {
				if ( null === Translations::translation( 'post_page', $page, $lang ) ) {
					$missing[] = $page;
				}
			}
			if ( ! $missing ) {
				continue;
			}
			$todo[] = array(
				'code'  => 'woo_pages',
				/* translators: %s: language name. */
				'label' => sprintf( __( 'Translate the WooCommerce pages (Cart, Checkout…) into %s.', 'devorba' ), Admin::language_label( $lang ) ),
				'link'  => Admin::duplicate_url( $missing[0], $lang ),
				'lang'  => $lang,
				'count' => count( $missing ),
			);
		}
		return $todo;
	}
}
