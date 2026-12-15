<?php
/**
 * The React admin app (src/admin, built into build/admin): the DeVorbaWP menu, its root element,
 * bundle and config.
 *
 * Menu, by capability:
 * - manage_options: DeVorbaWP (Overview, PAGE), Strings (STRINGS_PAGE), Settings (SETTINGS_PAGE);
 *   ImportPage adds Import from WPML after them while there is an import to run or finish.
 * - only the strings capability (Rest::STRINGS_CAP, editors by default): DeVorbaWP opens on
 *   Strings, its only item. The other pages are not registered, so WordPress refuses their URLs.
 *
 * @package DeVorba
 */

namespace DeVorba\Admin;

use DeVorba\Compat\Wpml\SwitcherLegacy;
use DeVorba\Core\Links;
use DeVorba\Core\Settings;
use DeVorba\Core\Switcher;
use DeVorba\Integrations\Loader;
use DeVorba\Integrations\Woocommerce\Toggle;
use DeVorba\Plugin;

defined( 'ABSPATH' ) || exit;

class App {

	const HANDLE       = 'devorba-admin';
	const STYLE_HANDLE = 'devorba-admin-app';
	const ROOT_ID      = 'devorba-admin';

	const PAGE          = 'devorba';
	const STRINGS_PAGE  = 'devorba-strings';
	const SETTINGS_PAGE = 'devorba-settings';
	const MENU_ICON     = 'dashicons-translation';
	const MENU_POSITION = 81;

	/**
	 * Test seam: path used instead of build/admin/index.asset.php; honoured only under the test
	 * runner (DEVORBA_TESTING).
	 *
	 * @internal
	 * @var string|null
	 */
	public static $asset_file_override = null;

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'version_notice' ) );
	}

	/**
	 * admin_notices: on a WordPress older than Plugin::MIN_WP_VERSION (an update that did not go
	 * through activation), tell the users of the DeVorbaWP screens why those screens do not load.
	 * The rest of the plugin keeps running.
	 */
	public static function version_notice(): void {
		$error = Plugin::wp_version_error();
		if ( null === $error || ! ( current_user_can( 'manage_options' ) || current_user_can( Rest::STRINGS_CAP ) ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html( $error->get_error_message() ) . '</p></div>';
	}

	/**
	 * Register the DeVorbaWP menu for the current user (see the class comment).
	 */
	public static function menu(): void {
		$title   = __( 'DeVorbaWP', 'devorba' );
		$strings = __( 'Strings', 'devorba' );
		if ( current_user_can( 'manage_options' ) ) {
			add_menu_page( $title, $title, 'manage_options', self::PAGE, array( __CLASS__, 'render_overview' ), self::MENU_ICON, self::MENU_POSITION );
			// Renames the automatic first submenu entry.
			add_submenu_page( self::PAGE, __( 'Overview', 'devorba' ), __( 'Overview', 'devorba' ), 'manage_options', self::PAGE, array( __CLASS__, 'render_overview' ) );
			add_submenu_page( self::PAGE, $strings, $strings, Rest::STRINGS_CAP, self::STRINGS_PAGE, array( __CLASS__, 'render_strings' ) );
			add_submenu_page( self::PAGE, __( 'Settings', 'devorba' ), __( 'Settings', 'devorba' ), 'manage_options', self::SETTINGS_PAGE, array( __CLASS__, 'render_settings' ) );
			return;
		}
		if ( current_user_can( Rest::STRINGS_CAP ) ) {
			add_menu_page( $strings, $title, Rest::STRINGS_CAP, self::STRINGS_PAGE, array( __CLASS__, 'render_strings' ), self::MENU_ICON, self::MENU_POSITION );
			add_submenu_page( self::STRINGS_PAGE, $strings, $strings, Rest::STRINGS_CAP, self::STRINGS_PAGE, array( __CLASS__, 'render_strings' ) );
		}
	}

	public static function render_overview(): void {
		self::guard( 'manage_options' );
		self::mount( 'overview' );
	}

	public static function render_strings(): void {
		self::guard( Rest::STRINGS_CAP );
		self::mount( 'strings' );
	}

	public static function render_settings(): void {
		self::guard( 'manage_options' );
		self::mount( 'settings' );
	}

	/**
	 * Refuse the page (403) to a user without $cap. WordPress already checks the menu
	 * capability; this keeps the render callbacks safe when called another way.
	 */
	private static function guard( string $cap ): void {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'devorba' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Print the app root for $screen and enqueue the bundle. On a WordPress older than
	 * Plugin::MIN_WP_VERSION (its wp-components and wp-data are older than the bundled DataViews
	 * needs) or without a build (a checkout where `npm run build` has not run) it prints an error
	 * notice instead and enqueues nothing.
	 */
	public static function mount( string $screen ): void {
		$too_old = Plugin::wp_version_error();
		if ( null !== $too_old ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $too_old->get_error_message() ) . '</p></div>';
			return;
		}
		if ( ! self::enqueue( $screen ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html(
				sprintf(
					/* translators: %s: shell command */
					__( 'The DeVorbaWP admin interface is not built. Run %s in the plugin folder.', 'devorba' ),
					'npm ci && npm run build'
				)
			) . '</p></div>';
			return;
		}
		printf( '<div id="%s" data-screen="%s"></div>', esc_attr( self::ROOT_ID ), esc_attr( $screen ) );
	}

	/**
	 * Enqueue the bundle, its stylesheet, translations and config; false when the build is missing.
	 */
	private static function enqueue( string $screen ): bool {
		$asset_file = self::asset_file();
		if ( ! is_readable( $asset_file ) ) {
			return false;
		}
		$asset = require $asset_file;
		if ( ! is_array( $asset ) || ! isset( $asset['dependencies'], $asset['version'] ) ) {
			return false;
		}
		self::register_jsx_runtime();
		wp_enqueue_script( self::HANDLE, DEVORBA_URL . 'build/admin/index.js', (array) $asset['dependencies'], (string) $asset['version'], true );
		wp_set_script_translations( self::HANDLE, 'devorba', DEVORBA_PATH . 'languages' );
		wp_add_inline_script( self::HANDLE, 'window.devorbaAdmin = ' . wp_json_encode( self::config( $screen ) ) . ';', 'before' );
		$css = DEVORBA_PATH . 'build/admin/style-index.css';
		if ( is_readable( $css ) ) {
			// Versioned by the stylesheet itself: a change to the styles alone (same JS) is not served stale.
			wp_enqueue_style( self::STYLE_HANDLE, DEVORBA_URL . 'build/admin/style-index.css', array( 'wp-components' ), (string) filemtime( $css ) );
			wp_style_add_data( self::STYLE_HANDLE, 'rtl', 'replace' );
			wp_style_add_data( self::STYLE_HANDLE, 'suffix', '' );
		}
		if ( 'settings' === $screen ) {
			// The language switcher previews use the site's stylesheets: the legacy switcher's...
			wp_enqueue_style( SwitcherLegacy::STYLE_HANDLE, DEVORBA_URL . 'assets/compat/wpml-ls.css', array(), DEVORBA_VERSION );
			// And the one of the DeVorbaWP switcher (block, shortcode, menu item).
			wp_enqueue_style( 'devorba-switcher', DEVORBA_URL . 'assets/switcher.css', array(), DEVORBA_VERSION );
		}
		return true;
	}

	private static function asset_file(): string {
		if ( null !== self::$asset_file_override && defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING ) {
			return self::$asset_file_override;
		}
		return DEVORBA_PATH . 'build/admin/index.asset.php';
	}

	/**
	 * WordPress 6.5 registers no `react-jsx-runtime` script (added in 6.6), which the bundle
	 * depends on: register the copy built into build/vendor/. Newer versions keep their own.
	 */
	private static function register_jsx_runtime(): void {
		if ( wp_script_is( 'react-jsx-runtime', 'registered' ) ) {
			return;
		}
		wp_register_script( 'react-jsx-runtime', DEVORBA_URL . 'build/vendor/react-jsx-runtime.js', array( 'react' ), '18.3.1', true );
	}

	/**
	 * Data the app reads from window.devorbaAdmin.
	 */
	public static function config( string $screen = '' ): array {
		$settings  = Settings::get();
		$prefixed  = Links::prefixed_languages( $settings );
		$default   = devorba_default_language();
		$languages = array();
		foreach ( devorba_active_languages() as $code => $language ) {
			$languages[] = array(
				'code'      => (string) $code,
				'name'      => $language['name'],
				'native'    => $language['native'],
				'flag'      => Switcher::flag_url( (string) $code ),
				'isDefault' => $code === $default,
				'prefix'    => in_array( $code, $prefixed, true ) ? '/' . $code . '/' : '/',
			);
		}
		return array(
			'screen'        => $screen,
			'restNamespace' => 'devorba/v1',
			'canManage'     => current_user_can( 'manage_options' ),
			'canTranslate'  => current_user_can( 'devorba_translate_strings' ),
			'languages'     => $languages,
			'flagBase'      => DEVORBA_URL . 'assets/flags/',
			'adminUrl'      => admin_url(),
			'woocommerce'   => self::woocommerce( $screen ),
		);
	}

	/**
	 * WooCommerce for the Integrations section of the settings screen: whether it is active, and
	 * the translated shop items the warning counts when the switch is turned off (one query, on
	 * that screen only, with WooCommerce active).
	 *
	 * @return array{active: bool, translated: int}
	 */
	private static function woocommerce( string $screen ): array {
		$active = Loader::woocommerce_class_exists();
		return array(
			'active'     => $active,
			'translated' => $active && 'settings' === $screen ? Toggle::translated_count() : 0,
		);
	}
}
