<?php
/**
 * The language switcher as a menu item.
 *
 * Classic menus: the "Language switcher" box of Appearance → Menus adds a custom link to
 * #devorba-switcher. Block themes: a navigation link with that URL. On the site the item becomes
 * the languages, with the look of Settings → Language switcher:
 * - list: one item per language, in its place;
 * - dropdown: the current language, with the others as its submenu.
 * Each language links to the translation of the current page (Switcher::items()).
 *
 * On a site migrated from WPML (or for an item the import created), with the WPML compatibility
 * on, the language items also get the classes of WPML's menu switcher (wpml-ls-item,
 * wpml-ls-menu-item, wpml-ls-item-{code}, wpml-ls-current-language, wpml-ls-first-item,
 * wpml-ls-last-item), so the theme's CSS for them keeps working. Other sites: unchanged.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class SwitcherMenu {

	/**
	 * URL of the menu item (or navigation link) that stands for the switcher.
	 */
	const URL = '#devorba-switcher';

	/**
	 * _menu_item_type of the language switcher items WPML saves in menus (shown as the DeVorbaWP
	 * switcher; the import keeps them). Here, not in the import, so a front request needs no
	 * import class.
	 */
	const WPML_ITEM_TYPE = 'wpml_ls_menu_item';

	/**
	 * Post meta of the switcher items the WPML import created (Import\SwitcherMenus::MARK). Here,
	 * not in the import, so a front request needs no import class.
	 */
	const IMPORT_MARK = '_devorba_import_switcher';

	/**
	 * Switcher entries of this request, by request key (see entries()).
	 *
	 * @var array
	 */
	private static $memo = array();

	public static function init(): void {
		add_action( 'admin_head-nav-menus.php', array( __CLASS__, 'add_meta_box' ) );
		add_filter( 'wp_nav_menu_objects', array( __CLASS__, 'menu_objects' ), 20 );
		add_filter( 'nav_menu_link_attributes', array( __CLASS__, 'link_attributes' ), 10, 2 );
		add_filter( 'nav_menu_item_title', array( __CLASS__, 'item_title' ), 10, 2 );
		add_filter( 'render_block_data', array( __CLASS__, 'remember_navigation' ), 10, 1 );
		add_filter( 'block_core_navigation_render_inner_blocks', array( __CLASS__, 'navigation_inner_blocks' ) );
		add_filter( 'render_block', array( __CLASS__, 'render_navigation_link' ), 10, 3 );
	}

	/* ------------------------------------------------------- Appearance → Menus */

	public static function add_meta_box(): void {
		add_meta_box( 'devorba-switcher', __( 'Language switcher', 'devorba' ), array( __CLASS__, 'meta_box' ), 'nav-menus', 'side', 'default' );
	}

	/**
	 * The box: one checkbox and "Add to Menu", wired the way nav-menu.js adds selected items
	 * (button #submit-{box id}, checked inputs of .tabs-panel-active .categorychecklist).
	 */
	public static function meta_box(): void {
		$label = __( 'Languages', 'devorba' );
		?>
		<div id="devorba-switcher-box" class="posttypediv">
			<p class="howto"><?php esc_html_e( 'Adds the languages to the menu: each one links to the translation of the page being read. Its look is set in DeVorbaWP → Settings → Language switcher.', 'devorba' ); ?></p>
			<div class="tabs-panel tabs-panel-active">
				<ul class="categorychecklist form-no-clear">
					<li>
						<label class="menu-item-title">
							<input type="checkbox" class="menu-item-checkbox" name="menu-item[-1][menu-item-object-id]" value="-1" checked="checked" />
							<?php echo esc_html( $label ); ?>
						</label>
						<input type="hidden" class="menu-item-type" name="menu-item[-1][menu-item-type]" value="custom" />
						<input type="hidden" class="menu-item-title" name="menu-item[-1][menu-item-title]" value="<?php echo esc_attr( $label ); ?>" />
						<input type="hidden" class="menu-item-url" name="menu-item[-1][menu-item-url]" value="<?php echo esc_attr( self::URL ); ?>" />
						<input type="hidden" class="menu-item-classes" name="menu-item[-1][menu-item-classes]" value="devorba-menu-switcher" />
					</li>
				</ul>
			</div>
			<p class="button-controls wp-clearfix">
				<span class="add-to-menu">
					<input type="submit" class="button submit-add-to-menu right" value="<?php esc_attr_e( 'Add to Menu', 'devorba' ); ?>" name="add-devorba-switcher-menu-item" id="submit-devorba-switcher-box" />
					<span class="spinner"></span>
				</span>
			</p>
		</div>
		<?php
	}

	/* ------------------------------------------------------------ classic menus */

	/**
	 * A link to #devorba-switcher, or a language switcher item saved by WPML (its type is
	 * WPML_ITEM_TYPE): shown as the DeVorbaWP switcher, nothing is written.
	 *
	 * @param mixed $item Menu item object.
	 */
	private static function is_switcher_item( $item ): bool {
		return is_object( $item ) && (
			( isset( $item->url ) && self::URL === trim( (string) $item->url ) )
			|| ( isset( $item->type ) && self::WPML_ITEM_TYPE === $item->type )
		);
	}

	/**
	 * Switcher entries of the current request, with the options of the settings; computed once per
	 * request (language, queried object, URL) for every menu and navigation that shows them.
	 *
	 * @return array{0: array, 1: array} Entries (the current one marked active) and options.
	 */
	private static function entries(): array {
		$options = Switcher::options( array() );
		$object  = get_queried_object();
		$key     = implode(
			'|',
			array(
				Context::current(),
				is_object( $object ) ? get_class( $object ) . ':' . (string) get_queried_object_id() : '',
				isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only a cache key.
				$options['skip_missing'] ? '1' : '0',
				(string) Settings::generation(),
			)
		);
		// The flag style (assets/switcher.css), printed in the footer when asked for in the body.
		wp_enqueue_style( 'devorba-switcher' );
		if ( ! isset( self::$memo[ $key ] ) ) {
			self::$memo = array( $key => Switcher::items( array( 'skip_missing' => $options['skip_missing'] ) ) );
		}
		return array( self::$memo[ $key ], $options );
	}

	/**
	 * Replace every switcher item of a menu with the languages.
	 *
	 * @param mixed $items Sorted menu items (wp_nav_menu()).
	 * @return mixed
	 */
	public static function menu_objects( $items ) {
		if ( ! is_array( $items ) ) {
			return $items;
		}
		$found = false;
		foreach ( $items as $item ) {
			if ( self::is_switcher_item( $item ) ) {
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			return $items;
		}
		list( $entries, $options ) = self::entries();

		$out = array();
		foreach ( $items as $item ) {
			if ( ! self::is_switcher_item( $item ) ) {
				$out[] = $item;
				continue;
			}
			foreach ( self::language_items( $item, $entries, $options ) as $language_item ) {
				$out[] = $language_item;
			}
		}
		// wp_nav_menu() numbers the sorted items from 1.
		$sorted = array();
		foreach ( $out as $i => $item ) {
			$item->menu_order   = $i + 1;
			$sorted[ $i + 1 ] = $item;
		}
		return $sorted;
	}

	/**
	 * Menu items for the languages, made from the switcher item (so they keep its parent, target,
	 * classes...). List: one per language. Dropdown: the current language, then the others as its
	 * children.
	 *
	 * @param object $item    The switcher item.
	 * @param array  $entries Switcher::items().
	 * @param array  $options Switcher::options().
	 * @return object[]
	 */
	private static function language_items( $item, array $entries, array $options ): array {
		if ( Switcher::is_empty( $entries, $options ) ) {
			return array();
		}
		$dropdown = 'dropdown' === $options['style'];
		$current  = null;
		foreach ( $entries as $entry ) {
			if ( $entry['active'] ) {
				$current = $entry;
			}
		}
		if ( $dropdown && null === $current && array() !== $entries ) {
			$current = $entries[0];
		}

		$out    = array();
		$parent = null;
		if ( $dropdown && null !== $current ) {
			$parent = self::language_item( $item, $current, $options, (int) $item->db_id );
			$out[]  = $parent;
		}
		foreach ( $entries as $entry ) {
			if ( $dropdown ) {
				if ( $entry['code'] === $current['code'] ) {
					continue;
				}
				$child                   = self::language_item( $item, $entry, $options, 0 );
				$child->menu_item_parent = (string) $parent->db_id;
				$out[]                   = $child;
				continue;
			}
			if ( $entry['active'] && ! $options['current'] ) {
				continue;
			}
			$out[] = self::language_item( $item, $entry, $options, 0 );
		}
		if ( null !== $parent && count( $out ) > 1 ) {
			$parent->classes[] = 'menu-item-has-children';
		}
		if ( array() !== $out && self::wants_wpml_classes( $item ) ) {
			$last = count( $out ) - 1;
			foreach ( $out as $i => $copy ) {
				$copy->classes[] = 'wpml-ls-item';
				$copy->classes[] = 'wpml-ls-menu-item';
				$copy->classes[] = 'wpml-ls-item-' . $copy->devorba_language;
				if ( $copy->current ) {
					$copy->classes[] = 'wpml-ls-current-language';
				}
				if ( 0 === $i ) {
					$copy->classes[] = 'wpml-ls-first-item';
				}
				if ( $last === $i ) {
					$copy->classes[] = 'wpml-ls-last-item';
				}
			}
		}
		return $out;
	}

	/**
	 * Whether the language items of $item get WPML's menu switcher classes: the WPML compatibility
	 * is on, and the site was migrated from WPML or the item comes from WPML (saved by WPML, or
	 * created by the import). Read only for a menu with a switcher item; the migration marker is
	 * autoloaded (no query).
	 *
	 * @param object $item The switcher item.
	 */
	private static function wants_wpml_classes( $item ): bool {
		if ( ! \DeVorba\Compat\Wpml\Module::enabled() ) {
			return false;
		}
		if ( isset( wp_load_alloptions()[ \DeVorba\Import\Checks::MIGRATED_OPTION ] ) || ( isset( $item->type ) && self::WPML_ITEM_TYPE === $item->type ) ) {
			return true;
		}
		$id = isset( $item->db_id ) ? (int) $item->db_id : ( isset( $item->ID ) ? (int) $item->ID : 0 );
		return $id > 0 && '' !== (string) get_post_meta( $id, self::IMPORT_MARK, true );
	}

	/**
	 * One language as a copy of the switcher item.
	 *
	 * @param object $item    The switcher item.
	 * @param array  $entry   Switcher entry.
	 * @param array  $options Switcher::options().
	 * @param int    $db_id   Its db_id: the switcher item's for a dropdown parent (its children
	 *                        point at it), else 0 (nothing hangs below it).
	 */
	private static function language_item( $item, array $entry, array $options, int $db_id ) {
		$copy                     = clone $item;
		$copy->ID                 = $item->ID . '-' . $entry['code'];
		$copy->db_id              = $db_id;
		// Plain text: some theme walkers escape the title. The flag is added by item_title().
		$copy->title              = Switcher::label_text( $entry, $options );
		$copy->devorba_label      = Switcher::label_html( $entry, $options );
		$copy->attr_title         = '';
		$copy->url                = $entry['url'];
		$copy->current            = (bool) $entry['active'];
		$copy->current_item_parent   = false;
		$copy->current_item_ancestor = false;
		$copy->devorba_language   = $entry['code'];
		$copy->devorba_names      = $options['names'];
		$copy->devorba_native     = (string) $entry['native'];
		$copy->devorba_short      = Switcher::short_label( $entry );
		$classes                  = array_values(
			array_filter(
				(array) $item->classes,
				static function ( $class ) {
					return ! in_array( $class, array( 'current-menu-item', 'current_page_item', 'menu-item-has-children', 'current-menu-parent', 'current-menu-ancestor' ), true );
				}
			)
		);
		$classes[] = 'devorba-menu-language';
		$classes[] = 'devorba-menu-language-' . $entry['code'];
		if ( $entry['active'] ) {
			$classes[] = 'current-menu-item';
		}
		if ( $entry['missing'] ) {
			$classes[] = 'devorba-menu-language--missing';
		}
		$copy->classes = $classes;
		return $copy;
	}

	/**
	 * hreflang and lang on the links of the languages (WordPress adds aria-current to the current one).
	 *
	 * @param mixed $atts Link attributes.
	 * @param mixed $item Menu item.
	 * @return mixed
	 */
	public static function link_attributes( $atts, $item ) {
		if ( ! is_array( $atts ) || ! is_object( $item ) || empty( $item->devorba_language ) ) {
			return $atts;
		}
		$atts['hreflang'] = (string) $item->devorba_language;
		$names = $item->devorba_names ?? 'native';
		if ( 'native' === $names || 'code' === $names ) {
			$atts['lang'] = (string) $item->devorba_language;
		}
		if ( 'code' === $names && ! empty( $item->devorba_short ) ) {
			// The short code is shown; the accessible name starts with it, then the full name.
			$atts['aria-label'] = (string) $item->devorba_short;
			$atts['title']      = (string) $item->devorba_native;
		}
		return $atts;
	}

	/**
	 * The flag and the marked-up name(s) of a language item, for walkers that apply the
	 * nav_menu_item_title filter (Walker_Nav_Menu does); the others print the plain title.
	 *
	 * @param mixed $title Item title.
	 * @param mixed $item  Menu item.
	 * @return mixed
	 */
	public static function item_title( $title, $item ) {
		return is_object( $item ) && ! empty( $item->devorba_label ) ? (string) $item->devorba_label : $title;
	}

	/* ------------------------------------------------------------- block themes */

	/**
	 * Attribute of the navigation blocks made for a language: [ code, current, lang attribute,
	 * accessible name ('' unless the short code is shown), native name (its tooltip) ].
	 */
	const BLOCK_ATTR = 'devorbaLanguage';

	/**
	 * Attributes (with their defaults) of the Navigation block being rendered: the context core
	 * gives the inner blocks of a Navigation stored in a wp_navigation post or of its fallback.
	 *
	 * @var array|null
	 */
	private static $navigation = null;

	/**
	 * @param mixed $block Parsed block.
	 */
	private static function is_switcher_block( $block ): bool {
		return is_array( $block ) && isset( $block['blockName'], $block['attrs']['url'] )
			&& in_array( $block['blockName'], array( 'core/navigation-link', 'core/navigation-submenu' ), true )
			&& self::URL === trim( (string) $block['attrs']['url'] );
	}

	/**
	 * Remember the attributes of each Navigation block before it renders (Navigation blocks do
	 * not nest, so the last one is the one whose inner blocks navigation_inner_blocks() gets).
	 *
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public static function remember_navigation( $block ) {
		if ( is_array( $block ) && isset( $block['blockName'] ) && 'core/navigation' === $block['blockName'] ) {
			$type             = \WP_Block_Type_Registry::get_instance()->get_registered( 'core/navigation' );
			$attrs            = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			self::$navigation = null === $type ? $attrs : $type->prepare_attributes_for_render( $attrs );
		}
		return $block;
	}

	/**
	 * The inner blocks of a Navigation (inline, stored in a wp_navigation post, or its fallback),
	 * with each switcher link replaced by real navigation blocks: language links (list) or a
	 * core/navigation-submenu holding them (dropdown). Core then sees the submenu (and adds its
	 * Interactivity directives) and gives it the Navigation's context (openSubmenusOnClick,
	 * submenuVisibility...).
	 *
	 * @param mixed $inner_blocks WP_Block_List.
	 * @return mixed
	 */
	public static function navigation_inner_blocks( $inner_blocks ) {
		if ( ! $inner_blocks instanceof \WP_Block_List || null === self::$navigation ) {
			return $inner_blocks;
		}
		$parsed = array();
		foreach ( $inner_blocks as $block ) {
			$parsed[] = $block->parsed_block;
		}
		$found  = false;
		$parsed = self::replace_switcher_blocks( $parsed, $found );
		if ( ! $found ) {
			return $inner_blocks;
		}
		// The context core gives the inner blocks of a stored Navigation: its attributes.
		return new \WP_Block_List( $parsed, self::$navigation );
	}

	/**
	 * Parsed blocks with every switcher link (at any depth) replaced by language_blocks().
	 *
	 * @param array $blocks Parsed blocks.
	 * @param bool  $found  Set to true when a switcher link was found.
	 */
	private static function replace_switcher_blocks( array $blocks, bool &$found ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( self::is_switcher_block( $block ) ) {
				$found = true;
				foreach ( self::language_blocks( $block ) as $language_block ) {
					$out[] = $language_block;
				}
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$inner    = array();
				$content  = array();
				$index    = 0;
				$children = $block['innerBlocks'];
				foreach ( (array) $block['innerContent'] as $chunk ) {
					if ( null !== $chunk ) {
						$content[] = $chunk;
						continue;
					}
					$child = $children[ $index++ ] ?? null;
					if ( null === $child ) {
						continue;
					}
					foreach ( self::replace_switcher_blocks( array( $child ), $found ) as $replaced ) {
						$inner[]   = $replaced;
						$content[] = null;
					}
				}
				$block['innerBlocks']  = $inner;
				$block['innerContent'] = $content;
			}
			$out[] = $block;
		}
		return $out;
	}

	/**
	 * The navigation blocks (parsed) that stand for the languages in place of a switcher link. The
	 * link's settings (class, new tab, rel, title, description) go to each of them.
	 *
	 * @param array $block The switcher link (parsed).
	 * @return array[]
	 */
	private static function language_blocks( array $block ): array {
		list( $entries, $options ) = self::entries();
		if ( Switcher::is_empty( $entries, $options ) ) {
			return array();
		}
		$keep = array_intersect_key( (array) $block['attrs'], array_flip( array( 'className', 'opensInNewTab', 'rel', 'title', 'description' ) ) );

		if ( 'dropdown' !== $options['style'] ) {
			$out = array();
			foreach ( $entries as $entry ) {
				if ( $entry['active'] && ! $options['current'] ) {
					continue;
				}
				$out[] = self::parsed_language( 'core/navigation-link', $entry, $options, $keep, array() );
			}
			return $out;
		}

		$current = null;
		foreach ( $entries as $entry ) {
			if ( $entry['active'] ) {
				$current = $entry;
			}
		}
		if ( null === $current ) {
			$current = $entries[0];
		}
		$children = array();
		foreach ( $entries as $entry ) {
			if ( $entry['code'] !== $current['code'] ) {
				$children[] = self::parsed_language( 'core/navigation-link', $entry, $options, $keep, array() );
			}
		}
		if ( array() === $children ) {
			return array( self::parsed_language( 'core/navigation-link', $current, $options, $keep, array() ) );
		}
		return array( self::parsed_language( 'core/navigation-submenu', $current, $options, $keep, $children ) );
	}

	/**
	 * A navigation link or submenu (parsed) for one language.
	 *
	 * @param string $name     Block name.
	 * @param array  $entry    Switcher entry.
	 * @param array  $options  Switcher::options().
	 * @param array  $keep     Attributes of the switcher link.
	 * @param array  $children Inner blocks (submenu).
	 */
	private static function parsed_language( string $name, array $entry, array $options, array $keep, array $children ): array {
		return array(
			'blockName'    => $name,
			'attrs'        => array_merge(
				$keep,
				array(
					'label'          => Switcher::label_html( $entry, $options ),
					'url'            => $entry['url'],
					'kind'           => 'custom',
					self::BLOCK_ATTR => array( $entry['code'], (bool) $entry['active'], in_array( $options['names'], array( 'native', 'code' ), true ), 'code' === $options['names'] ? Switcher::short_label( $entry ) : '', (string) $entry['native'] ),
				)
			),
			'innerBlocks'  => $children,
			'innerHTML'    => '',
			'innerContent' => array_fill( 0, count( $children ), null ),
		);
	}

	/**
	 * Rendered blocks: a switcher link outside a Navigation's inner blocks (rendered on its own,
	 * or nested where navigation_inner_blocks() did not reach) becomes the language blocks,
	 * rendered in its context; a language block gets hreflang, lang, aria-current and its classes.
	 *
	 * @param mixed $content  Rendered block.
	 * @param mixed $block    Parsed block.
	 * @param mixed $instance WP_Block.
	 * @return mixed
	 */
	public static function render_navigation_link( $content, $block, $instance = null ) {
		if ( is_array( $block ) && isset( $block['blockName'] ) && 'core/navigation' === $block['blockName'] ) {
			self::$navigation = null; // Its inner blocks are done.
			return $content;
		}
		if ( is_array( $block ) && isset( $block['attrs'][ self::BLOCK_ATTR ] ) && is_array( $block['attrs'][ self::BLOCK_ATTR ] ) ) {
			return self::mark_language( (string) $content, $block['attrs'][ self::BLOCK_ATTR ] );
		}
		if ( ! self::is_switcher_block( $block ) ) {
			return $content;
		}
		$context = $instance instanceof \WP_Block ? $instance->context : array();
		$html    = '';
		foreach ( self::language_blocks( $block ) as $language_block ) {
			$html .= ( new \WP_Block( $language_block, $context ) )->render();
		}
		return $html;
	}

	/**
	 * Mark the first navigation item of $html (the block's own <li> and its link) as language
	 * $language: [ code, current, lang attribute, accessible name, tooltip ].
	 *
	 * @param string $html     Rendered navigation link or submenu.
	 * @param array  $language Value of BLOCK_ATTR.
	 */
	private static function mark_language( string $html, array $language ): string {
		$code    = isset( $language[0] ) ? (string) $language[0] : '';
		$current = ! empty( $language[1] );
		if ( '' === $code ) {
			return $html;
		}
		$tags = new \WP_HTML_Tag_Processor( $html );
		if ( ! $tags->next_tag( array( 'tag_name' => 'LI' ) ) ) {
			return $html;
		}
		$tags->add_class( 'devorba-menu-language' );
		$tags->add_class( 'devorba-menu-language-' . $code );
		if ( $current ) {
			$tags->add_class( 'current-menu-item' );
		}
		// Its own link: the first link or toggle button, before any nested item.
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			if ( 'LI' === $tag || 'UL' === $tag ) {
				break;
			}
			if ( 'A' === $tag && $tags->has_class( 'wp-block-navigation-item__content' ) ) {
				$tags->set_attribute( 'hreflang', $code );
				if ( ! empty( $language[2] ) ) {
					$tags->set_attribute( 'lang', $code );
				}
				if ( ! empty( $language[3] ) ) {
					$tags->set_attribute( 'aria-label', (string) $language[3] );
					$tags->set_attribute( 'title', (string) ( $language[4] ?? '' ) );
				}
				if ( $current ) {
					$tags->set_attribute( 'aria-current', 'page' );
				}
				break;
			}
		}
		return $tags->get_updated_html();
	}
}
