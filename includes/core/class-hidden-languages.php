<?php
/**
 * Hidden languages (as WPML's hidden_languages): active languages that visitors and search engines
 * never see. A visitor asking for one is sent (302) to the default-language counterpart, or to the
 * default-language home; the language is left out of the switcher (for visitors), of hreflang and
 * of the core sitemaps (for everyone), and its pages carry noindex. Logged-in users who can edit
 * posts see it normally, with a label saying it is hidden.
 *
 * The noindex is sent three ways, because SEO plugins replace core's robots meta (AIOSEO even
 * removes every wp_robots callback): the wp_robots filter, an X-Robots-Tag HTTP header (through
 * wp_headers, which no SEO plugin owns), and the robots filters of AIOSEO, Yoast and Rank Math.
 *
 * Nothing is registered while no language is hidden.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class HiddenLanguages {

	/**
	 * Id of the admin bar node.
	 */
	const NODE = 'devorba-hidden-language';

	/**
	 * The robots directives of a hidden-language page (as the wp_robots filter sets them).
	 */
	const ROBOTS = 'noindex, nofollow';

	/**
	 * Register the hooks, only when at least one language is hidden. Idempotent (WordPress does not
	 * add an identical callback twice).
	 */
	public static function init(): void {
		if ( array() === self::codes() ) {
			return;
		}
		add_action( 'template_redirect', array( __CLASS__, 'redirect' ), 0 );
		add_filter( 'devorba/switcher_items', array( __CLASS__, 'filter_switcher_items' ), 10, 2 );
		add_filter( 'devorba/hreflang_links', array( __CLASS__, 'filter_hreflang' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'exclude_from_sitemap' ), 20 );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( __CLASS__, 'exclude_from_sitemap' ), 20 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
		add_filter( 'wp_headers', array( __CLASS__, 'headers' ) );
		// Hooks that only exist when the SEO plugin is active: registering them costs nothing otherwise.
		add_filter( 'aioseo_robots_meta', array( __CLASS__, 'aioseo_robots' ) );
		add_filter( 'wpseo_robots', array( __CLASS__, 'yoast_robots' ) );
		add_filter( 'rank_math/frontend/robots', array( __CLASS__, 'rank_math_robots' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'wp_footer', array( __CLASS__, 'badge' ) );
	}

	/**
	 * Codes of the hidden languages (active, never the default one, in settings order).
	 *
	 * @return string[]
	 */
	public static function codes(): array {
		return (array) Settings::get()['hidden_languages'];
	}

	public static function is_hidden( string $code ): bool {
		return in_array( $code, self::codes(), true );
	}

	/**
	 * Whether the current user sees the hidden languages: logged-in users who can edit posts.
	 */
	public static function viewer_sees_hidden(): bool {
		$sees = is_user_logged_in() && current_user_can( 'edit_posts' );
		/**
		 * Whether the current user sees the hidden languages on the front end.
		 *
		 * @param bool $sees Default: logged in and able to edit posts.
		 */
		return (bool) apply_filters( 'devorba/see_hidden_languages', $sees );
	}

	/**
	 * Whether the current front-end request is in a hidden language.
	 */
	private static function current_is_hidden(): bool {
		return Front::is_front_request() && self::is_hidden( Context::current() );
	}

	/**
	 * Whether the current request must be sent to the default language.
	 */
	public static function should_redirect(): bool {
		return self::current_is_hidden() && ! self::viewer_sees_hidden();
	}

	/**
	 * Where a visitor of a hidden-language URL is sent: the default-language translation of the
	 * queried object, else the default-language archive, else the default-language home.
	 */
	public static function redirect_target(): string {
		$default = devorba_default_language();
		$urls    = Front::element_urls( get_queried_object() );
		if ( isset( $urls[ $default ] ) ) {
			return (string) $urls[ $default ];
		}
		$urls = Front::archive_urls();
		if ( isset( $urls[ $default ] ) ) {
			return (string) $urls[ $default ];
		}
		return devorba_home_url( $default );
	}

	/**
	 * template_redirect (priority 0): send visitors away from a hidden language.
	 */
	public static function redirect(): void {
		if ( self::should_redirect() ) {
			self::send( self::redirect_target() );
		}
	}

	private static function send( string $url ): void {
		nocache_headers();
		wp_safe_redirect( $url, 302 );
		exit;
	}

	/**
	 * devorba/switcher_items: no hidden language for visitors.
	 *
	 * @param mixed $items
	 * @param mixed $args
	 * @return mixed
	 */
	public static function filter_switcher_items( $items, $args = array() ) {
		if ( ! is_array( $items ) || self::viewer_sees_hidden() ) {
			return $items;
		}
		$out = array();
		foreach ( $items as $item ) {
			if ( ! ( is_array( $item ) && isset( $item['code'] ) && self::is_hidden( (string) $item['code'] ) ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * devorba/hreflang_links: hidden languages are never announced, whoever looks.
	 *
	 * @param mixed $urls
	 * @return mixed
	 */
	public static function filter_hreflang( $urls ) {
		if ( ! is_array( $urls ) ) {
			return $urls;
		}
		foreach ( self::codes() as $code ) {
			unset( $urls[ $code ] );
		}
		return $urls;
	}

	/**
	 * Core sitemaps (after Query::all_languages()): every language but the hidden ones.
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public static function exclude_from_sitemap( $args ) {
		if ( is_array( $args ) && array() !== self::codes() ) {
			$args[ Query::EXCLUDE_ARG ] = self::codes();
		}
		return $args;
	}

	/**
	 * wp_robots: noindex, nofollow on a hidden-language page (seen only by editors).
	 */
	public static function robots( array $robots ): array {
		if ( self::current_is_hidden() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	/**
	 * wp_headers (WP::send_headers(), before any output): X-Robots-Tag on a hidden-language
	 * request, whatever an SEO plugin does to the robots meta.
	 *
	 * @param mixed $headers
	 * @return mixed
	 */
	public static function headers( $headers ) {
		if ( is_array( $headers ) && self::current_is_hidden() ) {
			$headers['X-Robots-Tag'] = self::ROBOTS;
		}
		return $headers;
	}

	/**
	 * aioseo_robots_meta: AIOSEO's directives, keyed by name (an empty value is left out).
	 *
	 * @param mixed $attributes
	 * @return mixed
	 */
	public static function aioseo_robots( $attributes ) {
		if ( is_array( $attributes ) && self::current_is_hidden() ) {
			unset( $attributes['index'], $attributes['follow'] );
			$attributes['noindex']  = 'noindex';
			$attributes['nofollow'] = 'nofollow';
		}
		return $attributes;
	}

	/**
	 * wpseo_robots: Yoast's robots meta content, as one string.
	 *
	 * @param mixed $robots
	 * @return mixed
	 */
	public static function yoast_robots( $robots ) {
		return self::current_is_hidden() ? self::ROBOTS : $robots;
	}

	/**
	 * rank_math/frontend/robots: Rank Math's directives (index => index|noindex, follow => follow|nofollow).
	 *
	 * @param mixed $robots
	 * @return mixed
	 */
	public static function rank_math_robots( $robots ) {
		if ( is_array( $robots ) && self::current_is_hidden() ) {
			$robots['index']  = 'noindex';
			$robots['follow'] = 'nofollow';
		}
		return $robots;
	}

	/**
	 * The label shown to editors on a hidden-language page.
	 */
	private static function label(): string {
		$default = devorba_default_language();
		/* translators: %s: name of the default language. */
		return sprintf( __( 'Hidden language: visitors are sent to %s', 'devorba' ), devorba_language_name_in( $default, Context::current() ) );
	}

	/**
	 * admin_bar_menu: a node on a hidden-language page.
	 *
	 * @param mixed $bar WP_Admin_Bar.
	 */
	public static function admin_bar( $bar ): void {
		if ( is_admin() || ! $bar instanceof \WP_Admin_Bar || ! self::current_is_hidden() || ! self::viewer_sees_hidden() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => self::NODE,
				'title' => esc_html( self::label() ),
			)
		);
	}

	/**
	 * wp_footer: the same label, discreet, when there is no admin bar.
	 */
	public static function badge(): void {
		if ( is_admin_bar_showing() || ! self::current_is_hidden() || ! self::viewer_sees_hidden() ) {
			return;
		}
		echo '<div class="devorba-hidden-badge" role="status" style="position:fixed;bottom:8px;left:8px;z-index:99999;padding:4px 8px;font:12px/1.4 sans-serif;color:#fff;background:rgba(0,0,0,.7);border-radius:3px;">' . esc_html( self::label() ) . '</div>';
	}
}
