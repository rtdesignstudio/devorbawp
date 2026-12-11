<?php
use DeVorba\Admin\App;
use DeVorba\Plugin;

class DevorbaTestAppDie extends \Exception {
	/**
	 * @var string
	 */
	public $error_code = '';
}

/**
 * Output of App::mount( $screen ).
 */
function devorba_app_mount( string $screen ): string {
	ob_start();
	try {
		App::mount( $screen );
	} finally {
		$out = (string) ob_get_clean();
	}
	return $out;
}

/**
 * Forget the app's script and style, so every test starts from a clean registry.
 */
function devorba_app_forget_assets(): void {
	wp_dequeue_script( 'devorba-admin' );
	wp_deregister_script( 'devorba-admin' );
	wp_dequeue_style( 'devorba-admin-app' );
	wp_deregister_style( 'devorba-admin-app' );
	wp_dequeue_style( \DeVorba\Compat\Wpml\SwitcherLegacy::STYLE_HANDLE );
	wp_deregister_style( \DeVorba\Compat\Wpml\SwitcherLegacy::STYLE_HANDLE );
	wp_dequeue_style( 'devorba-switcher' );
}

function test_app_settings_screen_loads_the_switcher_styles() {
	devorba_app_forget_assets();
	devorba_app_mount( 'overview' );
	devorba_assert( ! wp_style_is( \DeVorba\Compat\Wpml\SwitcherLegacy::STYLE_HANDLE, 'enqueued' ), 'other screens do not load the switcher styles' );
	devorba_app_forget_assets();
	devorba_app_mount( 'settings' );
	devorba_assert( wp_style_is( \DeVorba\Compat\Wpml\SwitcherLegacy::STYLE_HANDLE, 'enqueued' ), 'the settings screen loads the switcher styles (the preview uses them)' );
	devorba_assert( false !== strpos( (string) wp_styles()->registered[ \DeVorba\Compat\Wpml\SwitcherLegacy::STYLE_HANDLE ]->src, 'assets/compat/wpml-ls.css' ), 'the same stylesheet as the site' );
	devorba_assert( wp_style_is( 'devorba-switcher', 'enqueued' ), 'and the stylesheet of the DeVorbaWP switcher (its preview)' );
	devorba_assert( false !== strpos( (string) wp_styles()->registered['devorba-switcher']->src, 'assets/switcher.css' ), 'the one of the site' );
	devorba_app_forget_assets();
}

function test_app_mount_outputs_root_and_enqueues_bundle() {
	devorba_app_forget_assets();
	$out = devorba_app_mount( 'overview' );
	devorba_assert( false !== strpos( $out, 'id="devorba-admin"' ), 'mount prints the app root' );
	devorba_assert( false !== strpos( $out, 'data-screen="overview"' ), 'mount prints the screen' );
	devorba_assert( wp_script_is( 'devorba-admin', 'enqueued' ), 'mount enqueues the bundle' );

	$asset  = require DEVORBA_PATH . 'build/admin/index.asset.php';
	$script = wp_scripts()->registered['devorba-admin'];
	devorba_assert_eq( array_values( array_diff( $asset['dependencies'], $script->deps ) ), array(), 'the bundle depends on every script listed in index.asset.php' );
	devorba_assert_eq( $script->ver, $asset['version'], 'the bundle version comes from index.asset.php' );
	devorba_assert( ! in_array( 'wp-dataviews', $asset['dependencies'], true ), 'dataviews is bundled, not a WordPress dependency' );
	devorba_assert_eq( $script->textdomain, 'devorba', 'the bundle gets the devorba translations' );
	devorba_assert_eq( $script->translations_path, DEVORBA_PATH . 'languages', 'the translations come from languages/' );
	$before = implode( "\n", (array) wp_scripts()->get_data( 'devorba-admin', 'before' ) );
	devorba_assert( false !== strpos( $before, 'window.devorbaAdmin = ' ), 'the config is injected as window.devorbaAdmin' );
	devorba_assert( false !== strpos( $before, '"screen":"overview"' ), 'the injected config names the screen' );
	devorba_assert( wp_style_is( 'devorba-admin-app', 'enqueued' ), 'mount enqueues the app stylesheet' );
	// A change to the stylesheet alone (the JS unchanged) must not be served from the cache.
	devorba_assert_eq( wp_styles()->registered['devorba-admin-app']->ver, (string) filemtime( DEVORBA_PATH . 'build/admin/style-index.css' ), 'the stylesheet version comes from the CSS file itself' );
	devorba_app_forget_assets();
}

function test_app_mount_escapes_the_screen() {
	devorba_app_forget_assets();
	$out = devorba_app_mount( 'x"><script>' );
	devorba_assert( false === strpos( $out, '<script>' ), 'the screen attribute is escaped' );
	devorba_app_forget_assets();
}

function test_app_mount_without_build_shows_a_notice() {
	devorba_app_forget_assets();
	App::$asset_file_override = DEVORBA_PATH . 'build/admin/missing.asset.php';
	try {
		$out = devorba_app_mount( 'overview' );
	} finally {
		App::$asset_file_override = null;
	}
	devorba_assert( false !== strpos( $out, 'notice-error' ), 'a missing build prints an error notice' );
	devorba_assert( false !== strpos( $out, 'npm run build' ), 'the notice says how to build' );
	devorba_assert( false === strpos( $out, 'id="devorba-admin"' ), 'no app root without a build' );
	devorba_assert( ! wp_script_is( 'devorba-admin', 'enqueued' ), 'nothing is enqueued without a build' );
	devorba_app_forget_assets();
}

function test_app_registers_jsx_runtime_when_wordpress_lacks_it() {
	devorba_app_forget_assets();
	$scripts = wp_scripts();
	$saved   = isset( $scripts->registered['react-jsx-runtime'] ) ? $scripts->registered['react-jsx-runtime'] : null;
	unset( $scripts->registered['react-jsx-runtime'] );
	try {
		devorba_app_mount( 'overview' );
		$runtime = isset( $scripts->registered['react-jsx-runtime'] ) ? $scripts->registered['react-jsx-runtime'] : null;
		devorba_assert( null !== $runtime && DEVORBA_URL . 'build/vendor/react-jsx-runtime.js' === $runtime->src, 'WordPress 6.5 (no react-jsx-runtime): the plugin registers its own copy' );
		devorba_assert( null !== $runtime && in_array( 'react', $runtime->deps, true ), 'the copy depends on react' );
	} finally {
		if ( null !== $saved ) {
			$scripts->registered['react-jsx-runtime'] = $saved;
		}
		devorba_app_forget_assets();
	}
	if ( null !== $saved ) {
		devorba_app_mount( 'overview' );
		devorba_assert( $saved === $scripts->registered['react-jsx-runtime'], 'WordPress 6.6+: the core react-jsx-runtime is kept' );
		devorba_app_forget_assets();
	}
}

function test_app_config_lists_active_languages() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_settings( array( 'url' => array( 'prefix_default' => false ) ) );
	$config = App::config( 'settings' );
	$by     = array();
	foreach ( $config['languages'] as $language ) {
		$by[ $language['code'] ] = $language;
	}
	devorba_assert_eq( array_keys( $by ), array( 'ro', 'en' ), 'languages: the active ones, in order' );
	devorba_assert_eq( $by['ro']['isDefault'], true, 'ro is the default language' );
	devorba_assert_eq( $by['ro']['prefix'], '/', 'ro has no prefix' );
	devorba_assert_eq( $by['en']['isDefault'], false, 'en is not the default language' );
	devorba_assert_eq( $by['en']['prefix'], '/en/', 'en is under /en/' );
	devorba_assert_eq( $by['en']['name'], 'English', 'language name' );
	devorba_assert( '' !== $by['ro']['native'], 'native name' );
	devorba_assert_eq( $by['en']['flag'], \DeVorba\Core\Switcher::flag_url( 'en' ), 'flag URL' );
	devorba_assert_eq( $config['screen'], 'settings', 'screen' );
	devorba_assert_eq( $config['restNamespace'], 'devorba/v1', 'REST namespace' );
	devorba_assert_eq( $config['flagBase'], DEVORBA_URL . 'assets/flags/', 'flag base URL' );
	devorba_assert_eq( $config['adminUrl'], admin_url(), 'admin URL' );
	devorba_assert_eq( $config['canManage'], false, 'a visitor cannot manage' );
	devorba_assert_eq( $config['canTranslate'], false, 'a visitor cannot translate' );
	wp_set_current_user( 1 );
	devorba_assert_eq( App::config()['canManage'], true, 'an administrator can manage' );
}

function test_activation_refuses_old_wordpress() {
	$version = static function () {
		return '6.4';
	};
	$handler = static function () {
		return static function ( $message ) {
			$e = new DevorbaTestAppDie( is_wp_error( $message ) ? $message->get_error_message() : (string) $message );
			if ( is_wp_error( $message ) ) {
				$e->error_code = (string) $message->get_error_code();
			}
			throw $e;
		};
	};
	add_filter( 'devorba/wp_version', $version );
	add_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
	$code = '';
	$text = '';
	try {
		Plugin::activate();
	} catch ( DevorbaTestAppDie $e ) {
		$code = $e->error_code;
		$text = $e->getMessage();
	} finally {
		remove_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
	}
	devorba_assert_eq( $code, 'devorba_wp_too_old', 'activation on WordPress 6.4 stops with devorba_wp_too_old' );
	devorba_assert( false !== strpos( $text, '6.5' ) && false !== strpos( $text, '6.4' ), 'the message names the required and the current version' );
	devorba_assert( is_wp_error( Plugin::wp_version_error() ), 'wp_version_error() reports WordPress 6.4' );
	remove_filter( 'devorba/wp_version', $version );
	devorba_assert_eq( Plugin::wp_version_error(), null, 'the current WordPress passes the check' );
	$rc = static function () {
		return '6.5-RC1';
	};
	add_filter( 'devorba/wp_version', $rc );
	devorba_assert_eq( Plugin::wp_version_error(), null, 'a 6.5 release candidate passes the check' );
	remove_filter( 'devorba/wp_version', $rc );
}
