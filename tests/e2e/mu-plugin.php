<?php
/**
 * Test-only mu-plugin of the end-to-end sites (bin/e2e-site.sh), not part of the plugin:
 * - authors get the strings capability (the `devorba/strings_capability` filter), so the
 *   `translator` user can translate strings without `unfiltered_html`;
 * - the footer prints a text of the active theme's text domain, as a theme would
 *   (`[e2e-theme:...]`), so a translation made on the Strings screen shows on the front end;
 * - no HTTP request leaves the machine (update checks, dashboard feeds): the sites run offline.
 */

if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) ) {
	define( 'WP_HTTP_BLOCK_EXTERNAL', true );
}
// The update checks would fail offline, with a PHP warning.
remove_action( 'admin_init', '_maybe_update_core' );
remove_action( 'admin_init', '_maybe_update_plugins' );
remove_action( 'admin_init', '_maybe_update_themes' );
remove_action( 'admin_init', 'wp_maybe_auto_update' );
remove_action( 'wp_version_check', 'wp_version_check' );
remove_action( 'load-update-core.php', 'wp_update_plugins' );
remove_action( 'load-plugins.php', 'wp_update_plugins' );
remove_action( 'load-update.php', 'wp_update_plugins' );

// Answered here, offline: WordPress.org's plugin update check (nothing to update) and the
// DeVorbaWP manifests (unreachable), so "Check for updates" runs without a PHP warning also once
// the release keys are in the plugin.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( 0 === strpos( (string) $url, 'https://api.wordpress.org/plugins/update-check/' ) ) {
			return array(
				'headers'  => array(),
				'body'     => '{"plugins":[],"translations":[],"no_update":[]}',
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		if ( 0 === strpos( (string) $url, 'https://devorba.rt.md/' ) ) {
			return new WP_Error( 'http_request_failed', 'offline (e2e)' );
		}
		return $pre;
	},
	10,
	3
);

add_filter(
	'devorba/strings_capability',
	static function () {
		return 'edit_published_posts';
	}
);

add_action(
	'wp_footer',
	static function () {
		$domain = (string) wp_get_theme()->get( 'TextDomain' );
		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain
		echo '<p id="e2e-theme-text">[e2e-theme:' . esc_html( __( 'Bun venit pe site', $domain ) ) . ']</p>';
	}
);
