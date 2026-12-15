<?php
/**
 * The WooCommerce integration switch (0.8.0): off by default, nothing of the integration runs
 * while it is off; turned on for a site updated from 0.7.x that has translated shop items; the
 * other settings keep it; the WP-CLI command.
 *
 * The test environment boots with the switch on (bin/test.sh, devorba_test_enable_woo()), so the
 * WooCommerce tests find the module loaded; the tests here turn it off where they need it off.
 */

use DeVorba\Cli\IntegrationCommand;
use DeVorba\Core\Settings;
use DeVorba\Core\Translations;
use DeVorba\Installer;
use DeVorba\Integrations\Loader;
use DeVorba\Integrations\Woocommerce\Module;
use DeVorba\Integrations\Woocommerce\Toggle;
use DeVorba\Integrations\Woocommerce\Upgrade;
use DeVorba\Plugin;

require_once __DIR__ . '/lib-import.php';

/**
 * Remove the language rows of the shop types (rolled back with the test), so the counts start at 0
 * whatever the test database holds.
 */
function devorba_test_toggle_clear_shop_rows(): void {
	global $wpdb;
	$table = Installer::table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DELETE FROM {$table} WHERE element_type IN ('post_product','post_product_variation','tax_product_cat','tax_product_tag','tax_product_brand') OR element_type LIKE 'tax\\_pa\\_%'" );
	wp_cache_flush();
}

/**
 * A product in ro, and its translation in en when $translated (same group).
 *
 * @return int The ro product id.
 */
function devorba_test_toggle_product( bool $translated ): int {
	$ro = devorba_test_post( array( 'post_type' => 'product', 'post_title' => 'Produs' ), 'ro' );
	if ( $translated ) {
		$en    = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Product' ) );
		$group = (int) Translations::row( 'post_product', $ro )['group_id'];
		Translations::set( 'post_product', (int) $en, 'en', $group, 'ro' );
	}
	return $ro;
}

/**
 * The switch off, as on a site that never turned it on (settings stored without the key).
 */
function devorba_test_toggle_off(): void {
	$stored = get_option( Settings::OPTION, array() );
	$stored = is_array( $stored ) ? $stored : array();
	unset( $stored['integrations'] );
	update_option( Settings::OPTION, $stored );
	Settings::flush_cache();
}

/**
 * Default settings, WooCommerce active: the integration is not detected, Loader::run() does not
 * initialise the module, and register_configs() does not register the WooCommerce config.
 */
function test_woo_off_by_default_loads_nothing() {
	devorba_assert( class_exists( 'WooCommerce' ), 'WooCommerce is active in the dev environment' );
	devorba_assert_eq( Settings::defaults()['integrations'], array( 'woocommerce' => 0 ), 'off by default' );
	devorba_test_toggle_off();
	devorba_assert( false === Toggle::enabled(), 'the switch reads off' );
	devorba_assert( false === Loader::detect()['woocommerce'], 'not detected while off' );

	// Only the WooCommerce part of the detection: Loader::run() would initialise ACF and CF7 again.
	$inits = Module::$inits;
	devorba_assert_eq( Loader::load( array( 'woocommerce' => Loader::detect()['woocommerce'] ) ), array(), 'nothing loaded from the detection' );
	devorba_assert_eq( Module::$inits, $inits, 'the module is not initialised' );

	// Registered at boot (the test environment boots with the switch on): take it away first, and
	// put it back for the next tests.
	$priority = has_filter( 'devorba/config_files', array( Module::class, 'config_file' ) );
	remove_filter( 'devorba/config_files', array( Module::class, 'config_file' ), false === $priority ? 10 : $priority );
	try {
		devorba_assert_eq( Loader::register_configs(), array(), 'register_configs() registers nothing' );
		devorba_assert( false === has_filter( 'devorba/config_files', array( Module::class, 'config_file' ) ), 'the WooCommerce config is not registered' );
	} finally {
		if ( false !== $priority ) {
			add_filter( 'devorba/config_files', array( Module::class, 'config_file' ), $priority );
		}
	}
}

/**
 * Toggle::set( true ) turns the detection on (WooCommerce active).
 */
function test_woo_on_loads_module() {
	devorba_test_toggle_off();
	Toggle::set( true );
	devorba_assert( true === Toggle::enabled(), 'the switch reads on' );
	devorba_assert( true === Loader::detect()['woocommerce'], 'detected once on' );
	devorba_assert_eq( Loader::register_configs(), array( 'woocommerce' ), 'the config is registered once on' );
}

/**
 * The switch on, WooCommerce missing: the detection is false and loading the stubbed detection
 * initialises nothing, without errors.
 */
function test_toggle_on_without_woocommerce_is_harmless() {
	Toggle::set( true );
	$inits = Module::$inits;
	devorba_assert_eq( Loader::load( array( 'woocommerce' => false ) ), array(), 'nothing loaded' );
	devorba_assert_eq( Loader::register_configs( array( 'woocommerce' => false ) ), array(), 'no config registered' );
	devorba_assert_eq( Module::$inits, $inits, 'the module is not initialised' );

	Loader::$woocommerce_override = false;
	try {
		devorba_assert( false === Loader::detect()['woocommerce'], 'detect() is false without the WooCommerce class, switch on' );
	} finally {
		Loader::$woocommerce_override = null;
	}
	devorba_assert( true === Loader::detect()['woocommerce'], 'and true again with it' );
}

/**
 * Update from schema 6 (0.7.x) with a product translated into en: the switch turns on.
 */
function test_schema7_enables_site_with_translated_products() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( true );
	devorba_assert_eq( Toggle::translated_count(), 1, 'one translated group' );

	Installer::decide( 6 );
	devorba_assert( true === Toggle::enabled(), 'on after the migration' );
}

/**
 * Same update while the integration detection reads WooCommerce as inactive (Loader seam): the
 * switch still turns on, so the shop is translated again once WooCommerce is back.
 *
 * What it proves: the decision in Installer::decide( 6 ) reads only DeVorbaWP's own table
 * (translated_count() is one SQL query) and never the WooCommerce detection. What it cannot
 * prove: the WooCommerce classes stay loaded in this process, so code that calls
 * class_exists( 'WooCommerce' ) directly still sees it; the decision path does not.
 */
function test_schema7_enables_even_if_woocommerce_inactive() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( true );

	Loader::$woocommerce_override = false;
	try {
		devorba_assert( false === Loader::detect()['woocommerce'], 'WooCommerce reads inactive' );
		Installer::decide( 6 );
	} finally {
		Loader::$woocommerce_override = null;
	}
	devorba_assert( true === Toggle::enabled(), 'on although WooCommerce was inactive' );
}

/**
 * Update from schema 6 with a product only in ro (no translation): the switch stays off.
 */
function test_schema7_leaves_off_without_translations() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( false );
	devorba_assert_eq( Toggle::translated_count(), 0, 'no translated group' );

	Installer::decide( 6 );
	devorba_assert( false === Toggle::enabled(), 'still off' );
}

/**
 * A new install (schema 0): the switch stays off, even with translated shop rows around.
 */
function test_new_install_stays_off() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( true );

	Installer::decide( 0 );
	devorba_assert( false === Toggle::enabled(), 'off on a new install' );
}

/**
 * Schema 7 already reached (a later update): no new decision.
 */
function test_schema7_decides_once() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( true );

	Installer::decide( 7 );
	devorba_assert( false === Toggle::enabled(), 'a site already on schema 7 keeps its choice' );
}

/**
 * The decision writes the settings: a site from before 0.5.1 (settings stored without
 * media_duplicate) keeps its old default, as Plugin::keep_previous_defaults() gives it.
 */
function test_schema7_keeps_previous_defaults() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( true );
	$stored = get_option( Settings::OPTION );
	unset( $stored['media_duplicate'] );
	update_option( Settings::OPTION, $stored );
	Settings::flush_cache();

	Installer::decide( 6 );
	devorba_assert( true === Toggle::enabled(), 'on after the migration' );
	devorba_assert_eq( Settings::get()['media_duplicate'], 1, 'media copies kept on, as before 0.5.1' );
}

/**
 * Translated shop types counted: products, variations, categories, tags, brands, global attributes; one
 * group per translated item, items without a translation and other types not counted.
 */
function test_woo_translated_count_types() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_clear_shop_rows();
	$n = 900000;
	foreach ( array( 'post_product', 'post_product_variation', 'tax_product_cat', 'tax_product_tag', 'tax_product_brand', 'tax_pa_culoare', 'post_page', 'tax_category' ) as $type ) {
		$ro = ++$n;
		Translations::set( $type, $ro, 'ro' );
		Translations::set( $type, ++$n, 'en', (int) Translations::row( $type, $ro )['group_id'], 'ro' );
	}
	Translations::set( 'post_product', ++$n, 'ro' ); // Not translated.
	Translations::set( 'tax_paxx', ++$n, 'ro' );
	Translations::set( 'tax_paxx', ++$n, 'en', (int) Translations::row( 'tax_paxx', $n - 1 )['group_id'], 'ro' ); // Not an attribute (no pa_ prefix).
	devorba_assert_eq( Toggle::translated_count(), 6, 'six translated shop groups (brands of WooCommerce 9.6+ included)' );
}

/**
 * Saving the other settings keeps the switch; the sanitizer keeps only the known integrations, as 0/1.
 */
function test_saving_other_settings_keeps_integrations() {
	Toggle::set( true );
	Settings::update( array_merge( Settings::get(), array( 'languages' => array( 'ro', 'en' ) ) ) );
	devorba_assert_eq( Settings::get()['integrations']['woocommerce'], 1, 'still on after saving other settings' );
	devorba_assert_eq( Settings::sanitize( array( 'integrations' => array( 'woocommerce' => '1', 'acf' => 1 ) ) )['integrations'], array( 'woocommerce' => 1 ), 'only known keys, as 0/1' );
	devorba_assert_eq( Settings::sanitize( array( 'integrations' => 'yes' ) )['integrations'], array( 'woocommerce' => 0 ), 'junk gives the default' );
	devorba_assert( in_array( 'integrations', Settings::ROUTING_KEYS, true ), 'turning it on changes the routes' );
}

/**
 * wp devorba integration woocommerce status|on|off: status shows the state and the number of
 * translated groups; off asks for --yes when translations exist and deletes nothing.
 */
function test_cli_status_and_off_requires_yes() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_clear_shop_rows();
	$ro  = devorba_test_toggle_product( true );
	$cmd = new IntegrationCommand();

	$out = $cmd->run( 'status', false );
	devorba_assert_eq( array( $out['status'], $out['enabled'], $out['translated'] ), array( 'ok', false, 1 ), 'status: off, one translated group' );
	devorba_assert_eq( $out['message'], 'WooCommerce shop translation: off. Translated shop groups: 1.', 'status message' );

	$out = $cmd->run( 'on', false );
	devorba_assert_eq( array( $out['status'], $out['enabled'] ), array( 'ok', true ), 'on' );
	devorba_assert( true === Toggle::enabled(), 'stored on' );
	devorba_assert_eq( $out['message'], 'WooCommerce shop translation: on. Translated shop groups: 1.', 'on message' );

	$out = $cmd->run( 'off', false );
	devorba_assert_eq( array( $out['status'], $out['enabled'] ), array( 'confirm', true ), 'off without --yes is refused while translations exist' );
	devorba_assert( true === Toggle::enabled(), 'still on' );
	devorba_assert( false !== strpos( $out['message'], '--yes' ), 'the message names --yes' );
	devorba_assert( false !== strpos( $out['message'], 'not synced between languages' ), 'the message says what is not synced while off' );

	$out = $cmd->run( 'off', true );
	devorba_assert_eq( array( $out['status'], $out['enabled'], $out['translated'] ), array( 'ok', false, 1 ), 'off with --yes' );
	devorba_assert( false === Toggle::enabled(), 'stored off' );
	devorba_assert( null !== Translations::row( 'post_product', $ro ), 'the translations are kept' );

	devorba_assert_eq( $cmd->run( 'maybe', false )['status'], 'error', 'unknown action' );

	devorba_test_toggle_clear_shop_rows();
	Toggle::set( true );
	devorba_assert_eq( array_slice( $cmd->run( 'off', false ), 0, 2 ), array( 'status' => 'ok', 'enabled' => false ), 'off needs no --yes without translations' );

	$deferred = \WP_CLI::get_deferred_additions();
	devorba_assert_eq( $deferred['devorba integration woocommerce']['callable'] ?? null, IntegrationCommand::class, 'wp devorba integration woocommerce is registered' );
}

/* ------------------------------------------------------------ Turning it on (Task 2) ------------------------------------------------------------ */

/**
 * The upgrade queue as left by an earlier site: empty, nothing to align (a site installed on 0.7+).
 */
function devorba_test_toggle_queue_reset(): void {
	foreach ( array( Upgrade::PENDING, Upgrade::STATE, Upgrade::LOCK ) as $option ) {
		delete_option( $option );
	}
	update_option( Upgrade::ALIGNED, DEVORBA_VERSION, false );
	// As on a site that never had the switch on (turning it off marks it for a resync).
	delete_option( Toggle::WAS_OFF );
}

/**
 * Count the 0→1 transitions (devorba/woocommerce_enabled) while $fn runs.
 */
function devorba_test_toggle_count_enabled( callable $fn ): int {
	$count   = 0;
	$counter = static function () use ( &$count ): void {
		++$count;
	};
	add_action( 'devorba/woocommerce_enabled', $counter );
	try {
		$fn();
	} finally {
		remove_action( 'devorba/woocommerce_enabled', $counter );
	}
	return $count;
}

/**
 * Run $fn with the upgrade lock held, as if another request were running the queue: queue() writes
 * the queue but cannot run it, so the queue can be read.
 */
function devorba_test_toggle_with_lock( callable $fn ): void {
	$token = Upgrade::lock( 60 );
	devorba_assert( null !== $token, 'upgrade lock taken' );
	try {
		$fn();
	} finally {
		Upgrade::unlock( (string) $token );
	}
}

/**
 * A product created while the switch was off has no language row. Turning the switch on queues the
 * backfill: once the queue has run (the module is loaded), the product has the default language.
 */
function test_enabling_queues_backfill() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	$id = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Creat cu comutatorul oprit' ) );
	Translations::remove( 'post_product', $id ); // As the module does not run while off.
	devorba_assert( null === Translations::row( 'post_product', $id ), 'no language row while off' );

	devorba_test_toggle_with_lock(
		static function (): void {
			Toggle::set( true );
			devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'backfill', 'labels' ), 'backfill and labels queued' );
		}
	);
	Upgrade::run();
	$row = Translations::row( 'post_product', $id );
	devorba_assert_eq( null === $row ? null : $row['lang'], 'ro', 'the product got the default language' );
	devorba_assert_eq( get_option( Upgrade::PENDING ), array(), 'queue finished' );
}

/**
 * Never aligned (a 0.6.x site, or a WPML import, with the switch off until now): turning it on
 * queues the work of an old site too, as activating WooCommerce does.
 */
function test_enabling_never_aligned_queues_old_site_tasks() {
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	delete_option( Upgrade::ALIGNED );
	devorba_test_toggle_with_lock(
		static function (): void {
			Toggle::set( true );
			devorba_assert_eq( get_option( Upgrade::PENDING ), array_merge( array( 'backfill', 'labels' ), Upgrade::OLD_SITE_TASKS ), 'old site tasks queued' );
		}
	);
}

/**
 * set( true ) twice: on_enabled() runs once, the tasks are in the queue once.
 */
function test_enabling_twice_queues_once() {
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	devorba_test_toggle_with_lock(
		static function (): void {
			$runs = devorba_test_toggle_count_enabled(
				static function (): void {
					Toggle::set( true );
					Toggle::set( true );
				}
			);
			devorba_assert_eq( $runs, 1, 'on_enabled() once' );
			devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'backfill', 'labels' ), 'each task queued once' );
		}
	);
}

/**
 * Every writer of the switch runs on_enabled() exactly once per 0→1 transition: Toggle::set(),
 * Settings::update() (what the REST settings save and the import's settings step call), the CLI,
 * a direct update_option(), the add_option() of a site without stored settings, and the schema-7
 * decision inside Plugin::maybe_install() (plugins_loaded 1, before boot() adds its listeners).
 * Saves that keep it on, and turning it off, run nothing.
 */
function test_enabling_runs_once_per_transition_on_every_path() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_clear_shop_rows();
	$paths = array(
		'Toggle::set()'      => static function (): void {
			Toggle::set( true );
		},
		'Settings::update()' => static function (): void {
			$settings                                = Settings::get();
			$settings['integrations']['woocommerce'] = 1;
			Settings::update( $settings );
		},
		'CLI'                => static function (): void {
			( new IntegrationCommand() )->run( 'on', false );
		},
		'update_option()'    => static function (): void {
			$stored                                = get_option( Settings::OPTION );
			$stored['integrations']['woocommerce'] = 1;
			update_option( Settings::OPTION, $stored );
		},
		'add_option()'       => static function (): void {
			$stored = get_option( Settings::OPTION );
			delete_option( Settings::OPTION );
			$stored['integrations'] = array( 'woocommerce' => 1 );
			add_option( Settings::OPTION, $stored );
		},
		'maybe_install()'    => static function (): void {
			devorba_test_toggle_product( true );
			update_option( 'devorba_db_version', 6 );
			// maybe_install() leaves the private flag register_strings set: put it back.
			$flag = new \ReflectionProperty( Plugin::class, 'register_strings' );
			$flag->setAccessible( true );
			$before = $flag->getValue();
			try {
				Plugin::maybe_install();
			} finally {
				$flag->setValue( $before );
			}
		},
	);
	foreach ( $paths as $name => $path ) {
		devorba_test_toggle_off();
		devorba_test_toggle_queue_reset();
		devorba_test_toggle_with_lock(
			static function () use ( $name, $path ): void {
				devorba_assert_eq( devorba_test_toggle_count_enabled( $path ), 1, "{$name}: on_enabled() once" );
				Settings::flush_cache();
				devorba_assert( Toggle::enabled(), "{$name}: on" );
				devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'backfill', 'labels' ), "{$name}: queued" );
			}
		);
	}
	devorba_assert_eq( (int) get_option( 'devorba_db_version' ), DEVORBA_DB_VERSION, 'maybe_install() reached schema 7' );

	$runs = devorba_test_toggle_count_enabled(
		static function (): void {
			Settings::update( array_merge( Settings::get(), array( 'hreflang' => 0 ) ) );
			Toggle::set( false );
			Toggle::set( false );
		}
	);
	devorba_assert_eq( $runs, 0, 'saves that keep it on, and turning it off, run nothing' );
}

/**
 * The schema-7 decision writes the option itself: no Context::reset() at plugins_loaded 1. The
 * rewrite rules are dropped (not rebuilt: the module is not loaded in this request), so the next
 * request builds them with the shop routes; maybe_upgrade() regenerates them after the update.
 */
function test_schema7_decision_has_no_early_side_effects() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( true );
	update_option( 'rewrite_rules', array( 'x' => 'y' ) );
	$resets = did_action( 'devorba/language_ready' );

	Toggle::decide_for_existing_site();
	devorba_assert( Toggle::enabled(), 'on' );
	devorba_assert( empty( get_option( 'rewrite_rules' ) ), 'rules dropped at the decision, not rebuilt' );
	devorba_assert_eq( did_action( 'devorba/language_ready' ), $resets, 'no Context::reset() at the decision' );

	update_option( 'devorba_version', '0.7.5-old' );
	Plugin::maybe_upgrade();
	devorba_assert( ! empty( get_option( 'rewrite_rules' ) ), 'the plugin update regenerates the rules' );
}

/**
 * Updating from 0.7.x (schema 6) with the switch off queues no shop work and writes no queue; on
 * a 0.6.x site (schema 5) the old-site work waits for the switch too.
 */
function test_upgrade_from_07_with_switch_off_queues_nothing() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_clear_shop_rows();
	foreach ( array( 6, 5 ) as $from ) {
		devorba_test_toggle_off();
		devorba_test_toggle_queue_reset();
		Installer::migrate( $from );
		devorba_assert( ! Toggle::enabled(), "from {$from}: still off" );
		devorba_assert_eq( get_option( Upgrade::PENDING, 'none' ), 'none', "from {$from}: no queue written" );
	}
}

/**
 * Updating from 0.7.x with the switch already on (the WooCommerce work of 0.7 is done): nothing
 * new is queued.
 */
function test_upgrade_from_07_with_switch_on_queues_nothing() {
	Toggle::set( true );
	devorba_test_toggle_queue_reset();
	Installer::migrate( 6 );
	devorba_assert_eq( get_option( Upgrade::PENDING, 'none' ), 'none', 'no queue written' );
}

/**
 * With the switch off, activating WooCommerce, going to two languages, the update from 0.7.0 and
 * the end of an import queue nothing: turning the switch on queues the work.
 */
function test_switch_off_other_triggers_queue_nothing() {
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	delete_option( Upgrade::ALIGNED );
	do_action( 'activated_plugin', 'woocommerce/woocommerce.php' );
	devorba_test_langs( array( 'ro' ) );
	devorba_test_langs( array( 'ro', 'en' ) );
	Upgrade::after_update( '0.7.0' );
	Upgrade::after_import();
	devorba_assert_eq( get_option( Upgrade::PENDING, 'none' ), 'none', 'no queue written while off' );
}

/**
 * Run a whole WPML import through the engine (the HTTP checks answered locally).
 */
function devorba_test_toggle_import(): void {
	devorba_impf_steps();
	$http = static function () {
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $http, 10, 3 );
	try {
		$engine = new \DeVorba\Import\Engine();
		$engine->start( array() );
		for ( $i = 0; $i < 500 && empty( $engine->run_batch()['done'] ); $i++ ) {
			continue;
		}
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert( (bool) get_option( \DeVorba\Import\Checks::MIGRATED_OPTION ), 'import finished' );
}

/**
 * A WPML site with a product translated by WooCommerce Multilingual (ro + en): the import turns the
 * switch on, and the shop work is queued.
 */
function test_import_with_products_enables_switch() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	$ro = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Importat ro' ) );
	$en = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Imported en' ) );
	\DeVorba\Tests\Wpml\Seed::site( array( 'ro', 'en' ), array( 'custom_posts_sync_option' => array( 'post' => '1', 'page' => '1', 'product' => '1' ) ) );
	\DeVorba\Tests\Wpml\Seed::group( 'post_product', array( 'ro' => $ro, 'en' => $en ), 'ro' );

	$runs = 0;
	devorba_test_toggle_with_lock(
		static function () use ( &$runs ): void {
			$runs = devorba_test_toggle_count_enabled( 'devorba_test_toggle_import' );
		}
	);
	devorba_assert_eq( Translations::translation( 'post_product', $ro, 'en' ), $en, 'product group imported' );
	devorba_assert( Toggle::enabled(), 'the import turned the switch on' );
	devorba_assert_eq( $runs, 1, 'on_enabled() once' );
	devorba_assert_eq( get_option( Upgrade::PENDING ), array_merge( array( 'backfill', 'labels' ), Upgrade::OLD_SITE_TASKS ), 'the shop work of the imported groups queued' );
}

/**
 * A WPML site without translated products: the import leaves the switch off.
 */
function test_import_without_products_leaves_switch() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	devorba_impf_site();
	$ro = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Doar ro' ) );
	\DeVorba\Tests\Wpml\Seed::group( 'post_product', array( 'ro' => $ro ), 'ro' );

	devorba_test_toggle_import();
	devorba_assert( ! Toggle::enabled(), 'still off' );
	devorba_assert_eq( Toggle::translated_count(), 0, 'no translated shop group' );
}

/**
 * on_enabled() only writes the queue: nothing runs inside the option hook, even when the queue
 * could run (no lock held, WooCommerce loaded).
 */
function test_enabling_does_not_run_the_queue_inline() {
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	$id = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Fara rand' ) );
	Translations::remove( 'post_product', $id );
	Toggle::set( true );
	devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'backfill', 'labels' ), 'queued, not run' );
	devorba_assert( null === Translations::row( 'post_product', $id ), 'the backfill did not run inside the hook' );
	Upgrade::run();
	devorba_assert_eq( get_option( Upgrade::PENDING ), array(), 'the next run finishes it' );
}

/**
 * The import resets the alignment marker before it turns the switch on, so the old-site tasks are
 * queued by on_enabled() itself (this is what keeps them when WooCommerce is inactive at that time,
 * where after_import() cannot queue them).
 */
function test_import_resets_alignment_before_enabling() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	$ro = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Ordine ro' ) );
	$en = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Order en' ) );
	\DeVorba\Tests\Wpml\Seed::site( array( 'ro', 'en' ), array( 'custom_posts_sync_option' => array( 'post' => '1', 'page' => '1', 'product' => '1' ) ) );
	\DeVorba\Tests\Wpml\Seed::group( 'post_product', array( 'ro' => $ro, 'en' => $en ), 'ro' );

	$aligned = 'unset';
	$spy     = static function () use ( &$aligned ): void {
		$aligned = get_option( Upgrade::ALIGNED, false );
	};
	add_action( 'devorba/woocommerce_enabled', $spy );
	try {
		devorba_test_toggle_with_lock( 'devorba_test_toggle_import' );
	} finally {
		remove_action( 'devorba/woocommerce_enabled', $spy );
	}
	devorba_assert( false === $aligned, 'the marker was already reset when the switch turned on' );
}

/* ------------------------------------------------------------ The offer (Task 3) ------------------------------------------------------------ */

/**
 * The offer's render output.
 */
function devorba_test_toggle_offer_html(): string {
	ob_start();
	Toggle::render_offer();
	return (string) ob_get_clean();
}

/**
 * Run an admin-post handler of the offer with $action's nonce (or none), catching wp_die().
 *
 * @return string|null The wp_die message, or null when the handler returned.
 */
function devorba_test_toggle_post( string $handler, string $action, bool $with_nonce ): ?string {
	$_REQUEST['_wpnonce'] = $with_nonce ? wp_create_nonce( $action ) : 'bad';
	$died                 = null;
	$die                  = static function () use ( &$died ) {
		return static function ( $message ) use ( &$died ): void {
			$died = is_scalar( $message ) ? (string) $message : 'died';
			throw new \RuntimeException( 'died' );
		};
	};
	add_filter( 'wp_die_handler', $die, PHP_INT_MAX );
	try {
		Toggle::$handler( false );
	} catch ( \RuntimeException $e ) {
		unset( $e );
	} finally {
		remove_filter( 'wp_die_handler', $die, PHP_INT_MAX );
		unset( $_REQUEST['_wpnonce'] );
	}
	return $died;
}

function devorba_test_toggle_user( string $role ): int {
	$id = (int) wp_insert_user( array( 'user_login' => 'woo' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => $role ) );
	wp_set_current_user( $id );
	return $id;
}

/**
 * Run $fn as a new user with $role, then give the current user back (the next tests run as the
 * user they started with). $fn may switch to another user (devorba_test_toggle_user()).
 */
function devorba_test_toggle_as( string $role, callable $fn ): void {
	$previous = get_current_user_id();
	devorba_test_toggle_user( $role );
	try {
		$fn();
	} finally {
		wp_set_current_user( $previous );
	}
}

function devorba_test_toggle_offer_reset(): void {
	devorba_test_toggle_off();
	delete_option( Toggle::DISMISSED );
}

function test_offer_shows_for_admin_when_off() {
	devorba_test_toggle_offer_reset();
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			devorba_assert( Toggle::should_offer(), 'offered' );
			$html = devorba_test_toggle_offer_html();
			foreach ( array( 'DeVorbaWP found WooCommerce. Turn on shop translation?', 'Turn on', 'Not now', 'You can change this later in DeVorbaWP → Settings → Integrations.', 'devorba_woo_enable', 'devorba_woo_dismiss', '_wpnonce=' ) as $needle ) {
				devorba_assert( false !== strpos( $html, $needle ), "offer contains: {$needle}" );
			}
		}
	);
}

function test_offer_hidden_when_on() {
	devorba_test_toggle_offer_reset();
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			Toggle::set( true );
			devorba_assert( ! Toggle::should_offer(), 'not offered while on' );
			devorba_assert_eq( devorba_test_toggle_offer_html(), '', 'no output' );
		}
	);
}

function test_offer_hidden_for_editor() {
	devorba_test_toggle_offer_reset();
	devorba_test_toggle_as(
		'editor',
		static function (): void {
			devorba_assert( ! Toggle::should_offer(), 'not offered to an editor' );
			devorba_assert_eq( devorba_test_toggle_offer_html(), '', 'no output' );
		}
	);
}

function test_dismiss_hides_offer_for_good() {
	devorba_test_toggle_offer_reset();
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			devorba_assert_eq( devorba_test_toggle_post( 'dismiss', 'devorba_woo_dismiss', false ), 'The link you followed has expired.', 'dismiss needs the nonce' );
			devorba_assert( Toggle::should_offer(), 'still offered after a refused dismiss' );
			devorba_assert( null === devorba_test_toggle_post( 'dismiss', 'devorba_woo_dismiss', true ), 'dismiss with the nonce' );
			devorba_assert( ! Toggle::should_offer(), 'hidden' );
			devorba_assert_eq( (int) get_option( Toggle::DISMISSED ), 1, 'stored' );
			devorba_assert( ! in_array( Toggle::DISMISSED, array_keys( wp_load_alloptions() ), true ), 'not autoloaded' );
			do_action( 'activated_plugin', 'woocommerce/woocommerce.php' );
			devorba_assert( ! Toggle::should_offer(), 'hidden after WooCommerce is activated again' );
		}
	);
}

function test_enable_action_checks_nonce_and_cap() {
	devorba_test_toggle_offer_reset();
	devorba_test_toggle_as(
		'editor',
		static function (): void {
			devorba_assert( null !== devorba_test_toggle_post( 'enable', 'devorba_woo_enable', true ), 'an editor is refused' );
			devorba_assert( ! Toggle::enabled(), 'still off' );
			devorba_test_toggle_user( 'administrator' );
			devorba_assert( null !== devorba_test_toggle_post( 'enable', 'devorba_woo_enable', false ), 'no valid nonce: refused' );
			devorba_assert( ! Toggle::enabled(), 'still off' );
			devorba_test_toggle_with_lock(
				static function (): void {
					devorba_assert( null === devorba_test_toggle_post( 'enable', 'devorba_woo_enable', true ), 'valid nonce, administrator' );
				}
			);
			devorba_assert( true === Toggle::enabled(), 'on' );
			devorba_assert( ! Toggle::should_offer(), 'no more offer' );
		}
	);
}

/**
 * The message after "Turn on" (the offer) comes from a one-time flag of the user, not from the URL:
 * shown once, then gone (dismissing another notice there goes back to the same URL: 0.8.0 showed
 * it again).
 */
function test_success_notice_after_enable() {
	devorba_test_toggle_offer_reset();
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			devorba_assert_eq( devorba_test_toggle_done_html(), '', 'nothing before' );
			devorba_test_toggle_with_lock(
				static function (): void {
					devorba_assert( null === devorba_test_toggle_post( 'enable', Toggle::ENABLE_ACTION, true ), 'turned on' );
				}
			);
			$html = devorba_test_toggle_done_html();
			devorba_assert( false !== strpos( $html, 'notice-success' ) && false !== strpos( $html, 'Shop translation is on. DeVorbaWP prepares the shop in the background.' ), 'success notice' );
			devorba_assert_eq( devorba_test_toggle_done_html(), '', 'shown once' );
			// The 0.8.0 URL parameter means nothing now.
			$_GET['devorba_woo'] = 'on';
			try {
				devorba_assert_eq( devorba_test_toggle_done_html(), '', 'not from the URL' );
			} finally {
				unset( $_GET['devorba_woo'] );
			}
		}
	);
}

/**
 * The output of render_done().
 */
function devorba_test_toggle_done_html(): string {
	ob_start();
	Toggle::render_done();
	return (string) ob_get_clean();
}

/**
 * POST /settings/integrations as the current user.
 */
function devorba_test_toggle_rest_save( bool $on ): \WP_REST_Response {
	$request = new \WP_REST_Request( 'POST', '/devorba/v1/settings/integrations' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( (string) wp_json_encode( array( 'integrations' => array( 'woocommerce' => $on ) ) ) );
	return rest_do_request( $request );
}

/**
 * Saving the switch from Settings (off, then on) leaves a one-time message for the page reloaded
 * after the save; only for the user who saved it; a save that changes nothing leaves none.
 */
function test_settings_save_leaves_a_one_time_message() {
	devorba_test_toggle_queue_reset();
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			Toggle::set( true );
			delete_user_meta( get_current_user_id(), Toggle::FLASH );
			devorba_assert_eq( devorba_test_toggle_rest_save( true )->get_status(), 200, 'on again: saved' );
			devorba_assert_eq( devorba_test_toggle_done_html(), '', 'no change: no message' );

			devorba_assert_eq( devorba_test_toggle_rest_save( false )->get_status(), 200, 'off: saved' );
			$me   = get_current_user_id();
			$html = devorba_test_toggle_done_html();
			devorba_assert( false !== strpos( $html, 'Shop translation is off. Products of every language now show together in the shop.' ), 'off message' );
			devorba_assert_eq( devorba_test_toggle_done_html(), '', 'off message shown once' );

			devorba_test_toggle_with_lock(
				static function (): void {
					devorba_assert_eq( devorba_test_toggle_rest_save( true )->get_status(), 200, 'on: saved' );
				}
			);
			// Another administrator does not get it.
			devorba_test_toggle_user( 'administrator' );
			devorba_assert_eq( devorba_test_toggle_done_html(), '', 'not for another user' );
			wp_set_current_user( $me );
			$html = devorba_test_toggle_done_html();
			devorba_assert( false !== strpos( $html, 'Shop translation is on. DeVorbaWP prepares the shop in the background.' ), 'on message' );
			devorba_assert_eq( devorba_test_toggle_done_html(), '', 'on message shown once' );
		}
	);
}

/**
 * A flag older than its lifetime is dropped without a message (a user who saved and never came back
 * to the admin does not see it days later).
 */
function test_switch_message_expires() {
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			Toggle::set( true );
			update_user_meta(
				get_current_user_id(),
				Toggle::FLASH,
				array(
					'state' => 'on',
					'time'  => time() - Toggle::FLASH_TTL - 1,
					'blog'  => get_current_blog_id(),
				)
			);
			devorba_assert_eq( devorba_test_toggle_done_html(), '', 'expired: no message' );
			devorba_assert( '' === get_user_meta( get_current_user_id(), Toggle::FLASH, true ), 'expired flag removed' );
		}
	);
}

function test_no_option_read_without_woocommerce() {
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			global $wpdb;
			Loader::$woocommerce_override = false;
			try {
				wp_cache_delete( Toggle::DISMISSED, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				$before = $wpdb->num_queries;
				devorba_assert( ! Toggle::should_offer(), 'not offered without WooCommerce' );
				devorba_assert_eq( $wpdb->num_queries - $before, 0, 'no query' );
			} finally {
				Loader::$woocommerce_override = null;
			}
		}
	);
}

/* ------------------------------------------------------------ Settings screen (Task 4) ------------------------------------------------------------ */

/**
 * Turning the switch off is a choice: the offer does not come back after it, whoever turned it off.
 */
function test_turning_off_dismisses_the_offer() {
	devorba_test_toggle_offer_reset();
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			devorba_test_toggle_with_lock(
				static function (): void {
					Toggle::set( true );
				}
			);
			devorba_assert( false === get_option( Toggle::DISMISSED ), 'not dismissed by turning on' );
			Toggle::set( false );
			devorba_assert_eq( (int) get_option( Toggle::DISMISSED ), 1, 'turning off dismisses the offer' );
			devorba_assert( ! in_array( Toggle::DISMISSED, array_keys( wp_load_alloptions() ), true ), 'not autoloaded' );
			devorba_assert( ! Toggle::should_offer(), 'no offer after turning it off' );
			devorba_assert_eq( devorba_test_toggle_offer_html(), '', 'no output' );
		}
	);
}

/**
 * Multisite: user meta is shared by the network, so the flag names its site; another site of the
 * network neither shows nor uses it.
 */
function test_switch_message_only_on_its_site() {
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			Toggle::set( true );
			Toggle::flash( true );
			$flag = get_user_meta( get_current_user_id(), Toggle::FLASH, true );
			devorba_assert_eq( $flag['blog'], get_current_blog_id(), 'flag names its site' );
			$flag['blog'] = get_current_blog_id() + 1;
			update_user_meta( get_current_user_id(), Toggle::FLASH, $flag );
			devorba_assert_eq( devorba_test_toggle_done_html(), '', 'not on another site' );
			devorba_assert( '' !== get_user_meta( get_current_user_id(), Toggle::FLASH, true ), 'left for its site' );
			$flag['blog'] = get_current_blog_id();
			update_user_meta( get_current_user_id(), Toggle::FLASH, $flag );
			devorba_assert( false !== strpos( devorba_test_toggle_done_html(), 'Shop translation is on.' ), 'shown on its site' );
		}
	);
}

/**
 * The message says what the switch is now: a flag "on" left while the switch was turned off again
 * meanwhile shows nothing (and is used up).
 */
function test_success_notice_only_while_on() {
	devorba_test_toggle_offer_reset();
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			Toggle::flash( true );
			devorba_assert_eq( devorba_test_toggle_done_html(), '', 'no success notice while off' );
			devorba_assert( '' === get_user_meta( get_current_user_id(), Toggle::FLASH, true ), 'flag used up' );
		}
	);
}

/**
 * Turning the switch off clears an alignment notice not yet dismissed: shown after a later turn on,
 * it would look like a new alignment.
 */
function test_turning_off_clears_the_alignment_notice() {
	devorba_test_toggle_queue_reset();
	Toggle::set( true );
	update_option( Upgrade::NOTICE, array( 'stock' => array( 168, 169 ), 'unmatched' => array(), 'time' => time() ), false );
	Toggle::set( false );
	devorba_assert( false === get_option( Upgrade::NOTICE ), 'notice cleared' );
}

/**
 * The offer is not shown on DeVorbaWP's Settings (the switch is there) and Import (a migration is
 * running) screens; it is everywhere else in the admin.
 */
function test_offer_hidden_on_settings_and_import_screens() {
	devorba_test_toggle_offer_reset();
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			foreach ( array( 'devorba-settings' => '', 'devorba-import' => '', 'devorba' => 'offer', 'wc-settings' => 'offer' ) as $page => $expected ) {
				$_GET['page'] = $page;
				try {
					$html = devorba_test_toggle_offer_html();
				} finally {
					unset( $_GET['page'] );
				}
				devorba_assert_eq( '' === $html ? '' : 'offer', $expected, "offer on page={$page}" );
			}
			devorba_assert( '' !== devorba_test_toggle_offer_html(), 'offer on a screen without page=' );
		}
	);
}

/**
 * The site goes from one language to two with the switch on: the backfill is only queued inside the
 * option hook (write only), the next run does it.
 */
function test_second_language_queues_without_running() {
	devorba_test_langs( array( 'ro' ) );
	devorba_test_toggle_queue_reset();
	$id = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Fara rand' ) );
	Translations::remove( 'post_product', $id );
	devorba_test_langs( array( 'ro', 'en' ) );
	$pending = (array) get_option( Upgrade::PENDING, array() );
	devorba_assert( in_array( 'backfill', $pending, true ) && in_array( 'labels', $pending, true ), 'backfill and labels queued' );
	devorba_assert( null === Translations::row( 'post_product', $id ), 'the backfill did not run inside the hook' );
}

/**
 * POST /settings/integrations turns the switch off and on; turning it on queues the shop migration
 * (the option hook, as for every other way of turning it on).
 */
function test_rest_integrations_section_saves_the_switch() {
	devorba_test_toggle_queue_reset();
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			$post = static function ( $on ): \WP_REST_Response {
				$request = new \WP_REST_Request( 'POST', '/devorba/v1/settings/integrations' );
				$request->set_header( 'Content-Type', 'application/json' );
				$request->set_body( (string) wp_json_encode( array( 'integrations' => array( 'woocommerce' => $on ) ) ) );
				return rest_do_request( $request );
			};
			$r = $post( false );
			devorba_assert_eq( $r->get_status(), 200, 'off: saved' );
			devorba_assert( ! Toggle::enabled(), 'off' );
			$count = devorba_test_toggle_count_enabled(
				static function () use ( $post ): void {
					devorba_test_toggle_with_lock(
						static function () use ( $post ): void {
							devorba_assert_eq( $post( true )->get_status(), 200, 'on: saved' );
						}
					);
				}
			);
			devorba_assert( Toggle::enabled(), 'on' );
			devorba_assert_eq( $count, 1, 'turning it on through REST runs on_enabled() once' );
			// On, off, on again: the repair after a time off is queued too.
			devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'backfill', 'labels', 'link', 'variations', 'align', 'reviews', 'resync' ), 'shop migration and repair queued' );
		}
	);
}

/**
 * "Resync products" (Settings → Advanced) calls a route of the module, which is not loaded while the
 * switch is off: the catalog offers it only while on.
 */
function test_catalog_offers_resync_only_while_on() {
	devorba_test_toggle_as(
		'administrator',
		static function (): void {
			devorba_assert( true === \DeVorba\Admin\SettingsCatalog::catalog()['woocommerce'], 'on: resync offered' );
			devorba_test_toggle_off();
			$catalog = \DeVorba\Admin\SettingsCatalog::catalog();
			devorba_assert( false === $catalog['woocommerce'], 'off: no resync' );
			devorba_assert( false === $catalog['woocommerceResume'], 'off: no resume' );
		}
	);
}

/**
 * The app config of the settings screen says whether WooCommerce is active and how many shop items
 * are translated (for the warning when turning the switch off); the count is only computed there.
 */
function test_app_config_woocommerce() {
	global $wpdb;
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( true );
	devorba_test_toggle_product( false );
	devorba_test_toggle_as(
		'administrator',
		static function () use ( $wpdb ): void {
			$config = \DeVorba\Admin\App::config( 'settings' );
			devorba_assert_eq( $config['woocommerce'] ?? null, array( 'active' => true, 'translated' => 1 ), 'settings: active, one translated item' );
			\DeVorba\Admin\App::config( 'overview' );
			$before = $wpdb->num_queries;
			$config = \DeVorba\Admin\App::config( 'overview' );
			devorba_assert_eq( $config['woocommerce'] ?? null, array( 'active' => true, 'translated' => 0 ), 'other screens: not counted' );
			devorba_assert_eq( $wpdb->num_queries - $before, 0, 'other screens: no query' );
			Loader::$woocommerce_override = false;
			try {
				$before = $wpdb->num_queries;
				$config = \DeVorba\Admin\App::config( 'settings' );
				devorba_assert_eq( $config['woocommerce'] ?? null, array( 'active' => false, 'translated' => 0 ), 'without WooCommerce: inactive, not counted' );
				devorba_assert_eq( $wpdb->num_queries - $before, 0, 'without WooCommerce: no query' );
			} finally {
				Loader::$woocommerce_override = null;
			}
		}
	);
}

/* ------------------------------------------------------------ Shop types while off (Task 4 review) ------------------------------------------------------------ */

/**
 * The switch off with WooCommerce active: the shop types are not translatable (no language
 * filtering) and Settings → Content does not list them, whatever the stored settings say; the
 * stored flags are kept, so turning the switch on makes them translatable again.
 */
function test_shop_types_not_translatable_while_off() {
	devorba_test_langs( array( 'ro', 'en' ) );
	$settings                              = Settings::get();
	$settings['post_types']['product']     = 1;
	$settings['taxonomies']['product_cat'] = 1;
	$settings['taxonomies']['pa_zz_off']   = 1;
	Settings::update( $settings );
	devorba_assert( devorba_is_translatable_post_type( 'product' ), 'on: product translatable' );
	devorba_assert( devorba_is_translatable_post_type( 'product_variation' ), 'on: variations follow' );

	devorba_test_toggle_off();
	foreach ( array( 'product', 'product_variation' ) as $type ) {
		devorba_assert( ! devorba_is_translatable_post_type( $type ), "off: {$type} not translatable" );
	}
	foreach ( array( 'product_cat', 'product_tag', 'product_brand', 'pa_zz_off' ) as $tax ) {
		devorba_assert( ! devorba_is_translatable_taxonomy( $tax ), "off: {$tax} not translatable" );
	}
	devorba_assert( devorba_is_translatable_post_type( 'post' ), 'off: posts still translatable' );
	devorba_assert( devorba_is_translatable_taxonomy( 'category' ), 'off: categories still translatable' );
	$names = Settings::translatable_names();
	devorba_assert( ! in_array( 'product', $names['post_types'], true ) && ! in_array( 'product_cat', $names['taxonomies'], true ), 'off: not in translatable_names()' );

	// No language filtering on a product query.
	$ro   = devorba_test_post( array( 'post_type' => 'product', 'post_title' => 'Zz ro' ), 'ro' );
	$en   = devorba_test_post( array( 'post_type' => 'product', 'post_title' => 'Zz en' ), 'en' );
	$ids  = get_posts( array( 'post_type' => 'product', 'post__in' => array( $ro, $en ), 'fields' => 'ids', 'suppress_filters' => false ) );
	sort( $ids );
	devorba_assert_eq( $ids, array( $ro, $en ), 'off: products of every language are listed' );

	// Settings → Content: not listed, and the stored flags survive a Content save.
	$catalog = \DeVorba\Admin\SettingsCatalog::catalog();
	devorba_assert( true === ( $catalog['shopOff'] ?? null ), 'off: catalog says the shop is off' );
	devorba_assert( ! in_array( 'product', array_column( $catalog['postTypes'], 'name' ), true ), 'off: product not offered' );
	devorba_assert( ! in_array( 'product_cat', array_column( $catalog['taxonomies'], 'name' ), true ), 'off: product_cat not offered' );
	devorba_assert( array() === array_filter( array_column( $catalog['taxonomies'], 'name' ), static function ( $name ) { return 0 === strpos( (string) $name, 'pa_' ); } ), 'off: no attribute offered' );
	$stored = Settings::get();
	$result = \DeVorba\Admin\SettingsCatalog::apply( 'content', $stored, array( 'post_types' => array( 'post' => 1, 'page' => 1 ), 'taxonomies' => array( 'category' => 1 ) ) );
	devorba_assert( is_array( $result ), 'content save accepted' );
	Settings::update( $result );
	devorba_assert_eq( Settings::get()['post_types']['product'] ?? null, 1, 'off: stored product flag kept' );
	devorba_assert_eq( Settings::get()['taxonomies']['product_cat'] ?? null, 1, 'off: stored product_cat flag kept' );

	devorba_test_toggle_with_lock(
		static function (): void {
			Toggle::set( true );
		}
	);
	devorba_assert( devorba_is_translatable_post_type( 'product' ), 'on again: product translatable' );
	devorba_assert( devorba_is_translatable_taxonomy( 'product_cat' ), 'on again: product_cat translatable' );
	devorba_assert( false === ( \DeVorba\Admin\SettingsCatalog::catalog()['shopOff'] ?? null ), 'on again: shopOff false' );
}

/**
 * Without WooCommerce, a post type named product (a theme's own) keeps its setting: the switch only
 * concerns the WooCommerce shop.
 */
function test_shop_type_names_without_woocommerce_follow_settings() {
	devorba_test_langs( array( 'ro', 'en' ) );
	$settings                          = Settings::get();
	$settings['post_types']['product'] = 1;
	Settings::update( $settings );
	devorba_test_toggle_off();
	Loader::$woocommerce_override = false;
	try {
		devorba_assert( Settings::translatable( 'post_types', 'product' ), 'without WooCommerce: the setting decides' );
		devorba_assert( ! Toggle::shop_type_off( 'post_types', 'product' ), 'without WooCommerce: not a hidden shop type' );
		devorba_assert( false === \DeVorba\Admin\SettingsCatalog::catalog()['shopOff'], 'without WooCommerce: no shop note' );
	} finally {
		Loader::$woocommerce_override = null;
	}
}

/* ------------------------------------------------------------ Import: switch on before Verify (Task 4 review 2) ------------------------------------------------------------ */

/**
 * The WPML site of test_import_with_products_enables_switch(): a product translated ro + en.
 *
 * @return int[] [ ro, en ].
 */
function devorba_test_toggle_wpml_shop(): array {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	delete_option( Toggle::DISMISSED );
	devorba_test_toggle_queue_reset();
	$ro = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Importat ro' ) );
	$en = (int) wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Imported en' ) );
	\DeVorba\Tests\Wpml\Seed::site( array( 'ro', 'en' ), array( 'custom_posts_sync_option' => array( 'post' => '1', 'page' => '1', 'product' => '1' ) ) );
	\DeVorba\Tests\Wpml\Seed::group( 'post_product', array( 'ro' => $ro, 'en' => $en ), 'ro' );
	return array( $ro, $en );
}

/**
 * Run import batches until the import reaches $step (or is done).
 */
function devorba_test_toggle_import_until( \DeVorba\Import\Engine $engine, string $step ): array {
	$state = array();
	for ( $i = 0; $i < 500; $i++ ) {
		$state = $engine->run_batch();
		if ( ! empty( $state['done'] ) || $step === $state['step'] ) {
			break;
		}
	}
	return $state;
}

/**
 * The switch is turned on as soon as the translations are imported, so the verification step
 * samples the shop items too (they are translatable from then on).
 */
function test_import_turns_switch_on_before_verify() {
	devorba_test_toggle_wpml_shop();
	devorba_impf_steps();
	$http = static function () {
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $http, 10, 3 );
	try {
		devorba_test_toggle_with_lock(
			static function (): void {
				$engine = new \DeVorba\Import\Engine();
				$engine->start( array() );
				$state = devorba_test_toggle_import_until( $engine, 'acf' );
				devorba_assert_eq( $state['step'] ?? '', 'acf', 'the translations step is complete' );
				devorba_assert( Toggle::enabled(), 'the switch is on once the translations are imported' );
				devorba_assert( devorba_is_translatable_post_type( 'product' ), 'products are translatable for the verification' );
				devorba_assert_eq( get_option( Upgrade::PENDING ), array_merge( array( 'backfill', 'labels' ), Upgrade::OLD_SITE_TASKS ), 'the shop work queued, old-site part included' );
				$count = devorba_test_toggle_count_enabled(
					static function () use ( $engine ): void {
						devorba_test_toggle_import_until( $engine, 'never' );
					}
				);
				devorba_assert( (bool) get_option( \DeVorba\Import\Checks::MIGRATED_OPTION ), 'import finished' );
				devorba_assert_eq( $count, 0, 'finish() does not turn it on again' );
				devorba_assert( Toggle::enabled(), 'still on' );
			}
		);
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
}

/**
 * The upgrade queue waits while an import is running (the switch can be on from the translations
 * step); it runs after the import.
 */
function test_upgrade_queue_waits_for_the_import() {
	devorba_test_toggle_queue_reset();
	update_option( Upgrade::PENDING, array( 'labels' ), true );
	update_option( \DeVorba\Import\Engine::ACTIVE, 1, true );
	Upgrade::maybe_run();
	devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'labels' ), 'not run during an import' );
	delete_option( \DeVorba\Import\Engine::ACTIVE );
	Upgrade::maybe_run();
	devorba_assert_eq( get_option( Upgrade::PENDING ), array(), 'run after the import' );
}

/**
 * Cancelling the import after the switch was turned on puts the settings back (switch off) without
 * counting that as a "no" to the offer.
 */
function test_import_cancel_does_not_dismiss_the_offer() {
	devorba_test_toggle_wpml_shop();
	devorba_impf_steps();
	devorba_test_toggle_with_lock(
		static function (): void {
			$engine = new \DeVorba\Import\Engine();
			$engine->start( array() );
			devorba_test_toggle_import_until( $engine, 'acf' );
			devorba_assert( Toggle::enabled(), 'on after the translations step' );
			$engine->cancel();
		}
	);
	devorba_assert( ! Toggle::enabled(), 'off again after the cancel' );
	devorba_assert( false === get_option( Toggle::DISMISSED ), 'the offer is not dismissed by the cancel' );
}

/**
 * Changing the switch drops the rewrite rules instead of rebuilding them in the same request: the
 * module is loaded (or not) at boot, so only the next request builds the shop routes right.
 */
function test_switch_change_rebuilds_rules_on_next_request() {
	devorba_test_toggle_queue_reset();
	global $wp_rewrite;
	$wp_rewrite->flush_rules( false );
	devorba_assert( ! empty( get_option( 'rewrite_rules' ) ), 'rules stored' );
	Toggle::set( false );
	devorba_assert( empty( get_option( 'rewrite_rules' ) ), 'off: rules dropped, rebuilt by the next request' );
	$wp_rewrite->flush_rules( false );
	devorba_test_toggle_with_lock(
		static function (): void {
			Toggle::set( true );
		}
	);
	devorba_assert( empty( get_option( 'rewrite_rules' ) ), 'on: rules dropped, rebuilt by the next request' );
	// Another routing change still rebuilds them at once.
	$wp_rewrite->flush_rules( false );
	devorba_test_langs( array( 'ro', 'en', 'ru' ) );
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_assert( ! empty( get_option( 'rewrite_rules' ) ), 'languages: rules rebuilt' );
}

/**
 * A cancel that leaves the switch off undoes the shop work the import queued: the queue is gone
 * (turning the switch on later queues it again), the alignment marker is as before the import
 * (set or absent), and the rewrite rules are dropped for the next request to rebuild.
 */
function test_import_cancel_with_switch_off_undoes_the_shop_queue() {
	devorba_test_toggle_cancel_case( 'set' );
}

function test_import_cancel_with_switch_off_restores_an_absent_marker() {
	devorba_test_toggle_cancel_case( 'absent' );
}

/**
 * One case of the cancel test: the alignment marker 'set' or 'absent' before the import.
 */
function devorba_test_toggle_cancel_case( string $case ): void {
	{
		devorba_test_toggle_wpml_shop();
		if ( 'absent' === $case ) {
			delete_option( Upgrade::ALIGNED );
		}
		$aligned = get_option( Upgrade::ALIGNED, false );
		devorba_impf_steps();
		global $wp_rewrite;
		$wp_rewrite->flush_rules( false );
		devorba_test_toggle_with_lock(
			static function (): void {
				$engine = new \DeVorba\Import\Engine();
				$engine->start( array() );
				devorba_test_toggle_import_until( $engine, 'acf' );
				devorba_assert( Toggle::enabled(), 'on after the translations step' );
				devorba_assert( array() !== get_option( Upgrade::PENDING, array() ), 'shop work queued by the import' );
				devorba_assert( false === get_option( Upgrade::ALIGNED ), 'marker reset by the import' );
				$engine->cancel();
			}
		);
		devorba_assert( ! Toggle::enabled(), "$case: off again after the cancel" );
		devorba_assert( false === get_option( Upgrade::PENDING ), "$case: queue removed" );
		devorba_assert_eq( get_option( Upgrade::ALIGNED, false ), $aligned, "$case: alignment marker as before the import" );
		devorba_assert( empty( get_option( 'rewrite_rules' ) ), "$case: rules dropped, rebuilt by the next request" );
	}
}

/**
 * A cancel that leaves the switch on (it was on before the import) keeps the queue: the module
 * runs it.
 */
function test_import_cancel_with_switch_on_keeps_the_queue() {
	devorba_test_toggle_wpml_shop();
	devorba_test_toggle_with_lock(
		static function (): void {
			Toggle::set( true );
		}
	);
	devorba_impf_steps();
	devorba_test_toggle_with_lock(
		static function (): void {
			$engine = new \DeVorba\Import\Engine();
			$engine->start( array() );
			devorba_test_toggle_import_until( $engine, 'acf' );
			$engine->cancel();
		}
	);
	devorba_assert( Toggle::enabled(), 'still on after the cancel' );
	devorba_assert( array() !== get_option( Upgrade::PENDING, array() ), 'queue kept' );
}

/**
 * The queue check of every admin request costs no query when no import runs: the import flag is
 * read from the autoloaded options, not with get_option() (a query for a missing option until the
 * notoptions cache knows it).
 */
function test_upgrade_queue_check_without_import_costs_no_query() {
	global $wpdb;
	devorba_test_toggle_queue_reset();
	update_option( Upgrade::PENDING, array(), true );
	delete_option( \DeVorba\Import\Engine::ACTIVE );
	wp_load_alloptions();
	wp_cache_delete( 'notoptions', 'options' );
	$before = $wpdb->num_queries;
	Upgrade::maybe_run();
	devorba_assert_eq( $wpdb->num_queries - $before, 0, 'no query without an import' );
}

/**
 * Run the probe of a front-end request to the shop page in a fresh process, with the switch $on,
 * twice (the first run may rebuild the config cache, which follows the switch), and return the
 * decoded result of the second.
 */
function devorba_test_toggle_shop_probe( bool $on ): array {
	$code = <<<'PHP'
global $wpdb;
$hooks = array();
foreach ( $GLOBALS['wp_filter'] as $hook => $wh ) {
	foreach ( $wh->callbacks as $cbs ) {
		foreach ( $cbs as $cb ) {
			$f = $cb['function'];
			if ( is_array( $f ) ) {
				$name = ( is_object( $f[0] ) ? get_class( $f[0] ) : (string) $f[0] ) . '::' . $f[1];
				if ( 0 === strpos( $name, 'DeVorba\\Integrations\\Woocommerce\\' ) ) {
					$hooks[] = $hook . ' ' . $name;
				}
			}
		}
	}
}
$configs = array_values( array_filter( (array) apply_filters( 'devorba/config_files', array() ), static function ( $f ) {
	return false !== stripos( (string) $f, 'woocommerce' );
} ) );
add_filter( 'wp_redirect', '__return_false', PHP_INT_MAX );
add_filter( 'wp_using_themes', '__return_true' );
wp();
ob_start();
require ABSPATH . WPINC . '/template-loader.php';
ob_end_clean();
$module = 0;
foreach ( (array) $wpdb->queries as $q ) {
	if ( false !== strpos( $q[2], 'DeVorba\\Integrations\\Woocommerce\\' ) ) {
		++$module;
	}
}
echo "\n" . wp_json_encode( array( 'inits' => \DeVorba\Integrations\Woocommerce\Module::$inits, 'hooks' => $hooks, 'configs' => $configs, 'shop' => is_shop(), 'queries' => (int) $wpdb->num_queries, 'module_queries' => $module ) );
PHP;
	$boot = array(
		'settings' => array( 'integrations' => array( 'woocommerce' => $on ? 1 : 0 ) ),
		'consts'   => array( 'SAVEQUERIES' => true ),
	);
	$url  = get_permalink( wc_get_page_id( 'shop' ) );
	$out  = '';
	for ( $i = 0; $i < 2; $i++ ) {
		$out = devorba_test_subprocess( $code, $boot, (string) $url );
	}
	$lines = explode( "\n", trim( $out ) );
	$data  = json_decode( (string) end( $lines ), true );
	devorba_assert( is_array( $data ), is_array( $data ) ? 'probe output decoded' : 'probe output: ' . substr( $out, -300 ) );
	return $data;
}

/**
 * The real boot with the switch off (a fresh process; the in-process tests always boot with it
 * on). The process is WP-CLI (`wp eval` with the shop URL, rendering the template), not an HTTP
 * request: the structural checks (module, config, hooks, queries of the integration) hold for any
 * request; the HTTP query counts of the shop pages are bin/woo-perf.sh's (follow-ups notes): no module, no WooCommerce config, no module hook (the Store API ones included) on a shop
 * page, no query of the integration. Only the switch watchers and the queue check stay (the queue
 * check returns before any query while the module is not loaded). The query counts of the page,
 * off and on, are printed for the performance notes.
 */
function test_real_boot_with_switch_off_loads_nothing() {
	devorba_assert( class_exists( 'WooCommerce' ) && wc_get_page_id( 'shop' ) > 0, 'WooCommerce with a shop page in the test site' );
	$off = devorba_test_toggle_shop_probe( false );
	$on  = devorba_test_toggle_shop_probe( true );
	devorba_assert( $off['shop'] && $on['shop'], 'the shop page was requested' );
	devorba_assert_eq( $off['inits'], 0, 'off: module not initialised' );
	devorba_assert_eq( $off['configs'], array(), 'off: no WooCommerce config file' );
	$allowed = array(
		'wp_loaded DeVorba\\Integrations\\Woocommerce\\Upgrade::maybe_run',
		'add_option_devorba_settings DeVorba\\Integrations\\Woocommerce\\Toggle::on_option_added',
		'update_option_devorba_settings DeVorba\\Integrations\\Woocommerce\\Toggle::on_option_updated',
		'update_option_devorba_settings DeVorba\\Integrations\\Woocommerce\\Upgrade::on_settings_updated',
		'activated_plugin DeVorba\\Integrations\\Woocommerce\\Upgrade::on_activated_plugin',
		'delete_option DeVorba\\Integrations\\Woocommerce\\Toggle::on_option_deleting',
	);
	devorba_assert_eq( array_values( array_diff( $off['hooks'], $allowed ) ), array(), 'off: no module hook' );
	devorba_assert_eq( $off['module_queries'], 0, 'off: no query of the integration' );
	devorba_assert( $off['queries'] <= $on['queries'], "off ({$off['queries']} queries) not above on ({$on['queries']})" );
	// Control: the probe sees the module when it is on.
	devorba_assert_eq( $on['inits'], 1, 'on: module initialised' );
	devorba_assert( count( $on['configs'] ) > 0, 'on: WooCommerce config file' );
	devorba_assert( count( array_diff( $on['hooks'], $allowed ) ) > 0, 'on: module hooks' );
	devorba_assert( (bool) preg_grep( '/StoreApi::/', $on['hooks'] ), 'on: Store API hooks' );
	fwrite( STDERR, "  shop page queries: off {$off['queries']} (integration {$off['module_queries']}), on {$on['queries']} (integration {$on['module_queries']})\n" );
}

/**
 * Changing the switch drops the stored config cache: the WooCommerce config file comes and goes
 * with the switch, and front-end requests trust the cache (they never look at the files), so a
 * change made with the CLI would otherwise leave the front end on the old config.
 */
function test_switch_change_drops_the_config_cache() {
	devorba_test_toggle_queue_reset();
	\DeVorba\Config\Reader::load();
	devorba_assert( false !== get_option( \DeVorba\Config\Reader::OPTION ), 'cache stored' );
	Toggle::set( false );
	devorba_assert( false === get_option( \DeVorba\Config\Reader::OPTION ), 'off: cache dropped' );
	\DeVorba\Config\Reader::load();
	devorba_test_toggle_with_lock(
		static function (): void {
			Toggle::set( true );
		}
	);
	devorba_assert( false === get_option( \DeVorba\Config\Reader::OPTION ), 'on: cache dropped' );
	\DeVorba\Config\Reader::load();
	devorba_assert( false === get_option( \DeVorba\Config\Reader::OPTION ), 'not stored again in the request that changed the switch' );
	\DeVorba\Config\Reader::reset_request(); // The next request.
	\DeVorba\Config\Reader::load();
	devorba_assert( false !== get_option( \DeVorba\Config\Reader::OPTION ), 'stored again by the next request' );
	devorba_test_settings( array( 'compat_wpml' => 0 ) );
	devorba_assert( false !== get_option( \DeVorba\Config\Reader::OPTION ), 'another setting keeps the cache' );
}

/**
 * Write a meta value straight to the database (no hooks: while the switch is off the module does
 * not run, so nothing would copy it).
 */
function devorba_test_toggle_raw_meta( int $id, string $key, string $value ): void {
	global $wpdb;
	$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $value ), array( 'post_id' => $id, 'meta_key' => $key ) );
	\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
	wp_cache_delete( $id, 'post_meta' );
}

/**
 * Off, then on again: a sale made while off changed only one translation's stock and an edit of
 * the original did not reach the translations. Turning the switch on again queues the repair
 * (old-site work with the stock aligned to the smallest, then every original resynced), and the
 * queue does it.
 */
function test_switch_on_again_realigns_stock_and_resyncs() {
	require_once __DIR__ . '/lib-woo.php';
	devorba_test_toggle_queue_reset();
	$ro              = devorba_woo_simple( 'Cana pauza', 'ro', array( 'manage_stock' => true, 'stock_quantity' => 24 ) );
	list( , $en, $ru ) = devorba_woo_trio( $ro );
	Toggle::set( false );
	devorba_assert( false === get_option( Upgrade::ALIGNED ), 'off: alignment marker dropped' );
	devorba_assert( (bool) get_option( Toggle::WAS_OFF ), 'off: marked for the repair' );
	devorba_test_toggle_raw_meta( $en, '_stock', '20' ); // A sale in en while off.
	devorba_test_toggle_raw_meta( $ro, '_regular_price', '15' ); // The original edited while off.
	devorba_test_toggle_raw_meta( $ro, '_price', '15' );

	devorba_test_toggle_with_lock(
		static function (): void {
			Toggle::set( true );
		}
	);
	devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'backfill', 'labels', 'link', 'variations', 'align', 'reviews', 'resync' ), 'repair queued' );
	devorba_assert( false === get_option( Toggle::WAS_OFF ), 'marker used' );
	for ( $i = 0; $i < 10 && get_option( Upgrade::PENDING ); $i++ ) {
		Upgrade::run();
	}
	devorba_assert_eq( get_option( Upgrade::PENDING ), array(), 'queue done' );
	foreach ( array( $ro, $en, $ru ) as $id ) {
		\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
		wp_cache_delete( $id, 'post_meta' );
		devorba_assert_eq( (int) wc_get_product( $id )->get_stock_quantity( 'edit' ), 20, "stock of {$id}: the smallest" );
	}
	foreach ( array( $en, $ru ) as $id ) {
		devorba_assert_eq( get_post_meta( $id, '_regular_price', true ), '15', "price of {$id} resynced from the original" );
	}
}

/**
 * The schema-7 decision turns the switch on without the repair: the pilot update must not align
 * the stock again.
 */
function test_schema7_decision_queues_no_repair() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( true );
	devorba_test_toggle_with_lock(
		static function (): void {
			Installer::decide( 6 );
		}
	);
	devorba_assert( Toggle::enabled(), 'on' );
	devorba_assert_eq( get_option( Upgrade::PENDING ), array( 'backfill', 'labels' ), 'no alignment, no resync' );
	devorba_assert_eq( get_option( Upgrade::ALIGNED ), DEVORBA_VERSION, 'marker kept' );
}

/**
 * Plugin::maybe_install() writes the switch BEFORE storing schema 7: a request that sees schema 7
 * also sees the switch (no request in between boots with it off and caches the old config).
 */
function test_schema7_decision_written_before_the_version() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_queue_reset();
	devorba_test_toggle_clear_shop_rows();
	devorba_test_toggle_product( true );
	update_option( 'devorba_db_version', 6 );
	$seen = array();
	$spy  = static function ( $old, $new ) use ( &$seen ): void {
		$stored = get_option( Settings::OPTION );
		$seen[] = array( (int) $new, ! empty( $stored['integrations']['woocommerce'] ) );
	};
	add_action( 'update_option_devorba_db_version', $spy, 10, 2 );
	$flag = new \ReflectionProperty( Plugin::class, 'register_strings' );
	$flag->setAccessible( true );
	$before = $flag->getValue();
	try {
		devorba_test_toggle_with_lock(
			static function (): void {
				Plugin::maybe_install();
			}
		);
	} finally {
		remove_action( 'update_option_devorba_db_version', $spy, 10 );
		$flag->setValue( $before );
	}
	devorba_assert_eq( $seen, array( array( DEVORBA_DB_VERSION, true ) ), 'switch already on when schema 7 is stored' );
}

/**
 * The decision also counts translated WooCommerce pages: a shop translated through its pages only
 * keeps its translated Shop page as the product archive.
 */
function test_schema7_enables_site_with_translated_shop_pages() {
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_test_toggle_off();
	devorba_test_toggle_clear_shop_rows();
	devorba_assert_eq( Toggle::translated_count(), 0, 'no translated shop item' );
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Magazin' ), 'ro' );
	update_option( 'woocommerce_shop_page_id', $ro );
	devorba_assert_eq( Toggle::translated_shop_pages(), 0, 'page not translated yet' );
	Installer::decide( 6 );
	devorba_assert( ! Toggle::enabled(), 'off without a translation' );
	$en = devorba_test_post( array( 'post_type' => 'page', 'post_title' => 'Shop' ), 'en' );
	Translations::set( 'post_page', $en, 'en', (int) Translations::row( 'post_page', $ro )['group_id'], 'ro' );
	devorba_assert_eq( Toggle::translated_shop_pages(), 1, 'Shop page translated' );
	devorba_test_toggle_with_lock(
		static function (): void {
			Installer::decide( 6 );
		}
	);
	devorba_assert( Toggle::enabled(), 'on with a translated Shop page' );
}

/**
 * Cancelling an import on a site that had no stored settings deletes them: the switch goes off,
 * and the config cache is dropped as on any other change of the switch.
 */
function test_settings_deleted_counts_as_switch_off() {
	Toggle::set( true );
	\DeVorba\Config\Reader::reset_request();
	\DeVorba\Config\Reader::load();
	devorba_assert( false !== get_option( \DeVorba\Config\Reader::OPTION ), 'cache stored' );
	delete_option( Toggle::WAS_OFF );
	delete_option( Settings::OPTION );
	Settings::flush_cache();
	devorba_assert( ! Toggle::enabled(), 'off without settings' );
	devorba_assert( false === get_option( \DeVorba\Config\Reader::OPTION ), 'cache dropped' );
	devorba_assert( (bool) get_option( Toggle::WAS_OFF ), 'marked for the repair' );
}

/**
 * The import turns the switch on once: finish() does not run after_import() again when the
 * translations step already did (it would drop the alignment marker and the cursors again).
 */
function test_import_finish_does_not_enable_twice() {
	devorba_test_toggle_wpml_shop();
	devorba_impf_steps();
	$http = static function () {
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	};
	add_filter( 'pre_http_request', $http, 10, 3 );
	try {
		devorba_test_toggle_with_lock(
			static function (): void {
				$engine = new \DeVorba\Import\Engine();
				$engine->start( array() );
				$state = devorba_test_toggle_import_until( $engine, 'acf' );
				devorba_assert( ! empty( $state['shop'] ), 'translations step: shop enabled, flagged' );
				// Work done meanwhile: the marker set again by the queue.
				update_option( Upgrade::ALIGNED, 'x', false );
				$state = devorba_test_toggle_import_until( $engine, '__none__' );
				devorba_assert( ! empty( $state['done'] ), 'import finished' );
			}
		);
	} finally {
		remove_filter( 'pre_http_request', $http, 10 );
	}
	devorba_assert_eq( get_option( Upgrade::ALIGNED ), 'x', 'finish() did not reset the marker again' );
}
