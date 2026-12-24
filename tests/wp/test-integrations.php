<?php
/**
 * Integrations loader: loads only what is active, never errors when a plugin is missing.
 */

use DeVorba\Integrations\Loader;
use DeVorba\Integrations\Acf\Module as AcfModule;
use DeVorba\Integrations\Cf7\Module as Cf7Module;

function test_loader_skips_missing_plugins() {
	$acf = AcfModule::$inits;
	$cf7 = Cf7Module::$inits;
	devorba_assert_eq( Loader::load( array( 'acf' => false, 'cf7' => false ) ), array(), 'nothing loaded when both plugins are missing' );
	devorba_assert_eq( AcfModule::$inits, $acf, 'ACF integration not initialised without ACF' );
	devorba_assert_eq( Cf7Module::$inits, $cf7, 'CF7 integration not initialised without CF7' );
	devorba_assert_eq( Loader::load( array( 'acf' => false, 'cf7' => true ) ), array( 'cf7' ), 'only CF7 loaded when ACF is missing' );
}

function test_loader_loads_acf_and_cf7_when_active() {
	$acf = AcfModule::$inits;
	$cf7 = Cf7Module::$inits;
	devorba_assert_eq( Loader::load( array( 'acf' => true, 'cf7' => true ) ), array( 'acf', 'cf7' ), 'both integrations loaded' );
	devorba_assert_eq( AcfModule::$inits, $acf + 1, 'ACF integration initialised' );
	devorba_assert_eq( Cf7Module::$inits, $cf7 + 1, 'CF7 integration initialised' );
}

function test_loader_detects_dev_plugins() {
	devorba_assert( function_exists( 'acf_get_field' ), 'SCF/ACF is active in the dev environment' );
	devorba_assert( defined( 'WPCF7_VERSION' ), 'CF7 is active in the dev environment' );
	devorba_assert_eq( Loader::detect(), array( 'acf' => true, 'cf7' => true, 'yoast' => defined( 'WPSEO_VERSION' ), 'rankmath' => defined( 'RANK_MATH_VERSION' ), 'woocommerce' => true ), 'detector sees the plugins of the dev site' );
	devorba_assert( false !== has_action( 'plugins_loaded', array( Loader::class, 'run' ) ), 'loader is hooked to plugins_loaded' );
	devorba_assert_eq( has_action( 'plugins_loaded', array( Loader::class, 'run' ) ), 20, 'at priority 20' );
}
