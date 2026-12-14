<?php
/**
 * Texts of the WooCommerce settings (spec §5.13), translated in the Strings screen.
 *
 * The texts are admin texts (includes/config/woocommerce/devorba-config.xml, Strings\Options):
 * the store notice, privacy and terms texts, the price suffix, the emails, and through the
 * wildcard option woocommerce_*_settings the shipping methods (zone instances included, e.g.
 * woocommerce_flat_rate_3_settings) and the payment gateways (woocommerce_cod_settings). Their
 * settings are read with get_option(), so the option_{name} filter of Options serves them in the
 * current language. This class adds what the filter cannot do on its own:
 * - the source "WooCommerce → Settings" of the Strings screen (the admin_texts_woocommerce_*
 *   domains, which would otherwise be site settings), listed after WooCommerce;
 * - in the Strings editor these texts claim no original language (they are typed in any
 *   language; WooCommerce's defaults are English) and say where they are set, e.g.
 *   "WooCommerce → Settings → Payments → Cash on delivery";
 * - the shipping packages carry the language: WooCommerce keeps the calculated rates (and their
 *   labels) in the session by package, so a cart seen in another language gets its own rates;
 * - a kept rate still labelled with the method's original title (calculated before the title was
 *   translated) shows the title in the current language (classic cart and Store API);
 * - the payment instructions of an email are the gateway's in the language of the email (the
 *   gateway was built once in the language of the request; Emails switches the language and
 *   forces the translations while the email is rendered).
 *
 * With a single language nothing changes but the source grouping.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use DeVorba\Core\Context;
use DeVorba\Strings\Options;

defined( 'ABSPATH' ) || exit;

class Texts {

	/**
	 * Id of the Strings screen source.
	 */
	const SOURCE = 'woocommerce:settings';

	/**
	 * Prefix of the text domains of the WooCommerce options.
	 */
	const DOMAIN_PREFIX = 'admin_texts_woocommerce_';

	/**
	 * Key added to the shipping packages.
	 */
	const PACKAGE_KEY = 'devorba_lang';

	/**
	 * Gateways whose settings were reloaded for an email, innermost last: [ gateway, settings,
	 * instructions ] (null when the gateway was left alone).
	 *
	 * @var array
	 */
	private static $gateways = array();

	public static function init(): void {
		add_filter( 'devorba/strings/sources', array( __CLASS__, 'add_source' ), 10, 2 );
		add_filter( 'devorba/strings/original_language', array( __CLASS__, 'original_language' ), 10, 2 );
		add_filter( 'devorba/strings/place', array( __CLASS__, 'place' ), 10, 2 );
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'tag_packages' ), 20 );
		add_filter( 'woocommerce_shipping_rate_label', array( __CLASS__, 'rate_label' ), 10, 2 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'gateway_in_email_language' ), 9, 1 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'gateway_restore' ), 11, 0 );
	}

	/**
	 * devorba/strings/sources: the WooCommerce settings texts as a source of their own.
	 *
	 * @param mixed $sources
	 * @param mixed $known   The registered domains.
	 * @return mixed
	 */
	public static function add_source( $sources, $known = array() ) {
		if ( ! is_array( $sources ) ) {
			return $sources;
		}
		$domains = array();
		foreach ( (array) $known as $domain ) {
			if ( 0 === strpos( (string) $domain, self::DOMAIN_PREFIX ) ) {
				$domains[] = (string) $domain;
			}
		}
		sort( $domains, SORT_STRING );
		$sources[] = array(
			'group'   => 'plugins',
			'id'      => self::SOURCE,
			'label'   => __( 'WooCommerce → Settings', 'devorba' ),
			'domains' => $domains,
			'after'   => defined( 'WC_PLUGIN_FILE' ) ? 'plugin:' . plugin_basename( WC_PLUGIN_FILE ) : '',
		);
		return $sources;
	}

	/**
	 * devorba/strings/original_language: the WooCommerce settings texts are in whatever language
	 * they were typed in (or WooCommerce's English defaults), not known.
	 *
	 * @param mixed $lang
	 * @param mixed $domain
	 * @return mixed
	 */
	public static function original_language( $lang, $domain = '' ) {
		return 0 === strpos( (string) $domain, self::DOMAIN_PREFIX ) ? '' : $lang;
	}

	/**
	 * Options of the "Accounts & Privacy" settings tab.
	 */
	const PRIVACY_OPTIONS = array( 'woocommerce_registration_privacy_policy_text', 'woocommerce_checkout_privacy_policy_text' );

	/**
	 * Section labels memoised for the request: option => label.
	 *
	 * @var string[]
	 */
	private static $places = array();

	/**
	 * devorba/strings/place: the settings screen of a WooCommerce settings text.
	 *
	 * @param mixed $place
	 * @param mixed $domain
	 * @return mixed
	 */
	public static function place( $place, $domain = '' ) {
		$domain = (string) $domain;
		if ( 0 !== strpos( $domain, self::DOMAIN_PREFIX ) || ! function_exists( 'WC' ) ) {
			return $place;
		}
		$option = substr( $domain, strlen( 'admin_texts_' ) );
		if ( ! isset( self::$places[ $option ] ) ) {
			self::$places[ $option ] = self::section( $option );
		}
		return self::$places[ $option ];
	}

	/**
	 * "WooCommerce → Settings → {section}" of an option.
	 */
	private static function section( string $option ): string {
		/* translators: %s: a WooCommerce settings section, e.g. "Payments → Cash on delivery". */
		$settings = __( 'WooCommerce → Settings → %s', 'devorba' );
		$payments = __( 'Payments', 'devorba' );
		$shipping = __( 'Shipping', 'devorba' );
		$emails   = __( 'Emails', 'devorba' );
		if ( in_array( $option, self::PRIVACY_OPTIONS, true ) ) {
			return sprintf( $settings, __( 'Accounts & Privacy', 'devorba' ) );
		}
		if ( 'woocommerce_checkout_terms_and_conditions_checkbox_text' === $option ) {
			return sprintf( $settings, __( 'Advanced', 'devorba' ) );
		}
		if ( 'woocommerce_price_display_suffix' === $option ) {
			return sprintf( $settings, __( 'Tax', 'devorba' ) );
		}
		if ( 0 === strpos( $option, 'woocommerce_price_' ) ) {
			return sprintf( $settings, __( 'General', 'devorba' ) );
		}
		if ( 0 === strpos( $option, 'woocommerce_email_' ) ) {
			return sprintf( $settings, $emails );
		}
		if ( 'woocommerce_demo_store_notice' === $option ) {
			return __( 'Appearance → Customize → WooCommerce → Store Notice', 'devorba' );
		}
		if ( ! preg_match( '/^woocommerce_(.+)_settings$/', $option, $m ) ) {
			return __( 'WooCommerce → Settings', 'devorba' );
		}
		$id = $m[1];
		// A payment gateway.
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		if ( isset( $gateways[ $id ] ) && $gateways[ $id ] instanceof \WC_Payment_Gateway ) {
			return sprintf( $settings, $payments . ' → ' . wp_strip_all_tags( $gateways[ $id ]->get_method_title() ) );
		}
		// An email.
		foreach ( WC()->mailer()->get_emails() as $email ) {
			if ( $email instanceof \WC_Email && $email->id === $id ) {
				return sprintf( $settings, $emails . ' → ' . wp_strip_all_tags( $email->get_title() ) );
			}
		}
		// A shipping method (a zone instance: woocommerce_{method}_{instance}_settings).
		$methods = WC()->shipping() ? WC()->shipping()->get_shipping_methods() : array();
		$method  = preg_replace( '/_\d+$/', '', $id );
		if ( isset( $methods[ $method ] ) && $methods[ $method ] instanceof \WC_Shipping_Method ) {
			return sprintf( $settings, $shipping . ' → ' . wp_strip_all_tags( $methods[ $method ]->get_method_title() ) );
		}
		return __( 'WooCommerce → Settings', 'devorba' );
	}

	/**
	 * woocommerce_cart_shipping_packages: tag each package with the current language, so the
	 * rates WooCommerce keeps in the session (keyed by a hash of the package) are per language.
	 *
	 * @param mixed $packages
	 * @return mixed
	 */
	public static function tag_packages( $packages ) {
		if ( ! is_array( $packages ) || ! Module::active() ) {
			return $packages;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return $packages;
		}
		foreach ( $packages as $key => $package ) {
			if ( is_array( $package ) ) {
				$packages[ $key ][ self::PACKAGE_KEY ] = $lang;
			}
		}
		return $packages;
	}

	/**
	 * woocommerce_shipping_rate_label: a rate kept in the session with the original title of its
	 * method (worked out before the title had a translation in this language) shows the title in
	 * the current language. Other labels (set by the method or a plugin) are left alone.
	 *
	 * @param mixed $label
	 * @param mixed $rate WC_Shipping_Rate.
	 * @return mixed
	 */
	public static function rate_label( $label, $rate = null ) {
		if ( ! is_string( $label ) || '' === $label || ! $rate instanceof \WC_Shipping_Rate || ! Module::active() || Context::ALL === Context::current() ) {
			return $label;
		}
		$instance = (int) $rate->get_instance_id();
		$option   = 'woocommerce_' . $rate->get_method_id() . ( $instance > 0 ? '_' . $instance : '' ) . '_settings';
		$callback = array( Options::class, 'filter_option' );
		$priority = has_filter( 'option_' . $option, $callback );
		if ( false === $priority ) {
			return $label;
		}
		// The stored settings (the original texts), then as the current language reads them.
		remove_filter( 'option_' . $option, $callback, $priority );
		try {
			$stored = get_option( $option );
		} finally {
			add_filter( 'option_' . $option, $callback, $priority, 2 );
		}
		if ( ! is_array( $stored ) || ! isset( $stored['title'] ) || $label !== (string) $stored['title'] ) {
			return $label;
		}
		$current = get_option( $option );
		return is_array( $current ) && isset( $current['title'] ) && '' !== (string) $current['title'] ? (string) $current['title'] : $label;
	}

	/**
	 * woocommerce_email_before_order_table, before the gateways print their instructions: the
	 * order's gateway reads its settings again, in the language the email is written in.
	 *
	 * @param mixed $order
	 */
	public static function gateway_in_email_language( $order = null ): void {
		$gateway = $order instanceof \WC_Order && Module::active() ? self::gateway( (string) $order->get_payment_method() ) : null;
		if ( null === $gateway ) {
			self::$gateways[] = null;
			return;
		}
		$has_instructions = property_exists( $gateway, 'instructions' );
		self::$gateways[] = array( $gateway, $gateway->settings, $has_instructions ? $gateway->instructions : null );
		$gateway->init_settings();
		if ( $has_instructions ) {
			$gateway->instructions = $gateway->get_option( 'instructions' );
		}
	}

	/**
	 * woocommerce_email_before_order_table, after the instructions: the gateway holds its own
	 * settings again.
	 */
	public static function gateway_restore(): void {
		$frame = array_pop( self::$gateways );
		if ( ! is_array( $frame ) ) {
			return;
		}
		list( $gateway, $settings, $instructions ) = $frame;
		$gateway->settings = $settings;
		if ( property_exists( $gateway, 'instructions' ) ) {
			$gateway->instructions = $instructions;
		}
	}

	/**
	 * The loaded payment gateway $id, or null.
	 */
	private static function gateway( string $id ): ?\WC_Payment_Gateway {
		if ( '' === $id || ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		return isset( $gateways[ $id ] ) && $gateways[ $id ] instanceof \WC_Payment_Gateway ? $gateways[ $id ] : null;
	}
}
