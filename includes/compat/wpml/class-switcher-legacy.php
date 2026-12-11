<?php
/**
 * Legacy language switcher markup for themes written against the WPML switcher
 * (do_action( 'wpml_add_language_selector' )): a horizontal or vertical list and a CSS-only dropdown.
 * Themes style these by class name, so the structure is kept stable. The display options mirror the
 * shortcode_actions slot of the original plugin (link to the current language, native and/or
 * translated names, flags), as set by the import.
 *
 * @package DeVorba
 */

namespace DeVorba\Compat\Wpml;

use DeVorba\Core\Settings;

defined( 'ABSPATH' ) || exit;

class SwitcherLegacy {

	const STYLE_HANDLE = 'devorba-compat-wpml-ls';

	/**
	 * Variant to render: "list", "list_vertical", "dropdown" or "dropdown_click" (the dropdown markup
	 * with the class names of the click-to-open template too).
	 */
	public static function template(): string {
		$template = (string) ( Settings::get()['compat_switcher_template'] ?? '' );
		/**
		 * Switcher variant of the compatibility layer.
		 *
		 * @param string $template "list" (default), "list_vertical", "dropdown" or "dropdown_click".
		 */
		$template = (string) apply_filters( 'devorba/compat/switcher_template', $template );
		return in_array( $template, array( 'dropdown', 'dropdown_click', 'list_vertical' ), true ) ? $template : 'list';
	}

	/**
	 * Display options: current (bool, link to the current language), names ('native', 'current',
	 * 'both' or 'none'), flags (bool).
	 */
	public static function options(): array {
		$settings = Settings::get();
		$options  = array(
			'current' => ! empty( $settings['compat_switcher_current'] ),
			'names'   => (string) ( $settings['compat_switcher_names'] ?? 'native' ),
			'flags'   => ! empty( $settings['compat_switcher_flags'] ),
		);
		/**
		 * Display options of the compatibility switcher.
		 *
		 * @param array $options current (bool), names ('native'|'current'|'both'|'none'), flags (bool).
		 */
		$options = (array) apply_filters( 'devorba/compat/switcher_options', $options );
		return array(
			'current' => ! empty( $options['current'] ),
			'names'   => isset( $options['names'] ) && in_array( $options['names'], array( 'native', 'current', 'both', 'none' ), true ) ? $options['names'] : 'native',
			'flags'   => ! empty( $options['flags'] ),
		);
	}

	/**
	 * Print the switcher and load its base stylesheet.
	 *
	 * @param array $languages Output of Module::languages().
	 */
	public static function render( array $languages ): void {
		$template = self::template();
		$dropdown = in_array( $template, array( 'dropdown', 'dropdown_click' ), true );
		$html     = $dropdown ? self::dropdown_html( $languages, null, 'dropdown_click' === $template ) : self::list_html( $languages, 'list_vertical' === $template );
		if ( '' === $html ) {
			return;
		}
		self::load_css();
		if ( $dropdown ) {
			self::enqueue_js();
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builders.
	}

	/**
	 * Load the base stylesheet. Before wp_head it is enqueued normally (printed in the head). When the
	 * head is already out (a switcher in the page body) it is printed right before the markup, once,
	 * so the menu is never shown unstyled until the footer. Themes that already ship the styles can
	 * return false from devorba/compat/switcher_css.
	 */
	public static function load_css(): void {
		/**
		 * Whether the compatibility switcher loads its base stylesheet.
		 *
		 * @param bool $load Default true.
		 */
		if ( ! apply_filters( 'devorba/compat/switcher_css', true ) ) {
			return;
		}
		if ( ! wp_style_is( self::STYLE_HANDLE, 'registered' ) ) {
			wp_register_style( self::STYLE_HANDLE, DEVORBA_URL . 'assets/compat/wpml-ls.css', array(), DEVORBA_VERSION );
		}
		if ( did_action( 'wp_head' ) ) {
			if ( ! wp_style_is( self::STYLE_HANDLE, 'done' ) ) {
				wp_print_styles( self::STYLE_HANDLE );
			}
			return;
		}
		wp_enqueue_style( self::STYLE_HANDLE );
	}

	/**
	 * Enqueue the dropdown script (footer, no dependencies): it keeps the "#" toggle from jumping to the
	 * top and opens the menu on touch devices. Filter devorba/compat/switcher_js turns it off.
	 */
	public static function enqueue_js(): void {
		/**
		 * Whether the dropdown loads its small toggle script.
		 *
		 * @param bool $load Default true.
		 */
		if ( ! apply_filters( 'devorba/compat/switcher_js', true ) ) {
			return;
		}
		if ( ! wp_script_is( self::STYLE_HANDLE, 'registered' ) ) {
			wp_register_script( self::STYLE_HANDLE, DEVORBA_URL . 'assets/compat/wpml-ls.js', array(), DEVORBA_VERSION, true );
		}
		wp_enqueue_script( self::STYLE_HANDLE );
	}

	/**
	 * Legacy list markup: div.wpml-ls-statics-shortcode_actions.wpml-ls.wpml-ls-legacy-list-{horizontal|vertical}
	 * > ul > li.wpml-ls-slot-shortcode_actions.wpml-ls-item.wpml-ls-item-{code} > a.wpml-ls-link > span.wpml-ls-native.
	 * The current language is left out when the options say so; first/last-item mark the shown items.
	 *
	 * @param array      $languages Output of Module::languages().
	 * @param bool       $vertical  Vertical variant.
	 * @param array|null $options   Display options (default: options()).
	 */
	public static function list_html( array $languages, bool $vertical = false, ?array $options = null ): string {
		$options = null === $options ? self::options() : $options;
		if ( ! $options['current'] ) {
			$languages = array_filter(
				$languages,
				static function ( $language ) {
					return empty( $language['active'] );
				}
			);
		}
		if ( array() === $languages ) {
			return '';
		}
		$variant = $vertical ? 'legacy-list-vertical' : 'legacy-list-horizontal';
		$items   = '';
		$count   = count( $languages );
		$i       = 0;
		foreach ( $languages as $code => $language ) {
			$i++;
			$code    = (string) $code;
			$current = ! empty( $language['active'] );
			$classes = array( 'wpml-ls-slot-shortcode_actions', 'wpml-ls-item', 'wpml-ls-item-' . $code );
			if ( $current ) {
				$classes[] = 'wpml-ls-current-language';
			}
			if ( 1 === $i ) {
				$classes[] = 'wpml-ls-first-item';
			}
			if ( $count === $i ) {
				$classes[] = 'wpml-ls-last-item';
			}
			$classes[] = 'wpml-ls-item-' . $variant;
			$items    .= '<li class="' . esc_attr( implode( ' ', $classes ) ) . '">' . self::link( $code, $language, 'wpml-ls-link', $current, $options ) . '</li>';
		}
		return '<div role="navigation" aria-label="' . esc_attr__( 'Language Switcher', 'devorba' ) . '" class="wpml-ls-statics-shortcode_actions wpml-ls wpml-ls-' . $variant . '"><ul>'
			. $items . '</ul></div>';
	}

	/**
	 * Legacy dropdown markup: div.wpml-ls-statics-shortcode_actions.wpml-ls.wpml-ls-legacy-dropdown > ul >
	 * li.wpml-ls-slot-shortcode_actions.wpml-ls-item.wpml-ls-current-language.wpml-ls-item-legacy-dropdown >
	 * a.wpml-ls-item-toggle > span.wpml-ls-native, followed by ul.wpml-ls-sub-menu > li.wpml-ls-item >
	 * a.wpml-ls-link > span.wpml-ls-native for every other language. The toggle always shows the current
	 * language (the "current" option applies to the lists only).
	 *
	 * @param array      $languages Output of Module::languages().
	 * @param array|null $options   Display options (default: options()).
	 * @param bool       $click     Add the class names of the click-to-open template
	 *                              (wpml-ls-legacy-dropdown-click, wpml-ls-item-legacy-dropdown-click).
	 */
	public static function dropdown_html( array $languages, ?array $options = null, bool $click = false ): string {
		$options = null === $options ? self::options() : $options;
		if ( array() === $languages ) {
			return '';
		}
		$current_code = '';
		$has_active   = false;
		foreach ( $languages as $code => $language ) {
			if ( ! empty( $language['active'] ) ) {
				$current_code = (string) $code;
				$has_active   = true;
				break;
			}
		}
		if ( '' === $current_code ) {
			// No active language (unexpected): the first one stands in as the toggle.
			reset( $languages );
			$current_code = (string) key( $languages );
		}
		$sub = '';
		foreach ( $languages as $code => $language ) {
			$code = (string) $code;
			if ( $code === $current_code ) {
				continue;
			}
			$sub .= '<li class="' . esc_attr( 'wpml-ls-slot-shortcode_actions wpml-ls-item wpml-ls-item-' . $code ) . '">'
				. self::link( $code, $language, 'wpml-ls-link', false, $options ) . '</li>';
		}
		$current = $languages[ $current_code ];
		$native  = (string) $current['native_name'];
		$flag    = self::flag( $current, $options );
		$mode    = self::names_mode( $options, $flag );
		// As the original template: the translated name when it is displayed, else the native one.
		$name = in_array( $mode, array( 'current', 'both' ), true ) && isset( $current['translated_name'] ) && '' !== (string) $current['translated_name'] ? (string) $current['translated_name'] : $native;
		/* translators: %s: language name */
		$label  = $has_active ? sprintf( __( 'Current language: %s', 'devorba' ), $name ) : $name;
		$toggle = '<a href="#" class="wpml-ls-item-toggle"' . ( '' !== $sub ? ' aria-haspopup="true" aria-expanded="false"' : '' ) . ' aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">'
			. $flag . ( 'none' === $mode ? '' : '<span class="wpml-ls-native">' . esc_html( $name ) . '</span>' ) . '</a>';
		return '<div class="wpml-ls-statics-shortcode_actions wpml-ls wpml-ls-legacy-dropdown' . ( $click ? ' wpml-ls-legacy-dropdown-click' : '' ) . '"><ul>'
			. '<li class="' . esc_attr( 'wpml-ls-slot-shortcode_actions wpml-ls-item wpml-ls-item-' . $current_code . ' wpml-ls-current-language wpml-ls-item-legacy-dropdown' . ( $click ? ' wpml-ls-item-legacy-dropdown-click' : '' ) ) . '">'
			. $toggle
			. ( '' !== $sub ? '<ul class="wpml-ls-sub-menu">' . $sub . '</ul>' : '' )
			. '</li></ul></div>';
	}

	/**
	 * One language link with its flag and names, as the legacy templates print them: the current
	 * language shows one name in span.wpml-ls-native; another language shows its native name in
	 * span.wpml-ls-native[lang] and/or its translated name in span.wpml-ls-display (in brackets
	 * after a different native name).
	 *
	 * @param string $code     Language code.
	 * @param array  $language Entry of Module::languages().
	 * @param string $class    Link class.
	 * @param bool   $current  Whether it is the current language.
	 * @param array  $options  Display options.
	 */
	private static function link( string $code, array $language, string $class, bool $current, array $options ): string {
		$native     = (string) $language['native_name'];
		$translated = isset( $language['translated_name'] ) ? (string) $language['translated_name'] : $native;
		$flag       = self::flag( $language, $options );
		$mode       = self::names_mode( $options, $flag );
		$show_n     = in_array( $mode, array( 'native', 'both' ), true );
		$show_t     = in_array( $mode, array( 'current', 'both' ), true );
		$names      = '';
		if ( $current && ( $show_n || $show_t ) ) {
			$names = '<span class="wpml-ls-native">' . esc_html( $show_n ? $native : $translated ) . '</span>';
		} elseif ( ! $current ) {
			if ( $show_n ) {
				$names .= '<span class="wpml-ls-native" lang="' . esc_attr( $code ) . '">' . esc_html( $native ) . '</span>';
			}
			if ( $show_t && ( ! $show_n || $translated !== $native ) ) {
				$names .= '<span class="wpml-ls-display">'
					. ( $show_n ? '<span class="wpml-ls-bracket"> (</span>' : '' )
					. esc_html( $translated )
					. ( $show_n ? '<span class="wpml-ls-bracket">)</span>' : '' )
					. '</span>';
			}
		}
		/* translators: %s: language name */
		$label = sprintf( __( 'Switch to %s', 'devorba' ), $native );
		return '<a href="' . esc_url( (string) $language['url'] ) . '" hreflang="' . esc_attr( $code ) . '" lang="' . esc_attr( $code ) . '" class="' . esc_attr( $class ) . '"'
			. ( $current ? ' aria-current="page"' : '' )
			. ' aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">'
			. $flag . $names . '</a>';
	}

	/**
	 * Name mode to print: flags-only ('none') falls back to the native name when the language has no
	 * flag image, so the link is never empty.
	 *
	 * @param array  $options Display options.
	 * @param string $flag    Flag markup of the language ('' when none).
	 */
	private static function names_mode( array $options, string $flag ): string {
		return 'none' === $options['names'] && '' === $flag ? 'native' : (string) $options['names'];
	}

	/**
	 * img.wpml-ls-flag when flags are on and the language has a flag image (16x12, like every
	 * DeVorba flag). The alt text names the language only when no name is printed next to it.
	 *
	 * @param array $language Entry of Module::languages().
	 * @param array $options  Display options.
	 */
	private static function flag( array $language, array $options ): string {
		$url = isset( $language['country_flag_url'] ) ? (string) $language['country_flag_url'] : '';
		if ( ! $options['flags'] || '' === $url ) {
			return '';
		}
		$alt = 'none' === $options['names'] ? (string) ( $language['translated_name'] ?? $language['native_name'] ) : '';
		return '<img class="wpml-ls-flag" src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" width="16" height="12" />';
	}
}
