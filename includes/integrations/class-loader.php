<?php
/**
 * Loads the integrations whose plugin is active (ACF/SCF, Contact Form 7, Yoast SEO, Rank Math, and WooCommerce
 * when its switch is on).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations;

defined( 'ABSPATH' ) || exit;

class Loader {

	/**
	 * @internal Test seam: whether the WooCommerce class exists (true/false), null to look. Read only
	 * under the test runner (DEVORBA_TESTING); there is no filter.
	 *
	 * @var bool|null
	 */
	public static $woocommerce_override = null;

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
		if ( ! empty( $detected['yoast'] ) ) {
			Yoast\Module::register_config();
			$registered[] = 'yoast';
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
	 * Which supported integrations are to load. ACF Pro and SCF share the acf_* API. WooCommerce
	 * also needs its switch on (Settings → Integrations, off by default): off, the site runs as
	 * one without WooCommerce support (no module, no config, no query).
	 *
	 * @return array<string,bool>
	 */
	public static function detect(): array {
		return array(
			'acf'         => function_exists( 'acf_get_field' ),
			'cf7'         => defined( 'WPCF7_VERSION' ),
			'yoast'       => defined( 'WPSEO_VERSION' ),
			'rankmath'    => defined( 'RANK_MATH_VERSION' ),
			'woocommerce' => self::woocommerce_class_exists() && Woocommerce\Toggle::enabled(),
		);
	}

	public static function woocommerce_class_exists(): bool {
		if ( null !== self::$woocommerce_override && defined( 'DEVORBA_TESTING' ) && DEVORBA_TESTING ) {
			return (bool) self::$woocommerce_override;
		}
		return class_exists( 'WooCommerce' );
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
		if ( ! empty( $detected['yoast'] ) ) {
			Yoast\Module::init();
			$loaded[] = 'yoast';
		}
		if ( ! empty( $detected['rankmath'] ) ) {
			RankMath\Module::init();
			$loaded[] = 'rankmath';
		}
		if ( ! empty( $detected['woocommerce'] ) ) {
			Woocommerce\Module::init();
			$loaded[] = 'woocommerce';
		}
		return $loaded;
	}
}
