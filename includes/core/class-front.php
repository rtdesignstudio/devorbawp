<?php
/**
 * Front-end language behaviour: per-language front page and posts page, locale
 * (html lang and translation files) and hreflang alternates.
 *
 * Everything here applies to the front end only; the stored options, the admin
 * locale and WP-CLI are left alone.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

use DeVorba\Installer;

defined( 'ABSPATH' ) || exit;

class Front {

	public static function init(): void {
		add_filter( 'option_page_on_front', array( __CLASS__, 'filter_page_option' ) );
		add_filter( 'option_page_for_posts', array( __CLASS__, 'filter_page_option' ) );
		add_filter( 'locale', array( __CLASS__, 'filter_locale' ) );
		add_action( 'wp_head', array( __CLASS__, 'print_hreflang' ), 1 );
	}

	/**
	 * Whether this is a real front-end page request: not admin, AJAX, REST, cron, XML-RPC or
	 * the login screen (those keep the site locale), and an HTTP request at all (WP-CLI has an
	 * empty REQUEST_URI, so it is never a front-end request).
	 */
	public static function is_front_request(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || Context::is_rest_request() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
			return false;
		}
		return isset( $_SERVER['REQUEST_URI'] ) && '' !== (string) $_SERVER['REQUEST_URI'];
	}

	/**
	 * page_on_front / page_for_posts: the translation in the current language, when it exists.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function filter_page_option( $value ) {
		$id = (int) $value;
		if ( $id <= 0 || ! self::is_front_request() || ! devorba_is_translatable_post_type( 'page' ) ) {
			return $value;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return $value;
		}
		$translated = Translations::translation( 'post_page', $id, $lang );
		// An unpublished translation would make the page non-public: keep the original.
		return null === $translated || 'publish' !== get_post_status( $translated ) ? $value : (string) $translated;
	}

	/**
	 * Locale of the current language (front end only). Read by get_locale(), so
	 * html lang, load_default_textdomain() and theme/plugin .mo files all follow it.
	 *
	 * @param mixed $locale
	 * @return mixed
	 */
	public static function filter_locale( $locale ) {
		if ( ! self::is_front_request() ) {
			return $locale;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return $locale;
		}
		$language = Languages::get( $lang );
		return $language && '' !== $language['locale'] ? $language['locale'] : $locale;
	}

	/**
	 * hreflang alternates of the current request: language (or 'x-default') => URL.
	 * Empty on 404s, search results, paged listings and requests that have no per-language counterpart.
	 */
	public static function hreflang_links(): array {
		/**
		 * Filter the hreflang alternates of the current request (also when there are none).
		 *
		 * @param array $urls Language (or 'x-default') => URL.
		 */
		return (array) apply_filters( 'devorba/hreflang_links', self::collect_hreflang_links() );
	}

	/**
	 * hreflang alternates before the devorba/hreflang_links filter.
	 */
	private static function collect_hreflang_links(): array {
		// Paged listings get none, as in WPML_SEO_HeadLangs::must_render().
		if ( ! self::is_front_request() || is_404() || is_search() || is_feed() || is_paged() ) {
			return array();
		}
		$urls = array();
		if ( is_front_page() ) {
			$urls = self::front_page_urls();
			if ( null === $urls ) {
				$urls = array();
				foreach ( devorba_active_languages() as $code => $language ) {
					$urls[ $code ] = devorba_home_url( $code );
				}
			}
		} else {
			$urls = self::element_urls( get_queried_object() );
			if ( null === $urls ) {
				$urls = (array) self::archive_urls();
				// An archive with nothing in this language does not list itself: no alternates, which
				// have to name the page they are on.
				if ( ! isset( $urls[ Context::current() ] ) ) {
					return array();
				}
			}
		}
		if ( array() === $urls ) {
			return array();
		}
		$default = devorba_default_language();
		if ( isset( $urls[ $default ] ) ) {
			$urls['x-default'] = $urls[ $default ];
		}
		return $urls;
	}

	/**
	 * On a static front page (show_on_front=page), the homes of the languages that have a published
	 * translation of it (code => home URL, settings order): /L/ is not the L version of the home
	 * when the front page is not translated into L (0.9.1). Null for a latest-posts front page,
	 * where every language home is a real listing, and when pages are not translatable.
	 */
	public static function front_page_urls(): ?array {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return null;
		}
		$page = get_queried_object();
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type ) {
			return null;
		}
		// The front page and its translations link to their language home (Links::front_page_home()).
		return self::element_urls( $page );
	}

	/**
	 * Permalinks of the published translations of a post or term, in settings order.
	 * Null when the object is not a translatable post or term.
	 *
	 * @param mixed $object WP_Post or WP_Term.
	 */
	public static function element_urls( $object ): ?array {
		if ( $object instanceof \WP_Post ) {
			if ( null === Links::element_language( $object ) ) {
				return null;
			}
			$type = 'post_' . $object->post_type;
			$id   = (int) $object->ID;
		} elseif ( $object instanceof \WP_Term ) {
			if ( null === Links::element_language( $object ) ) {
				return null;
			}
			$type = 'tax_' . $object->taxonomy;
			$id   = (int) $object->term_taxonomy_id;
		} else {
			return null;
		}
		$members = devorba_get_translations( $id, $type );
		if ( array() === $members ) {
			// Untagged elements belong to the default language.
			$members = array( devorba_default_language() => $id );
		}
		$out = array();
		foreach ( devorba_active_languages() as $code => $language ) {
			if ( ! isset( $members[ $code ] ) ) {
				continue;
			}
			$url = $object instanceof \WP_Post ? self::post_url( (int) $members[ $code ] ) : self::term_url( (int) $members[ $code ], $object->taxonomy );
			if ( null !== $url ) {
				$out[ $code ] = $url;
			}
		}
		return $out;
	}

	/**
	 * Memo of archive_urls() for the current main query.
	 *
	 * @var array|null [ key, result ]
	 */
	private static $archive_memo = null;

	/**
	 * URLs of the current date, author or post type archive in each language that has published
	 * posts in it (code => URL, settings order), as WPML lists them (WPML_Languages::
	 * add_date_or_cpt_url_to_ls_lang(), add_author_url_to_ls_lang()). Null when the request is not
	 * such an archive or its post type is not translatable (no per-language counterpart: the
	 * switcher then links every language home, as before).
	 */
	public static function archive_urls(): ?array {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || ! ( $wp_query->is_date() || $wp_query->is_author() || $wp_query->is_post_type_archive() ) ) {
			return null;
		}
		$type = $wp_query->get( 'post_type' );
		$type = is_array( $type ) ? (string) reset( $type ) : (string) $type;
		$type = '' === $type || 'any' === $type ? 'post' : $type;
		if ( ! devorba_is_translatable_post_type( $type ) ) {
			return null;
		}
		$key = md5( (string) wp_json_encode( array( $wp_query->query_vars, $type, Settings::generation(), wp_cache_get_last_changed( 'posts' ) ) ) );
		if ( null !== self::$archive_memo && self::$archive_memo[0] === $key ) {
			return self::$archive_memo[1];
		}
		$out = array();
		$url = self::archive_link( $wp_query, $type );
		if ( null !== $url ) {
			foreach ( self::archive_languages( $wp_query, $type ) as $code ) {
				$out[ $code ] = devorba_translate_url( $url, $code );
			}
		}
		self::$archive_memo = array( $key, $out );
		return $out;
	}

	/**
	 * Active languages (settings order) with at least one published post of $type.
	 *
	 * @return string[]
	 */
	public static function languages_with( string $type ): array {
		return self::archive_languages( new \WP_Query(), $type );
	}

	/**
	 * Active languages (settings order) with at least one published post of $type in the current
	 * date or author archive (or at all, for a post type archive). One query: an EXISTS per language,
	 * each stopping at its first match; untagged posts count as the default language.
	 */
	private static function archive_languages( \WP_Query $query, string $type ): array {
		global $wpdb;
		$where = $wpdb->prepare( "p.post_type = %s AND p.post_status = 'publish'", $type );
		if ( $query->is_date() ) {
			list( $year, $month, $day ) = self::archive_date( $query );
			if ( $year < 1 ) {
				return array();
			}
			$from = sprintf( '%04d-%02d-%02d 00:00:00', $year, max( 1, $month ), max( 1, $day ) );
			if ( $day > 0 ) {
				$to = gmdate( 'Y-m-d H:i:s', (int) strtotime( $from . ' +1 day' ) );
			} elseif ( $month > 0 ) {
				$to = gmdate( 'Y-m-d H:i:s', (int) strtotime( $from . ' +1 month' ) );
			} else {
				$to = sprintf( '%04d-01-01 00:00:00', $year + 1 );
			}
			$where .= $wpdb->prepare( ' AND p.post_date >= %s AND p.post_date < %s', $from, $to );
		}
		if ( $query->is_author() ) {
			$where .= $wpdb->prepare( ' AND p.post_author = %d', (int) $query->get( 'author' ) );
		}
		$table   = Installer::table();
		$default = devorba_default_language();
		$codes   = array_keys( devorba_active_languages() );
		$parts   = array();
		foreach ( $codes as $i => $code ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours, $where is prepared above.
			if ( $code === $default ) {
				$parts[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM {$wpdb->posts} p LEFT JOIN {$table} t ON t.element_type = %s AND t.element_id = p.ID WHERE {$where} AND ( t.lang = %s OR t.element_id IS NULL ) LIMIT 1) AS l{$i}", 'post_' . $type, $code );
			} else {
				$parts[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM {$wpdb->posts} p INNER JOIN {$table} t ON t.element_type = %s AND t.element_id = p.ID AND t.lang = %s WHERE {$where} LIMIT 1) AS l{$i}", 'post_' . $type, $code );
			}
			// phpcs:enable
		}
		if ( array() === $parts ) {
			return array();
		}
		$row = $wpdb->get_row( 'SELECT ' . implode( ', ', $parts ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every part is prepared above.
		$out = array();
		foreach ( $codes as $i => $code ) {
			if ( ! empty( $row[ 'l' . $i ] ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * [ year, month, day ] of a date archive (0 when absent), from year/monthnum/day or m.
	 */
	private static function archive_date( \WP_Query $query ): array {
		$m = preg_replace( '/\D/', '', (string) $query->get( 'm' ) );
		return array(
			(int) ( $query->get( 'year' ) ? $query->get( 'year' ) : substr( $m, 0, 4 ) ),
			(int) ( $query->get( 'monthnum' ) ? $query->get( 'monthnum' ) : substr( $m, 4, 2 ) ),
			(int) ( $query->get( 'day' ) ? $query->get( 'day' ) : substr( $m, 6, 2 ) ),
		);
	}

	/**
	 * Canonical link of the current date, author or post type archive.
	 */
	private static function archive_link( \WP_Query $query, string $type ): ?string {
		list( $year, $month, $day ) = self::archive_date( $query );
		if ( $query->is_day() ) {
			$url = get_day_link( $year, $month, $day );
		} elseif ( $query->is_month() ) {
			$url = get_month_link( $year, $month );
		} elseif ( $query->is_year() ) {
			$url = get_year_link( $year );
		} elseif ( $query->is_author() ) {
			$author = (int) $query->get( 'author' );
			$url    = $author > 0 ? get_author_posts_url( $author ) : '';
		} elseif ( $query->is_post_type_archive() ) {
			$url = get_post_type_archive_link( $type );
		} else {
			$url = '';
		}
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	private static function post_url( int $id ): ?string {
		if ( 'publish' !== get_post_status( $id ) ) {
			return null;
		}
		// The URL of this very post, in its own language: not adjusted to the current one.
		$url = Links::without_adjust(
			static function () use ( $id ) {
				return get_permalink( $id );
			}
		);
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	private static function term_url( int $tt_id, string $taxonomy ): ?string {
		// This very term and its URL, in its own language: not adjusted to the current one.
		$url = Links::without_adjust(
			static function () use ( $tt_id, $taxonomy ) {
				$term = get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy );
				return $term instanceof \WP_Term ? get_term_link( $term ) : null;
			}
		);
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * wp_head: <link rel="alternate" hreflang> tags.
	 */
	public static function print_hreflang(): void {
		if ( empty( Settings::get()['hreflang'] ) ) {
			return;
		}
		foreach ( self::hreflang_links() as $code => $url ) {
			echo '<link rel="alternate" hreflang="' . esc_attr( (string) $code ) . '" href="' . esc_url( $url ) . '" />' . "\n";
		}
	}
}
