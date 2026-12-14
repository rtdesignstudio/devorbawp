<?php
/**
 * Loads the integrations whose plugin is active (ACF/SCF, Contact Form 7, WooCommerce).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations;

defined( 'ABSPATH' ) || exit;

class Loader {

	public static function init(): void {
		add_action( 'plugins_loaded', array( __CLASS__, 'run' ), 20 );
	}

	/**
	 * Register the config files of the detected integrations. Plugin::boot() calls it before the
	 * first read of the config (Strings\Options::init()), at plugins_loaded priority 1, when every
	 * active plugin's main file is already loaded.
	 *
	 * @param array<string,bool>|null $detected Result of detect() (or a stub of it); null detects.
	 * @return string[] Keys of the integrations whose config was registered.
	 */
	public static function register_configs( ?array $detected = null ): array {
		$detected   = null === $detected ? self::detect() : $detected;
		$registered = array();
		if ( ! empty( $detected['woocommerce'] ) ) {
			Woocommerce\Module::register_config();
			$registered[] = 'woocommerce';
		}
		return $registered;
	}

	/**
	 * plugins_loaded callback: detect the active plugins and load their integrations.
	 */
	public static function run(): void {
		self::load( self::detect() );
	}

	/**
	 * Which supported plugins are active. ACF Pro and SCF share the acf_* API.
	 *
	 * @return array<string,bool>
	 */
	public static function detect(): array {
		return array(
			'acf'         => function_exists( 'acf_get_field' ),
			'cf7'         => defined( 'WPCF7_VERSION' ),
			'woocommerce' => class_exists( 'WooCommerce' ),
		);
	}

	/**
	 * Initialise the integration of every detected plugin.
	 *
	 * @param array<string,bool> $detected Result of detect() (or a stub of it).
	 * @return string[] Keys of the integrations that were loaded.
	 */
	public static function load( array $detected ): array {
		$loaded = array();
		if ( ! empty( $detected['acf'] ) ) {
			Acf\Module::init();
			$loaded[] = 'acf';
		}
		if ( ! empty( $detected['cf7'] ) ) {
			Cf7\Module::init();
			$loaded[] = 'cf7';
		}
		if ( ! empty( $detected['woocommerce'] ) ) {
			Woocommerce\Module::init();
			$loaded[] = 'woocommerce';
		}
		return $loaded;
	}
}
