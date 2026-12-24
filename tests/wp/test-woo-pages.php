<?php
/**
 * WooCommerce pages per language (spec §5.8): Shop, Cart, Checkout, My account and Terms answer
 * with their translation in the current language (the default-language page when there is none),
 * the translated Shop page is the product archive in its language, the block settings carry the
 * pages of the current language, and the Overview lists the pages still to translate.
 */

use DeVorba\Admin\Stats;
use DeVorba\Core\Translations;
use DeVorba\Integrations\Woocommerce\Pages;

require_once __DIR__ . '/lib-woo.php';

/**
 * ro, en and ru active. The pages WooCommerce installed (shop, cart, checkout, my-account) become
 * the en translations of new ro pages (magazin, cos, finalizare, contul-meu); Terms is a new ro
 * page "termeni" with an en "terms". The ro pages are the WooCommerce pages. Pass $skip to leave
 * some en translations out (keys: shop, cart, checkout, myaccount, terms).
 *
 * @return array [ key => [ 'ro' => id, 'en' => id|null ] ]
 */
function devorba_test_woo_pages( array $skip = array() ): array {
	devorba_test_langs();
	$slugs = array(
		'shop'      => array( 'magazin', 'shop' ),
		'cart'      => array( 'cos', 'cart' ),
		'checkout'  => array( 'finalizare', 'checkout' ),
		'myaccount' => array( 'contul-meu', 'my-account' ),
		'terms'     => array( 'termeni', 'terms' ),
	);
	$out = array();
	foreach ( $slugs as $key => $pair ) {
		$installed = (int) get_option( 'woocommerce_' . $key . '_page_id' );
		$ro        = devorba_test_post( array( 'post_type' => 'page', 'post_name' => $pair[0], 'post_title' => ucfirst( $pair[0] ) ), 'ro' );
		$en        = null;
		if ( ! in_array( $key, $skip, true ) ) {
			$en = $installed > 0 && get_post( $installed ) ? $installed : devorba_test_post( array( 'post_type' => 'page', 'post_name' => $pair[1], 'post_title' => ucfirst( $pair[1] ) ), 'en' );
			Translations::set( 'post_page', $en, 'en', (int) Translations::row( 'post_page', $ro )['group_id'], 'ro' );
		} elseif ( $installed > 0 && get_post( $installed ) ) {
			// Out of the way: an untagged installed page would count as a second ro page.
			wp_delete_post( $installed, true );
		}
		update_option( 'woocommerce_' . $key . '_page_id', $ro );
		$out[ $key ] = array(
			'ro' => $ro,
			'en' => $en,
		);
	}
	return $out;
}

/**
 * Point the product archive at the current Shop page, the way WooCommerce registers it on init
 * (has_archive = the Shop page path), and rebuild the rewrite rules. Call again after the test
 * (with the options restored) to put the archive back.
 */
function devorba_test_woo_shop_archive(): void {
	$type = get_post_type_object( 'product' );
	$type->remove_rewrite_rules();
	$args = apply_filters( 'woocommerce_register_post_type_product', array( 'has_archive' => urldecode( get_page_uri( (int) get_option( 'woocommerce_shop_page_id' ) ) ) ) );
	$type->has_archive = $args['has_archive'];
	$type->add_rewrite_rules();
	flush_rewrite_rules( false );
}

/**
 * WooCommerce remembers is_cart() / is_checkout() for the request (CartCheckoutUtils): forget it
 * between the simulated requests.
 */
function devorba_test_woo_forget_page_type(): void {
	foreach ( array( 'is_cart_page', 'is_checkout_page' ) as $name ) {
		$prop = new \ReflectionProperty( \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::class, $name );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}
}

function test_woo_page_ids_follow_language() {
	$pages = devorba_test_woo_pages();
	devorba_test_go( home_url_raw( '/en/' ) );
	foreach ( $pages as $key => $ids ) {
		devorba_assert_eq( wc_get_page_id( $key ), $ids['en'], "en: wc_get_page_id( $key ) is the en page" );
	}
	devorba_assert_eq( wc_get_page_permalink( 'checkout' ), home_url_raw( '/en/checkout/' ), 'en: the checkout permalink is the en page' );
	devorba_assert( false !== strpos( wc_get_page_permalink( 'checkout' ), '/en/' ), 'en: the checkout permalink contains /en/' );
	$account = home_url_raw( '/en/my-account/' );
	devorba_assert_eq( wc_get_page_permalink( 'myaccount' ), $account, 'en: the account permalink is the en page' );
	devorba_assert( 0 === strpos( wc_get_endpoint_url( 'view-order', 5, wc_get_page_permalink( 'myaccount' ) ), $account ), 'en: view-order builds on the en account page' );
	devorba_assert( 0 === strpos( wc_get_cart_url(), home_url_raw( '/en/cart/' ) ), 'en: the cart URL is the en page' );

	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( wc_get_page_id( 'cart' ), $pages['cart']['ro'], 'ro: the ro cart' );
	devorba_assert_eq( wc_get_page_permalink( 'cart' ), home_url_raw( '/cos/' ), 'ro: the ro cart permalink' );

	devorba_test_go( home_url_raw( '/en/cart/' ) );
	devorba_test_woo_forget_page_type();
	devorba_assert( is_cart(), 'the en cart page is the cart (is_cart)' );
	devorba_test_go( home_url_raw( '/en/checkout/' ) );
	devorba_test_woo_forget_page_type();
	devorba_assert( is_checkout(), 'the en checkout page is the checkout (is_checkout)' );
	devorba_test_go( home_url_raw( '/en/my-account/' ) );
	devorba_assert( is_account_page(), 'the en account page is the account page' );
}

function test_woo_page_missing_translation_falls_back() {
	$pages = devorba_test_woo_pages( array( 'cart' ) );
	$errors = array();
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
	set_error_handler(
		static function ( $no, $str, $file, $line ) use ( &$errors ) {
			$errors[] = $str . ' (' . $file . ':' . $line . ')';
			return true;
		}
	);
	try {
		devorba_test_go( home_url_raw( '/ru/' ) );
		$ru_cart = wc_get_page_id( 'cart' );
		$ru_link = wc_get_page_permalink( 'cart' );
		devorba_test_go( home_url_raw( '/en/' ) );
		$en_cart = wc_get_page_id( 'cart' );
		$en_shop = wc_get_page_id( 'shop' );
	} finally {
		restore_error_handler();
	}
	devorba_assert_eq( $ru_cart, $pages['cart']['ro'], 'ru without a cart translation: the ro cart' );
	devorba_assert_eq( $ru_link, home_url_raw( '/cos/' ), 'ru: the link stays on the ro cart' );
	devorba_assert_eq( $en_cart, $pages['cart']['ro'], 'en without a cart translation: the ro cart' );
	devorba_assert_eq( $en_shop, $pages['shop']['en'], 'en: the shop translation still applies' );
	devorba_assert_eq( $errors, array(), 'no PHP notice' );

	// An unpublished translation is not used either.
	wp_update_post( array( 'ID' => $pages['checkout']['en'], 'post_status' => 'draft' ) );
	devorba_test_go( home_url_raw( '/en/' ) );
	devorba_assert_eq( wc_get_page_id( 'checkout' ), $pages['checkout']['ro'], 'en draft checkout: the ro checkout' );

	// A translation added later is used at once.
	$ru_cart = (int) devorba_duplicate_post( $pages['cart']['ro'], 'ru' );
	wp_update_post( array( 'ID' => $ru_cart, 'post_status' => 'publish' ) );
	devorba_test_go( home_url_raw( '/ru/' ) );
	devorba_assert_eq( wc_get_page_id( 'cart' ), $ru_cart, 'ru: the cart translated later' );
}

function test_woo_page_ids_one_language_untouched() {
	$pages = devorba_test_woo_pages();
	devorba_test_langs( array( 'ro' ) );
	devorba_switch_language( 'en' );
	devorba_assert_eq( wc_get_page_id( 'cart' ), $pages['cart']['ro'], 'one language: the stored page' );
	devorba_switch_language( null );
}

function test_woo_page_ids_cost_no_query_per_view() {
	devorba_test_woo_pages();
	devorba_test_go( home_url_raw( '/en/' ) );
	wc_get_page_id( 'cart' );
	global $wpdb;
	$count = 0;
	$spy   = static function ( $sql ) use ( &$count ) {
		$count++;
		return $sql;
	};
	// A new request: the memo is empty, the stored map (autoloaded) answers.
	Pages::flush_memo();
	wp_cache_delete( 'alloptions', 'options' );
	wp_load_alloptions();
	add_filter( 'query', $spy );
	try {
		for ( $i = 0; $i < 10; $i++ ) {
			foreach ( array( 'shop', 'cart', 'checkout', 'myaccount', 'terms' ) as $key ) {
				wc_get_page_id( $key );
			}
		}
		\DeVorba\Core\Links::slug_map();
	} finally {
		remove_filter( 'query', $spy );
	}
	devorba_assert_eq( $count, 0, 'page ids and the shop slugs cost no SQL query on a view' );
}

function test_woo_translated_shop_is_archive() {
	$pages = devorba_test_woo_pages();
	devorba_test_woo_shop_archive();
	try {
		$ro = devorba_woo_simple( 'Cana', 'ro' );
		list( , $en, $ru ) = devorba_woo_trio( $ro );
		wp_update_post( array( 'ID' => $en, 'post_title' => 'Mug' ) );
		devorba_assert_eq( get_post_field( 'post_name', $pages['shop']['ro'] ), 'magazin', 'the ro shop is magazin' );
		devorba_assert_eq( get_post_field( 'post_name', $pages['shop']['en'] ), 'shop', 'the en shop is shop' );

		devorba_test_go( home_url_raw( '/en/shop/' ) );
		devorba_assert( is_post_type_archive( 'product' ), '/en/shop/ is the product archive' );
		devorba_assert( is_shop(), '/en/shop/ is the shop' );
		$ids = array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		devorba_assert( in_array( $en, $ids, true ), 'the en product is listed' );
		devorba_assert( ! in_array( $ro, $ids, true ) && ! in_array( $ru, $ids, true ), 'only en products are listed' );
		devorba_assert_eq( get_post_type_archive_link( 'product' ), home_url_raw( '/en/shop/' ), 'en: the archive link is /en/shop/' );
		devorba_assert_eq( wc_get_page_permalink( 'shop' ), home_url_raw( '/en/shop/' ), 'en: the shop permalink is /en/shop/' );

		devorba_test_go( home_url_raw( '/magazin/' ) );
		devorba_assert( is_post_type_archive( 'product' ) && is_shop(), '/magazin/ is still the ro product archive' );
		$ids = array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		devorba_assert( in_array( $ro, $ids, true ) && ! in_array( $en, $ids, true ), 'only ro products on /magazin/' );

		devorba_test_go( home_url_raw( '/ru/magazin/' ) );
		devorba_assert( is_post_type_archive( 'product' ), 'ru without a shop translation: /ru/magazin/ is the archive' );

		// A renamed translated shop page moves the archive with it.
		wp_update_post( array( 'ID' => $pages['shop']['en'], 'post_name' => 'store' ) );
		devorba_test_go( home_url_raw( '/en/store/' ) );
		devorba_assert( is_post_type_archive( 'product' ) && is_shop(), '/en/store/ is the archive after the rename' );
	} finally {
		update_option( 'woocommerce_shop_page_id', 0 );
		wp_cache_flush();
		devorba_test_woo_shop_archive();
	}
}

function test_woo_store_pages_setting() {
	$pages = devorba_test_woo_pages();
	devorba_test_go( home_url_raw( '/en/' ) );
	$registry = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry::class );
	$method   = new \ReflectionMethod( $registry, 'get_store_pages' );
	$method->setAccessible( true );
	$store = $method->invoke( $registry );
	devorba_assert_eq( $store['cart']['id'], $pages['cart']['en'], 'storePages.cart is the en cart' );
	devorba_assert_eq( $store['cart']['permalink'], home_url_raw( '/en/cart/' ), 'storePages.cart.permalink is the en URL' );
	devorba_assert_eq( $store['checkout']['permalink'], home_url_raw( '/en/checkout/' ), 'storePages.checkout.permalink is the en URL' );
	devorba_assert_eq( $store['terms']['id'], $pages['terms']['en'], 'storePages.terms is the en terms page' );
}

function test_woo_overview_todo() {
	$pages = devorba_test_woo_pages( array( 'cart' ) );
	wp_set_current_user( 1 );
	$todo = wp_list_pluck( Stats::get()['todo'], 'code' );
	devorba_assert( in_array( 'woo_pages', $todo, true ), 'the Overview lists woo_pages while the en cart is missing' );
	$items = array_values(
		array_filter(
			Stats::get()['todo'],
			static function ( $item ) {
				return 'woo_pages' === $item['code'];
			}
		)
	);
	$en = array_values(
		array_filter(
			$items,
			static function ( $item ) {
				return 'en' === $item['lang'];
			}
		)
	);
	devorba_assert_eq( count( $en ), 1, 'one en item' );
	devorba_assert( isset( $en[0] ) && false !== strpos( $en[0]['link'], 'post=' . $pages['cart']['ro'] ) && false !== strpos( $en[0]['link'], 'lang=en' ), 'the en item duplicates the ro cart into en' );

	// Every page translated into en and ru: nothing to do.
	foreach ( $pages as $ids ) {
		foreach ( array( 'en', 'ru' ) as $lang ) {
			if ( null === Translations::translation( 'post_page', $ids['ro'], $lang ) ) {
				devorba_duplicate_post( $ids['ro'], $lang );
			}
		}
	}
	devorba_assert( ! in_array( 'woo_pages', wp_list_pluck( Stats::get()['todo'], 'code' ), true ), 'no woo_pages item once every page is translated' );
}

/**
 * Count the rules regenerations (flush_rewrite_rules() and lazy rebuilds) while $fn runs.
 */
function devorba_test_woo_count_rule_builds( callable $fn ): int {
	$builds = 0;
	$spy    = static function () use ( &$builds ) {
		$builds++;
	};
	add_action( 'generate_rewrite_rules', $spy );
	try {
		$fn();
	} finally {
		remove_action( 'generate_rewrite_rules', $spy );
	}
	return $builds;
}

function test_woo_cold_view_does_not_regenerate_rules() {
	$pages = devorba_test_woo_pages();
	devorba_test_woo_shop_archive();
	try {
		// A change no hook saw (direct SQL), then a view with no stored map.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_name' => 'boutique' ), array( 'ID' => $pages['shop']['en'] ) );
		clean_post_cache( $pages['shop']['en'] );
		delete_option( Pages::OPTION );
		Pages::flush_memo();
		devorba_test_request( home_url_raw( '/en/' ) );
		$builds = devorba_test_woo_count_rule_builds(
			static function () {
				wc_get_page_id( 'cart' );
				\DeVorba\Core\Links::slug_map();
			}
		);
		devorba_assert_eq( $builds, 0, 'a cold view does not regenerate the rewrite rules' );
		devorba_assert( false === get_option( 'rewrite_rules' ), 'it only drops them (WordPress rebuilds them lazily)' );
		devorba_assert_eq( get_option( Pages::OPTION )['slugs']['en'] ?? null, 'boutique', 'the map is built for the view and stored' );
		devorba_assert_eq( \DeVorba\Core\Links::slug_map()['en']['magazin'] ?? null, 'boutique', 'the slug map has the new path' );
		devorba_test_go( home_url_raw( '/en/boutique/' ) );
		devorba_assert( is_post_type_archive( 'product' ), 'the lazily rebuilt rules route the new path' );

		// A warm view: nothing at all.
		Pages::flush_memo();
		devorba_test_request( home_url_raw( '/en/' ) );
		$builds = devorba_test_woo_count_rule_builds(
			static function () {
				wc_get_page_id( 'shop' );
			}
		);
		devorba_assert_eq( $builds, 0, 'a warm view does not touch the rules' );
		devorba_assert( false !== get_option( 'rewrite_rules' ), 'the rules stay stored' );
	} finally {
		update_option( 'woocommerce_shop_page_id', 0 );
		wp_cache_flush();
		devorba_test_woo_shop_archive();
	}
}

function test_woo_settings_save_refreshes_map() {
	$pages = devorba_test_woo_pages();
	devorba_assert_eq( get_option( Pages::OPTION )['ids'][ $pages['cart']['ro'] ]['en'] ?? null, $pages['cart']['en'], 'the stored map has the en cart' );
	devorba_test_settings( array( 'post_types' => array( 'page' => 0 ) ) );
	devorba_assert_eq( get_option( Pages::OPTION )['ids'][ $pages['cart']['ro'] ] ?? null, array(), 'pages not translatable: the settings save emptied the stored map' );
	devorba_test_settings( array( 'post_types' => array( 'page' => 1 ) ) );
	devorba_assert_eq( get_option( Pages::OPTION )['ids'][ $pages['cart']['ro'] ]['en'] ?? null, $pages['cart']['en'], 'translatable again: the settings save rebuilt it' );
}

function test_woo_shop_parent_rename_moves_archive() {
	$pages = devorba_test_woo_pages();
	devorba_test_woo_shop_archive();
	try {
		$parent = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'outlet', 'post_title' => 'Outlet' ), 'en' );
		wp_update_post( array( 'ID' => $pages['shop']['en'], 'post_parent' => $parent ) );
		devorba_test_go( home_url_raw( '/en/outlet/shop/' ) );
		devorba_assert( is_post_type_archive( 'product' ), 'the en shop under a parent: /en/outlet/shop/ is the archive' );
		wp_update_post( array( 'ID' => $parent, 'post_name' => 'deals' ) );
		devorba_test_go( home_url_raw( '/en/deals/shop/' ) );
		devorba_assert( is_post_type_archive( 'product' ), 'the parent renamed: /en/deals/shop/ is the archive' );
	} finally {
		update_option( 'woocommerce_shop_page_id', 0 );
		wp_cache_flush();
		devorba_test_woo_shop_archive();
	}
}

function test_woo_cyrillic_shop_slug_is_archive() {
	$pages = devorba_test_woo_pages();
	devorba_test_woo_shop_archive();
	try {
		$ru_shop = (int) devorba_duplicate_post( $pages['shop']['ro'], 'ru' );
		// A shop that has its Cyrillic address already (new ones get Latin letters).
		devorba_test_settings( array( 'latin_slugs' => 0 ) );
		wp_update_post( array( 'ID' => $ru_shop, 'post_status' => 'publish', 'post_name' => 'магазин' ) );
		devorba_test_settings( array( 'latin_slugs' => 1 ) );
		$ro = devorba_woo_simple( 'Cana', 'ro' );
		list( , $en, $ru ) = devorba_woo_trio( $ro );
		foreach ( array( '/ru/магазин/', '/ru/' . rawurlencode( 'магазин' ) . '/' ) as $path ) {
			devorba_test_go( home_url_raw( $path ) );
			devorba_assert( is_post_type_archive( 'product' ) && is_shop(), $path . ' is the ru product archive' );
			$ids = array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
			devorba_assert( in_array( $ru, $ids, true ) && ! in_array( $ro, $ids, true ) && ! in_array( $en, $ids, true ), $path . ' lists only ru products' );
		}
		devorba_assert_eq( urldecode( get_post_type_archive_link( 'product' ) ), home_url_raw( '/ru/магазин/' ), 'ru: the archive link uses the Cyrillic path' );
	} finally {
		update_option( 'woocommerce_shop_page_id', 0 );
		wp_cache_flush();
		devorba_test_woo_shop_archive();
	}
}

function test_woo_shop_translation_keeps_stored_template() {
	devorba_test_langs();
	$ro = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'magazin', 'post_title' => 'Magazin' ), 'ro' );
	update_post_meta( $ro, '_wp_page_template', 'default' );
	update_option( 'woocommerce_shop_page_id', $ro );
	devorba_assert( wp_is_block_theme(), 'the test theme is a block theme' );
	devorba_assert_eq( get_post_meta( $ro, '_wp_page_template', true ), 'archive-product', 'WooCommerce shows the Shop page with its product catalog template' );
	$en = devorba_duplicate_post( $ro, 'en' );
	devorba_assert( is_int( $en ), 'Shop page duplicated' );
	$stored = update_meta_cache( 'post', array( $en ) );
	devorba_assert_eq( $stored[ $en ]['_wp_page_template'] ?? null, array( 'default' ), 'the translation gets the stored template, not the displayed one' );
	$saved = wp_update_post( array( 'ID' => $en, 'post_title' => 'Shop', 'post_status' => 'publish' ), true );
	devorba_assert( ! is_wp_error( $saved ), 'the translation can be saved (no invalid page template)' );

	// Template sync: a change of the original's template reaches the translation as stored.
	update_post_meta( $ro, '_wp_page_template', 'page-no-title' );
	\DeVorba\Core\Sync::on_save( $ro );
	$stored = update_meta_cache( 'post', array( $en ) );
	devorba_assert_eq( $stored[ $en ]['_wp_page_template'] ?? null, array( 'page-no-title' ), 'the synced template is the stored one' );
}

function test_woo_ajax_endpoint_carries_language() {
	devorba_test_langs();
	devorba_test_request( '/en/shop/' );
	// WooCommerce builds the endpoint from home_url( '/', 'relative' ) (WP-CLI makes it absolute).
	devorba_assert_eq( Pages::ajax_endpoint( '/?wc-ajax=checkout' ), '/en/?wc-ajax=checkout', 'the wc-ajax endpoint of an en page carries /en/' );
	devorba_assert_eq( Pages::ajax_endpoint( '/?wc-ajax=%%endpoint%%' ), '/en/?wc-ajax=%%endpoint%%', 'the endpoint template of the scripts too' );
	devorba_assert_eq( wp_make_link_relative( \WC_AJAX::get_endpoint( 'checkout' ) ), '/en/?wc-ajax=checkout', 'WC_AJAX::get_endpoint() gives it' );
	devorba_assert_eq( Pages::ajax_endpoint( '//cdn.example.test/?wc-ajax=x' ), '//cdn.example.test/?wc-ajax=x', 'other hosts are left alone' );
	devorba_test_request( '/magazin/' );
	devorba_assert_eq( Pages::ajax_endpoint( '/?wc-ajax=checkout' ), '/?wc-ajax=checkout', 'the default language has no prefix' );
	devorba_test_langs( array( 'ro' ) );
	devorba_test_request( '/magazin/' );
	devorba_assert_eq( Pages::ajax_endpoint( '/?wc-ajax=checkout' ), '/?wc-ajax=checkout', 'one language: unchanged' );
}

function test_woo_pages_map_kept_on_version_write() {
	devorba_test_langs();
	$map = array( 'marker' => true );
	update_option( Pages::OPTION, $map );
	// A plugin update writes devorba_version: the stored map is checked lazily (its key), not dropped.
	update_option( 'devorba_version', 'test-' . wp_generate_password( 6, false ) );
	delete_option( 'devorba_version' );
	add_option( 'devorba_version', 'test-' . wp_generate_password( 6, false ) );
	wp_cache_delete( Pages::OPTION, 'options' );
	devorba_assert_eq( get_option( Pages::OPTION ), $map, 'writing devorba_version leaves the stored map alone' );
}

function test_woo_default_shop_rename_queues_woocommerce_flush() {
	$pages = devorba_test_woo_pages();
	devorba_test_woo_shop_archive();
	try {
		update_option( 'woocommerce_queue_flush_rewrite_rules', 'no' );
		wp_update_post( array( 'ID' => $pages['shop']['en'], 'post_name' => 'store' ) );
		devorba_assert_eq( get_option( 'woocommerce_queue_flush_rewrite_rules' ), 'no', 'a translated Shop path changed: the archive of the request is still right, nothing queued' );
		// Another page becomes the Shop page (no Shop page save: recent WooCommerce queues one only
		// on that). The archive was registered with the old path this request: WooCommerce (8.9
		// included) must rebuild the rules on its next request.
		$other = devorba_test_post( array( 'post_type' => 'page', 'post_name' => 'produse', 'post_title' => 'Produse' ), 'ro' );
		update_option( 'woocommerce_shop_page_id', $other );
		devorba_assert_eq( get_option( 'woocommerce_queue_flush_rewrite_rules' ), 'yes', 'the default Shop path changed: WooCommerce flush queued' );
	} finally {
		update_option( 'woocommerce_queue_flush_rewrite_rules', 'no' );
		update_option( 'woocommerce_shop_page_id', 0 );
		wp_cache_flush();
		devorba_test_woo_shop_archive();
	}
}

/**
 * The redirect Pages::redirect_old_shop() asks for on the current request: [ url, status ] or null.
 */
function devorba_test_woo_old_shop_redirect( string $url ): ?array {
	devorba_test_go( $url );
	$caught  = null;
	$capture = static function ( $location, $status ) use ( &$caught ) {
		$caught = array( $location, (int) $status );
		return false; // No header, no exit.
	};
	// Alone on wp_redirect (other tests may have left a trap that throws there).
	global $wp_filter;
	$saved = $wp_filter['wp_redirect'] ?? null;
	unset( $wp_filter['wp_redirect'] );
	add_filter( 'wp_redirect', $capture, 10, 2 );
	try {
		Pages::redirect_old_shop();
	} finally {
		unset( $wp_filter['wp_redirect'] );
		if ( null !== $saved ) {
			$wp_filter['wp_redirect'] = $saved;
		}
	}
	return $caught;
}

function test_woo_old_translated_shop_url_redirects() {
	devorba_test_woo_pages();
	devorba_test_woo_shop_archive();
	try {
		$ro = devorba_woo_simple( 'Cana', 'ro' );
		devorba_woo_trio( $ro );
		devorba_assert( false !== has_action( 'template_redirect', array( Pages::class, 'redirect_old_shop' ) ), 'hooked on template_redirect' );

		devorba_assert_eq( devorba_test_woo_old_shop_redirect( home_url_raw( '/en/magazin/' ) ), array( home_url_raw( '/en/shop/' ), 301 ), '/en/magazin/ (the 0.6 en shop URL) moves to /en/shop/ for good' );
		devorba_assert_eq( devorba_test_woo_old_shop_redirect( home_url_raw( '/en/magazin/page/2/' ) ), array( home_url_raw( '/en/shop/page/2/' ), 301 ), 'with its paging' );
		devorba_assert_eq( devorba_test_woo_old_shop_redirect( home_url_raw( '/en/magazin/?orderby=price' ) ), array( home_url_raw( '/en/shop/?orderby=price' ), 301 ), 'with its query' );
		devorba_assert_eq( devorba_test_woo_old_shop_redirect( home_url_raw( '/magazin/' ) ), null, 'never on the default language' );
		devorba_assert_eq( devorba_test_woo_old_shop_redirect( home_url_raw( '/ru/magazin/' ) ), null, 'ru has no shop translation: its shop is /ru/magazin/' );
		devorba_assert_eq( devorba_test_woo_old_shop_redirect( home_url_raw( '/en/shop/' ) ), null, 'the en shop itself' );
		devorba_assert_eq( devorba_test_woo_old_shop_redirect( home_url_raw( '/en/magazin-vechi/' ) ), null, 'another missing page stays a 404' );
		// The archive link names the requested path itself (rules not rebuilt yet): no loop.
		$same = static function () {
			return home_url_raw( '/en/magazin/' );
		};
		add_filter( 'post_type_archive_link', $same, 99 );
		try {
			devorba_assert_eq( devorba_test_woo_old_shop_redirect( home_url_raw( '/en/magazin/' ) ), null, 'never a redirect to the same path' );
			devorba_assert_eq( devorba_test_woo_old_shop_redirect( home_url_raw( '/en/magazin/?orderby=price' ) ), null, 'nor with its query' );
		} finally {
			remove_filter( 'post_type_archive_link', $same, 99 );
		}
	} finally {
		update_option( 'woocommerce_shop_page_id', 0 );
		wp_cache_flush();
		devorba_test_woo_shop_archive();
	}
}
