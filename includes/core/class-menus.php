<?php
/**
 * Per-language navigation menus: on the front end every menu location shows the translation
 * of its assigned menu in the current language (translations are `tax_nav_menu` rows keyed
 * by term_taxonomy_id), and keeps the assigned menu when there is none.
 *
 * A menu with no translation in the current language (one menu for every language, as WPML
 * sites often have) is translated item by item when it is displayed, the way WPML does it:
 * items linking to a translatable post point at its translation (ID, title, permalink), and
 * are dropped when there is none or the visitor cannot read it. Custom links and terms are
 * left alone.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Menus {

	public static function init(): void {
		add_filter( 'theme_mod_nav_menu_locations', array( __CLASS__, 'filter_locations' ) );
		add_filter( 'update_post_metadata_cache', array( __CLASS__, 'prime_menu_items' ), 10, 2 );
		add_filter( 'wp_nav_menu_args', array( __CLASS__, 'filter_nav_menu_args' ) );
		add_filter( 'wp_get_nav_menu_items', array( __CLASS__, 'translate_items' ), 10, 2 );
	}

	/**
	 * Front end: translate the items of a menu that has no translation in the current language
	 * (itself included; an untagged menu is in the default language). Filter
	 * `devorba/translate_menu_items` (bool, menu) turns it off.
	 *
	 * Each item linking to a post of a translatable type gets the translation's ID, title and
	 * permalink (a custom label is replaced, as WPML does); it is dropped when the post has no
	 * translation in the current language or the current user cannot read the translation.
	 *
	 * @param mixed $items Menu item objects.
	 * @param mixed $menu  WP_Term of the menu.
	 * @return mixed
	 */
	public static function translate_items( $items, $menu ) {
		if ( ! is_array( $items ) || array() === $items || ! $menu instanceof \WP_Term || ! Front::is_front_request() ) {
			return $items;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang || ! self::needs_item_translation( $menu, $lang ) ) {
			return $items;
		}
		if ( ! apply_filters( 'devorba/translate_menu_items', true, $menu ) ) {
			return $items;
		}

		// Groups of the linked posts, then the rows and posts of their translations: a few
		// queries for the whole menu instead of some per item.
		$by_type = array();
		foreach ( $items as $item ) {
			if ( self::is_translatable_post_item( $item ) ) {
				$by_type[ $item->object ][] = (int) $item->object_id;
			}
		}
		$targets = array();
		foreach ( $by_type as $post_type => $ids ) {
			Translations::prime( 'post_' . $post_type, $ids );
			$translated = array();
			foreach ( $ids as $id ) {
				$tr = Translations::translation( 'post_' . $post_type, $id, $lang );
				if ( null !== $tr ) {
					$targets[ $post_type ][ $id ] = $tr;
					$translated[]                 = $tr;
				}
			}
			Translations::prime_rows( 'post_' . $post_type, $translated );
			if ( $translated ) {
				_prime_post_caches( $translated, false, false );
			}
		}

		$out = array();
		foreach ( $items as $key => $item ) {
			if ( self::is_translatable_post_item( $item ) ) {
				$tr   = $targets[ $item->object ][ (int) $item->object_id ] ?? null;
				$post = null === $tr ? null : get_post( $tr );
				if ( ! $post instanceof \WP_Post || ! self::can_read( $post ) ) {
					continue;
				}
				$item->object_id = (string) $post->ID;
				$item->title     = '' !== $post->post_title ? $post->post_title : $item->title;
				$item->url       = (string) get_permalink( $post );
			}
			$out[ $key ] = $item;
		}
		return array_values( $out );
	}

	/**
	 * Whether a menu has no element in $lang: neither itself nor a translation.
	 */
	private static function needs_item_translation( \WP_Term $menu, string $lang ): bool {
		$row = Translations::row( 'tax_nav_menu', (int) $menu->term_taxonomy_id );
		if ( null === $row ) {
			return devorba_default_language() !== $lang;
		}
		if ( $row['lang'] === $lang ) {
			return false;
		}
		return null === Translations::translation( 'tax_nav_menu', (int) $menu->term_taxonomy_id, $lang );
	}

	/**
	 * @param mixed $item
	 */
	private static function is_translatable_post_item( $item ): bool {
		return is_object( $item ) && isset( $item->type, $item->object, $item->object_id )
			&& 'post_type' === $item->type && (int) $item->object_id > 0
			&& devorba_is_translatable_post_type( (string) $item->object );
	}

	/**
	 * Whether the current user may see a link to $post (published, or readable by them).
	 */
	private static function can_read( \WP_Post $post ): bool {
		return is_post_publicly_viewable( $post ) || current_user_can( 'read_post', $post->ID );
	}

	/**
	 * Recursion guard for prime_menu_items().
	 *
	 * @var bool
	 */
	private static $priming = false;

	/**
	 * Front end: when the meta of a batch of menu items is loaded (wp_get_nav_menu_items), load it
	 * ourselves, then the language rows of the linked posts and terms, one query per type, so the
	 * item URLs built by wp_setup_nav_menu_item() cost no query per item.
	 *
	 * @param mixed $check      Null to let WordPress load the meta.
	 * @param int[] $object_ids
	 * @return mixed
	 */
	public static function prime_menu_items( $check, $object_ids ) {
		if ( null !== $check || self::$priming || ! is_array( $object_ids ) || count( $object_ids ) < 2 ) {
			return $check;
		}
		$items = array();
		foreach ( $object_ids as $id ) {
			$cached = wp_cache_get( (int) $id, 'posts' );
			if ( is_object( $cached ) && isset( $cached->post_type ) && 'nav_menu_item' === $cached->post_type ) {
				$items[] = (int) $id;
			}
		}
		if ( array() === $items || ! Front::is_front_request() ) {
			return $check;
		}
		self::$priming = true;
		try {
			update_meta_cache( 'post', $object_ids );
		} finally {
			self::$priming = false;
		}
		$posts = array();
		$terms = array();
		foreach ( $items as $item ) {
			$type   = (string) get_post_meta( $item, '_menu_item_type', true );
			$object = (string) get_post_meta( $item, '_menu_item_object', true );
			$id     = (int) get_post_meta( $item, '_menu_item_object_id', true );
			if ( $id <= 0 ) {
				continue;
			}
			if ( 'post_type' === $type && devorba_is_translatable_post_type( $object ) ) {
				$posts[ $object ][] = $id;
			} elseif ( 'taxonomy' === $type && devorba_is_translatable_taxonomy( $object ) ) {
				$terms[] = $id;
			}
		}
		foreach ( $posts as $post_type => $ids ) {
			Translations::prime_rows( 'post_' . $post_type, $ids );
		}
		// Adjusted links (AdjustIds, Links): the translations of the items' posts in the current
		// language, read for the whole menu instead of per item by get_permalink().
		if ( array() !== $posts && Links::adjusts() ) {
			AdjustIds::post_map( array_merge( ...array_values( $posts ) ), Context::current() );
		}
		if ( $terms ) {
			// Loaded now instead of by update_menu_item_cache() right after: no extra query.
			_prime_term_caches( $terms, false );
			// The items' own terms (AdjustIds would give their translations).
			$by_tax = Links::without_adjust(
				static function () use ( $terms ) {
					$by_tax = array();
					foreach ( $terms as $term_id ) {
						$term = get_term( $term_id );
						if ( $term instanceof \WP_Term ) {
							$by_tax[ $term->taxonomy ][] = (int) $term->term_taxonomy_id;
						}
					}
					return $by_tax;
				}
			);
			foreach ( $by_tax as $taxonomy => $tt_ids ) {
				Translations::prime_rows( 'tax_' . $taxonomy, $tt_ids );
			}
		}
		// The meta is loaded: WordPress skips its own load.
		return true;
	}

	/**
	 * @param mixed $locations Location => menu term_id.
	 * @return mixed
	 */
	public static function filter_locations( $locations ) {
		if ( ! is_array( $locations ) || array() === $locations || ! Front::is_front_request() ) {
			return $locations;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return $locations;
		}
		foreach ( $locations as $location => $menu_id ) {
			$translated = self::translated_menu( (int) $menu_id, $lang );
			if ( null !== $translated ) {
				$locations[ $location ] = $translated;
			}
		}
		return $locations;
	}

	/**
	 * Front end: a `wp_nav_menu()` call asking for a menu by `menu` (ID, slug, name or WP_Term)
	 * shows that menu's translation in the current language, when there is one; otherwise the
	 * requested menu (its items are translated by translate_items()). `theme_location` is left
	 * alone. No query when there is no `menu` argument.
	 *
	 * @param mixed $args wp_nav_menu() arguments.
	 * @return mixed
	 */
	public static function filter_nav_menu_args( $args ) {
		if ( ! is_array( $args ) || empty( $args['menu'] ) || ! Front::is_front_request() ) {
			return $args;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return $args;
		}
		$menu = wp_get_nav_menu_object( $args['menu'] );
		if ( ! $menu instanceof \WP_Term ) {
			return $args;
		}
		// A menu already in the current language stays (the row is the one translate_items() reads).
		$row = Translations::row( 'tax_nav_menu', (int) $menu->term_taxonomy_id );
		if ( null !== $row && $row['lang'] === $lang ) {
			return $args;
		}
		$translated = self::translated_menu( (int) $menu->term_id, $lang );
		if ( null !== $translated ) {
			$args['menu'] = $translated;
		}
		return $args;
	}

	/**
	 * term_id of the existing translation of a menu in $lang, or null (also for the menu itself).
	 */
	private static function translated_menu( int $term_id, string $lang ): ?int {
		if ( $term_id <= 0 ) {
			return null;
		}
		$term = get_term( $term_id, 'nav_menu' );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$tt_id = Translations::translation( 'tax_nav_menu', (int) $term->term_taxonomy_id, $lang );
		if ( null === $tt_id || $tt_id === (int) $term->term_taxonomy_id ) {
			return null;
		}
		$menu = Duplicator::term_by_tt( $tt_id );
		return $menu && 'nav_menu' === $menu->taxonomy ? (int) $menu->term_id : null;
	}
}
