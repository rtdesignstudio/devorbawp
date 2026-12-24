<?php
/**
 * Latin letters in the addresses of Cyrillic content (0.9.7): "Продажа дома" gets
 * /ru/prodaja-doma/, not /ru/%d0%bf%d1%80.../.
 *
 * Only a slug being given is converted: that of new content, and one typed by hand. A slug that is
 * stored already stays (its address may be linked and indexed); SlugConverter converts those, on
 * request, with redirects. sanitize_title() itself is not filtered: WooCommerce and other plugins
 * use it for the keys of stored data, which a changed result would no longer find.
 *
 * Not converted: content brought by the WordPress importer (it keeps its addresses), post types and
 * taxonomies without an address, copies the Duplicator makes (the copy starts with the slug of its
 * original; the slug its own title gives it later is Latin), other scripts.
 *
 * The letters follow the Romanian reading (ж is j: prodaja, kategoria). A plugin that makes slugs
 * Latin itself (Cyr2Lat) runs before, and leaves nothing to convert.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class LatinSlugs {

	/**
	 * Lowercase letters. я and ю after и are a and u, й after и is left out (kategoria, russki).
	 */
	const LETTERS = array(
		'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'j',
		'з' => 'z', 'и' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o',
		'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts',
		'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'iu',
		'я' => 'ia',
		// Ukrainian, Belarusian, Serbian, Macedonian.
		'і' => 'i', 'ї' => 'i', 'є' => 'ie', 'ґ' => 'g', 'ў' => 'u', 'ђ' => 'dj', 'ј' => 'j', 'љ' => 'lj',
		'њ' => 'nj', 'ћ' => 'c', 'џ' => 'dz', 'ѓ' => 'g', 'ѕ' => 'dz', 'ќ' => 'k', 'ѐ' => 'e', 'ѝ' => 'i',
	);

	/**
	 * Letters read differently in a language.
	 */
	const BY_LANGUAGE = array(
		'uk' => array( 'г' => 'h', 'и' => 'y', 'щ' => 'shch' ),
		'be' => array( 'г' => 'h' ),
		'bg' => array( 'щ' => 'sht', 'ъ' => 'a' ),
	);

	public static function init(): void {
		// Before Slugs::translation_slug() (20).
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'filter_post_data' ), 15, 2 );
		add_filter( 'wp_insert_attachment_data', array( __CLASS__, 'filter_post_data' ), 15, 2 );
		add_filter( 'get_sample_permalink', array( __CLASS__, 'filter_sample_permalink' ), 10, 5 );
		add_filter( 'wp_insert_term_data', array( __CLASS__, 'filter_new_term_data' ), 10, 2 );
		// Before Slugs::translation_term_slug() (10).
		add_filter( 'wp_update_term_data', array( __CLASS__, 'filter_term_data' ), 5, 3 );
	}

	public static function enabled(): bool {
		return ! empty( Settings::get()['latin_slugs'] );
	}

	/*
	 * ------------------------------------------------------------------
	 * Text to slug.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Slug of a title: sanitize_title(), with Latin letters when the setting is on.
	 */
	public static function from_title( string $title, string $lang ): string {
		return sanitize_title( self::enabled() && self::is_cyrillic( $title ) ? self::transliterate( $title, $lang ) : $title );
	}

	/**
	 * A slug as WordPress stores it (Cyrillic bytes percent-encoded) with Latin letters. A slug
	 * without Cyrillic letters, or that would be empty, is returned as it is.
	 */
	public static function convert( string $slug, string $lang ): string {
		if ( ! self::has_cyrillic( $slug ) ) {
			return $slug;
		}
		$latin = sanitize_title( self::transliterate( rawurldecode( $slug ), $lang ) );
		return '' === $latin ? $slug : $latin;
	}

	/**
	 * Whether a slug or path has Cyrillic letters, percent-encoded or not.
	 */
	public static function has_cyrillic( string $slug ): bool {
		if ( false !== strpos( $slug, '%' ) ) {
			// U+0400 to U+04FF: lead bytes D0 to D3.
			return 1 === preg_match( '/%d[0-3]%/i', $slug ) && self::is_cyrillic( rawurldecode( $slug ) );
		}
		return self::is_cyrillic( $slug );
	}

	private static function is_cyrillic( string $text ): bool {
		return 1 === preg_match( '/[\x{0400}-\x{04FF}]/u', $text );
	}

	private static function transliterate( string $text, string $lang ): string {
		$lang    = strtolower( substr( $lang, 0, 2 ) );
		$letters = isset( self::BY_LANGUAGE[ $lang ] ) ? array_merge( self::LETTERS, self::BY_LANGUAGE[ $lang ] ) : self::LETTERS;
		/**
		 * Letters used for Latin slugs.
		 *
		 * @param array  $letters Lowercase Cyrillic letter => Latin letters.
		 * @param string $lang    Language code of the content.
		 */
		$letters = (array) apply_filters( 'devorba/latin_letters', $letters, $lang );
		$text    = mb_strtolower( $text, 'UTF-8' );
		$text    = (string) preg_replace( array( '/(?<=[иіїы])й(?![\x{0400}-\x{04FF}])/u', '/(?<=[иіїй])я/u', '/(?<=[иіїй])ю/u' ), array( '', 'а', 'у' ), $text );
		return strtr( $text, $letters );
	}

	/*
	 * ------------------------------------------------------------------
	 * Slugs being given.
	 * ------------------------------------------------------------------
	 */

	/**
	 * wp_insert_post_data: a new slug, from the title or typed by hand.
	 *
	 * @param array $data    Slashed post data about to be saved.
	 * @param array $postarr Raw arguments of wp_insert_post().
	 * @return array
	 */
	public static function filter_post_data( $data, $postarr = array() ) {
		if ( ! is_array( $data ) || empty( $data['post_name'] ) || empty( $data['post_type'] ) || self::keeps_slugs() || ! self::has_cyrillic( (string) $data['post_name'] ) ) {
			return $data;
		}
		$slug   = (string) $data['post_name'];
		$type   = (string) $data['post_type'];
		$status = isset( $data['post_status'] ) ? (string) $data['post_status'] : 'publish';
		if ( 'trash' === $status || ! self::has_address( $type ) ) {
			return $data;
		}
		$id = is_array( $postarr ) && ! empty( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( $id > 0 ) {
			$before = get_post( $id );
			// Stored already, or coming back from the trash.
			if ( $before instanceof \WP_Post && ( $before->post_name === $slug || get_post_meta( $id, '_wp_desired_post_slug', true ) === $slug || 'trash' === $before->post_status ) ) {
				return $data;
			}
		}
		$data['post_name'] = self::unique_post_slug( self::convert( $slug, Slugs::post_language( $id, $type ) ), $id, $status, $type, isset( $data['post_parent'] ) ? (int) $data['post_parent'] : 0 );
		return $data;
	}

	/**
	 * get_sample_permalink: the address the editor shows for content that has none yet.
	 *
	 * @param array         $permalink [ address with a placeholder, slug ].
	 * @param int           $post_id
	 * @param string|null   $title
	 * @param string|null   $name
	 * @param \WP_Post|null $post
	 * @return array
	 */
	public static function filter_sample_permalink( $permalink, $post_id = 0, $title = null, $name = null, $post = null ) {
		$stored = get_post( $post_id );
		if ( ! is_array( $permalink ) || ! isset( $permalink[1] ) || ! $stored instanceof \WP_Post || $permalink[1] === $stored->post_name || self::keeps_slugs() || ! self::has_address( $stored->post_type ) || ! self::has_cyrillic( (string) $permalink[1] ) ) {
			return $permalink;
		}
		$permalink[1] = self::unique_post_slug( self::convert( (string) $permalink[1], Slugs::post_language( $stored->ID, $stored->post_type ) ), $stored->ID, 'publish', $stored->post_type, (int) $stored->post_parent );
		return $permalink;
	}

	/**
	 * wp_insert_term_data.
	 *
	 * @param array  $data     name, slug, term_group.
	 * @param string $taxonomy
	 * @return array
	 */
	public static function filter_new_term_data( $data, $taxonomy = '' ) {
		return self::term_data( $data, 0, (string) $taxonomy );
	}

	/**
	 * wp_update_term_data: only another slug than the stored one.
	 *
	 * @param array  $data
	 * @param int    $term_id
	 * @param string $taxonomy
	 * @return array
	 */
	public static function filter_term_data( $data, $term_id = 0, $taxonomy = '' ) {
		$term = get_term( (int) $term_id, (string) $taxonomy );
		if ( ! $term instanceof \WP_Term || ( is_array( $data ) && isset( $data['slug'] ) && (string) $data['slug'] === $term->slug ) ) {
			return $data;
		}
		return self::term_data( $data, (int) $term_id, (string) $taxonomy );
	}

	/**
	 * @param mixed $data
	 * @return mixed
	 */
	private static function term_data( $data, int $term_id, string $taxonomy ) {
		if ( ! is_array( $data ) || empty( $data['slug'] ) || self::keeps_slugs() || ! is_taxonomy_viewable( $taxonomy ) || ! self::has_cyrillic( (string) $data['slug'] ) ) {
			return $data;
		}
		$data['slug'] = Slugs::unique_term_slug( self::convert( (string) $data['slug'], self::term_language( $term_id, $taxonomy ) ), $term_id, $taxonomy );
		return $data;
	}

	public static function term_language( int $term_id, string $taxonomy ): string {
		if ( $term_id > 0 ) {
			$lang = Links::element_language( get_term( $term_id, $taxonomy ) );
			return null === $lang ? devorba_default_language() : $lang;
		}
		return Lifecycle::new_element_language( 'tax_' . $taxonomy, 0 );
	}

	/**
	 * Whether content of this type has an address of its own.
	 */
	public static function has_address( string $type ): bool {
		return 'revision' !== $type && 'nav_menu_item' !== $type && post_type_exists( $type ) && is_post_type_viewable( $type );
	}

	/**
	 * wp_unique_post_slug() for a public status: for drafts it checks nothing.
	 */
	public static function unique_post_slug( string $slug, int $id, string $status, string $type, int $parent ): string {
		return wp_unique_post_slug( $slug, $id, in_array( $status, Slugs::PUBLIC_STATUSES, true ) || 'inherit' === $status ? $status : 'publish', $type, $parent );
	}

	/**
	 * Slugs are kept as given: the setting is off, an import by the WordPress importer, a copy of the
	 * Duplicator.
	 */
	private static function keeps_slugs(): bool {
		return ! self::enabled() || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) || Duplicator::running();
	}
}
