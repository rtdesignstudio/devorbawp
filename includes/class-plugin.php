<?php
/**
 * Plugin bootstrap.
 *
 * @package DeVorba
 */

namespace DeVorba;

defined( 'ABSPATH' ) || exit;

class Plugin {

	/**
	 * True when WPML is active (delegates to the compat guard).
	 */
	public static function wpml_active(): bool {
		return Compat\Wpml\Guard::wpml_active();
	}

	private static function conflict_message(): string {
		return __( 'Deactivate WPML before activating DeVorbaWP.', 'devorba' );
	}

	/**
	 * Oldest WordPress version the plugin runs on (keep in step with "Requires at least").
	 */
	const MIN_WP_VERSION = '6.5';

	/**
	 * Error when WordPress is older than MIN_WP_VERSION, else null. The `devorba/wp_version`
	 * filter replaces the detected version (tests).
	 */
	public static function wp_version_error(): ?\WP_Error {
		$version = (string) apply_filters( 'devorba/wp_version', (string) get_bloginfo( 'version' ) );
		// Development and release candidate builds ("6.5-RC1", "6.5-alpha-1234") count as their release.
		if ( version_compare( explode( '-', $version )[0], self::MIN_WP_VERSION, '>=' ) ) {
			return null;
		}
		return new \WP_Error(
			'devorba_wp_too_old',
			sprintf(
				/* translators: 1: required WordPress version, 2: installed WordPress version */
				__( 'DeVorbaWP needs WordPress %1$s or newer. This site runs WordPress %2$s.', 'devorba' ),
				self::MIN_WP_VERSION,
				$version
			)
		);
	}

	/**
	 * Activation hook: refuse to activate on an old WordPress or next to WPML, otherwise install.
	 */
	public static function activate(): void {
		$too_old = self::wp_version_error();
		if ( null !== $too_old ) {
			// A WP_Error, so the handler (WP-CLI, tests) also gets the code; wp_die() prints the message as HTML.
			wp_die( new \WP_Error( $too_old->get_error_code(), esc_html( $too_old->get_error_message() ) ), esc_html__( 'Plugin could not be activated', 'devorba' ), array( 'back_link' => true ) );
		}
		if ( self::wpml_active() ) {
			wp_die( esc_html( self::conflict_message() ), '', array( 'back_link' => true ) );
		}
		$from = (int) get_option( 'devorba_db_version', 0 );
		Installer::decide( $from );
		Installer::install();
		Installer::migrate( $from );
		self::keep_previous_defaults();
		Config\Reader::clean_imported();
		Strings\Options::init();
		Strings\Options::register_all();
		Strings\Widgets::register_all();
		$previous = get_option( 'devorba_version' );
		update_option( 'devorba_version', DEVORBA_VERSION );
		Integrations\Woocommerce\Upgrade::after_update( is_string( $previous ) ? $previous : '' );
		// WordPress regenerates the rules on the next request, with the language prefixes.
		delete_option( 'rewrite_rules' );
		self::clear_term_hierarchies();
	}

	/**
	 * Delete the parent => children map WordPress stores per hierarchical taxonomy
	 * ({taxonomy}_children) of every translatable one; WordPress rebuilds it on demand. Before
	 * 0.9.0 its query was language-filtered, so the stored map may hold one language's parents
	 * only. Run once the taxonomies are registered: now after init, otherwise on wp_loaded.
	 */
	public static function clear_term_hierarchies(): void {
		if ( ! did_action( 'init' ) ) {
			if ( false === has_action( 'wp_loaded', array( __CLASS__, 'clear_term_hierarchies' ) ) ) {
				add_action( 'wp_loaded', array( __CLASS__, 'clear_term_hierarchies' ) );
			}
			return;
		}
		foreach ( get_taxonomies( array( 'hierarchical' => true ) ) as $taxonomy ) {
			if ( is_string( $taxonomy ) && devorba_is_translatable_taxonomy( $taxonomy ) ) {
				delete_option( $taxonomy . '_children' );
			}
		}
	}

	/**
	 * Defaults that changed: stored settings written before the change and missing the key keep
	 * the old default (media_duplicate was 1 before 0.5.1), or take what the WPML import would
	 * have set (adjust_ids). A new install has no stored settings and gets the new defaults; a
	 * value the user chose is never touched.
	 */
	public static function keep_previous_defaults(): void {
		$stored = get_option( Core\Settings::OPTION, null );
		if ( ! is_array( $stored ) ) {
			return;
		}
		$changed = false;
		if ( ! array_key_exists( 'media_duplicate', $stored ) ) {
			$stored['media_duplicate'] = 1;
			$changed                   = true;
		}
		// The ACF/SCF options fallback was off before 0.5.1: a site that already stores option
		// values per language keeps it off (its pages do not change), and is told once.
		if ( ! array_key_exists( 'acf_options_fallback', $stored ) ) {
			$off                            = self::has_language_option_values( $stored );
			$stored['acf_options_fallback'] = $off ? 0 : 1;
			$changed                        = true;
			if ( $off ) {
				update_option( self::OPTIONS_FALLBACK_NOTICE, 1, false );
			}
		}
		// Adjust IDs (adjust_ids, 0.6.0): settings stored before it existed never got WPML's
		// value, the import being done. A site migrated from WPML whose WPML settings are still in
		// the database takes WPML's auto_adjust_ids, as the import would have; otherwise the default.
		if ( ! array_key_exists( 'adjust_ids', $stored ) && false !== get_option( Import\Checks::MIGRATED_OPTION, false ) ) {
			$adjust = ( new Import\Source() )->auto_adjust_ids();
			if ( null !== $adjust ) {
				$stored['adjust_ids'] = $adjust;
				$changed              = true;
			}
		}
		if ( $changed ) {
			update_option( Core\Settings::OPTION, $stored, true );
			Core\Settings::flush_cache();
		}
	}

	/**
	 * Option set while the one-time notice about the options fallback is to be shown.
	 */
	const OPTIONS_FALLBACK_NOTICE = 'devorba_notice_options_fallback';

	/**
	 * Whether ACF/SCF option values are stored for a non-default language (options_{lang}_*).
	 *
	 * @param array $stored Stored settings.
	 */
	private static function has_language_option_values( array $stored ): bool {
		global $wpdb;
		$clean = Core\Settings::sanitize( $stored );
		foreach ( $clean['languages'] as $lang ) {
			if ( $lang === $clean['default_language'] ) {
				continue;
			}
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1", $wpdb->esc_like( 'options_' . $lang . '_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $found ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Deactivation hook: regenerate the rewrite rules without the language prefixes.
	 */
	public static function deactivate(): void {
		remove_filter( 'rewrite_rules_array', array( Core\Router::class, 'filter_rewrite_rules' ), 999 );
		flush_rewrite_rules( false );
	}

	/**
	 * True when this request upgraded the schema or the plugin version, so the site strings
	 * (title, tagline, admin texts, widget titles) are registered once in maybe_upgrade().
	 *
	 * @var bool
	 */
	private static $register_strings = false;

	/**
	 * Schema upgrade (stored db version lower than DEVORBA_DB_VERSION): install the tables and
	 * remember to register the site strings once the string classes are initialised.
	 */
	public static function maybe_install(): void {
		$from = (int) get_option( 'devorba_db_version', 0 );
		if ( $from >= DEVORBA_DB_VERSION ) {
			return;
		}
		Installer::decide( $from );
		Installer::install();
		Installer::migrate( $from );
		self::$register_strings = true;
	}

	/**
	 * Option set while the Strings screen asks for a rescan (strings registered before their
	 * locations were stored cannot be classified as admin only). Any scan clears it.
	 */
	const RESCAN_NOTICE = 'devorba_notice_rescan_strings';

	/**
	 * Whether strings of a theme or plugin have no stored location (scanned before 0.4).
	 */
	public static function strings_need_rescan(): bool {
		foreach ( Strings\Store::domains_without_locations() as $domain ) {
			if ( preg_match( '/^(theme|plugin|mu-plugin):/', Strings\Sources::source_of( $domain ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * After a plugin update (stored version differs): regenerate the rewrite rules once. After a
	 * plugin update or a schema upgrade: register the site strings (insert-only).
	 */
	public static function maybe_upgrade(): void {
		$previous = get_option( 'devorba_version' );
		if ( DEVORBA_VERSION !== $previous ) {
			update_option( 'devorba_version', DEVORBA_VERSION );
			Integrations\Woocommerce\Upgrade::after_update( is_string( $previous ) ? $previous : '' );
			self::keep_previous_defaults();
			delete_option( Core\Translations::MANY_TERMS_OPTION );
			Config\Reader::clean_imported();
			Core\Router::flush();
			self::clear_term_hierarchies();
			self::$register_strings = true;
		}
		if ( ! self::$register_strings ) {
			return;
		}
		self::$register_strings = false;
		Strings\Options::register_all();
		Strings\Widgets::register_all();
	}

	/**
	 * Load the translations shipped in languages/, for the current locale (on the front end the
	 * locale of the request language, once Front's locale filter is registered). Reloads the
	 * domain when it was loaded before for another locale.
	 */
	public static function load_textdomain(): void {
		// Reloadable: the next string is looked up again for the current locale.
		unload_textdomain( 'devorba', true );
		load_plugin_textdomain( 'devorba', false, dirname( plugin_basename( DEVORBA_FILE ) ) . '/languages' );
	}

	/**
	 * Runtime entry point (plugins_loaded, priority 1, so the language is known before other plugins run).
	 */
	public static function boot(): void {
		// The Plugins screen row (details window, update check) and the signed updates, also while
		// WPML blocks the rest: a fix must still reach the site.
		Admin\PluginRow::init();
		Updater::register();
		Admin\UpdateCheck::init();
		if ( self::wpml_active() ) {
			self::load_textdomain();
			// The dry run stays available: its first check tells the user to deactivate WPML.
			Cli\ImportCommand::register();
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>' . esc_html( self::conflict_message() ) . '</p></div>';
				}
			);
			return;
		}
		self::maybe_install();
		// The schema 8 conversion of the translations table while it is pending (WP-Cron, the next
		// admin or WP-CLI request, or a front-end request whose joins fail).
		add_action( 'init', array( Installer::class, 'maybe_align_collation' ), 1 );
		add_action( Installer::ALIGN_HOOK, array( Installer::class, 'maybe_align_collation' ) );
		Core\Settings::init();
		Config\Reader::init();
		// Before the first read of the config (Strings\Options::init()).
		Integrations\Loader::register_configs();
		// Before the context: it must see the first language_ready.
		Strings\Gettext::init();
		Strings\Options::init();
		Strings\Widgets::init();
		Strings\Sources::init();
		Cli\StringsCommand::register();
		Cli\DuplicateCommand::register();
		Cli\CheckUpdatesCommand::register();
		Cli\IntegrationCommand::register();
		Cli\LanguageCommand::register();
		Cli\LatinSlugsCommand::register();
		Cli\ImportCommand::register();
		Cli\CollationCommand::register();
		Import\Steps\SettingsStep::register();
		Import\Steps\TranslationsStep::register();
		Import\Steps\AcfStep::register();
		Import\Steps\StringsStep::register();
		Import\Verify::register();
		Import\Maintenance::init();
		// Before the context: the compat constants are defined when the language is ready.
		Compat\Wpml\Module::maybe_init();
		Core\Context::init();
		Core\Lifecycle::init();
		Core\Duplicator::init();
		Core\Sync::init();
		Integrations\Loader::init();
		// Whether WooCommerce is active or not: its activation queues the WooCommerce migration.
		Integrations\Woocommerce\Upgrade::register();
		Core\Router::init();
		// After Options::init() and Widgets::init(): registration needs the declared options.
		self::maybe_upgrade();
		Core\Links::init();
		Core\AdjustIds::init();
		Core\Query::init();
		Core\Slugs::init();
		Core\LatinSlugs::init();
		Core\SlugConverter::init();
		Core\Front::init();
		// Registers nothing unless a language is hidden.
		Core\HiddenLanguages::init();
		// Registers nothing unless untranslated content is redirected (setting untranslated).
		Core\Untranslated::init();
		// After the locale filter: front-end plugin strings follow the request language.
		self::load_textdomain();
		add_action( 'devorba/language_ready', array( __CLASS__, 'load_textdomain' ), 10, 0 );
		Core\Switcher::init();
		Core\SwitcherMenu::init();
		Core\Menus::init();
		Core\Blocks::init();
		Admin\Admin::init();
		Admin\ListScreens::init();
		Admin\Metabox::init();
		Admin\TermForm::init();
		Admin\NavMenus::init();
		Admin\UpgradeNotices::init();
		if ( is_admin() ) {
			Integrations\Woocommerce\Toggle::init_admin();
		}
		Admin\App::init();
		Admin\PluginRow::init_settings_link();
		Admin\ImportPage::init();
		Admin\ImportNotices::init();
		Admin\Rest::init();
	}
}
