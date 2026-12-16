<?php
/**
 * The WPML language switchers of the menus (wpml_language_switcher, menu slots) become DeVorbaWP
 * switcher items: a custom link to #devorba-switcher (SwitcherMenu) in the slot's menu and in its
 * translations, first or last as the slot says. WPML switcher items saved in menus
 * (wpml_ls_menu_item) need nothing: SwitcherMenu shows them as switchers. The other places WPML
 * shows a switcher (widget areas, footer, post translations, widgets, shortcodes) are listed to
 * redo by hand.
 *
 * The items are the only writes of the import outside the DeVorba tables and options. Each one
 * carries a marker with the start time of its import, so that the conversion is idempotent (a
 * batch run again finds its items, another import leaves them alone) and a cancel removes only
 * the items this import created.
 *
 * @package DeVorba
 */

namespace DeVorba\Import;

use DeVorba\Core\SwitcherMenu;
use DeVorba\Core\Translations;

defined( 'ABSPATH' ) || exit;

class SwitcherMenus {

	/**
	 * Post meta of the items the import created: the start time of that import.
	 */
	const MARK = '_devorba_import_switcher';

	/**
	 * Class of the created items (as the Language switcher box of Appearance → Menus gives).
	 */
	const ITEM_CLASS = 'devorba-menu-switcher';

	/**
	 * _menu_item_type of the switcher items WPML saves in menus.
	 */
	const WPML_TYPE = SwitcherMenu::WPML_ITEM_TYPE;

	/**
	 * Convert the menu slots of the WPML language switcher.
	 *
	 * @param Source $source The WPML data.
	 * @param string $mark   The import's marker (its start time, required): items with this
	 *                       marker are this import's own (found again, not created twice).
	 * @return array converted (menus with a switcher item of this import), kept (WPML switcher
	 *               items saved in menus), created (ids of this import's items), menus (their menu
	 *               names), redo (Source::switcher_other_places()).
	 */
	public static function convert( Source $source, string $mark ): array {
		$out  = array(
			'converted' => 0,
			'kept'      => self::kept_count(),
			'created'   => array(),
			'menus'     => array(),
			'redo'      => $source->switcher_other_places(),
		);
		$done = array();
		foreach ( $source->switcher_menu_slots() as $menu => $slot ) {
			foreach ( self::menu_family( (int) $menu ) as $term_id => $tt_id ) {
				if ( isset( $done[ $term_id ] ) ) {
					continue;
				}
				$done[ $term_id ] = true;
				$id               = self::convert_menu( $term_id, $tt_id, $slot['position'], $mark );
				if ( $id > 0 ) {
					$out['created'][] = $id;
					$out['menus'][]   = self::menu_name( $term_id );
				}
			}
		}
		$out['converted'] = count( $out['created'] );
		return $out;
	}

	/**
	 * The look of the switcher from the menu slots (the first slot decides): flags, names, link to
	 * the current language, list or dropdown. Unchanged without slots.
	 *
	 * @param array $in    Settings being built.
	 * @param array $slots Source::switcher_menu_slots().
	 */
	public static function settings_from_slots( array $in, array $slots ): array {
		if ( array() === $slots ) {
			return $in;
		}
		$slot    = reset( $slots );
		$flags   = isset( $slot['flags'] ) && is_array( $slot['flags'] ) ? $slot['flags'] : array();
		$native  = ! empty( $flags['display_names_in_native_lang'] );
		$current = ! empty( $flags['display_names_in_current_lang'] );

		$in['switcher_flags']   = empty( $flags['display_flags'] ) ? 0 : 1;
		$in['switcher_names']   = $native ? ( $current ? 'both' : 'native' ) : ( $current ? 'current' : 'code' );
		$in['switcher_current'] = empty( $flags['display_link_for_current_lang'] ) ? 0 : 1;
		$in['switcher_layout']  = empty( $slot['hierarchical'] ) ? 'list' : 'dropdown';
		return $in;
	}

	/**
	 * Delete the given switcher items, only those that are still menu items created by an import
	 * (they carry the marker) and still link to #devorba-switcher.
	 *
	 * @param int[] $ids
	 */
	public static function remove_created( array $ids ): void {
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post instanceof \WP_Post || 'nav_menu_item' !== $post->post_type || ! metadata_exists( 'post', $id, self::MARK ) ) {
				continue;
			}
			if ( SwitcherMenu::URL === trim( (string) get_post_meta( $id, '_menu_item_url', true ) ) ) {
				wp_delete_post( $id, true );
			}
		}
	}

	/**
	 * Ids of the items created by the import with this marker (also those whose batch ended
	 * before its state was saved).
	 *
	 * @return int[]
	 */
	public static function marked( string $mark ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s ORDER BY post_id", self::MARK, $mark ) ) );
	}

	/**
	 * Number of WPML switcher items saved in menus: items of an existing menu, not trashed (the
	 * statuses items() reads).
	 */
	private static function kept_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id"
				. " INNER JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID"
				. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = 'nav_menu'"
				. " WHERE m.meta_key = '_menu_item_type' AND m.meta_value = %s AND p.post_type = 'nav_menu_item' AND p.post_status NOT IN ( 'trash', 'auto-draft' )",
				self::WPML_TYPE
			)
		);
	}

	/**
	 * The menu and its translations (DeVorba tax_nav_menu group, read by term_taxonomy_id):
	 * [ term_id => term_taxonomy_id ], the menu first. Empty when the menu is gone.
	 */
	private static function menu_family( int $term_id ): array {
		global $wpdb;
		$tt_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = 'nav_menu'", $term_id ) );
		if ( $tt_id <= 0 ) {
			return array();
		}
		$out = array( $term_id => $tt_id );
		$row = Translations::row( 'tax_nav_menu', $tt_id );
		if ( null === $row ) {
			return $out;
		}
		$members = array();
		foreach ( Translations::group( (int) $row['group_id'] ) as $member ) {
			if ( 'tax_nav_menu' === $member['type'] && (int) $member['id'] !== $tt_id ) {
				$members[] = (int) $member['id'];
			}
		}
		if ( array() === $members ) {
			return $out;
		}
		$rows = $wpdb->get_results( "SELECT term_id, term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'nav_menu' AND term_taxonomy_id IN (" . implode( ',', $members ) . ') ORDER BY term_taxonomy_id', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integers.
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['term_id'] ] = (int) $r['term_taxonomy_id'];
		}
		return $out;
	}

	private static function menu_name( int $term_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->terms} WHERE term_id = %d", $term_id ) );
	}

	/**
	 * The items of a menu, in their order: ID, menu_order, post_status, url, type, mark (null
	 * without one).
	 */
	private static function items( int $tt_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.menu_order, p.post_status, u.meta_value AS url, t.meta_value AS type, m.meta_value AS mark FROM {$wpdb->posts} p"
				. " INNER JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID AND r.term_taxonomy_id = %d"
				. " LEFT JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = '_menu_item_url'"
				. " LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_menu_item_type'"
				. " LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s"
				. " WHERE p.post_type = 'nav_menu_item' AND p.post_status NOT IN ( 'trash', 'auto-draft' ) ORDER BY p.menu_order, p.ID",
				$tt_id,
				self::MARK
			),
			ARRAY_A
		);
	}

	/**
	 * Give a menu its switcher item. A menu that already has one (or a saved WPML switcher item)
	 * gets none; the item of this import is returned again.
	 *
	 * @return int The item of this import, or 0.
	 */
	private static function convert_menu( int $term_id, int $tt_id, string $position, string $mark ): int {
		global $wpdb;
		$items = self::items( $tt_id );
		$has   = false;
		foreach ( $items as $item ) {
			$url = null === $item['url'] ? '' : trim( (string) $item['url'] );
			if ( SwitcherMenu::URL === $url && null !== $item['mark'] && $mark === (string) $item['mark'] ) {
				// This import's item. Not published: its creation stopped half-way (see
				// create_item()), so it is completed now.
				return 'publish' === $item['post_status'] ? (int) $item['ID'] : self::fill_item( $term_id, (int) $item['ID'], (int) $item['menu_order'] );
			}
			if ( SwitcherMenu::URL === $url || self::WPML_TYPE === (string) $item['type'] ) {
				$has = true;
			}
		}
		if ( $has ) {
			return 0;
		}
		$orders = array_map( 'intval', array_column( $items, 'menu_order' ) );
		if ( 'before' === $position ) {
			if ( array() !== $items ) {
				// The others move down, so that the switcher (at 1) comes first.
				$shift = max( 1, 2 - min( $orders ) );
				$ids   = array_map( 'intval', array_column( $items, 'ID' ) );
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET menu_order = menu_order + %d WHERE ID IN (" . implode( ',', $ids ) . ')', $shift ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integers.
				foreach ( $ids as $id ) {
					clean_post_cache( $id );
				}
			}
			$at = 1;
		} else {
			$at = array() === $orders ? 1 : max( $orders ) + 1;
		}
		$id = self::create_item( $term_id, $at, $mark );
		return $id > 0 ? self::fill_item( $term_id, $id, $at ) : 0;
	}

	/**
	 * Create the switcher item as a draft in the menu, with the import's marker and the switcher
	 * URL written before any hook of another plugin can run: the post row and its meta are
	 * inserted directly (wp_insert_post() and add_post_meta() fire hooks before the marker would
	 * exist). Then the item is put in the menu (wp_set_object_terms() fires hooks, the marker is
	 * already there). Whatever stops the rest (a hook that throws, a timeout), the item is this
	 * import's: a batch run again finds and completes it, a cancel removes it.
	 *
	 * @return int The item, or 0.
	 */
	private static function create_item( int $term_id, int $at, string $mark ): int {
		global $wpdb;
		$now  = current_time( 'mysql' );
		$gmt  = current_time( 'mysql', true );
		$done = $wpdb->insert(
			$wpdb->posts,
			array(
				'post_author'       => get_current_user_id(),
				'post_date'         => $now,
				'post_date_gmt'     => $gmt,
				'post_modified'     => $now,
				'post_modified_gmt' => $gmt,
				'post_title'        => __( 'Languages', 'devorba' ),
				'post_content'      => '',
				'post_excerpt'      => '',
				'to_ping'           => '',
				'pinged'            => '',
				'post_content_filtered' => '',
				'post_status'       => 'draft',
				'comment_status'    => 'closed',
				'ping_status'       => 'closed',
				'post_type'         => 'nav_menu_item',
				'menu_order'        => $at,
			)
		);
		$id = $done ? (int) $wpdb->insert_id : 0;
		if ( $id <= 0 ) {
			return 0;
		}
		foreach ( array( self::MARK => $mark, '_menu_item_url' => SwitcherMenu::URL, '_menu_item_type' => 'custom' ) as $key => $value ) {
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $id,
					'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
		}
		clean_post_cache( $id );
		wp_cache_delete( $id, 'post_meta' );
		// Not checked: an item outside the menu is still found by marked() (cancel).
		wp_set_object_terms( $id, array( $term_id ), 'nav_menu' );
		return $id;
	}

	/**
	 * Complete a switcher item of this import (title, URL, class, published, its place) with the
	 * core API, which fires the hooks of a new menu item.
	 *
	 * @return int The item, or 0 when core refuses it.
	 */
	private static function fill_item( int $term_id, int $id, int $at ): int {
		$done = wp_update_nav_menu_item(
			$term_id,
			$id,
			array(
				'menu-item-title'    => __( 'Languages', 'devorba' ),
				'menu-item-url'      => SwitcherMenu::URL,
				'menu-item-type'     => 'custom',
				'menu-item-classes'  => self::ITEM_CLASS,
				'menu-item-status'   => 'publish',
				'menu-item-position' => max( 1, $at ),
			)
		);
		return is_wp_error( $done ) || (int) $done <= 0 ? 0 : $id;
	}
}
