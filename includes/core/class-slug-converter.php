<?php
/**
 * Converts the stored Cyrillic addresses to Latin letters (wp devorba latin-slugs) and redirects the
 * old ones (301). Never runs by itself: published addresses are linked and indexed.
 *
 * run() changes the slugs of posts and terms directly (no save: the dates and the other languages are
 * not touched) and the translated slugs of post types and taxonomies in the settings, then keeps, for
 * every public address that changed (also those of child pages, and of posts under a category), the
 * old path and the element it belongs to. A request for an old path that is a 404 now goes to the
 * current address of that element; the option is read only for a 404 with Cyrillic letters in it.
 *
 * Product attributes (pa_*) are left out and reported: variations store their term slugs.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class SlugConverter {

	/**
	 * Old path (relative to the home, decoded, lowercase, no slashes around) => element:
	 * p{post id}, t{term id}, a{post type}:{language}.
	 */
	const OPTION = 'devorba_latin_redirects';

	public static function init(): void {
		// Before Untranslated (1, registered later).
		add_action( 'template_redirect', array( __CLASS__, 'redirect' ), 1 );
	}

	/**
	 * What run() would change; nothing is written.
	 *
	 * @return array items (kind post|term|type|taxonomy, id, lang, from, to; taxonomy of a term), skipped (taxonomy => terms).
	 */
	public static function plan(): array {
		global $wpdb;
		$items   = array();
		$taken   = array();
		$skipped = array();
		// The first bytes of U+0400 to U+04FF, as WordPress stores them.
		$posts = $wpdb->get_results( "SELECT ID, post_type, post_name, post_parent, post_status FROM {$wpdb->posts} WHERE post_status NOT IN ( 'trash', 'auto-draft' ) AND post_name REGEXP '%d[0-3]%' ORDER BY ID" );
		$terms = $wpdb->get_results( "SELECT t.term_id, t.slug, tt.taxonomy FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.slug REGEXP '%d[0-3]%' ORDER BY t.term_id" );
		foreach ( (array) $posts as $post ) {
			if ( ! LatinSlugs::has_address( $post->post_type ) ) {
				continue;
			}
			$lang = Slugs::post_language( (int) $post->ID, $post->post_type );
			$base = LatinSlugs::convert( $post->post_name, $lang );
			$to   = self::free(
				$base,
				"p|{$post->post_type}|{$lang}|" . ( is_post_type_hierarchical( $post->post_type ) ? (int) $post->post_parent : 0 ),
				$taken,
				static function ( string $slug ) use ( $post ): bool {
					return LatinSlugs::unique_post_slug( $slug, (int) $post->ID, $post->post_status, $post->post_type, (int) $post->post_parent ) === $slug;
				}
			);
			if ( $base !== $post->post_name ) {
				$items[] = array( 'kind' => 'post', 'id' => (int) $post->ID, 'lang' => $lang, 'from' => $post->post_name, 'to' => $to );
			}
		}
		foreach ( (array) $terms as $term ) {
			if ( ! taxonomy_exists( $term->taxonomy ) || ! is_taxonomy_viewable( $term->taxonomy ) ) {
				continue;
			}
			if ( 0 === strpos( $term->taxonomy, 'pa_' ) ) {
				$skipped[ $term->taxonomy ] = ( $skipped[ $term->taxonomy ] ?? 0 ) + 1;
				continue;
			}
			$lang = LatinSlugs::term_language( (int) $term->term_id, $term->taxonomy );
			$base = LatinSlugs::convert( $term->slug, $lang );
			$to   = self::free(
				$base,
				't|' . $term->taxonomy,
				$taken,
				static function ( string $slug ) use ( $term ): bool {
					return Slugs::unique_term_slug( $slug, (int) $term->term_id, $term->taxonomy ) === $slug;
				}
			);
			if ( $base !== $term->slug ) {
				$items[] = array( 'kind' => 'term', 'id' => (int) $term->term_id, 'taxonomy' => $term->taxonomy, 'lang' => $lang, 'from' => $term->slug, 'to' => $to );
			}
		}
		foreach ( array( 'post_type' => 'type', 'taxonomy' => 'taxonomy' ) as $group => $kind ) {
			foreach ( (array) Settings::get()['slugs'][ $group ] as $name => $by_lang ) {
				foreach ( (array) $by_lang as $lang => $slug ) {
					$to = LatinSlugs::convert( (string) $slug, (string) $lang );
					if ( $to !== $slug ) {
						$items[] = array( 'kind' => $kind, 'id' => (string) $name, 'lang' => (string) $lang, 'from' => (string) $slug, 'to' => $to );
					}
				}
			}
		}
		return array(
			'items'   => $items,
			'skipped' => $skipped,
		);
	}

	/**
	 * $base, or $base-2, -3... : free in the database and among the slugs of this plan.
	 */
	private static function free( string $base, string $scope, array &$taken, callable $is_free ): string {
		$slug = $base;
		for ( $n = 2; isset( $taken[ $scope ][ $slug ] ) || ! $is_free( $slug ); $n++ ) {
			$slug = substr( $base, 0, 190 ) . '-' . $n;
		}
		$taken[ $scope ][ $slug ] = true;
		return $slug;
	}

	/**
	 * Convert everything plan() lists and keep the redirects.
	 *
	 * @return array posts, terms, types (converted), redirects (old addresses kept).
	 */
	public static function run(): array {
		global $wpdb;
		$plan   = self::plan();
		$counts = array( 'posts' => 0, 'terms' => 0, 'types' => 0, 'redirects' => 0 );
		if ( array() === $plan['items'] ) {
			return $counts;
		}
		$before = self::addresses();
		$slugs  = Settings::get()['slugs'];
		foreach ( $plan['items'] as $item ) {
			if ( 'post' === $item['kind'] ) {
				$wpdb->update( $wpdb->posts, array( 'post_name' => $item['to'] ), array( 'ID' => $item['id'] ) );
				if ( get_post_meta( $item['id'], Slugs::AUTO_SLUG_META, true ) === $item['from'] ) {
					update_post_meta( $item['id'], Slugs::AUTO_SLUG_META, $item['to'] );
				}
				clean_post_cache( $item['id'] );
				++$counts['posts'];
			} elseif ( 'term' === $item['kind'] ) {
				$wpdb->update( $wpdb->terms, array( 'slug' => $item['to'] ), array( 'term_id' => $item['id'] ) );
				clean_term_cache( $item['id'], $item['taxonomy'] ); // Without the taxonomy, core takes the id for a term_taxonomy_id.
				++$counts['terms'];
			} else {
				$slugs[ 'type' === $item['kind'] ? 'post_type' : 'taxonomy' ][ $item['id'] ][ $item['lang'] ] = $item['to'];
				++$counts['types'];
			}
		}
		if ( $counts['types'] > 0 ) {
			Settings::update( array_merge( Settings::get(), array( 'slugs' => $slugs ) ) );
		}
		delete_option( 'rewrite_rules' );

		$after = self::addresses();
		$map   = get_option( self::OPTION, array() );
		$map   = is_array( $map ) ? $map : array();
		foreach ( $before as $element => $url ) {
			$key = self::key( $url );
			if ( isset( $after[ $element ] ) && $after[ $element ] !== $url && '' !== $key && LatinSlugs::has_cyrillic( $key ) ) {
				$map[ $key ] = $element;
				++$counts['redirects'];
			}
		}
		update_option( self::OPTION, $map, false );
		/**
		 * Fires after stored addresses were converted to Latin letters (page caches can be emptied).
		 *
		 * @param array $items What changed: kind, id, lang, from, to.
		 */
		do_action( 'devorba/slugs_converted', $plan['items'] );
		return $counts;
	}

	/**
	 * Every public address, in its own language: element => URL.
	 */
	private static function addresses(): array {
		global $wpdb;
		return Links::without_adjust(
			static function () use ( $wpdb ): array {
				$out   = array();
				$types = array_values( array_filter( get_post_types(), array( LatinSlugs::class, 'has_address' ) ) );
				$ids   = array() === $types ? array() : $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_status IN ( 'publish', 'inherit' ) AND post_type IN ( '" . implode( "','", array_map( 'esc_sql', $types ) ) . "' )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				foreach ( array_chunk( array_map( 'intval', $ids ), 200 ) as $chunk ) {
					_prime_post_caches( $chunk );
					foreach ( $chunk as $id ) {
						$out[ 'p' . $id ] = (string) get_permalink( $id );
					}
				}
				foreach ( array_filter( get_taxonomies(), 'is_taxonomy_viewable' ) as $taxonomy ) {
					$terms = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", $taxonomy ) );
					foreach ( $terms as $id ) {
						$url = get_term_link( (int) $id, $taxonomy );
						if ( is_string( $url ) ) {
							$out[ 't' . (int) $id ] = $url;
						}
					}
				}
				foreach ( array_keys( (array) Settings::get()['slugs']['post_type'] ) as $type ) {
					foreach ( array_keys( devorba_active_languages() ) as $lang ) {
						$url = self::archive( (string) $type, (string) $lang );
						if ( '' !== $url ) {
							$out[ "a{$type}:{$lang}" ] = $url;
						}
					}
				}
				return $out;
			}
		);
	}

	private static function archive( string $type, string $lang ): string {
		$url = post_type_exists( $type ) ? get_post_type_archive_link( $type ) : false;
		return is_string( $url ) ? (string) devorba_translate_url( $url, $lang ) : '';
	}

	/**
	 * Letters outside ASCII percent-encoded: some systems break their bytes in wp_parse_url(). The
	 * translated address of a post type is stored, and printed, with its letters.
	 */
	private static function encode( string $url ): string {
		return (string) preg_replace_callback(
			'/[^\x00-\x7F]+/',
			static function ( array $m ): string {
				return rawurlencode( $m[0] );
			},
			$url
		);
	}

	/**
	 * Path of a URL as the option keeps it: relative to the home, decoded, lowercase.
	 */
	private static function key( string $url ): string {
		$path = (string) wp_parse_url( self::encode( $url ), PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && 0 === strpos( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		$path = rawurldecode( $path );
		return 1 === preg_match( '//u', $path ) ? trim( mb_strtolower( $path, 'UTF-8' ), '/' ) : '';
	}

	/**
	 * Current address of the element an old address belonged to ('' when there is none, or it is not
	 * public any more). The page number, the feed and the query arguments are kept.
	 */
	public static function target( string $url ): string {
		$url = self::encode( $url );
		$key = self::key( $url );
		$end = '';
		if ( preg_match( '#^(.+?)/((?:page/\d+)|(?:feed(?:/[a-z0-9]+)?))$#', $key, $m ) ) {
			$key = $m[1];
			$end = $m[2];
		}
		$map = get_option( self::OPTION, array() );
		if ( '' === $key || ! is_array( $map ) || ! isset( $map[ $key ] ) ) {
			return '';
		}
		$element = (string) $map[ $key ];
		$new     = Links::without_adjust(
			static function () use ( $element ) {
				$id = (int) substr( $element, 1 );
				if ( 'p' === $element[0] ) {
					return 'publish' === get_post_status( $id ) ? get_permalink( $id ) : '';
				}
				if ( 't' === $element[0] ) {
					return get_term_link( $id );
				}
				list( $type, $lang ) = array_pad( explode( ':', substr( $element, 1 ), 2 ), 2, '' );
				return self::archive( $type, $lang );
			}
		);
		if ( ! is_string( $new ) || '' === $new || self::key( $new ) === $key ) {
			return '';
		}
		if ( '' !== $end ) {
			$new = trailingslashit( $new ) . user_trailingslashit( $end );
		}
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return '' === $query ? $new : $new . ( false === strpos( $new, '?' ) ? '?' : '&' ) . $query;
	}

	/**
	 * template_redirect: an old address, now a 404, leads to the new one.
	 */
	public static function redirect(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only looked up in the option.
		if ( ! is_404() || ! LatinSlugs::has_cyrillic( (string) strtok( $uri, '?' ) ) ) {
			return;
		}
		$home   = wp_parse_url( (string) get_option( 'home' ) );
		$target = self::target( ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? '' ) . $uri );
		if ( '' !== $target && wp_safe_redirect( $target, 301, 'DeVorbaWP' ) ) {
			exit;
		}
	}
}
