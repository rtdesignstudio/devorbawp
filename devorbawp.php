<?php
/**
 * Plugin Name: DeVorbaWP
 * Plugin URI: https://devorba.rt.md/
 * Description: Free multilingual WordPress: translate pages, posts, menus, taxonomies, ACF/SCF fields, Contact Form 7 forms and theme and plugin strings, with language URLs, hreflang and a language switcher. Imports sites from WPML.
 * Version: 0.9.7
 * Requires PHP: 7.4
 * Requires at least: 6.5
 * Author: RT.md
 * Author URI: https://rt.md
 * Text Domain: devorba
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI: https://devorba.rt.md/
 *
 * @package DeVorba
 */

defined( 'ABSPATH' ) || exit;

define( 'DEVORBA_VERSION', '0.9.7' );
define( 'DEVORBA_FILE', __FILE__ );
define( 'DEVORBA_PATH', plugin_dir_path( __FILE__ ) );
define( 'DEVORBA_URL', plugin_dir_url( __FILE__ ) );
define( 'DEVORBA_DB_VERSION', 8 );

require_once DEVORBA_PATH . 'includes/autoload.php';
require_once DEVORBA_PATH . 'includes/functions.php';

register_activation_hook( __FILE__, array( 'DeVorba\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'DeVorba\\Plugin', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'DeVorba\\Plugin', 'boot' ), 1 );
// Before boot: the WooCommerce switch going on is noticed whoever writes the settings, also the
// schema-7 decision in Plugin::maybe_install().
DeVorba\Integrations\Woocommerce\Toggle::watch();

// WooCommerce: compatible with the order tables (HPOS; orders are only read and written through
// WC_Order) and with the cart and checkout blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);
