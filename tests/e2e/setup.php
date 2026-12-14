<?php
/**
 * Content of the end-to-end sites (bin/e2e-site.sh), on a freshly installed WordPress:
 *   wp eval-file tests/e2e/setup.php
 *
 * Languages ro (default), en and ru; strings of the active theme's text domain:
 * - "Bun venit pe site": printed in the footer by tests/e2e/mu-plugin.php, untranslated;
 * - "Program de lucru" and "Contacte": translated in en only, so ru always misses the most;
 * - "Text simplu": untranslated, for the translation refused without unfiltered_html;
 * a published post with the custom field `e2e_field`, listed on the Fields settings section.
 */

use DeVorba\Core\Settings;
use DeVorba\Strings\Store;

function devorba_e2e_must( $result, string $what ) {
	if ( is_wp_error( $result ) || ! $result ) {
		fwrite( STDERR, 'e2e setup failed: ' . $what . ( is_wp_error( $result ) ? ' - ' . $result->get_error_message() : '' ) . "\n" );
		exit( 1 );
	}
	return $result;
}

$settings                     = Settings::get();
$settings['languages']        = array( 'ro', 'en', 'ru' );
$settings['default_language'] = 'ro';
Settings::update( $settings );
\DeVorba\Core\Context::reset();

$domain = (string) wp_get_theme()->get( 'TextDomain' );
devorba_e2e_must( '' !== $domain, 'theme text domain' );
devorba_e2e_must( Store::register( $domain, Store::gettext_name( 'Bun venit pe site' ), 'Bun venit pe site' ), 'theme string' );
devorba_e2e_must( Store::register( $domain, Store::gettext_name( 'Text simplu' ), 'Text simplu' ), 'plain string' );
foreach ( array( 'Program de lucru' => 'Opening hours', 'Contacte' => 'Contacts' ) as $original => $en ) {
	$id = devorba_e2e_must( Store::register( $domain, Store::gettext_name( $original ), $original ), 'string ' . $original );
	devorba_e2e_must( Store::set_translation( $id, 'en', $en ), 'en translation of ' . $original );
}

$post = devorba_e2e_must( wp_insert_post( array( 'post_title' => 'Articol', 'post_status' => 'publish' ), true ), 'post' );
\DeVorba\Core\Translations::set( 'post_post', $post, 'ro' );
update_post_meta( $post, 'e2e_field', 'valoare' );

// A page with the language switcher as a dropdown that opens on hover (switcher.spec.js).
$selector = devorba_e2e_must( wp_insert_post( array( 'post_type' => 'page', 'post_name' => 'selector', 'post_title' => 'Selector', 'post_status' => 'publish', 'post_content' => '<!-- wp:shortcode -->[devorba_switcher style="dropdown" open="hover"]<!-- /wp:shortcode --><!-- wp:paragraph --><p><a href="#after">După selector</a></p><!-- /wp:paragraph -->' ), true ), 'switcher page' );
\DeVorba\Core\Translations::set( 'post_page', $selector, 'ro' );

// WooCommerce (both sites when bin/e2e-site.sh installed it; 8.9 on wp65), woo.spec.js. Shipping off, one country (GB),
// cash on delivery titled per language (Strings), the WooCommerce pages in ro, en and ru:
// - Shop: /magazin/, /en/shop/, /ru/katalog/ (2 products per page);
// - Cart: /cos/ (Cart block), /en/cart/ (classic shortcode), /ru/korzina/ (Cart block);
// - Checkout: /finalizare/ (block), /en/checkout/ (classic shortcode), /ru/oformlenie/ (block);
//   the cart and checkout pages also show the language switcher;
// products in ro with en and ru translations: Cana/Mug/Кружка (10), Tricou/T-shirt/Футболка
// (variable, pa_marime Mic/Small/Маленький 20 and Mare/Large/Большой 25, stock 5 each), Pix/Pen/
// Ручка (5), Caiet/Notebook/Тетрадь (15); "Doar în română" (30) has no translation. Cana and
// Tricou are in the category Cadouri/Gifts/Подарки. Coupon CADOU10: 10% on Cana and on Cadouri.
if ( class_exists( 'WooCommerce' ) ) {
	require_once dirname( __DIR__ ) . '/wp/lib-woo.php';

	foreach (
		array(
			'woocommerce_default_country'            => 'GB',
			'woocommerce_allowed_countries'          => 'specific',
			'woocommerce_specific_allowed_countries' => array( 'GB' ),
			'woocommerce_ship_to_countries'          => 'disabled',
			'woocommerce_currency'                   => 'GBP',
			'woocommerce_checkout_phone_field'       => 'optional',
			'woocommerce_catalog_columns'            => 2,
			'woocommerce_catalog_rows'               => 1,
			'woocommerce_enable_coupons'             => 'yes',
			'woocommerce_cod_settings'               => array(
				'enabled'            => 'yes',
				'title'              => 'Plata ramburs',
				'description'        => 'Plătești la livrare.',
				'instructions'       => 'Plătești la livrare.',
				'enable_for_methods' => array(),
				'enable_for_virtual' => 'yes',
			),
		) as $option => $value
	) {
		update_option( $option, $value );
	}
	// The payment method texts, translated in the Strings screen.
	foreach (
		array(
			'title'        => array( 'Plata ramburs', 'Cash on delivery', 'Оплата при доставке' ),
			'description'  => array( 'Plătești la livrare.', 'Pay on delivery.', 'Оплата при получении.' ),
			'instructions' => array( 'Plătești la livrare.', 'Pay on delivery.', 'Оплата при получении.' ),
		) as $key => $texts
	) {
		$name = '[woocommerce_cod_settings]' . $key;
		$row  = Store::find( 'admin_texts_woocommerce_cod_settings', $name );
		$id   = $row ? (int) $row['id'] : devorba_e2e_must( Store::register( 'admin_texts_woocommerce_cod_settings', $name, $texts[0] ), 'cod ' . $key . ' string' );
		devorba_e2e_must( Store::set_translation( (int) $id, 'en', $texts[1] ), 'en cod ' . $key );
		devorba_e2e_must( Store::set_translation( (int) $id, 'ru', $texts[2] ), 'ru cod ' . $key );
	}

	$switcher = '<!-- wp:shortcode -->[devorba_switcher]<!-- /wp:shortcode -->';
	$classic  = array(
		'cart'     => '<!-- wp:shortcode -->[woocommerce_cart]<!-- /wp:shortcode -->',
		'checkout' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
	);
	$pages    = array(
		'shop'     => array( 'ro' => array( 'magazin', 'Magazin' ), 'en' => array( 'shop', 'Shop' ), 'ru' => array( 'katalog', 'Каталог' ) ),
		'cart'     => array( 'ro' => array( 'cos', 'Coș' ), 'en' => array( 'cart', 'Cart' ), 'ru' => array( 'korzina', 'Корзина' ) ),
		'checkout' => array( 'ro' => array( 'finalizare', 'Finalizare comandă' ), 'en' => array( 'checkout', 'Checkout' ), 'ru' => array( 'oformlenie', 'Оформление заказа' ) ),
	);
	foreach ( $pages as $page => $names ) {
		$ro_page = (int) get_option( 'woocommerce_' . $page . '_page_id' );
		devorba_e2e_must( $ro_page > 0, 'WooCommerce ' . $page . ' page' );
		if ( 'shop' !== $page ) {
			devorba_e2e_must( has_block( 'woocommerce/' . $page, $ro_page ), 'WooCommerce ' . $page . ' page with its block' );
		}
		\DeVorba\Core\Translations::set( 'post_page', $ro_page, 'ro' );
		$content = get_post_field( 'post_content', $ro_page );
		if ( 'shop' !== $page ) {
			$content = $switcher . $content;
		}
		wp_update_post( array( 'ID' => $ro_page, 'post_name' => $names['ro'][0], 'post_title' => $names['ro'][1], 'post_content' => wp_slash( $content ) ) );
		foreach ( array( 'en', 'ru' ) as $lang ) {
			$id = devorba_e2e_must( devorba_duplicate_post( $ro_page, $lang ), $lang . ' ' . $page . ' page' );
			$update = array( 'ID' => (int) $id, 'post_name' => $names[ $lang ][0], 'post_title' => $names[ $lang ][1], 'post_status' => 'publish' );
			if ( 'en' === $lang && isset( $classic[ $page ] ) ) {
				$update['post_content'] = wp_slash( $switcher . $classic[ $page ] );
			}
			devorba_e2e_must( wp_update_post( $update, true ), $lang . ' ' . $page . ' page published' );
		}
	}

	// Category and attribute terms, translated before the products (duplication maps them).
	$category = devorba_e2e_must( wp_insert_term( 'Cadouri', 'product_cat', array( 'slug' => 'cadouri' ) ), 'category' );
	$category = (int) $category['term_id'];
	\DeVorba\Core\Translations::set( 'tax_product_cat', (int) get_term( $category, 'product_cat' )->term_taxonomy_id, 'ro' );
	foreach ( array( 'en' => array( 'Gifts', 'gifts' ), 'ru' => array( 'Подарки', 'podarki' ) ) as $lang => $name ) {
		$term = devorba_e2e_must( devorba_duplicate_term( $category, 'product_cat', $lang ), $lang . ' category' );
		devorba_e2e_must( wp_update_term( (int) $term, 'product_cat', array( 'name' => $name[0], 'slug' => $name[1] ) ), $lang . ' category renamed' );
	}
	$sizes = array(
		'ro' => array( 'Mic', 'Mare' ),
		'en' => array( 'Small', 'Large' ),
		'ru' => array( 'Маленький', 'Большой' ),
	);
	$terms = array();
	foreach ( $sizes as $lang => $names ) {
		$terms[ $lang ] = array_values( devorba_woo_attribute_terms( 'pa_marime', $names, $lang ) );
	}
	foreach ( array( 'en', 'ru' ) as $lang ) {
		foreach ( $terms['ro'] as $i => $ro_term ) {
			$row = \DeVorba\Core\Translations::row( 'tax_pa_marime', (int) $ro_term->term_taxonomy_id );
			devorba_e2e_must( $row, 'pa_marime term language' );
			\DeVorba\Core\Translations::set( 'tax_pa_marime', (int) $terms[ $lang ][ $i ]->term_taxonomy_id, $lang, (int) $row['group_id'], 'ro' );
		}
	}

	$products = array(
		'cana'   => array( 'ro' => 'Cana', 'en' => array( 'Mug', 'mug' ), 'ru' => array( 'Кружка', 'kruzhka' ) ),
		'tricou' => array( 'ro' => 'Tricou', 'en' => array( 'T-shirt', 't-shirt' ), 'ru' => array( 'Футболка', 'futbolka' ) ),
		'pix'    => array( 'ro' => 'Pix', 'en' => array( 'Pen', 'pen' ), 'ru' => array( 'Ручка', 'ruchka' ) ),
		'caiet'  => array( 'ro' => 'Caiet', 'en' => array( 'Notebook', 'notebook' ), 'ru' => array( 'Тетрадь', 'tetrad' ) ),
	);
	$ids = array(
		'cana'   => devorba_woo_simple( 'Cana', 'ro', array( 'slug' => 'cana', 'regular_price' => '10', 'category_ids' => array( $category ) ) ),
		'tricou' => devorba_woo_variable(
			'Tricou',
			'ro',
			array(
				array( 'attributes' => array( 'pa_marime' => 'Mic' ), 'sku' => 'TRICOU-M', 'regular_price' => '20', 'manage_stock' => true, 'stock_quantity' => 5 ),
				array( 'attributes' => array( 'pa_marime' => 'Mare' ), 'sku' => 'TRICOU-L', 'regular_price' => '25', 'manage_stock' => true, 'stock_quantity' => 5 ),
			)
		),
		'pix'    => devorba_woo_simple( 'Pix', 'ro', array( 'slug' => 'pix', 'regular_price' => '5' ) ),
		'caiet'  => devorba_woo_simple( 'Caiet', 'ro', array( 'slug' => 'caiet', 'regular_price' => '15' ) ),
	);
	wp_set_object_terms( $ids['tricou'], array( $category ), 'product_cat' );
	wp_update_post( array( 'ID' => $ids['tricou'], 'post_name' => 'tricou' ) );
	foreach ( $products as $key => $names ) {
		foreach ( array( 'en', 'ru' ) as $lang ) {
			$id = devorba_e2e_must( devorba_duplicate_post( $ids[ $key ], $lang ), $lang . ' ' . $key );
			devorba_e2e_must( wp_update_post( array( 'ID' => (int) $id, 'post_name' => $names[ $lang ][1], 'post_title' => $names[ $lang ][0], 'post_status' => 'publish' ), true ), $lang . ' ' . $key . ' published' );
		}
	}
	devorba_woo_simple( 'Doar în română', 'ro', array( 'slug' => 'doar-in-romana', 'regular_price' => '30' ) );

	$coupon = new \WC_Coupon();
	$coupon->set_props( array( 'code' => 'cadou10', 'discount_type' => 'percent', 'amount' => '10', 'product_ids' => array( $ids['cana'] ), 'product_categories' => array( $category ) ) );
	devorba_e2e_must( $coupon->save(), 'coupon' );
}

flush_rewrite_rules();
echo "e2e content ready\n";
