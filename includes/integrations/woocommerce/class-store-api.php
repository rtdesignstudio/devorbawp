<?php
/**
 * Store API requests (/wp-json/wc/store/...) follow the language of the page that sends them.
 *
 * The Cart and Checkout blocks talk to the Store API through wp.apiFetch; the request URL has no
 * language prefix. On a page holding one of those blocks, assets/woo-store-api.js adds an apiFetch
 * middleware that sends the page language in the X-DeVorba-Lang header (Context::HEADER, the
 * header the block editor already uses). Context reads that header for every REST request and,
 * without it, falls back on the referer (the page that issued the request), then the default
 * language: product names, links, shipping and payment texts come back in the page language.
 *
 * @package DeVorba
 */

namespace DeVorba\Integrations\Woocommerce;

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use DeVorba\Core\Context;

defined( 'ABSPATH' ) || exit;

class StoreApi {

	/**
	 * Script handle of the apiFetch middleware.
	 */
	const HANDLE = 'devorba-woo-store-api';

	/**
	 * Store API namespace, as it starts a REST route.
	 */
	const ROUTE = '/wc/store/';

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Hooked at boot (Module::register_config()), before the string translations of the request
	 * are first resolved: hooked at plugins_loaded 20, the request would keep the empty map an
	 * earlier gettext call resolved without it.
	 */
	public static function register_early(): void {
		if ( false === has_filter( 'devorba/strings/front_rest_request', array( __CLASS__, 'claim_front_request' ) ) ) {
			add_filter( 'devorba/strings/front_rest_request', array( __CLASS__, 'claim_front_request' ) );
		}
	}

	/**
	 * devorba/strings/front_rest_request: a Store API request is a front-end one even with
	 * _locale=user, which wp.apiFetch adds and WooCommerce 8.9 keeps (newer versions replace it
	 * with _locale=site). The settings texts (payment and shipping titles) are then translated
	 * there too, e.g. the payment method title stored on a block checkout order.
	 *
	 * @param mixed $claimed
	 * @return mixed
	 */
	public static function claim_front_request( $claimed ) {
		return $claimed || ( Module::active() && self::is_store_api_request() );
	}

	/**
	 * Language of the running Store API request (header, referer, then the default language), or
	 * null when the request is not a Store API request.
	 */
	public static function request_language(): ?string {
		if ( ! self::is_store_api_request() ) {
			return null;
		}
		$lang = Context::current();
		return Context::ALL === $lang ? devorba_default_language() : $lang;
	}

	/**
	 * Whether the running request is a Store API one (/wp-json/wc/store/..., an optional language
	 * prefix before it, or ?rest_route=/wc/store/...).
	 */
	public static function is_store_api_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only request classification.
		if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
			return 0 === strpos( '/' . ltrim( (string) wp_unslash( $_GET['rest_route'] ), '/' ), self::ROUTE );
		}
		if ( ! Context::is_rest_request() ) {
			return false;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		return false !== strpos( $path, '/' . trim( rest_get_url_prefix(), '/' ) . self::ROUTE );
	}

	/**
	 * On a page with the Cart or Checkout block: the apiFetch middleware, with the page language.
	 * Nowhere else (wp_enqueue_scripts).
	 */
	public static function enqueue(): void {
		if ( ! Module::active() || ! self::has_cart_or_checkout_block() ) {
			return;
		}
		$lang = Context::current();
		if ( Context::ALL === $lang ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, DEVORBA_URL . 'assets/woo-store-api.js', array( 'wp-api-fetch' ), DEVORBA_VERSION, false );
		wp_add_inline_script(
			self::HANDLE,
			'window.devorbaStoreApi = ' . wp_json_encode(
				array(
					'lang'   => $lang,
					'header' => Context::HEADER,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Whether the viewed page holds the Cart or Checkout block: in its content, or (block themes)
	 * in the cart / checkout template WooCommerce renders for its cart and checkout pages.
	 */
	private static function has_cart_or_checkout_block(): bool {
		if ( ! is_singular() ) {
			return false;
		}
		$post = get_queried_object();
		if ( $post instanceof \WP_Post && ( has_block( 'woocommerce/cart', $post ) || has_block( 'woocommerce/checkout', $post ) ) ) {
			return true;
		}
		if ( ! class_exists( CartCheckoutUtils::class ) || ! wp_is_block_theme() ) {
			return false;
		}
		if ( is_cart() && CartCheckoutUtils::is_cart_block_default() ) {
			return true;
		}
		return is_checkout() && CartCheckoutUtils::is_checkout_block_default();
	}
}
