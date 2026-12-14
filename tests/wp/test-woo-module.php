<?php
/**
 * WooCommerce integration: loaded when WooCommerce is active, inert with one language, the
 * product field modes and admin texts come from its config file, HPOS compatibility is declared.
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;
use DeVorba\Config\Reader;
use DeVorba\Core\FieldModes;
use DeVorba\Core\Translations;
use DeVorba\Integrations\Loader;
use DeVorba\Integrations\Woocommerce\Module;

require_once __DIR__ . '/lib-woo.php';

function test_woo_loader_detects_woocommerce() {
	devorba_assert( class_exists( 'WooCommerce' ), 'WooCommerce is active in the dev environment' );
	devorba_assert( true === Loader::detect()['woocommerce'], 'detector sees WooCommerce' );
	devorba_assert( class_exists( Module::class ), 'the WooCommerce module exists' );
	devorba_assert_eq( class_exists( Module::class ) ? Module::$inits : null, 1, 'the module was initialised once, at boot' );
}

function test_woo_config_field_modes() {
	devorba_assert_eq( FieldModes::mode( '_regular_price' ), 'copy', '_regular_price is copied' );
	devorba_assert_eq( FieldModes::mode( '_sku' ), 'copy', '_sku is copied' );
	devorba_assert_eq( FieldModes::mode( '_purchase_note' ), 'translate', '_purchase_note is translated' );
	devorba_assert_eq( FieldModes::mode( '_stock' ), 'ignore', '_stock is left to the stock sync' );
	devorba_assert_eq( FieldModes::mode( '_upsell_ids' ), 'copy', '_upsell_ids is copied (ids mapped later)' );
	devorba_assert_eq( FieldModes::mode( '_min_price_variation_id' ), 'ignore', 'technical variation ids are ignored' );
	devorba_assert_eq( FieldModes::mode( '_variation_description' ), 'translate', '_variation_description is translated' );

	// A choice made in the Fields screen still wins over the file.
	devorba_test_settings( array( 'fields' => array( '_sku' => 'translate' ) ) );
	devorba_assert_eq( FieldModes::mode( '_sku' ), 'translate', 'settings win over the WooCommerce config' );
}

function test_woo_config_admin_texts() {
	$texts = Reader::get()['admin_texts'];
	devorba_assert( isset( $texts['woocommerce_demo_store_notice'] ), 'store notice declared' );
	devorba_assert( isset( $texts['woocommerce_email_footer_text'] ), 'email footer declared' );
	devorba_assert( isset( $texts['woocommerce_email_from_name'] ), 'the sender name is translatable' );
	foreach ( array( 'woocommerce_email_from_address', 'woocommerce_price_thousand_sep', 'woocommerce_price_decimal_sep' ) as $option ) {
		// A "translated" address can break sending; the separators belong to the currency format.
		devorba_assert( ! isset( $texts[ $option ] ), $option . ' is not a text to translate' );
	}
	devorba_assert( isset( $texts['woocommerce_*_settings'] ) && is_array( $texts['woocommerce_*_settings'] ), 'shipping and payment settings declared with a wildcard' );
	$settings = isset( $texts['woocommerce_*_settings'] ) ? (array) $texts['woocommerce_*_settings'] : array();
	foreach ( array( 'title', 'description', 'instructions' ) as $key ) {
		devorba_assert( isset( $settings[ $key ] ), "woocommerce_*_settings declares $key" );
	}
	$email = isset( $texts['woocommerce_new_order_settings'] ) ? (array) $texts['woocommerce_new_order_settings'] : array();
	foreach ( array( 'subject', 'heading', 'additional_content' ) as $key ) {
		devorba_assert( isset( $email[ $key ] ), "new order email declares $key" );
	}
	devorba_assert( in_array( dirname( DEVORBA_FILE ) . '/includes/config/woocommerce/devorba-config.xml', Reader::files(), true ), 'the file is registered through devorba/config_files' );
}

/**
 * The config read at boot (no flush) already has the WooCommerce file: it is registered before
 * the strings code first reads the config at plugins_loaded priority 1.
 */
function test_woo_config_loaded_at_boot() {
	// A fresh process: earlier tests reset the strings code with their own configs.
	$code = 'echo ( false !== has_filter( "option_woocommerce_demo_store_notice" ) ? "hooked" : "not hooked" ) . "|" . \\DeVorba\\Core\\FieldModes::mode( "_regular_price" );';
	devorba_assert_eq( devorba_test_subprocess( $code ), 'hooked|copy', 'the boot-time config has the WooCommerce admin texts and field modes' );
	devorba_assert_eq( FieldModes::mode( '_regular_price' ), 'copy', 'and so does this request' );
	devorba_assert_eq( Loader::register_configs( array( 'woocommerce' => false ) ), array(), 'no config without WooCommerce' );
	devorba_assert_eq( Loader::register_configs(), array( 'woocommerce' ), 'WooCommerce config registered when detected' );
	devorba_assert_eq( count( array_keys( Reader::files(), dirname( DEVORBA_FILE ) . '/includes/config/woocommerce/devorba-config.xml', true ) ), 1, 'registered once' );
}

function test_woo_single_language_is_inert() {
	devorba_test_langs( array( 'ro' ) );
	devorba_assert( false === Module::active(), 'inactive with one language' );
	devorba_test_langs( array( 'ro', 'en' ) );
	devorba_assert( true === Module::active(), 'active with two languages and WooCommerce' );
}

function test_woo_hpos_declared() {
	$plugins = FeaturesUtil::get_compatible_plugins_for_feature( 'custom_order_tables' );
	devorba_assert( in_array( 'devorbawp/devorbawp.php', $plugins['compatible'], true ), 'DeVorbaWP declares HPOS compatibility' );
	$plugins = FeaturesUtil::get_compatible_plugins_for_feature( 'cart_checkout_blocks' );
	devorba_assert( in_array( 'devorbawp/devorbawp.php', $plugins['compatible'], true ), 'and cart and checkout blocks compatibility' );
}

function test_woo_helpers() {
	$simple = devorba_woo_simple( 'Cană', 'ro', array( 'sku' => 'CANA-1' ) );
	$product = wc_get_product( $simple );
	devorba_assert_eq( $product ? $product->get_sku() : null, 'CANA-1', 'simple product saved through the CRUD' );
	devorba_assert_eq( $product ? $product->get_price() : null, '10', 'with the default price' );
	devorba_assert_eq( Translations::row( 'post_product', $simple )['lang'] ?? null, 'ro', 'in ro' );

	$variable = devorba_woo_variable(
		'Tricou',
		'ro',
		array(
			array( 'attributes' => array( 'pa_marime' => 'Mic', 'Culoare' => 'Roșu' ), 'regular_price' => '12' ),
			array( 'attributes' => array( 'pa_marime' => 'Mare', 'Culoare' => 'Albastru' ) ),
		)
	);
	$product = wc_get_product( $variable );
	devorba_assert( $product instanceof \WC_Product_Variable, 'variable product saved' );
	$children = $product ? $product->get_children() : array();
	devorba_assert_eq( count( $children ), 2, 'with two variations' );
	$first = $children ? wc_get_product( $children[0] ) : null;
	devorba_assert_eq( $first ? $first->get_attributes() : null, array( 'pa_marime' => 'mic', 'culoare' => 'Roșu' ), 'global value is the term slug, local value the text' );
	devorba_assert_eq( $product ? (float) $product->get_variation_price( 'max' ) : null, 12.0, 'variation prices synced to the parent' );

	list( $ro, $en, $ru ) = devorba_woo_trio( $simple );
	devorba_assert_eq( $ro, $simple, 'trio starts with the original' );
	devorba_assert_eq( Translations::translation( 'post_product', $ro, 'en' ), $en, 'en translation linked' );
	devorba_assert_eq( Translations::translation( 'post_product', $ro, 'ru' ), $ru, 'ru translation linked' );
	devorba_assert_eq( get_post_status( $en ), 'publish', 'translations published' );

	devorba_woo_hpos( false );
	devorba_assert( false === OrderUtil::custom_orders_table_usage_is_enabled(), 'HPOS off' );
	devorba_woo_hpos( true );
	devorba_assert( true === OrderUtil::custom_orders_table_usage_is_enabled(), 'HPOS on' );
}
