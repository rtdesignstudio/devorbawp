<?php
/**
 * Plugin Name: DeVorbaWP
 * Plugin URI: https://devorba.rt.md/
 * Description: Free multilingual WordPress: translate pages, posts, menus, taxonomies, ACF/SCF fields, Contact Form 7 forms and theme and plugin strings, with language URLs, hreflang and a language switcher. Imports sites from WPML.
 * Version: 0.6.0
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

define( 'DEVORBA_VERSION', '0.6.0' );
define( 'DEVORBA_FILE', __FILE__ );
define( 'DEVORBA_PATH', plugin_dir_path( __FILE__ ) );
define( 'DEVORBA_URL', plugin_dir_url( __FILE__ ) );
define( 'DEVORBA_DB_VERSION', 5 );

require_once DEVORBA_PATH . 'includes/autoload.php';
require_once DEVORBA_PATH . 'includes/functions.php';

register_activation_hook( __FILE__, array( 'DeVorba\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'DeVorba\\Plugin', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'DeVorba\\Plugin', 'boot' ), 1 );
