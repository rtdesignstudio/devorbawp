<?php
/**
 * Language-aware links: home_url and permalink filters, URL translation.
 *
 * Elements without a row in the translations table are default-language.
 * Non-translatable elements follow the current language (through home_url).
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Links {

	/**
	 * Nesting depth of suspend() calls; home_url is left untouched while > 0.
	 *
	 * @var int
	 */
	private static $suspended = 0;

	/**
	 * Nesting depth of without_adjust() calls; links are not adjusted while > 0.
	 *
	 * @var int
	 */
	private static $exact = 0;

	public static function init(): void {
		add_filter( 'home_url', array( __CLASS__, 'filter_home_url' ), 10, 2 );
		add_filter( 'post_link', array( __CLASS__, 'filter_post_link' ), 10, 3 );
		add_filter( 'post_type_link', array( __CLASS__, 'filter_post_link' ), 10, 3 );
		add_filter( 'page_link', array( __CLASS__, 'filter_page_link' ), 10, 3 );
		add_filter( 'attachment_link', array( __CLASS__, 'filter_post_link' ), 10, 2 );
		add_filter( 'term_link', array( __CLASS__, 'filter_term_link' ), 10, 3 );
		foreach ( array( 'registered_post_type', 'unregistered_post_type', 'registered_taxonomy', 'unregistered_taxonomy' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush_slug_cache' ) );
		}
		foreach ( array( 'devorba/translations/changed', 'update_option_' . Settings::OPTION, 'add_option_' . Settings::OPTION, 'permalink_structure_changed', 'switch_blog' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush_resolved' ) );
		}
	}

	/**
	 * Depth of url_element() calls: the language switches made there are internal.
	 *
	 * @var int
	 */
	private static $resolving = 0;

	/**
	 * Whether a URL is being resolved to its element (url_element()): a language switch now is
	 * DeVorbaWP's own, undone before anything is shown (listeners of devorba/language_switched
	 * that reload per-language state, e.g. ACF field labels, can ignore it).
	 */
	public static function resolving(): bool {
		return self::$resolving > 0;
	}

	/**
	 * resolved_translation() results of this request: key => URL, or '' for null.
	 *
	 * @var array<string,string>
	 */
	private static $resolved = array();

	/**
	 * Forget the memoised resolved_translation() results (data or settings changed).
	 */
	public static function flush_resolved(): void {
		self::$resolved = array();
	}

	/**
	 * Stop filtering home_url until resume().
	 */
	public static function suspend(): void {
		self::$suspended++;
	}

	public static function resume(): void {
		self::$suspended = max( 0, self::$suspended - 1 );
	}

	/**
	 * Run $callback with post and term links not adjusted to the current language (see
	 * adjusts()): for code that asks for the URL of an element in its own language on purpose
	 * (switcher, hreflang, URL translation, import verification).
	 *
	 * @return mixed What $callback returns.
	 */
	public static function without_adjust( callable $callback ) {
		self::$exact++;
		try {
			return $callback();
		} finally {
			self::$exact--;
		}
	}

	/**
	 * Whether links of elements in another language are adjusted to their translation in the
	 * current language now: the `adjust_ids` setting (WPML's "Adjust IDs for multilingual
	 * functionality", auto_adjust_ids) is on, and the request is a front-end page or an AJAX
	 * request (WPML adjusts there too, wpml-url-filters.class.php get_translated_permalink()),
	 * outside without_adjust() and outside core sitemaps (which list every language, each
	 * element at its own URL). Never in the admin, REST, cron, WP-CLI or XML-RPC, unlike WPML:
	 * there, code that reacts to a save (SEO indexes, newsletters, IndexNow) must get the
	 * element's own URL, and a loaded field value may be written back.
	 */
	public static function adjusts(): bool {
		if ( self::$exact > 0 || empty( Settings::get()['adjust_ids'] ) ) {
			return false;
		}
		if ( ! self::is_front_or_ajax() ) {
			return false;
		}
		if ( isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof \WP_Query && '' !== (string) get_query_var( 'sitemap' ) ) {
			return false;
		}
		$lang = Context::current();
		return Context::ALL !== $lang;
	}

	/**
	 * A front-end page request (Front::is_front_request()) or an AJAX request made over HTTP;
	 * not the admin, the login screen, cron, XML-RPC, REST or WP-CLI (empty REQUEST_URI).
	 */
	private static function is_front_or_ajax(): bool {
		if ( wp_doing_cron() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ! isset( $_SERVER['REQUEST_URI'] ) || '' === (string) $_SERVER['REQUEST_URI'] ) {
			return false;
		}
		if ( ! wp_doing_ajax() && ( is_admin() || ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) ) ) {
			return false;
		}
		return ! self::is_rest_request();
	}

	/**
	 * Memo of Context::is_rest_request(): [ request key, result ].
	 *
	 * @var array|null
	 */
	private static $rest_memo = null;

	/**
	 * Context::is_rest_request(), remembered for the request (it runs for every adjusted link).
	 */
	private static function is_rest_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		$key = ( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '' ) . '|' . ( isset( $_GET['rest_route'] ) ? '1' : '0' ) . '|' . ( defined( 'REST_REQUEST' ) && REST_REQUEST ? '1' : '0' );
		if ( null === self::$rest_memo || self::$rest_memo[0] !== $key ) {
			self::$rest_memo = array( $key, Context::is_rest_request() );
		}
		return self::$rest_memo[1];
	}

	/**
	 * Whether language directories are used: directory URL mode with pretty permalinks.
	 */
	public static function directory_mode(): bool {
		return 'directory' === Settings::get()['url']['mode'] && '' !== (string) get_option( 'permalink_structure' );
	}

	/**
	 * Languages that carry a URL prefix.
	 */
	public static function prefixed_languages( array $settings ): array {
		$out = array();
		foreach ( $settings['languages'] as $code ) {
			if ( $code !== $settings['default_language'] || ! empty( $settings['url']['prefix_default'] ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * Memo of slug_map(): [ 'key' => settings generation + permalink front, 'map' => array ].
	 *
	 * @var array|null
	 */
	private static $slug_cache = null;

	/**
	 * Forget the memoised slug map (post types or taxonomies changed).
	 */
	public static function flush_slug_cache(): void {
		self::$slug_cache = null;
		self::$resolved   = array();
	}

	/**
	 * Translated rewrite slugs of the prefixed languages for the current settings:
	 * [ lang => [ original => translated ] ]. Keys include the permalink front when the
	 * post type / taxonomy uses it. Memoised until the settings, the permalink front or
	 * the registered post types / taxonomies change.
	 */
	public static function slug_map(): array {
		global $wp_rewrite;
		$settings = Settings::get();
		$key      = Settings::generation() . '|' . ( $wp_rewrite instanceof \WP_Rewrite ? (string) $wp_rewrite->front : '' );
		if ( null !== self::$slug_cache && self::$slug_cache['key'] === $key ) {
			return self::$slug_cache['map'];
		}
		$map              = self::build_slug_map( $settings );
		self::$slug_cache = array(
			'key' => $key,
			'map' => $map,
		);
		return $map;
	}

	private static function build_slug_map( array $settings ): array {
		$prefixed = self::prefixed_languages( $settings );
		$out      = array();
		$sources  = array(
			'post_type' => 'get_post_type_object',
			'taxonomy'  => 'get_taxonomy',
		);
		foreach ( $sources as $kind => $getter ) {
			$configured = isset( $settings['slugs'][ $kind ] ) ? (array) $settings['slugs'][ $kind ] : array();
			foreach ( $configured as $name => $by_lang ) {
				$object = call_user_func( $getter, (string) $name );
				if ( ! $object || ! is_array( $object->rewrite ) || empty( $object->rewrite['slug'] ) ) {
					continue;
				}
				$front    = self::rewrite_front( $object->rewrite );
				$original = trim( $front . trim( (string) $object->rewrite['slug'], '/' ), '/' );
				foreach ( (array) $by_lang as $lang => $slug ) {
					if ( in_array( $lang, $prefixed, true ) && '' !== (string) $slug ) {
						$out[ $lang ][ $original ] = trim( $front . (string) $slug, '/' );
					}
				}
			}
		}
		/**
		 * Extra translated leading slugs of the prefixed languages, routed and linked like the
		 * translated rewrite slugs: e.g. the path of a page used as a post type archive (the
		 * WooCommerce Shop page) mapped to its translation's path. The result is memoised with the
		 * rest of the map: a filter whose answer changes calls Links::flush_slug_cache() and
		 * Router::flush().
		 *
		 * @param array    $out      [ lang => [ original => translated ] ].
		 * @param string[] $prefixed Prefixed languages.
		 */
		$filtered = apply_filters( 'devorba/slug_map', $out, $prefixed );
		return is_array( $filtered ) ? $filtered : $out;
	}

	/**
	 * Permalink front ("blog/") used by a rewrite definition, or ''.
	 */
	private static function rewrite_front( array $rewrite ): string {
		global $wp_rewrite;
		if ( empty( $rewrite['with_front'] ) || ! $wp_rewrite instanceof \WP_Rewrite ) {
			return '';
		}
		$front = trim( (string) $wp_rewrite->front, '/' );
		return '' === $front ? '' : $front . '/';
	}

	/**
	 * Language of a post or term for linking: its stored language, the default when
	 * untagged, null when the element is not translatable (or not a post/term).
	 *
	 * @param mixed $element WP_Post or WP_Term.
	 */
	public static function element_language( $element ): ?string {
		if ( $element instanceof \WP_Post ) {
			if ( ! devorba_is_translatable_post_type( $element->post_type ) ) {
				return null;
			}
			$lang = devorba_get_element_language( (int) $element->ID, 'post_' . $element->post_type );
		} elseif ( $element instanceof \WP_Term ) {
			if ( ! devorba_is_translatable_taxonomy( $element->taxonomy ) ) {
				return null;
			}
			$lang = devorba_get_element_language( (int) $element->term_taxonomy_id, 'tax_' . $element->taxonomy );
		} else {
			return null;
		}
		return null === $lang ? devorba_default_language() : $lang;
	}

	/**
	 * Split a URL under the home URL into [ before, path relative to home, query+fragment ].
	 * Null for relative URLs, other hosts and paths outside the home path.
	 */
	private static function split( string $url ): ?array {
		if ( ! preg_match( '#^((?:[a-z][a-z0-9+.\-]*:)?//[^/?\#]*)([^?\#]*)(.*)$#is', $url, $m ) ) {
			return null;
		}
		$home      = (string) get_option( 'home' );
		$home_host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$host      = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( $host !== $home_host ) {
			return null;
		}
		$home_path = rtrim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' );
		$path      = $m[2];
		if ( '' !== $home_path ) {
			if ( $path === $home_path ) {
				$path = '';
			} elseif ( 0 === strpos( $path, $home_path . '/' ) ) {
				$path = substr( $path, strlen( $home_path ) );
			} else {
				return null;
			}
		}
		return array( $m[1] . $home_path, $path, $m[3] );
	}

	/**
	 * Language a URL of this site is addressed in, read from its path alone (language prefix,
	 * else the default language); null for other URLs or outside directory mode. No query.
	 */
	public static function url_language( string $url ): ?string {
		if ( ! self::directory_mode() ) {
			return null;
		}
		$parts = self::split( $url );
		if ( null === $parts ) {
			return null;
		}
		$settings = Settings::get();
		return Router::detect_from_path( $parts[1], $settings['languages'], $settings['default_language'], ! empty( $settings['url']['prefix_default'] ) );
	}

	/**
	 * Rewrite a URL for $lang (prefix and translated slugs); other URLs are returned unchanged.
	 */
	public static function localize( string $url, string $lang ): string {
		$parts = self::split( $url );
		if ( null === $parts ) {
			return $url;
		}
		$settings = Settings::get();
		$path     = Router::localize_path( $parts[1], $lang, $settings['languages'], self::prefixed_languages( $settings ), self::slug_map() );
		return $parts[0] . $path . $parts[2];
	}

	/**
	 * Home URL of a language, with a trailing slash.
	 */
	public static function home( string $lang ): string {
		$home = rtrim( (string) get_option( 'home' ), '/' ) . '/';
		if ( ! self::directory_mode() || ! in_array( $lang, Settings::get()['languages'], true ) ) {
			return $home;
		}
		return self::localize( $home, $lang );
	}

	/**
	 * Translate a URL into $lang. Post and term URLs give the translation's URL, or the
	 * language home when the translation is missing; other URLs only change their prefix.
	 */
	public static function translate_url( string $url, string $lang ): string {
		$settings = Settings::get();
		if ( ! self::directory_mode() || ! in_array( $lang, $settings['languages'], true ) ) {
			return $url;
		}
		$parts = self::split( $url );
		if ( null === $parts ) {
			return $url;
		}
		$element = self::url_element( $parts, $settings );
		if ( null === $element || null === self::element_language( $element ) ) {
			return self::localize( $url, $lang );
		}
		$translated = self::element_translation( $element, $lang );
		return null === $translated ? self::home( $lang ) : $translated;
	}

	/**
	 * Permalink of the translation in $lang of the post or term a URL on this site points at, with the
	 * URL's query string and fragment. Null when the URL is not one of this site's posts or terms, or
	 * when that element has no translation in $lang (no fallback, unlike translate_url()). With
	 * $published, a post translation counts only when it is published.
	 *
	 * Only the element part of the path is mapped: what follows the element's own permalink path
	 * (page/2/, feed/, comment-page-2/, a post's page number) is kept after the translation's. A
	 * URL whose path does not start with its element's permalink path gives null, or with
	 * $exact_path false the translation's own URL (link conversion). Results are
	 * memoised for the request (until posts, terms, translations or settings change).
	 */
	public static function resolved_translation( string $url, string $lang, bool $published = false, bool $exact_path = true ): ?string {
		$settings = Settings::get();
		if ( ! self::directory_mode() || ! in_array( $lang, $settings['languages'], true ) ) {
			return null;
		}
		$key = $lang . '|' . ( $published ? 1 : 0 ) . ( $exact_path ? 1 : 0 ) . '|' . wp_cache_get_last_changed( 'posts' ) . '|' . wp_cache_get_last_changed( 'terms' ) . '|' . $url;
		if ( ! isset( self::$resolved[ $key ] ) ) {
			if ( count( self::$resolved ) >= 1000 ) {
				self::$resolved = array();
			}
			$found                  = self::resolve_translation( $url, $lang, $published, $exact_path, $settings );
			self::$resolved[ $key ] = null === $found ? '' : $found;
		}
		return '' === self::$resolved[ $key ] ? null : self::$resolved[ $key ];
	}

	/**
	 * resolved_translation(), not memoised.
	 */
	private static function resolve_translation( string $url, string $lang, bool $published, bool $exact_path, array $settings ): ?string {
		$parts = self::split( $url );
		if ( null === $parts ) {
			return null;
		}
		$element = self::url_element( $parts, $settings );
		// Media URLs stay as they are: an attachment is not a page to link to.
		if ( null === $element || ( $element instanceof \WP_Post && 'attachment' === $element->post_type ) || null === self::element_language( $element ) ) {
			return null;
		}
		if ( $published && $element instanceof \WP_Post && ! self::published_translation( $element, $lang ) ) {
			return null;
		}
		$own = self::split( (string) self::element_translation( $element, (string) self::element_language( $element ) ) );
		if ( null === $own ) {
			return null;
		}
		// Compared decoded and case-insensitively (%C8%9B and ț, as WordPress matches slugs).
		$path = untrailingslashit( rawurldecode( $parts[1] ) );
		$base = untrailingslashit( rawurldecode( $own[1] ) );
		if ( 0 === strcasecmp( $path, $base ) ) {
			$suffix = '';
		} elseif ( 0 === stripos( $path, $base . '/' ) ) {
			// page/2/, feed/, comment-page-2/... with the URL's own trailing slash.
			$suffix = substr( rawurldecode( $parts[1] ), strlen( $base ) );
		} elseif ( ! $exact_path ) {
			// Another path to the element (a child term's short path, a ro element under /en/):
			// the translation's own URL.
			$suffix = '';
		} else {
			return null;
		}
		$translated = self::element_translation( $element, $lang );
		if ( null === $translated ) {
			return null;
		}
		if ( '' !== $suffix ) {
			if ( false !== strpos( $translated, '?' ) ) {
				// A plain permalink (?p=): a path suffix cannot follow it.
				return null;
			}
			$translated = untrailingslashit( $translated ) . $suffix;
		}
		return $translated . $parts[2];
	}

	/**
	 * Where a URL under the prefix of $lang (a non-default language) that found nothing should go
	 * (Untranslated): its path, without the prefix and with the slugs of $lang mapped back, is
	 * resolved in the default language (a page path, a post or CPT single, a term archive). When
	 * that is a published, translatable post or a term, the result is the permalink of its
	 * published translation in $lang, else its own default-language permalink, with the URL's
	 * query string. Null when nothing published is found there, or the URL is not under $lang.
	 */
	public static function untranslated_target( string $url, string $lang ): ?string {
		$settings = Settings::get();
		$default  = (string) $settings['default_language'];
		if ( ! self::directory_mode() || $lang === $default || ! in_array( $lang, $settings['languages'], true ) ) {
			return null;
		}
		$parts = self::split( $url );
		if ( null === $parts ) {
			return null;
		}
		list( $source, $neutral ) = Router::neutral_path( $parts[1], $settings['languages'], self::slug_map() );
		if ( $source !== $lang || '' === trim( $neutral, '/' ) ) {
			return null;
		}
		$in_default = self::split( self::localize( $parts[0] . $parts[1], $default ) );
		if ( null === $in_default ) {
			return null;
		}
		$element = self::url_element( array( $in_default[0], $in_default[1], '' ), $settings );
		if ( null === $element && devorba_is_translatable_post_type( 'page' ) ) {
			// url_to_postid() gives 0 for the posts page (page_for_posts): look the page path up.
			$id      = Slugs::find_by_path( trim( $neutral, '/' ), array( 'page' ), $default );
			$element = null === $id ? null : get_post( $id );
		}
		if ( $element instanceof \WP_Post && ( 'attachment' === $element->post_type || 'publish' !== $element->post_status ) ) {
			return null;
		}
		if ( null === $element || self::element_language( $element ) !== $default ) {
			return null;
		}
		$target = self::published_translation( $element, $lang ) ? self::element_translation( $element, $lang ) : null;
		if ( null === $target ) {
			$target = self::element_translation( $element, $default );
		}
		return null === $target ? null : $target . $parts[2];
	}

	/**
	 * Whether a post or term has a translation in $lang (a published one, for posts).
	 *
	 * @param \WP_Post|\WP_Term $element
	 */
	private static function published_translation( $element, string $lang ): bool {
		if ( $element instanceof \WP_Post ) {
			$id = Translations::translation( 'post_' . $element->post_type, (int) $element->ID, $lang );
			return null !== $id && 'publish' === get_post_status( $id );
		}
		return null !== Translations::translation( 'tax_' . $element->taxonomy, (int) $element->term_taxonomy_id, $lang );
	}

	/**
	 * Permalink of the translation in $lang of a post given by ID, or null when the post is an
	 * attachment, is not translatable or has no translation in $lang.
	 */
	public static function post_translation( int $post_id, string $lang ): ?string {
		if ( ! self::directory_mode() || ! in_array( $lang, Settings::get()['languages'], true ) ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'attachment' === $post->post_type || null === self::element_language( $post ) ) {
			return null;
		}
		return self::element_translation( $post, $lang );
	}

	/**
	 * Post or term a split URL points at, or null.
	 *
	 * @param array $parts Result of split().
	 * @return \WP_Post|\WP_Term|null
	 */
	private static function url_element( array $parts, array $settings ) {
		list( $source, $neutral ) = Router::neutral_path( $parts[1], $settings['languages'], self::slug_map() );
		$source = null === $source ? $settings['default_language'] : $source;

		self::suspend();
		self::$resolving++;
		// Only when the URL is in another language than the current one.
		$switch = Context::current() !== $source;
		if ( $switch ) {
			Context::switch_to( $source );
		}
		try {
			// The element the URL names, never its translation (AdjustIds).
			$element = self::without_adjust(
				static function () use ( $neutral, $parts ) {
					$element = self::element_from_path( $neutral );
					if ( null === $element ) {
						$id      = url_to_postid( $parts[0] . $neutral . $parts[2] );
						$element = $id ? get_post( $id ) : null;
					}
					return $element;
				}
			);
		} finally {
			if ( $switch ) {
				Context::switch_to( null );
			}
			self::$resolving--;
			self::resume();
		}
		return $element;
	}

	/**
	 * Permalink of an element's translation in $lang, or null when it has none.
	 *
	 * @param \WP_Post|\WP_Term $element
	 */
	private static function element_translation( $element, string $lang ): ?string {
		if ( $element instanceof \WP_Post ) {
			$type = 'post_' . $element->post_type;
			$id   = (int) $element->ID;
		} else {
			$type = 'tax_' . $element->taxonomy;
			$id   = (int) $element->term_taxonomy_id;
		}
		if ( null === Translations::row( $type, $id ) ) {
			$target = devorba_default_language() === $lang ? $id : null;
		} else {
			$target = Translations::translation( $type, $id, $lang );
		}
		if ( null === $target ) {
			return null;
		}
		// The translation's own URL, in $lang: never adjusted to the current language.
		$link = self::without_adjust(
			static function () use ( $element, $target ) {
				if ( $element instanceof \WP_Post ) {
					return get_permalink( $target );
				}
				$term = get_term_by( 'term_taxonomy_id', $target, $element->taxonomy );
				return $term instanceof \WP_Term ? get_term_link( $term ) : null;
			}
		);
		return is_string( $link ) && '' !== $link ? $link : null;
	}

	/**
	 * Term addressed by an unprefixed path, matched against the rewrite rules.
	 */
	private static function element_from_path( string $path ): ?\WP_Term {
		global $wp_rewrite;
		$request = trim( $path, '/' );
		if ( '' === $request || ! $wp_rewrite instanceof \WP_Rewrite ) {
			return null;
		}
		$vars = null;
		foreach ( (array) $wp_rewrite->wp_rewrite_rules() as $match => $query ) {
			if ( preg_match( "#^$match#", $request, $matches ) || preg_match( "#^$match#", urldecode( $request ), $matches ) ) {
				$query = (string) preg_replace( '!^.+\?!', '', (string) $query );
				parse_str( \WP_MatchesMapRegex::apply( $query, $matches ), $vars );
				break;
			}
		}
		if ( ! is_array( $vars ) ) {
			return null;
		}
		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
			if ( empty( $taxonomy->query_var ) || empty( $vars[ $taxonomy->query_var ] ) || ! is_string( $vars[ $taxonomy->query_var ] ) ) {
				continue;
			}
			$slugs = explode( '/', trim( $vars[ $taxonomy->query_var ], '/' ) );
			$term  = get_term_by( 'slug', (string) end( $slugs ), $taxonomy->name );
			return $term instanceof \WP_Term ? $term : null;
		}
		return null;
	}

	/**
	 * Whether home_url should carry the current language: front end and REST only.
	 */
	private static function filters_home_url(): bool {
		return 0 === self::$suspended && ! is_admin() && self::directory_mode();
	}

	/**
	 * @param string $url
	 * @param string $path
	 * @return string
	 */
	public static function filter_home_url( $url, $path = '' ) {
		if ( ! is_string( $url ) || ! self::filters_home_url() ) {
			return $url;
		}
		$path = ltrim( (string) $path, '/' );
		if ( preg_match( '#^(wp-admin|wp-login\.php|wp-content)(/|\?|$)#', $path ) ) {
			return $url;
		}
		$settings = Settings::get();
		$first    = explode( '/', $path, 2 )[0];
		if ( '' !== $first && in_array( $first, $settings['languages'], true ) ) {
			return $url;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return $url;
		}
		$localized = self::localize( $url, $lang );
		// home_url() with no path in a prefixed language is that language's home, with its
		// trailing slash as WPML gives it: /en/ answers 200, /en would redirect.
		if ( '' === $path && $localized !== $url && false === strpbrk( $localized, '?#' ) ) {
			$localized = trailingslashit( $localized );
		}
		return $localized;
	}

	/**
	 * post_link, post_type_link, page_link and attachment_link.
	 *
	 * @param string           $link
	 * @param \WP_Post|int|mixed $post
	 * @return string
	 */
	public static function filter_post_link( $link, $post, $leavename = false ) {
		$post     = get_post( $post );
		$adjusted = self::adjusted_link( $post, (bool) $leavename );
		if ( null !== $adjusted ) {
			return $adjusted;
		}
		$home = self::front_page_home( $post );
		return null === $home ? self::localize_element_link( $link, $post ) : $home;
	}

	/**
	 * page_link: as filter_post_link(); a sample permalink (get_sample_permalink()) keeps its
	 * %pagename% placeholder when adjusted.
	 *
	 * @param string           $link
	 * @param \WP_Post|int|mixed $post
	 * @param mixed            $sample
	 * @return string
	 */
	public static function filter_page_link( $link, $post, $sample = false ) {
		$post     = get_post( $post );
		$adjusted = self::adjusted_link( $post, (bool) $sample, (bool) $sample );
		if ( null !== $adjusted ) {
			return $adjusted;
		}
		$home = self::front_page_home( $post );
		return null === $home ? self::localize_element_link( $link, $post ) : $home;
	}

	/**
	 * The language home when $post is the static front page or its published translation in
	 * another language (as WordPress links the front page itself), null otherwise. Without this,
	 * outside the translation's own language (sitemaps, WP-CLI, the switcher on other pages) the
	 * en translation of the front page would link to /en/{slug}/, which redirects to /en/.
	 *
	 * @param mixed $post
	 */
	private static function front_page_home( $post ): ?string {
		if ( ! $post instanceof \WP_Post || 'page' !== $post->post_type || 'publish' !== $post->post_status || ! self::directory_mode() || 'page' !== get_option( 'show_on_front' ) ) {
			return null;
		}
		$front = (int) get_option( 'page_on_front' );
		if ( $front <= 0 ) {
			return null;
		}
		$lang = self::element_language( $post );
		if ( null === $lang ) {
			return null;
		}
		if ( (int) $post->ID !== $front && Translations::translation( 'post_page', $front, $lang ) !== (int) $post->ID ) {
			return null;
		}
		return self::home( $lang );
	}

	/**
	 * @param string   $link
	 * @param \WP_Term $term
	 * @param string   $taxonomy
	 * @return string
	 */
	public static function filter_term_link( $link, $term, $taxonomy = '' ) {
		$adjusted = $term instanceof \WP_Term ? self::adjusted_link( $term ) : null;
		return null === $adjusted ? self::localize_element_link( $link, $term ) : $adjusted;
	}

	/**
	 * When adjusts(): the URL of the translation in the current language of a post or term in
	 * another language, as WPML gives it with auto_adjust_ids: a theme or plugin that links
	 * get_permalink( <ID stored in one language> ) then links the page being read in. Null
	 * (the element's own URL) when the element is in the current language, is not translatable,
	 * has no translation in it, or the translation is not published (posts: not publicly
	 * viewable nor readable by the current user).
	 *
	 * @param mixed $element   WP_Post or WP_Term.
	 * @param bool  $leavename Keep the post name placeholder (sample permalinks).
	 * @param bool  $sample    A page sample permalink.
	 */
	private static function adjusted_link( $element, bool $leavename = false, bool $sample = false ): ?string {
		if ( ! ( $element instanceof \WP_Post || $element instanceof \WP_Term ) || ! self::adjusts() ) {
			return null;
		}
		$own = self::element_language( $element );
		$lang = Context::current();
		if ( null === $own || $own === $lang ) {
			return null;
		}
		if ( $element instanceof \WP_Post ) {
			if ( 'attachment' === $element->post_type ) {
				return null;
			}
			$type = 'post_' . $element->post_type;
			$id   = (int) $element->ID;
		} else {
			$type = 'tax_' . $element->taxonomy;
			$id   = (int) $element->term_taxonomy_id;
		}
		$target = null === Translations::row( $type, $id ) ? null : Translations::translation( $type, $id, $lang );
		if ( null === $target || $target === $id ) {
			return null;
		}
		if ( $element instanceof \WP_Post ) {
			$translation = get_post( $target );
			if ( ! $translation instanceof \WP_Post || ! ( is_post_publicly_viewable( $translation ) || current_user_can( 'read_post', $target ) ) ) {
				return null;
			}
		} else {
			$translation = get_term_by( 'term_taxonomy_id', $target, $element->taxonomy );
			if ( ! $translation instanceof \WP_Term ) {
				return null;
			}
		}
		$link = self::without_adjust(
			static function () use ( $translation, $leavename, $sample ) {
				if ( $translation instanceof \WP_Term ) {
					return get_term_link( $translation );
				}
				return 'page' === $translation->post_type ? get_page_link( $translation, $leavename, $sample ) : get_permalink( $translation, $leavename );
			}
		);
		return is_string( $link ) && '' !== $link ? $link : null;
	}

	/**
	 * @param mixed $link
	 * @param mixed $element
	 * @return mixed
	 */
	private static function localize_element_link( $link, $element ) {
		if ( ! is_string( $link ) || ! self::directory_mode() ) {
			return $link;
		}
		$lang = self::element_language( $element );
		return null === $lang ? $link : self::localize( $link, $lang );
	}
}
