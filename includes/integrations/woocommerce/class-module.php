<?php
/**
 * WooCommerce integration entry point (only loaded when WooCommerce is active).
 *
 * Each translation of a product is a WooCommerce product of its own; the shared fields are copied
 * (modes from includes/config/woocommerce/devorba-config.xml). The config file is registered at
 * boot, whatever the number of languages, so the Fields screen shows the WooCommerce defaults;
 * every behaviour hook checks active() and does nothing while the site has a single language.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Settings;

defined( 'ABSPATH' ) || exit;

class Module {

	/**
	 * Number of times init() ran (tests use it to check the loader).
	 *
	 * @var int
	 */
	public static $inits = 0;

	public static function init(): void {
		++self::$inits;
		self::register_config();
		Types::init();
		Products::init();
		Sku::init();
		Attributes::init();
		Variations::init();
		Stock::init();
		Pages::init();
		StoreApi::init();
		Cart::init();
		Orders::init();
		Emails::init();
		Texts::init();
		Coupons::init();
		Reviews::init();
		Admin::init();
	}

	/**
	 * Register the config file. Called from Plugin::boot() through Loader::register_configs(),
	 * before the strings code first reads the config (plugins_loaded, priority 1): registered later,
	 * the request would keep the config read without it. Safe to call again.
	 */
	public static function register_config(): void {
		if ( false === has_filter( 'devorba/config_files', array( __CLASS__, 'config_file' ) ) ) {
			add_filter( 'devorba/config_files', array( __CLASS__, 'config_file' ) );
		}
		// Also before the first string translation of the request: Store API requests with
		// _locale=user (WooCommerce 8.9) are front-end ones.
		StoreApi::register_early();
	}

	/**
	 * Whether the integration changes anything: WooCommerce active and at least two languages.
	 */
	public static function active(): bool {
		return class_exists( 'WooCommerce' ) && count( (array) Settings::get()['languages'] ) >= 2;
	}

	/**
	 * Add the WooCommerce config file (field modes, admin texts) after the theme and plugin ones,
	 * so it wins over a wpml-config.xml that names the same keys; the Fields screen still wins.
	 *
	 * @param mixed $files Config file paths.
	 * @return array
	 */
	public static function config_file( $files ): array {
		$files   = (array) $files;
		$files[] = DEVORBA_PATH . 'includes/config/woocommerce/devorba-config.xml';
		return $files;
	}
}
