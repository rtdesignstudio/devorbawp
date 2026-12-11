<?php
/**
 * Appearance > Menus: the Pages, Posts and other post type boxes list the content of the admin
 * working language (the admin bar language; every language with "All languages"), as WPML does,
 * and a notice explains how menus are translated.
 *
 * Core runs those box queries with suppress_filters, which leaves out the language filter of
 * Query; the box object's _default_query turns the filters back on for translatable types. The
 * taxonomy boxes (get_terms()) are language-filtered already.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Core\Context;

defined( 'ABSPATH' ) || exit;

class NavMenus {

	public static function init(): void {
		// After core's _wp_nav_menu_meta_box_object(), which replaces the _default_query of pages.
		add_filter( 'nav_menu_meta_box_object', array( __CLASS__, 'box_object' ), 20 );
		add_action( 'load-nav-menus.php', array( __CLASS__, 'on_load' ) );
	}

	public static function on_load(): void {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * @param mixed $object Post type or taxonomy object of a menu box.
	 * @return mixed
	 */
	public static function box_object( $object ) {
		if ( $object instanceof \WP_Post_Type && devorba_is_translatable_post_type( $object->name ) ) {
			$object                 = clone $object;
			$default                = isset( $object->_default_query ) ? (array) $object->_default_query : array();
			$object->_default_query = array_merge( $default, array( 'suppress_filters' => false ) );
		}
		return $object;
	}

	/**
	 * How menus are translated, and which language the boxes list.
	 */
	public static function notice(): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		$lang = Context::current();
		$text = Context::ALL === $lang
			? __( 'The boxes on the left list the content of every language. Choose a language in the admin bar to list only its content.', 'devorba' )
			/* translators: %s: language name. */
			: sprintf( __( 'The boxes on the left list the content in %s, the language chosen in the admin bar.', 'devorba' ), Admin::language_label( $lang ) );
		echo '<div class="notice notice-info devorba-menus-notice"><p><strong>' . esc_html__( 'Menus are translated automatically.', 'devorba' ) . '</strong> '
			. esc_html__( 'On the site, a menu that has no version in the visitor\'s language shows, for each page or post it links to, the title and link of its translation; items without a translation are left out. Custom links stay as they are.', 'devorba' )
			. ' ' . esc_html( $text ) . '</p><p>'
			. sprintf(
				/* translators: %s: PHP code. */
				esc_html__( 'For a different menu in a language, the menu must be linked as the translation of the assigned one. Menus imported from WPML are linked already; otherwise create the linked copy with %s and edit its items.', 'devorba' ),
				'<code>devorba_duplicate_term( $menu_id, \'nav_menu\', \'en\' )</code>'
			)
			. '</p></div>';
	}
}
