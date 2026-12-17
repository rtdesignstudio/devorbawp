<?php
/**
 * ACF/SCF integration entry point (only loaded when the plugin is active).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Acf;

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
		Fields::init();
		Relations::init();
		Options::init();
		LoadLinks::init();
		Labels::init();
	}
}
