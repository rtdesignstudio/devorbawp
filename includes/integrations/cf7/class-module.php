<?php
/**
 * Contact Form 7 integration entry point (only loaded when the plugin is active).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Cf7;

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
		Forms::init();
	}
}
