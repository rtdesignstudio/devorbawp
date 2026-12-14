<?php
/**
 * Texts of the WooCommerce settings (spec §5.13): shipping methods (zone instances included) and
 * payment gateways are translated through the Strings screen, on the front (product page, cart,
 * checkout) and in emails, and are listed under the source "WooCommerce → Settings".
 */

use DeVorba\Integrations\Woocommerce\Texts;
use DeVorba\Strings\Gettext;
use DeVorba\Strings\Options;
use DeVorba\Strings\Sources;
use DeVorba\Strings\Store;

require_once __DIR__ . '/lib-woo.php';
require_once __DIR__ . '/test-woo-cart.php';
require_once __DIR__ . '/test-woo-emails.php';
require_once __DIR__ . '/test-strings-sources.php';
require_once __DIR__ . '/test-admin-rest.php';

/**
 * An admin request (settings are saved, texts registered there).
 */
function devorba_test_texts_admin(): void {
	devorba_test_request( '/wp-admin/admin.php?page=wc-settings' );
	set_current_screen( 'woocommerce_page_wc-settings' );
	Gettext::reset();
	\DeVorba\Core\Context::reset();
}

/**
 * A front request for $url (the language maps of earlier requests are forgotten).
 */
function devorba_test_texts_front( string $url ): void {
	unset( $GLOBALS['current_screen'] );
	Gettext::reset();
	devorba_test_request( $url );
}

function devorba_test_texts_translate( string $option, string $key, string $source, string $lang, string $value ): void {
	$row = Store::find( 'admin_texts_' . $option, '[' . $option . ']' . $key );
	devorba_assert_eq( $row['value'] ?? null, $source, $option . ' ' . $key . ' is registered when saved' );
	Store::set_translation( (int) ( $row['id'] ?? 0 ), $lang, $value );
}

/**
 * A free shipping method in the "rest of the world" zone, titled $title (saved in the admin, the
 * way the zone screen does). Returns the instance id.
 */
function devorba_test_texts_free_shipping( string $title ): int {
	$zone     = new \WC_Shipping_Zone( 0 );
	$instance = (int) $zone->add_shipping_method( 'free_shipping' );
	devorba_assert( $instance > 0, 'free shipping method added' );
	update_option( 'woocommerce_free_shipping_' . $instance . '_settings', array( 'title' => $title, 'requires' => '', 'min_amount' => '0', 'ignore_discounts' => 'no' ) );
	return $instance;
}

/**
 * Labels of the shipping rates of the current cart.
 *
 * @return string[]
 */
function devorba_test_texts_rate_labels(): array {
	WC()->customer->set_shipping_country( 'RO' );
	WC()->customer->set_billing_country( 'RO' );
	WC()->cart->calculate_totals();
	$labels = array();
	foreach ( WC()->shipping()->get_packages() as $package ) {
		foreach ( (array) $package['rates'] as $rate ) {
			$labels[] = $rate->get_label();
		}
	}
	return $labels;
}

function test_woo_shipping_title_translated() {
	devorba_test_langs();
	devorba_test_texts_admin();
	$instance = devorba_test_texts_free_shipping( 'Livrare gratuită' );
	$option   = 'woocommerce_free_shipping_' . $instance . '_settings';
	devorba_test_texts_translate( $option, 'title', 'Livrare gratuită', 'en', 'Free shipping' );
	$ro = devorba_woo_simple( 'Cana', 'ro' );
	try {
		devorba_test_texts_front( '/en/' );
		$method = \WC_Shipping_Zones::get_shipping_method( $instance );
		devorba_assert_eq( $method ? $method->get_title() : null, 'Free shipping', 'WC_Shipping_Method::get_title() is translated in en' );

		// The cart in ro first: WooCommerce keeps the rates in the session.
		devorba_test_texts_front( '/' );
		devorba_test_cart_start( '/' );
		WC()->cart->add_to_cart( $ro, 1 );
		$labels = devorba_test_texts_rate_labels();
		devorba_assert( in_array( 'Livrare gratuită', $labels, true ), 'the ro cart shows the original title (got ' . implode( ', ', $labels ) . ')' );
		devorba_test_texts_front( '/en/' );
		devorba_test_cart_load( '/en/' );
		$labels = devorba_test_texts_rate_labels();
		devorba_assert( in_array( 'Free shipping', $labels, true ), 'the en cart shows "Free shipping" (got ' . implode( ', ', $labels ) . ')' );
		devorba_assert( ! in_array( 'Livrare gratuită', $labels, true ), 'the rates kept from the ro request are not reused in en' );

		devorba_test_texts_front( '/ru/' );
		$method = \WC_Shipping_Zones::get_shipping_method( $instance );
		devorba_assert_eq( $method ? $method->get_title() : null, 'Livrare gratuită', 'a language without a translation keeps the original' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_shipping_rate_label_follows_new_translation() {
	devorba_test_langs();
	devorba_test_texts_admin();
	$instance = devorba_test_texts_free_shipping( 'Livrare gratuită' );
	$option   = 'woocommerce_free_shipping_' . $instance . '_settings';
	$ro       = devorba_woo_simple( 'Cana', 'ro' );
	try {
		// The ru checkout is open before the title has a ru translation: the rate is kept in the session.
		devorba_test_texts_front( '/ru/' );
		devorba_test_cart_start( '/ru/' );
		WC()->cart->add_to_cart( $ro, 1 );
		$labels = devorba_test_texts_rate_labels();
		devorba_assert( in_array( 'Livrare gratuită', $labels, true ), 'ru before the translation: the original title (got ' . implode( ', ', $labels ) . ')' );

		devorba_test_texts_admin();
		devorba_test_texts_translate( $option, 'title', 'Livrare gratuită', 'ru', 'Бесплатная доставка' );

		// The next Store API call of that checkout, same package (no recalculation).
		$_SERVER['HTTP_X_DEVORBA_LANG'] = 'ru';
		devorba_test_texts_front( '/wp-json/wc/store/v1/cart' );
		devorba_test_cart_load( '/wp-json/wc/store/v1/cart' );
		$data  = rest_ensure_response( rest_do_request( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) ) )->get_data();
		$names = array();
		foreach ( (array) ( $data['shipping_rates'] ?? array() ) as $package ) {
			foreach ( (array) ( $package['shipping_rates'] ?? array() ) as $rate ) {
				$names[] = $rate['name'] ?? '';
			}
		}
		devorba_assert( in_array( 'Бесплатная доставка', $names, true ), 'Store API in ru: the new translation (got ' . implode( ', ', $names ) . ')' );
		$labels = devorba_test_texts_rate_labels();
		devorba_assert( in_array( 'Бесплатная доставка', $labels, true ), 'classic: the rate label too (got ' . implode( ', ', $labels ) . ')' );
	} finally {
		devorba_test_cart_end();
	}
}

function test_woo_gateway_texts_translated() {
	devorba_test_langs();
	devorba_test_texts_admin();
	$option = 'woocommerce_cod_settings';
	update_option(
		$option,
		array(
			'enabled'      => 'yes',
			'title'        => 'Plata la livrare',
			'description'  => 'Plătești curierului.',
			'instructions' => 'Pregătește suma exactă.',
		)
	);
	devorba_test_texts_translate( $option, 'title', 'Plata la livrare', 'en', 'Cash on delivery' );
	devorba_test_texts_translate( $option, 'description', 'Plătești curierului.', 'en', 'Pay the courier.' );
	devorba_test_texts_translate( $option, 'instructions', 'Pregătește suma exactă.', 'ru', 'Подготовьте точную сумму.' );
	$ro = devorba_woo_simple( 'Cana', 'ro' );
	try {
		devorba_test_texts_front( '/en/' );
		WC()->payment_gateways()->init();
		$gateway = WC()->payment_gateways()->payment_gateways()['cod'] ?? null;
		devorba_assert( $gateway instanceof \WC_Payment_Gateway, 'cod gateway loaded' );
		devorba_assert_eq( $gateway->get_title(), 'Cash on delivery', 'gateway title translated on checkout' );
		devorba_assert_eq( $gateway->get_description(), 'Pay the courier.', 'gateway description translated on checkout' );
		$html = wc_get_template_html( 'checkout/payment-method.php', array( 'gateway' => $gateway ) );
		devorba_assert( false !== strpos( $html, 'Cash on delivery' ) && false !== strpos( $html, 'Pay the courier.' ), 'the checkout payment method shows the translated title and description' );

		// The instructions in the email of a ru order, sent from the admin.
		$order = devorba_test_email_order( 'ru', $ro, 'pending' );
		$order->set_payment_method( 'cod' );
		$order->save();
		devorba_test_texts_admin();
		WC()->payment_gateways()->init();
		$email = devorba_test_wc_email( 'WC_Email_Customer_On_Hold_Order' );
		$mails = devorba_test_emails(
			static function () use ( $email, $order ) {
				$email->trigger( $order->get_id(), $order );
			}
		);
		$mail = devorba_test_email_to( $mails, 'ana@example.test' );
		devorba_assert( false !== strpos( $mail['message'], 'Подготовьте точную сумму.' ), 'the email of a ru order shows the translated gateway instructions' );
		devorba_assert_eq( WC()->payment_gateways()->payment_gateways()['cod']->instructions, 'Pregătește suma exactă.', 'the gateway holds its own instructions again after the email' );
	} finally {
		delete_option( $option );
		WC()->payment_gateways()->init();
	}
}

function test_woo_texts_source() {
	devorba_test_langs();
	devorba_test_texts_admin();
	$instance = devorba_test_texts_free_shipping( 'Livrare gratuită' );
	update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Plata la livrare', 'description' => 'Plătești curierului.' ) );
	update_option( 'woocommerce_customer_processing_order_settings', array( 'enabled' => 'yes', 'subject' => 'Comanda ta' ) );
	update_option( 'blogname', 'Magazin' );
	Store::forget_stats();

	$groups = Sources::all();
	$found  = devorba_sources_find( $groups, Texts::SOURCE );
	devorba_assert_eq( $found['group'] ?? null, 'plugins', 'the WooCommerce settings source is in the plugins group' );
	devorba_assert_eq( $found['source']['label'] ?? null, 'WooCommerce → Settings', 'its label' );
	$domains = $found['source']['domains'] ?? array();
	foreach ( array( 'woocommerce_free_shipping_' . $instance . '_settings', 'woocommerce_cod_settings', 'woocommerce_customer_processing_order_settings' ) as $option ) {
		devorba_assert( in_array( 'admin_texts_' . $option, $domains, true ), $option . ' texts are in WooCommerce → Settings' );
	}
	devorba_assert( $found['source']['count'] >= 4, 'it counts their texts' );
	$site = devorba_sources_find( $groups, 'wordpress:site' );
	devorba_assert( ! in_array( 'admin_texts_woocommerce_cod_settings', $site['source']['domains'] ?? array(), true ), 'they are not site settings' );
	devorba_assert( in_array( 'WP', $site['source']['domains'] ?? array(), true ), 'the site title stays in site settings' );
	devorba_assert_eq( Sources::domains_of( Texts::SOURCE ), $domains, 'domains_of() gives the same domains' );
	devorba_assert_eq( Sources::source_of( 'admin_texts_woocommerce_cod_settings' ), Texts::SOURCE, 'source_of() names it' );

	// Listed right after the WooCommerce plugin.
	foreach ( $groups as $group ) {
		if ( 'plugins' === $group['group'] ) {
			$ids = array_column( $group['sources'], 'id' );
			$at  = array_search( Texts::SOURCE, $ids, true );
			$woo = array_search( 'plugin:woocommerce/woocommerce.php', $ids, true );
			if ( false !== $woo ) {
				devorba_assert_eq( $at, $woo + 1, 'listed right after the WooCommerce plugin' );
			}
		}
	}
}

function test_woo_texts_source_rest_list() {
	devorba_test_langs();
	devorba_test_texts_admin();
	devorba_admin_user( 'administrator' );
	update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Zzwoo cash', 'description' => 'Zzwoo pay the courier.' ) );
	Store::forget_stats();

	$r = devorba_ar_get_url( '/strings?source=' . rawurlencode( Texts::SOURCE ) . '&search=Zzwoo' );
	devorba_assert_eq( devorba_ar_code( $r ), '', 'the WooCommerce settings source (an id of an integration) is accepted' );
	devorba_assert_eq( $r->get_status(), 200, 'with 200' );
	$data = $r->get_data();
	devorba_assert_eq( isset( $data['items'] ) ? array_column( $data['items'], 'value' ) : null, array( 'Zzwoo cash', 'Zzwoo pay the courier.' ), 'its texts are listed' );
	foreach ( array( 'woocommerce%3Anope', 'nope%3Asettings' ) as $bad ) {
		devorba_assert_eq( devorba_ar_code( devorba_ar_get_url( '/strings?source=' . $bad ) ), 'devorba_invalid_source', 'an unknown source with an unknown prefix is still refused: ' . $bad );
	}
}

function test_woo_texts_original_language_and_place() {
	devorba_test_langs();
	devorba_test_texts_admin();
	devorba_admin_user( 'administrator' );
	$instance = devorba_test_texts_free_shipping( 'Zzplace free' );
	update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'title' => 'Zzplace cash', 'description' => 'Zzplace courier.' ) );
	update_option( 'woocommerce_customer_processing_order_settings', array( 'enabled' => 'yes', 'subject' => 'Zzplace subject' ) );
	update_option( 'woocommerce_email_footer_text', 'Zzplace footer' );
	update_option( 'woocommerce_checkout_privacy_policy_text', 'Zzplace privacy' );
	update_option( 'woocommerce_price_display_suffix', 'Zzplace suffix' );
	Store::forget_stats();

	$data  = devorba_ar_get_url( '/strings?source=' . rawurlencode( Texts::SOURCE ) . '&search=Zzplace&per_page=100' )->get_data();
	$items = array();
	foreach ( $data['items'] ?? array() as $item ) {
		$items[ $item['value'] ] = $item;
	}
	devorba_assert_eq( count( $items ), 7, 'the seven texts are listed' );
	foreach ( $items as $value => $item ) {
		devorba_assert_eq( $item['originalLang'] ?? null, '', $value . ': its original language is not claimed (typed in any language)' );
	}
	$want = array(
		'Zzplace cash'    => 'WooCommerce → Settings → Payments → ' . WC()->payment_gateways()->payment_gateways()['cod']->get_method_title(),
		'Zzplace free'    => 'WooCommerce → Settings → Shipping → ' . WC()->shipping()->get_shipping_methods()['free_shipping']->get_method_title(),
		'Zzplace subject' => 'WooCommerce → Settings → Emails → ' . WC()->mailer()->get_emails()['WC_Email_Customer_Processing_Order']->get_title(),
		'Zzplace footer'  => 'WooCommerce → Settings → Emails',
		'Zzplace privacy' => 'WooCommerce → Settings → Accounts & Privacy',
		'Zzplace suffix'  => 'WooCommerce → Settings → Tax',
	);
	foreach ( $want as $value => $place ) {
		devorba_assert_eq( $items[ $value ]['place'] ?? null, $place, $value . ': where it appears' );
	}
	unset( $instance );

	$core = devorba_ar_string( 'Zzplace core' );
	$data = devorba_ar_get_url( '/strings?search=Zzplace+core' )->get_data();
	devorba_assert_eq( array( $data['items'][0]['originalLang'] ?? null, $data['items'][0]['place'] ?? null ), array( 'ro', '' ), 'another string: the default language, no place' );
	unset( $core );
}

function test_woo_texts_one_language_untouched() {
	devorba_test_langs( array( 'ro' ) );
	$packages = apply_filters( 'woocommerce_cart_shipping_packages', array( array( 'contents' => array() ) ) );
	devorba_assert( ! isset( $packages[0]['devorba_lang'] ), 'with one language the shipping packages are left as they are' );
}
