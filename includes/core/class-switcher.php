<?php
/**
 * Language switcher: data, HTML, shortcode and block.
 *
 * @package DeVorba
 */

namespace DeVorba\Core;

defined( 'ABSPATH' ) || exit;

class Switcher {

	public static function init(): void {
		add_shortcode( 'devorba_switcher', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
	}

	public static function register_assets(): void {
		wp_register_style( 'devorba-switcher', DEVORBA_URL . 'assets/switcher.css', array(), DEVORBA_VERSION );
		wp_register_script(
			'devorba-switcher-editor',
			DEVORBA_URL . 'blocks/switcher/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
			DEVORBA_VERSION,
			true
		);
		wp_set_script_translations( 'devorba-switcher-editor', 'devorba', DEVORBA_PATH . 'languages' );
		// The dropdown that opens on hover (and focus, tap, Escape): loaded only where one is shown.
		wp_register_script(
			'devorba-switcher-hover',
			DEVORBA_URL . 'assets/switcher-hover.js',
			array(),
			DEVORBA_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	public static function register_block(): void {
		register_block_type(
			DEVORBA_PATH . 'blocks/switcher',
			array( 'render_callback' => array( __CLASS__, 'render_block' ) )
		);
	}

	/**
	 * Block render callback (loads blocks/switcher/render.php).
	 *
	 * @param array $attributes Block attributes.
	 */
	public static function render_block( $attributes ): string {
		ob_start();
		require DEVORBA_PATH . 'blocks/switcher/render.php';
		return (string) ob_get_clean();
	}

	/**
	 * [devorba_switcher style="list|dropdown" skip_missing="0|1" flags="0|1" names="native|current|both"
	 * current="0|1" open="click|hover"]. An attribute left out takes its value from the switcher settings.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'style'        => null,
				'skip_missing' => null,
				'flags'        => null,
				'names'        => null,
				'current'      => null,
				'open'         => null,
			),
			is_array( $atts ) ? $atts : array(),
			'devorba_switcher'
		);
		$args = array();
		foreach ( $atts as $key => $value ) {
			if ( null === $value ) {
				continue;
			}
			$args[ $key ] = in_array( $key, array( 'skip_missing', 'flags', 'current' ), true )
				? filter_var( $value, FILTER_VALIDATE_BOOLEAN )
				: (string) $value;
		}
		return self::render( $args );
	}

	/**
	 * Display options of a switcher: $args as given, with the switcher settings for each option
	 * that is missing, null or not valid (style, flags, names, current, skip_missing). Other args
	 * are kept.
	 *
	 * @param array $args Switcher arguments.
	 */
	public static function options( array $args ): array {
		$settings = Settings::get();
		$out      = $args;

		$style        = isset( $args['style'] ) ? (string) $args['style'] : '';
		$out['style'] = in_array( $style, Settings::SWITCHER_LAYOUTS, true ) ? $style : $settings['switcher_layout'];
		$out['flags'] = isset( $args['flags'] ) ? (bool) $args['flags'] : ! empty( $settings['switcher_flags'] );
		$names        = isset( $args['names'] ) ? (string) $args['names'] : '';
		$out['names'] = in_array( $names, Settings::SWITCHER_NAME_MODES, true ) ? $names : $settings['switcher_names'];
		$out['current']      = isset( $args['current'] ) ? (bool) $args['current'] : ! empty( $settings['switcher_current'] );
		$out['skip_missing'] = isset( $args['skip_missing'] ) ? (bool) $args['skip_missing'] : ! empty( $settings['switcher_skip_missing'] );
		$open                = isset( $args['open'] ) ? (string) $args['open'] : '';
		$out['open']         = in_array( $open, Settings::SWITCHER_DROPDOWN_OPEN, true ) ? $open : $settings['switcher_dropdown_open'];
		return $out;
	}

	/**
	 * Switcher entries for the current request. Each language links to the published
	 * translation of the queried object, or to its own home when there is none.
	 *
	 * @param array $args skip_missing (bool), order ('settings').
	 */
	public static function items( array $args = array() ): array {
		$args = array_merge(
			array(
				'skip_missing' => false,
				'order'        => 'settings',
			),
			$args
		);
		$urls = self::request_urls();
		$current = Context::current();
		if ( Context::ALL === $current ) {
			$current = devorba_default_language();
		}
		// A search is repeated in the other language: the words are kept (as with WPML).
		$search = is_search() ? get_search_query( false ) : '';
		$items  = array();
		foreach ( devorba_active_languages() as $code => $language ) {
			$home    = devorba_home_url( $code );
			$home    = '' === $search ? $home : add_query_arg( 's', rawurlencode( $search ), $home );
			$missing = null !== $urls && ! isset( $urls[ $code ] );
			// The language being read is never skipped (an untranslated static front page shown
			// under its prefix): themes render it as the current item.
			if ( $missing && $args['skip_missing'] && $code !== $current ) {
				continue;
			}
			$items[] = array(
				'code'     => $code,
				'name'     => $language['name'],
				'native'   => $language['native'],
				'locale'   => $language['locale'],
				'url'      => isset( $urls[ $code ] ) ? $urls[ $code ] : $home,
				'active'   => $code === $current,
				'missing'  => $missing,
				'flag_url' => self::flag_url( $code ),
			);
		}
		/**
		 * Filter the language switcher entries.
		 *
		 * @param array $items Entries.
		 * @param array $args  Arguments.
		 */
		return (array) apply_filters( 'devorba/switcher_items', $items, $args );
	}

	/**
	 * Published translation URLs of the queried object (code => url), or of the date, author or
	 * post type archive in the languages that have posts in it, or of a static front page; null
	 * when the request has no per-language counterpart (latest-posts front page, search, 404...).
	 */
	private static function request_urls(): ?array {
		if ( is_front_page() ) {
			// A static front page: the languages that have it translated (0.9.1), as for any page.
			return Front::front_page_urls();
		}
		if ( is_404() || is_search() ) {
			return null;
		}
		$urls = Front::element_urls( get_queried_object() );
		// Date, author and post type archives: the languages that have posts in them.
		return null === $urls ? Front::archive_urls() : $urls;
	}

	/**
	 * URL of the flag image of a language (language code -> country -> assets/flags/{country}.svg),
	 * or '' when the language is unknown or its flag file is missing.
	 */
	public static function flag_url( string $code ): string {
		$language = Languages::get( $code );
		$country  = null === $language ? '' : $language['country'];
		if ( 1 !== preg_match( '/^[a-z]{2}(-[a-z]{2,3})?$/', $country ) || ! is_readable( DEVORBA_PATH . 'assets/flags/' . $country . '.svg' ) ) {
			return '';
		}
		return DEVORBA_URL . 'assets/flags/' . $country . '.svg';
	}

	/**
	 * Switcher HTML.
	 *
	 * @param array $args style ('list'|'dropdown'), skip_missing, flags, names
	 *                    ('native'|'current'|'both'), current (show the current language), open
	 *                    ('click'|'hover', for the dropdown), order.
	 *                    Each display option left out comes from the switcher settings.
	 */
	public static function render( array $args = array() ): string {
		$args  = self::options( $args );
		$style = $args['style'];
		$items = self::items( $args );
		if ( array() === $items ) {
			return '';
		}
		wp_enqueue_style( 'devorba-switcher' );

		$list        = '';
		$active_html = '';
		$active_name = '';
		foreach ( $items as $item ) {
			$inner = self::label_html( $item, $args );
			if ( $item['active'] ) {
				$active_html = $inner;
				$active_name = 'code' === $args['names'] && '' !== self::short_label( $item ) ? ' aria-label="' . esc_attr( self::short_label( $item ) ) . '" title="' . esc_attr( (string) $item['native'] ) . '"' : '';
				if ( ! $args['current'] ) {
					continue;
				}
			}
			$classes = 'devorba-switcher__item' . ( $item['active'] ? ' is-active' : '' ) . ( $item['missing'] ? ' is-missing' : '' );
			$list   .= '<li class="' . esc_attr( $classes ) . '"><a href="' . esc_url( $item['url'] ) . '" hreflang="' . esc_attr( $item['code'] ) . '"'
				. self::name_attributes( $item, $args )
				. ( $item['active'] ? ' aria-current="true"' : '' ) . '>' . $inner . '</a></li>';
		}
		// Nothing to switch to: no other language, and the current one is not shown.
		if ( '' === $list ) {
			return '';
		}
		$list = '<ul class="devorba-switcher__list">' . $list . '</ul>';

		$label = esc_attr__( 'Language', 'devorba' );
		if ( 'dropdown' === $style ) {
			if ( '' === $active_html ) {
				$active_html = esc_html__( 'Language', 'devorba' );
			}
			if ( 'hover' === $args['open'] ) {
				wp_enqueue_script( 'devorba-switcher-hover' );
				return '<nav class="devorba-switcher devorba-switcher--dropdown devorba-switcher--hover" aria-label="' . $label . '"><details class="devorba-switcher__details"><summary class="devorba-switcher__summary"' . $active_name . '>' . $active_html . '</summary>' . $list . '</details></nav>';
			}
			return '<nav class="devorba-switcher devorba-switcher--dropdown" aria-label="' . $label . '"><details class="devorba-switcher__details"><summary class="devorba-switcher__summary"' . $active_name . '>' . $active_html . '</summary>' . $list . '</details></nav>';
		}
		return '<nav class="devorba-switcher devorba-switcher--list" aria-label="' . $label . '">' . $list . '</nav>';
	}

	/**
	 * Attributes of a language link that come from the names shown: lang when the text is in that
	 * language (native name, short code), and with the short code the native name as its
	 * accessible name and tooltip. With a leading space, escaped.
	 *
	 * @param array $item    Entry of items().
	 * @param array $options Options of options().
	 */
	public static function name_attributes( array $item, array $options ): string {
		$names = isset( $options['names'] ) ? (string) $options['names'] : 'native';
		$code  = esc_attr( (string) $item['code'] );
		if ( 'native' === $names ) {
			return ' lang="' . $code . '"';
		}
		if ( 'code' === $names ) {
			$label = self::short_label( $item );
			return ' lang="' . $code . '"' . ( '' === $label ? '' : ' aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( (string) $item['native'] ) . '"' );
		}
		return '';
	}

	/**
	 * Accessible name of a language shown by its short code: the visible code first, so voice
	 * control finds it (WCAG 2.5.3), then the native name: "Zh – 中文". '' without a native name.
	 *
	 * @param array $item Entry of items() (code, native).
	 */
	public static function short_label( array $item ): string {
		$native = trim( (string) ( $item['native'] ?? '' ) );
		if ( '' === $native ) {
			return '';
		}
		return self::short_name( (string) $item['code'], array_keys( devorba_active_languages() ) ) . ' – ' . $native;
	}

	/**
	 * Short name of a language: its code with a capital first letter, of the part before a hyphen
	 * ("Ro", "Zh" for zh-hans); when another of $codes has the same first part (pt and pt-br),
	 * the whole code with the rest uppercased ("Pt-BR").
	 *
	 * The collisions are looked for among all the active languages, not only those a given
	 * switcher shows (one hiding the current language or the missing ones): a language keeps the
	 * same short name on every page and in every switcher.
	 *
	 * @param string   $code  Language code.
	 * @param string[] $codes The codes shown with it (the active languages).
	 */
	public static function short_name( string $code, array $codes ): string {
		$parts = explode( '-', strtolower( $code ), 2 );
		$first = ucfirst( $parts[0] );
		if ( ! isset( $parts[1] ) ) {
			return $first;
		}
		foreach ( $codes as $other ) {
			$other = strtolower( (string) $other );
			if ( $other !== strtolower( $code ) && explode( '-', $other, 2 )[0] === $parts[0] ) {
				return $first . '-' . strtoupper( $parts[1] );
			}
		}
		return $first;
	}

	/**
	 * Whether a switcher has nothing to show: no language other than the current one, and the
	 * current one hidden (in every layout).
	 *
	 * @param array $items   Entries of items().
	 * @param array $options Options of options().
	 */
	public static function is_empty( array $items, array $options ): bool {
		foreach ( $items as $item ) {
			if ( ! $item['active'] || ! empty( $options['current'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Content of a language link: its flag (when flags are on and it has one) and its name, as
	 * options() says (flags, names). Escaped HTML.
	 *
	 * @param array $item    Entry of items().
	 * @param array $options Options of options().
	 */
	public static function label_html( array $item, array $options ): string {
		$html = '';
		if ( ! empty( $options['flags'] ) && ! empty( $item['flag_url'] ) ) {
			$html .= '<img class="devorba-switcher__flag" src="' . esc_url( $item['flag_url'] ) . '" alt="" width="16" height="12" loading="lazy" /> ';
		}
		$names  = isset( $options['names'] ) ? (string) $options['names'] : 'native';
		$native = (string) $item['native'];
		if ( 'native' === $names ) {
			return $html . '<span class="devorba-switcher__name">' . esc_html( $native ) . '</span>';
		}
		if ( 'code' === $names ) {
			return $html . '<span class="devorba-switcher__name">' . esc_html( self::short_name( (string) $item['code'], array_keys( devorba_active_languages() ) ) ) . '</span>';
		}
		$translated = self::translated_name( $item );
		if ( 'current' === $names ) {
			return $html . '<span class="devorba-switcher__name">' . esc_html( $translated ) . '</span>';
		}
		$html .= '<span class="devorba-switcher__name" lang="' . esc_attr( (string) $item['code'] ) . '">' . esc_html( $native ) . '</span>';
		if ( $translated !== $native ) {
			$html .= ' <span class="devorba-switcher__translated">(' . esc_html( $translated ) . ')</span>';
		}
		return $html;
	}

	/**
	 * The name(s) of label_html() as plain text, without the flag: "Română", "Romanian",
	 * "Română (Romanian)" or "Ro".
	 *
	 * @param array $item    Entry of items().
	 * @param array $options Options of options().
	 */
	public static function label_text( array $item, array $options ): string {
		$names  = isset( $options['names'] ) ? (string) $options['names'] : 'native';
		$native = (string) $item['native'];
		if ( 'native' === $names ) {
			return $native;
		}
		if ( 'code' === $names ) {
			return self::short_name( (string) $item['code'], array_keys( devorba_active_languages() ) );
		}
		$translated = self::translated_name( $item );
		if ( 'current' === $names ) {
			return $translated;
		}
		return $translated !== $native ? $native . ' (' . $translated . ')' : $native;
	}

	/**
	 * Name of an entry's language in the language being read (its native name for the current one).
	 *
	 * @param array $item Entry of items().
	 */
	private static function translated_name( array $item ): string {
		if ( ! empty( $item['active'] ) ) {
			return (string) $item['native'];
		}
		$current = Context::current();
		if ( Context::ALL === $current ) {
			$current = devorba_default_language();
		}
		return devorba_language_name_in( (string) $item['code'], $current );
	}
}
