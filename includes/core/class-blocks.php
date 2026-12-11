<?php
/**
 * Per-language block references, block templates and classic widgets, on the front end only:
 * - core/navigation, core/block and core/template-part references follow the current language;
 * - among database wp_template / wp_template_part posts that share a slug, the one in the
 *   current language wins, then the default language (file-based templates are never touched);
 * - classic widgets can be limited to one language (instance key `devorba_lang`, '' = all).
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Blocks {

	const WIDGET_KEY = 'devorba_lang';

	public static function init(): void {
		add_filter( 'render_block_data', array( __CLASS__, 'filter_block_data' ) );
		// get_block_template() returns a database template without any later filter,
		// so its lookup is short-circuited (filter exists since WordPress 5.9).
		add_filter( 'pre_get_block_template', array( __CLASS__, 'pre_get_block_template' ), 10, 3 );
		add_filter( 'get_block_templates', array( __CLASS__, 'filter_block_templates' ), 10, 3 );
		add_action( 'in_widget_form', array( __CLASS__, 'widget_form' ), 10, 3 );
		add_filter( 'widget_update_callback', array( __CLASS__, 'widget_update' ), 10, 4 );
		add_filter( 'widget_display_callback', array( __CLASS__, 'widget_display' ), 10, 3 );
	}

	/**
	 * Current language on a front-end request, null in admin/REST/etc. or when showing all languages.
	 */
	private static function front_language(): ?string {
		if ( ! Front::is_front_request() ) {
			return null;
		}
		$lang = Context::current();
		return Context::ALL === $lang ? null : $lang;
	}

	/* ---- block references ---- */

	/**
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public static function filter_block_data( $block ) {
		if ( ! is_array( $block ) || empty( $block['blockName'] ) || empty( $block['attrs'] ) ) {
			return $block;
		}
		$keys = array();
		if ( 'core/navigation' === $block['blockName'] || 'core/block' === $block['blockName'] ) {
			$keys = array( 'ref' );
		} elseif ( 'core/template-part' === $block['blockName'] ) {
			$keys = array( 'ref', 'id' );
		}
		if ( array() === $keys ) {
			return $block;
		}
		$lang = self::front_language();
		if ( null === $lang ) {
			return $block;
		}
		foreach ( $keys as $key ) {
			if ( isset( $block['attrs'][ $key ] ) && is_numeric( $block['attrs'][ $key ] ) ) {
				$new = self::published_translation( (int) $block['attrs'][ $key ], $lang );
				if ( null !== $new ) {
					$block['attrs'][ $key ] = $new;
				}
			}
		}
		return $block;
	}

	/**
	 * Translation of a post in $lang that is published and differs from the post itself.
	 */
	private static function published_translation( int $post_id, string $lang ): ?int {
		$new = Duplicator::translated_post( $post_id, $lang );
		return null !== $new && $new !== $post_id && 'publish' === get_post_status( $new ) ? $new : null;
	}

	/* ---- block templates ---- */

	/**
	 * Database templates of one type that share a slug and theme, current language first.
	 *
	 * @return \WP_Post[] Ranked best first (current language, default language, others).
	 */
	private static function ranked_candidates( string $type, string $slug, string $theme, string $lang ): array {
		$posts = get_posts(
			array(
				'post_type'        => $type,
				'post_name__in'    => array( $slug ),
				'post_status'      => array( 'publish' ),
				'posts_per_page'   => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'devorba_lang'     => 'all',
				'suppress_filters' => false,
				'tax_query'        => array(
					array(
						'taxonomy' => 'wp_theme',
						'field'    => 'name',
						'terms'    => $theme,
					),
				),
			)
		);
		return self::rank_posts( $posts, $type, $lang );
	}

	/**
	 * @param \WP_Post[] $posts
	 * @return \WP_Post[]
	 */
	private static function rank_posts( array $posts, string $type, string $lang ): array {
		$default = Settings::get()['default_language'];
		$scored  = array();
		foreach ( $posts as $i => $post ) {
			$row   = Translations::row( 'post_' . $type, (int) $post->ID );
			$plang = $row ? $row['lang'] : $default; // Untagged posts belong to the default language.
			$rank  = $plang === $lang ? 0 : ( $plang === $default ? 1 : 2 );
			$scored[] = array( $rank, $i, $post );
		}
		usort(
			$scored,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
			}
		);
		return array_map(
			static function ( $item ) {
				return $item[2];
			},
			$scored
		);
	}

	/**
	 * get_block_template(): when several database templates share the slug, return the best one.
	 *
	 * @param mixed  $template Null unless already resolved.
	 * @param mixed  $id       'theme//slug'.
	 * @param mixed  $type
	 * @return mixed
	 */
	public static function pre_get_block_template( $template, $id = '', $type = 'wp_template' ) {
		if ( null !== $template || ! is_string( $id ) || ! in_array( $type, array( 'wp_template', 'wp_template_part' ), true ) || ! function_exists( '_build_block_template_result_from_post' ) ) {
			return $template;
		}
		$lang  = self::front_language();
		$parts = explode( '//', $id, 2 );
		if ( null === $lang || 2 !== count( $parts ) ) {
			return $template;
		}
		$candidates = self::ranked_candidates( $type, $parts[1], $parts[0], $lang );
		if ( count( $candidates ) < 2 ) {
			return $template; // Zero or one: core resolves it (database or theme file).
		}
		$built = _build_block_template_result_from_post( $candidates[0] );
		return is_wp_error( $built ) ? $template : $built;
	}

	/**
	 * get_block_templates(): swap every database template for the best one of its slug (core
	 * limits the query to one post per requested slug, so the right language may be missing).
	 *
	 * @param mixed  $templates WP_Block_Template[].
	 * @param mixed  $query
	 * @param mixed  $type
	 * @return mixed
	 */
	public static function filter_block_templates( $templates, $query = array(), $type = '' ) {
		$lang = self::front_language();
		if ( null === $lang || ! is_array( $templates ) || ! in_array( $type, array( 'wp_template', 'wp_template_part' ), true ) || ! function_exists( '_build_block_template_result_from_post' ) ) {
			return $templates;
		}
		$seen = array();
		foreach ( $templates as $i => $template ) {
			if ( ! is_object( $template ) || empty( $template->wp_id ) ) {
				continue;
			}
			$key = $template->theme . '//' . $template->slug;
			if ( isset( $seen[ $key ] ) ) {
				unset( $templates[ $i ] );
				continue;
			}
			$seen[ $key ] = true;
			$candidates   = self::ranked_candidates( $type, (string) $template->slug, (string) $template->theme, $lang );
			if ( array() === $candidates || (int) $candidates[0]->ID === (int) $template->wp_id ) {
				continue;
			}
			$built = _build_block_template_result_from_post( $candidates[0] );
			if ( ! is_wp_error( $built ) ) {
				$templates[ $i ] = $built;
			}
		}
		return array_values( $templates );
	}

	/* ---- classic widgets ---- */

	/**
	 * in_widget_form: "Language" select.
	 *
	 * @param mixed $widget   WP_Widget.
	 * @param mixed $ret      Unused.
	 * @param mixed $instance Widget settings.
	 */
	public static function widget_form( $widget, $ret = null, $instance = array() ): void {
		if ( ! $widget instanceof \WP_Widget ) {
			return;
		}
		$current = is_array( $instance ) && isset( $instance[ self::WIDGET_KEY ] ) ? (string) $instance[ self::WIDGET_KEY ] : '';
		?>
		<p>
			<label for="<?php echo esc_attr( $widget->get_field_id( self::WIDGET_KEY ) ); ?>"><?php esc_html_e( 'Language', 'devorba' ); ?></label>
			<select class="widefat" id="<?php echo esc_attr( $widget->get_field_id( self::WIDGET_KEY ) ); ?>" name="<?php echo esc_attr( $widget->get_field_name( self::WIDGET_KEY ) ); ?>">
				<option value=""<?php selected( $current, '' ); ?>><?php esc_html_e( 'All languages', 'devorba' ); ?></option>
				<?php foreach ( devorba_active_languages() as $code => $language ) : ?>
					<option value="<?php echo esc_attr( $code ); ?>"<?php selected( $current, $code ); ?>><?php echo esc_html( $language['native'] ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php
	}

	/**
	 * widget_update_callback: keep only '' or an active language code.
	 *
	 * @param mixed $instance     Settings being saved.
	 * @param mixed $new_instance Submitted settings.
	 * @return mixed
	 */
	public static function widget_update( $instance, $new_instance = array(), $old_instance = array(), $widget = null ) {
		if ( ! is_array( $instance ) ) {
			return $instance;
		}
		$value = is_array( $new_instance ) && isset( $new_instance[ self::WIDGET_KEY ] ) ? sanitize_text_field( wp_unslash( (string) $new_instance[ self::WIDGET_KEY ] ) ) : '';
		$value = strtolower( $value );
		$instance[ self::WIDGET_KEY ] = array_key_exists( $value, devorba_active_languages() ) ? $value : '';
		return $instance;
	}

	/**
	 * widget_display_callback: hide a widget limited to another language (front end only).
	 *
	 * @param mixed $instance Widget settings.
	 * @return mixed Settings, or false to skip the widget.
	 */
	public static function widget_display( $instance, $widget = null, $args = array() ) {
		if ( ! is_array( $instance ) || empty( $instance[ self::WIDGET_KEY ] ) ) {
			return $instance;
		}
		$lang = self::front_language();
		if ( null !== $lang && (string) $instance[ self::WIDGET_KEY ] !== $lang ) {
			return false;
		}
		return $instance;
	}
}
