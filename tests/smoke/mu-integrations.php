<?php
/**
 * Test-only mu-plugin for bin/smoke.sh (not part of the plugin): an ACF/SCF options page with a
 * `phone` field, and a footer marker that prints the value read for the current language, a gettext call
 * from a "theme" text domain (string translation), and the language switcher of a theme written
 * for WPML (do_action( 'wpml_add_language_selector' ), compatibility layer).
 */

add_action(
	'acf/init',
	static function () {
		acf_add_options_page(
			array(
				'page_title' => 'Smoke options',
				'menu_slug'  => 'smoke-options',
			)
		);
		acf_add_local_field_group(
			array(
				'key'      => 'group_smoke_options',
				'title'    => 'Smoke options',
				'fields'   => array(
					array( 'key' => 'field_smoke_phone', 'label' => 'Phone', 'name' => 'phone', 'type' => 'text' ),
				),
				'location' => array( array( array( 'param' => 'options_page', 'operator' => '==', 'value' => 'smoke-options' ) ) ),
			)
		);
	}
);

add_action(
	'wp_footer',
	static function () {
		if ( function_exists( 'get_field' ) ) {
			echo '<div id="smoke-phone">[phone:' . esc_html( (string) get_field( 'phone', 'option' ) ) . ']</div>';
		}
	}
);

add_action(
	'wp_footer',
	static function () {
		echo '<div id="smoke-gettext">[gettext:' . esc_html( __( 'Hello from theme', 'smoke-theme' ) ) . ']</div>';
	}
);

add_action(
	'wp_footer',
	static function () {
		echo '<div id="smoke-wpml-switcher">';
		do_action( 'wpml_add_language_selector' );
		echo '</div>';
	}
);
