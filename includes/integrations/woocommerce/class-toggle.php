<?php
/**
 * The switch of the WooCommerce integration (0.8.0): setting integrations.woocommerce, off by
 * default. Off, Integrations\Loader does not load the module or its config, as on a site without
 * WooCommerce. Turning it off deletes nothing: the translations and their groups stay, and come
 * back into use when it is turned on again.
 *
 * This class never needs WooCommerce loaded (the update decision and the CLI run without it).
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Settings;
use DeVorba\Installer;
use DeVorba\Integrations\Loader;
use DeVorba\Plugin;

defined( 'ABSPATH' ) || exit;

class Toggle {

	/**
	 * Option set (not autoloaded) when an administrator chose "Not now": the offer is never shown
	 * again.
	 */
	const DISMISSED = 'devorba_woo_offer_dismissed';

	/**
	 * The shop types: not translatable, and not offered in Settings → Content, while the switch is
	 * off with WooCommerce active (besides the pa_* attribute taxonomies). Their stored flags are
	 * kept for when it is turned on again.
	 */
	const SHOP_POST_TYPES = array( 'product', 'product_variation' );
	const SHOP_TAXONOMIES = array( 'product_cat', 'product_tag', 'product_brand' );

	/**
	 * Option set (not autoloaded) when the switch went from on to off: while off, sales change only
	 * each product's own stock and edits to originals do not reach their translations, so turning
	 * it on again realigns the stock and resyncs the products (on_enabled()).
	 */
	const WAS_OFF = 'devorba_woo_was_off';

	const ENABLE_ACTION  = 'devorba_woo_enable';
	const DISMISS_ACTION = 'devorba_woo_dismiss';

	/**
	 * User meta: a one-time flag for the next admin screen of the user who switched the shop
	 * translation on or off (the offer's "Turn on", a Settings save), [ 'state' => 'on'|'off',
	 * 'time' => timestamp, 'blog' => site id (user meta is network-wide on multisite) ]. Shown once by render_done(), then deleted; ignored after FLASH_TTL.
	 * User meta, not a transient: the current user's meta is already loaded, so the check on every
	 * admin screen costs no query.
	 */
	const FLASH     = 'devorba_woo_switched';
	const FLASH_TTL = 600;

	/**
	 * Whether the switch is on. Reads the memoised settings: no query of its own.
	 */
	public static function enabled(): bool {
		$settings = Settings::get();
		return ! empty( $settings['integrations']['woocommerce'] );
	}

	/**
	 * Whether the shop is off: WooCommerce is active and the switch is off.
	 */
	public static function shop_off(): bool {
		return ! self::enabled() && Loader::woocommerce_class_exists();
	}

	/**
	 * Whether $name is a shop type ('post_types' or 'taxonomies' $group) set aside because the shop is
	 * off. The name is checked first: for any other type this costs two string comparisons.
	 *
	 * Every taxonomy whose name starts with pa_ counts as a WooCommerce attribute, without asking
	 * WooCommerce (wc_attribute_taxonomy_id_by_name() reads the attribute list, a cost on every
	 * check). Trade-off: a taxonomy of another plugin named pa_* is also set aside while the switch
	 * is off with WooCommerce active (WooCommerce reserves the prefix, so this is unlikely).
	 */
	public static function shop_type_off( string $group, string $name ): bool {
		if ( 'post_types' === $group ) {
			if ( ! in_array( $name, self::SHOP_POST_TYPES, true ) ) {
				return false;
			}
		} elseif ( 0 !== strpos( $name, 'pa_' ) && ! in_array( $name, self::SHOP_TAXONOMIES, true ) ) {
			return false;
		}
		return self::shop_off();
	}

	/**
	 * Number of translation groups of the shop that have a translation (at least two rows):
	 * products, variations, product categories, tags and brands (WooCommerce 9.6+), global
	 * attributes (pa_*). One query.
	 */
	public static function translated_count(): int {
		global $wpdb;
		$table = Installer::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = $wpdb->get_var(
			"SELECT COUNT(*) FROM ( SELECT group_id FROM {$table}
				WHERE element_type IN ('post_product','post_product_variation','tax_product_cat','tax_product_tag','tax_product_brand') OR element_type LIKE 'tax\\_pa\\_%'
				GROUP BY group_id HAVING COUNT(*) >= 2 ) AS translated"
		);
		return (int) $count;
	}

	/**
	 * Watch every write of the settings option (devorbawp.php, when the plugin file loads, so the
	 * writes made before Plugin::boot() are seen too: the schema-7 decision in maybe_install()).
	 * The one place that notices the switch going from off to on, whoever writes it: set(), a
	 * settings save (Settings::update()), the CLI, the WPML import, a direct update_option().
	 */
	public static function watch(): void {
		add_action( 'add_option_' . Settings::OPTION, array( __CLASS__, 'on_option_added' ), 10, 2 );
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'on_option_updated' ), 10, 2 );
		add_action( 'delete_option', array( __CLASS__, 'on_option_deleting' ) );
	}

	/**
	 * delete_option (fired before any option is deleted; delete_option_devorba_settings comes
	 * after, when the old value is gone): the settings deleted (an import cancel on a site that had
	 * none stored) leave the switch off.
	 *
	 * @param mixed $option Option name.
	 */
	public static function on_option_deleting( $option ): void {
		if ( Settings::OPTION === $option ) {
			self::on_option_updated( get_option( Settings::OPTION, array() ), array() );
		}
	}

	/**
	 * add_option_devorba_settings: the first stored settings (none before: the switch was off).
	 *
	 * @param mixed $option Option name.
	 * @param mixed $value  Stored value.
	 */
	public static function on_option_added( $option, $value ): void {
		self::on_option_updated( array(), $value );
	}

	/**
	 * update_option_devorba_settings (only fired when the value changed): off → on runs
	 * on_enabled(), once per transition; on → off is a choice made, so the offer to turn it on is
	 * not shown again.
	 *
	 * Either way the stored config cache is dropped: the WooCommerce config file is registered
	 * only while the switch is on, and front-end requests trust the cache without looking at the
	 * files (Config\Reader::revalidate()), so after a change made outside an admin screen (the CLI,
	 * an import batch) the front end would keep the old config until the next admin screen. The
	 * next request rebuilds it; this request keeps its memo (its module state matches it).
	 *
	 * @param mixed $old Previous value.
	 * @param mixed $new New value.
	 */
	public static function on_option_updated( $old, $new ): void {
		$was = self::is_on( $old );
		$is  = self::is_on( $new );
		if ( $was !== $is ) {
			\DeVorba\Config\Reader::drop_stored();
		}
		if ( ! $was && $is ) {
			// The memo may still hold the old value (this hook can run before Settings' own).
			Settings::flush_cache();
			self::on_enabled();
		} elseif ( $was && ! $is ) {
			update_option( self::DISMISSED, 1, false );
			self::on_disabled();
		}
	}

	/**
	 * Whether a stored settings value has the switch on.
	 *
	 * @param mixed $value
	 */
	private static function is_on( $value ): bool {
		return is_array( $value ) && isset( $value['integrations'] ) && is_array( $value['integrations'] ) && ! empty( $value['integrations']['woocommerce'] );
	}

	/**
	 * Turn the switch on or off, the other settings unchanged. Going from off to on runs
	 * on_enabled() (through the option hook). The module itself loads from the next request (it is
	 * loaded at boot).
	 */
	public static function set( bool $on ): void {
		if ( self::enabled() === $on ) {
			return;
		}
		$settings                                = Settings::get();
		$settings['integrations']['woocommerce'] = $on ? 1 : 0;
		Settings::update( $settings );
	}

	/**
	 * The switch went from off to on: queue the WooCommerce migration, as activating WooCommerce
	 * does (Upgrade::on_activated_plugin()): language rows of the shop types, attribute labels,
	 * and the work of an old site (0.6.x data or a WPML import) when the stock was never aligned.
	 * Only queued; it runs on an admin, cron or WP-CLI request once the module is loaded. The
	 * rewrite rules are dropped by Settings::update() and rebuilt by the next request, which loads
	 * the module (or by the plugin update for the schema-7 decision).
	 */
	public static function on_enabled(): void {
		$tasks = array( 'backfill', 'labels' );
		if ( ! get_option( Upgrade::ALIGNED ) ) {
			$tasks = array_merge( $tasks, Upgrade::OLD_SITE_TASKS );
		}
		if ( get_option( self::WAS_OFF ) ) {
			// On again after a time off: edits to the originals made meanwhile reach the
			// translations (Resync products, queued).
			$tasks[] = 'resync';
			delete_option( self::WAS_OFF );
		}
		// Write only: this runs inside an option hook; maybe_run() starts the queue later.
		Upgrade::enqueue( $tasks );
		/**
		 * The WooCommerce integration switch went from off to on.
		 */
		do_action( 'devorba/woocommerce_enabled' );
	}

	/**
	 * The switch went from on to off (not the schema-7 decision, which only turns it on): while off
	 * the module does not run, so a sale changes only the stock of the product sold and an edit to
	 * an original does not reach its translations. Turning it on again must repair both: the
	 * alignment marker is dropped (so on_enabled() queues the old-site work: link, variations,
	 * stock aligned to the smallest of each group, reviews), the cursors of that work are reset,
	 * and WAS_OFF asks for a resync of every original.
	 */
	private static function on_disabled(): void {
		// An alignment notice not dismissed would come back after the next turn on and look like
		// a new alignment: that one writes its own.
		delete_option( Upgrade::NOTICE );
		delete_option( Upgrade::ALIGNED );
		Upgrade::reset_cursors();
		update_option( self::WAS_OFF, 1, false );
	}

	/**
	 * Update to schema 7 (from 0.7.x and older): a site with translated shop items keeps its shop
	 * translated, whether WooCommerce is active at that moment or not. Otherwise nothing changes.
	 *
	 * Translated shop items count (translated_count()), and so do translations of the WooCommerce
	 * pages (Shop, Cart, Checkout, My account; their ids are WooCommerce options, readable without
	 * WooCommerce): a shop translated only through its pages keeps its /en/shop/ archive.
	 *
	 * Runs at plugins_loaded 1 (Installer::decide(), from Plugin::maybe_install() and activate(),
	 * before the schema version is stored), before the context and the rewrite object exist: the
	 * option is written directly, without Settings::update() (no Context::reset()). The rewrite
	 * rules are dropped (rebuilt by the next request, which loads the module), and
	 * Plugin::maybe_upgrade() regenerates them after the plugin update. The option hook still runs
	 * on_enabled() and drops the config cache.
	 */
	public static function decide_for_existing_site(): void {
		if ( self::enabled() || ( self::translated_count() <= 0 && self::translated_shop_pages() <= 0 ) ) {
			return;
		}
		// The complete settings are written: the defaults that changed for older sites are filled
		// in first, or the new defaults would be written for them (this runs before
		// keep_previous_defaults() in the upgrade and in the activation).
		Plugin::keep_previous_defaults();
		Settings::flush_cache();
		$settings                                = Settings::get();
		$settings['integrations']['woocommerce'] = 1;
		update_option( Settings::OPTION, Settings::sanitize( $settings ), true );
		Settings::flush_cache();
		delete_option( 'rewrite_rules' );
	}

	/**
	 * WooCommerce pages (Shop, Cart, Checkout, My account) whose translation group has a
	 * translation (at least two rows). One query; none when no page is set.
	 */
	public static function translated_shop_pages(): int {
		global $wpdb;
		$ids = array();
		foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $page ) {
			$id = (int) get_option( 'woocommerce_' . $page . '_page_id', 0 );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		if ( ! $ids ) {
			return 0;
		}
		$table = Installer::table();
		$in    = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = $wpdb->get_var(
			"SELECT COUNT(*) FROM ( SELECT p.group_id FROM {$table} p INNER JOIN {$table} g ON g.group_id = p.group_id
				WHERE p.element_type = 'post_page' AND p.element_id IN ({$in})
				GROUP BY p.group_id HAVING COUNT(*) >= 2 ) AS translated"
		);
		return (int) $count;
	}

	/**
	 * Admin only (Plugin::boot()): the offer to turn the switch on, and the admin-post handlers.
	 */
	public static function init_admin(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render_offer' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_done' ) );
		add_action( 'admin_post_' . self::ENABLE_ACTION, array( __CLASS__, 'enable' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * Whether to offer the switch: WooCommerce is there, the switch is off, the user is an
	 * administrator and has not said "Not now". The cheap checks come first, so a site without
	 * WooCommerce reads no option.
	 */
	public static function should_offer(): bool {
		return Loader::woocommerce_class_exists() && ! self::enabled() && current_user_can( 'manage_options' ) && ! get_option( self::DISMISSED );
	}

	public static function render_offer(): void {
		if ( self::on_own_screen() || ! self::should_offer() ) {
			return;
		}
		$enable  = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ENABLE_ACTION ), self::ENABLE_ACTION );
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION );
		echo '<div class="notice notice-info devorba-upgrade-notice"><p><strong>' . esc_html__( 'DeVorbaWP found WooCommerce. Turn on shop translation?', 'devorba' ) . '</strong></p><p>'
			. '<a class="button button-primary" href="' . esc_url( $enable ) . '">' . esc_html__( 'Turn on', 'devorba' ) . '</a> '
			. '<a class="button" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Not now', 'devorba' ) . '</a></p><p>'
			. esc_html__( 'You can change this later in DeVorbaWP → Settings → Integrations.', 'devorba' )
			. '</p></div>';
	}

	/**
	 * DeVorbaWP's Settings screen (the switch is there) or Import screen (a migration is running):
	 * the offer is not shown there.
	 */
	private static function on_own_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return in_array( $page, array( \DeVorba\Admin\App::SETTINGS_PAGE, \DeVorba\Admin\ImportPage::PAGE ), true );
	}

	/**
	 * Leave the current user a one-time message about the switch, now $on, for their next admin
	 * screen (render_done()).
	 */
	public static function flash( bool $on ): void {
		$user = get_current_user_id();
		if ( $user > 0 ) {
			update_user_meta(
				$user,
				self::FLASH,
				array(
					'state' => $on ? 'on' : 'off',
					'time'  => time(),
					// User meta is shared by a multisite network: the message is for this site.
					'blog'  => get_current_blog_id(),
				)
			);
		}
	}

	/**
	 * admin_notices: the message left by flash(), once (the flag is deleted when read), and only
	 * while it is still true (a flag "on" with the switch turned off meanwhile shows nothing).
	 */
	public static function render_done(): void {
		$user = get_current_user_id();
		if ( $user <= 0 || ! Loader::woocommerce_class_exists() ) {
			return;
		}
		$flag = get_user_meta( $user, self::FLASH, true );
		if ( ! $flag ) {
			return;
		}
		if ( is_array( $flag ) && isset( $flag['blog'] ) && (int) $flag['blog'] !== get_current_blog_id() ) {
			// Another site of the network: left for it (it expires there after FLASH_TTL).
			return;
		}
		delete_user_meta( $user, self::FLASH );
		if ( ! is_array( $flag ) || ! isset( $flag['state'], $flag['time'] ) || time() - (int) $flag['time'] > self::FLASH_TTL || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$on = self::enabled();
		if ( 'on' === $flag['state'] && $on ) {
			$text = __( 'Shop translation is on. DeVorbaWP prepares the shop in the background.', 'devorba' );
		} elseif ( 'off' === $flag['state'] && ! $on ) {
			$text = __( 'Shop translation is off. Products of every language now show together in the shop.', 'devorba' );
		} else {
			return;
		}
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * admin-post "Turn on": turn the switch on, then go back, with a one-time success message
	 * (flash(); not a URL parameter, which a reload or another notice's redirect back would show
	 * again).
	 *
	 * @param bool $redirect Redirect back (false in tests).
	 */
	public static function enable( $redirect = true ): void {
		self::guard( self::ENABLE_ACTION );
		self::set( true );
		self::flash( true );
		if ( false !== $redirect ) {
			wp_safe_redirect( self::back() );
			exit;
		}
	}

	/**
	 * admin-post "Not now": never offer again, then go back.
	 *
	 * @param bool $redirect Redirect back (false in tests).
	 */
	public static function dismiss( $redirect = true ): void {
		self::guard( self::DISMISS_ACTION );
		update_option( self::DISMISSED, 1, false );
		if ( false !== $redirect ) {
			wp_safe_redirect( self::back() );
			exit;
		}
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'devorba' ), 403 );
		}
		check_admin_referer( $action );
	}

	private static function back(): string {
		$referer = wp_get_referer();
		return $referer ? remove_query_arg( 'devorba_woo', $referer ) : admin_url( 'index.php' );
	}
}
