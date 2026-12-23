<?php
/**
 * The addresses Yoast SEO prints (canonical, og:url, schema, breadcrumbs) are those of the element
 * in its own language.
 *
 * Yoast stores the permalink of every element (table yoast_indexable) and prints the stored one. For
 * a translation it may hold the address of the original, or a slug that answers 404: under WPML the
 * add-on WPML SEO replaced it at display, so nobody saw it, and after a migration it reached the
 * canonical tag. An author or a post type archive has one row for every language. As that add-on
 * did, the current address is put in place of the stored one when Yoast prints; nothing is written.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Yoast;

use DeVorba\Core\Links;

defined( 'ABSPATH' ) || exit;

class Addresses {

	public static function init(): void {
		add_filter( 'wpseo_frontend_presentation', array( __CLASS__, 'filter_presentation' ), 10, 2 );
		// Last: Yoast itself puts the WooCommerce shop page in with this filter.
		add_filter( 'wpseo_breadcrumb_indexables', array( __CLASS__, 'filter_breadcrumbs' ), PHP_INT_MAX );
	}

	/**
	 * wpseo_frontend_presentation: the address of the page (or of the element asked through Yoast's
	 * API and REST field), and the home of the language as the site in the schema.
	 *
	 * @param mixed $presentation Yoast's Indexable_Presentation.
	 * @param mixed $context      Yoast's Meta_Tags_Context.
	 * @return mixed
	 */
	public static function filter_presentation( $presentation, $context = null ) {
		if ( ! is_object( $presentation ) || empty( $presentation->model ) || ! is_object( $presentation->model ) ) {
			return $presentation;
		}
		self::correct( $presentation->model );
		if ( is_object( $context ) ) {
			$context->site_url = trailingslashit( home_url( '/' ) );
		}
		return $presentation;
	}

	/**
	 * wpseo_breadcrumb_indexables: the address of every step.
	 *
	 * @param mixed $indexables
	 * @return mixed
	 */
	public static function filter_breadcrumbs( $indexables ) {
		foreach ( is_array( $indexables ) ? $indexables : array() as $indexable ) {
			if ( is_object( $indexable ) ) {
				self::correct( $indexable );
			}
		}
		return $indexables;
	}

	/**
	 * Put the current address of the element in place of the stored one.
	 *
	 * @param object $indexable Yoast's Indexable: object_type, object_sub_type, object_id, permalink.
	 */
	private static function correct( $indexable ): void {
		$url = self::address( (string) $indexable->object_type, (string) $indexable->object_sub_type, (int) $indexable->object_id );
		if ( '' !== $url && $url !== $indexable->permalink ) {
			$indexable->permalink = $url;
		}
	}

	/**
	 * Address of an element, in its own language ('' when it has none of its own: the stored one
	 * stays).
	 */
	private static function address( string $type, string $sub_type, int $id ): string {
		$url = Links::without_adjust(
			static function () use ( $type, $sub_type, $id ) {
				switch ( $type ) {
					case 'post':
						// Yoast keeps the address of the file for an attachment.
						return 'attachment' === $sub_type ? '' : get_permalink( $id );
					case 'term':
						return get_term_link( $id, $sub_type );
					case 'user':
						return get_author_posts_url( $id );
					case 'post-type-archive':
						return get_post_type_archive_link( $sub_type );
					case 'home-page':
						return home_url( '/' );
				}
				return '';
			}
		);
		return is_string( $url ) ? $url : '';
	}
}
