/**
 * WooCommerce on the front end, on both sites: latest (the WooCommerce of the dev install) and wp65
 * (WooCommerce 8.9 on WordPress 6.5 and PHP 7.4, the minimum versions; skipped when bin/e2e-site.sh
 * found no WooCommerce 8.9 copy for it). Content from tests/e2e/setup.php:
 * - pages: Shop /magazin/, /en/shop/, /ru/katalog/; Cart /cos/ (block), /en/cart/ (classic),
 *   /ru/korzina/ (block); Checkout /finalizare/ (block), /en/checkout/ (classic), /ru/oformlenie/
 *   (block); the cart and checkout pages show the language switcher;
 * - products: Cana/Mug/Кружка (10), Tricou/T-shirt/Футболка (variable: Mare/Large/Большой 25,
 *   Mic/Small/Маленький 20, stock 5 each), Pix/Pen/Ручка (5), Caiet/Notebook/Тетрадь (15), and
 *   "Doar în română" (30, ro only); 2 products per Shop page;
 * - cash on delivery, titled Plata ramburs / Cash on delivery / Оплата при доставке; shipping off,
 *   GB only. Emails are written to wp-content/e2e-mail.log (tests/e2e/mu-plugin.php).
 * The tests share the site: stock is compared before and after each purchase.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { execFileSync } = require( 'child_process' );
const { test, expect } = require( './fixtures' );

test.beforeEach( ( {}, testInfo ) => {
	test.skip(
		! fs.existsSync(
			path.join(
				testInfo.project.metadata.wpPath,
				'wp-content/plugins/woocommerce/woocommerce.php'
			)
		),
		'No WooCommerce on this site (bin/e2e-site.sh: DEVORBA_WC_WP65_SOURCE)'
	);
} );

/**
 * Run PHP on the site of the project (WP-CLI eval) and return what it printed, parsed as JSON.
 *
 * @param {Object} testInfo Playwright test info.
 * @param {string} code     PHP code that echoes JSON.
 * @return {*} Decoded output.
 */
function wpJson( testInfo, code ) {
	// WP-CLI on the site's own PHP (7.4 for wp65), as bin/e2e-site.sh runs it.
	const { php, wpPath } = testInfo.project.metadata;
	const wp = execFileSync( 'which', [ 'wp' ], { encoding: 'utf8' } ).trim();
	const out = execFileSync( php, [ wp, `--path=${ wpPath }`, 'eval', code ], {
		encoding: 'utf8',
	} );
	return JSON.parse( out );
}

/**
 * Stock of the Large variation of the T-shirt in ro, en and ru.
 *
 * @param {Object} testInfo Playwright test info.
 * @return {Object} { ro, en, ru }.
 */
function largeStock( testInfo ) {
	return wpJson(
		testInfo,
		`$ro = get_page_by_path( 'tricou', OBJECT, 'product' );
		$out = array();
		foreach ( wc_get_product( $ro->ID )->get_children() as $id ) {
			if ( 'mare' === get_post_meta( $id, 'attribute_pa_marime', true ) ) {
				foreach ( array( 'ro', 'en', 'ru' ) as $lang ) {
					$var = \\DeVorba\\Integrations\\Woocommerce\\Variations::translated_variation( $id, $lang );
					$out[ $lang ] = $var ? wc_get_product( $var )->get_stock_quantity() : null;
				}
			}
		}
		echo wp_json_encode( $out );`
	);
}

/**
 * Language stored on an order.
 *
 * @param {Object} testInfo Playwright test info.
 * @param {number} orderId  Order id.
 * @return {string} Language code.
 */
function orderLanguage( testInfo, orderId ) {
	return wpJson(
		testInfo,
		`echo wp_json_encode( wc_get_order( ${ Number(
			orderId
		) } )->get_meta( '_devorba_language' ) );`
	);
}

/**
 * Emails captured since the site was set up, sent to $to.
 *
 * @param {Object} testInfo Playwright test info.
 * @param {string} to       Recipient.
 * @return {Object[]} { to, subject, message }.
 */
function mailsTo( testInfo, to ) {
	const file = path.join(
		testInfo.project.metadata.wpPath,
		'wp-content/e2e-mail.log'
	);
	if ( ! fs.existsSync( file ) ) {
		return [];
	}
	return fs
		.readFileSync( file, 'utf8' )
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => JSON.parse( line ) )
		.filter( ( mail ) => mail.to.includes( to ) );
}

/**
 * The next Store API request the page sends that changes the cart.
 *
 * @param {Object} page Playwright page.
 */
function nextCartUpdate( page ) {
	return page.waitForRequest(
		( request ) =>
			/\/wc\/store\/v1\/(batch|cart\/update-item)/.test(
				decodeURIComponent( request.url() )
			) && 'POST' === request.method()
	);
}

/**
 * Wait until the Store API has been quiet for a while: the Checkout block pushes the address
 * typed in a debounced batch request, and WooCommerce 8.9 ignores a Place Order click made while
 * that push is pending or running (with or without DeVorbaWP).
 *
 * @param {Object} page Playwright page.
 */
async function storeApiSettled( page ) {
	let pending = 0;
	let last = Date.now();
	const isStore = ( request ) =>
		/\/wc\/store\//.test( decodeURIComponent( request.url() ) );
	const start = ( request ) => {
		if ( isStore( request ) ) {
			pending++;
			last = Date.now();
		}
	};
	const end = ( request ) => {
		if ( isStore( request ) ) {
			pending = Math.max( 0, pending - 1 );
			last = Date.now();
		}
	};
	page.on( 'request', start );
	page.on( 'requestfinished', end );
	page.on( 'requestfailed', end );
	try {
		await expect
			.poll( () => 0 === pending && Date.now() - last > 2000, {
				timeout: 15000,
				intervals: [ 250 ],
			} )
			.toBe( true );
	} finally {
		page.off( 'request', start );
		page.off( 'requestfinished', end );
		page.off( 'requestfailed', end );
	}
}

/**
 * Add the Large T-shirt to the cart from its product page ($size is the option's label).
 *
 * @param {Object} page     Playwright page.
 * @param {string} url      Product page.
 * @param {string} size     Label of the Large option in the page language.
 * @param {number} quantity Quantity.
 */
async function addLargeShirt( page, url, size, quantity = 1 ) {
	await page.goto( url );
	await page.locator( 'select[name="attribute_pa_marime"]' ).selectOption( {
		label: size,
	} );
	// WooCommerce's variation script enables the button once it found the variation.
	const button = page.locator( '.single_add_to_cart_button' );
	await expect( button ).not.toHaveClass( /disabled/ );
	await page.locator( 'input.qty' ).fill( String( quantity ) );
	await button.click();
	await expect( page.locator( '.wc-block-components-notice-banner.is-success, .woocommerce-message' ).first() ).toBeVisible();
}

/**
 * Add a simple product to the cart from its product page.
 *
 * @param {Object} page Playwright page.
 * @param {string} url  Product page.
 */
async function addSimple( page, url ) {
	await page.goto( url );
	await page.locator( 'button[name="add-to-cart"]' ).click();
	await expect( page.locator( '.wc-block-components-notice-banner.is-success, .woocommerce-message' ).first() ).toBeVisible();
}

/**
 * Digits of a price text ("£45.00" -> "4500").
 *
 * @param {string} text Price.
 */
function digits( text ) {
	return text.replace( /\D/g, '' );
}

test( 'classic purchase on /en/: thank-you page and email in English, stock down in every language', async ( {
	page,
}, testInfo ) => {
	const before = largeStock( testInfo );
	expect( new Set( Object.values( before ) ).size ).toBe( 1 );

	await addLargeShirt( page, '/en/product/t-shirt/', 'Large' );
	await page.goto( '/en/cart/' );
	const cartForm = page.locator( '.woocommerce-cart-form' );
	await expect( cartForm ).toContainText( 'T-shirt' );
	await expect( cartForm ).toContainText( 'Large' );
	await page.locator( '.checkout-button' ).click();
	await expect( page ).toHaveURL( /\/en\/checkout\/$/ );

	await page.locator( '#billing_first_name' ).fill( 'Ann' );
	await page.locator( '#billing_last_name' ).fill( 'Smith' );
	await page.locator( '#billing_address_1' ).fill( '1 High Street' );
	await page.locator( '#billing_city' ).fill( 'London' );
	await page.locator( '#billing_postcode' ).fill( 'SW1A 1AA' );
	await page.locator( '#billing_email' ).fill( 'ann@example.test' );
	await expect( page.locator( '#payment' ) ).toContainText(
		'Cash on delivery'
	);
	await page.locator( '#place_order' ).click();

	await expect( page ).toHaveURL(
		/\/en\/checkout\/order-received\/\d+\//,
		{ timeout: 20000 }
	);
	await expect(
		page.getByText( 'Thank you. Your order has been received.' )
	).toBeVisible();
	await expect( page.locator( 'main' ) ).toContainText( 'T-shirt' );
	// The payment instructions, translated in the Strings screen.
	await expect( page.locator( 'main' ) ).toContainText( 'Pay on delivery.' );
	const orderId = /order-received\/(\d+)\//.exec( page.url() )[ 1 ];
	expect( orderLanguage( testInfo, orderId ) ).toBe( 'en' );

	const mails = mailsTo( testInfo, 'ann@example.test' );
	expect( mails ).toHaveLength( 1 );
	expect( mails[ 0 ].subject ).toMatch( /order has been received/ );
	expect( mails[ 0 ].message ).toContain( 'T-shirt' );
	expect( mails[ 0 ].message ).toContain( 'Cash on delivery' );
	expect( mails[ 0 ].message ).not.toContain( 'Tricou' );

	const after = largeStock( testInfo );
	expect( after ).toEqual( {
		ro: before.ro - 1,
		en: before.en - 1,
		ru: before.ru - 1,
	} );
} );

test( 'block purchase on /ru/: Store API in Russian, checkout POST in ru, order language ru', async ( {
	page,
}, testInfo ) => {
	const before = largeStock( testInfo );

	await addLargeShirt( page, '/ru/product/futbolka/', 'Большой' );
	await page.goto( '/ru/korzina/' );
	const row = page.locator( '.wc-block-cart-items__row' ).first();
	await expect( row ).toContainText( 'Футболка' );
	await expect( row ).toContainText( 'Большой' );
	await page.locator( '.wc-block-cart__submit-button' ).click();
	await expect( page ).toHaveURL( /\/ru\/oformlenie\/$/ );

	await page.locator( '#email' ).fill( 'ivan@example.test' );
	await page.locator( '#billing-first_name' ).fill( 'Ivan' );
	await page.locator( '#billing-last_name' ).fill( 'Petrov' );
	await page.locator( '#billing-address_1' ).fill( '2 High Street' );
	await page.locator( '#billing-city' ).fill( 'London' );
	await page.locator( '#billing-postcode' ).fill( 'SW1A 2AA' );
	// The payment method title from the page's settings, in the page language.
	await expect(
		page.locator( '.wp-block-woocommerce-checkout-payment-block' )
	).toContainText( 'Оплата при доставке' );
	await expect(
		page.locator( '.wc-block-components-order-summary' )
	).toContainText( 'Футболка' );
	await storeApiSettled( page );

	const checkout = page.waitForRequest(
		( request ) =>
			/\/wc\/store\/v1\/checkout/.test(
				decodeURIComponent( request.url() )
			) && 'POST' === request.method()
	);
	await page
		.locator( '.wc-block-components-checkout-place-order-button' )
		.click();
	expect( ( await checkout ).headers()[ 'x-devorba-lang' ] ).toBe( 'ru' );

	await expect( page ).toHaveURL(
		/\/ru\/oformlenie\/order-received\/\d+\//,
		{ timeout: 20000 }
	);
	await expect(
		page.locator( '.wc-block-order-confirmation-summary, .woocommerce-order' ).first()
	).toBeVisible();
	await expect( page.getByText( 'Футболка' ).first() ).toBeVisible();
	const orderId = /order-received\/(\d+)\//.exec( page.url() )[ 1 ];
	expect( orderLanguage( testInfo, orderId ) ).toBe( 'ru' );

	const mails = mailsTo( testInfo, 'ivan@example.test' );
	expect( mails ).toHaveLength( 1 );
	expect( mails[ 0 ].message ).toContain( 'Футболка' );
	expect( mails[ 0 ].message ).toContain( 'Оплата при доставке' );
	// WooCommerce's own texts in Russian need the Russian translations of WordPress and of
	// WooCommerce installed (WordPress switches only to installed locales); the e2e site lacks
	// WordPress's (pilot.spec.js offers to install it).
	const languages = path.join(
		testInfo.project.metadata.wpPath,
		'wp-content/languages'
	);
	if (
		fs.existsSync( path.join( languages, 'ru_RU.mo' ) ) &&
		fs.existsSync( path.join( languages, 'plugins/woocommerce-ru_RU.mo' ) )
	) {
		expect( mails[ 0 ].subject ).toMatch( /[А-Яа-я]/ );
	}

	expect( largeStock( testInfo ) ).toEqual( {
		ro: before.ro - 1,
		en: before.en - 1,
		ru: before.ru - 1,
	} );
} );

test( 'switcher with a full cart: the en cart shows in Russian, same quantities and total', async ( {
	page,
} ) => {
	await addSimple( page, '/en/product/mug/' );
	await addLargeShirt( page, '/en/product/t-shirt/', 'Large', 2 );
	await page.goto( '/en/cart/' );
	const form = page.locator( '.woocommerce-cart-form' );
	await expect( form ).toContainText( 'Mug' );
	await expect( form ).toContainText( 'T-shirt' );
	await expect( form ).toContainText( 'Large' );
	const total = digits(
		await page.locator( '.order-total .amount' ).innerText()
	);
	expect( total ).toBe( '6000' );

	// The switcher of the page content: a list, or a dropdown once settings.spec.js changed the
	// layout (the tests share the site).
	const switcher = page.locator( 'main .devorba-switcher' ).first();
	const summary = switcher.locator( 'summary' );
	if ( await summary.count() ) {
		await summary.click();
	}
	await switcher.locator( 'a[hreflang="ru"]' ).click();
	await expect( page ).toHaveURL( /\/ru\/korzina\/$/ );
	const rows = page.locator( '.wc-block-cart-items__row' );
	await expect( rows ).toHaveCount( 2 );
	await expect( rows.filter( { hasText: 'Кружка' } ) ).toHaveCount( 1 );
	const shirt = rows.filter( { hasText: 'Футболка' } );
	await expect( shirt ).toContainText( 'Большой' );
	await expect(
		shirt.locator( '.wc-block-components-quantity-selector__input' )
	).toHaveValue( '2' );
	await expect(
		rows
			.filter( { hasText: 'Кружка' } )
			.locator( '.wc-block-components-quantity-selector__input' )
	).toHaveValue( '1' );
	await expect( page.locator( 'body' ) ).not.toContainText( 'Mug' );
	const ruTotal = page.locator(
		'.wc-block-components-totals-footer-item .wc-block-components-totals-item__value'
	);
	await expect( ruTotal ).toBeVisible();
	expect( digits( await ruTotal.innerText() ) ).toBe( total );
} );

test( 'wc-ajax cart fragments come in the language of the page', async ( {
	page,
} ) => {
	await addSimple( page, '/en/product/mug/' );
	const fragments = () =>
		page.evaluate( async () => {
			// The URL WooCommerce's own scripts use (woocommerce.js on every shop page).
			const url = window.woocommerce_params.wc_ajax_url.replace(
				'%%endpoint%%',
				'get_refreshed_fragments'
			);
			const response = await fetch( url, { method: 'POST' } );
			const body = await response.json();
			return body.fragments[ 'div.widget_shopping_cart_content' ];
		} );
	const en = await fragments();
	expect( en ).toContain( 'Mug' );
	expect( en ).not.toContain( 'Кружка' );

	await page.goto( '/ru/product/kruzhka/' );
	const ru = await fragments();
	expect( ru ).toContain( 'Кружка' );
	expect( ru ).not.toContain( 'Mug' );
} );

test( 'the translated shop is the product archive of its language, paged and filtered by price', async ( {
	page,
} ) => {
	const titles = page.locator( '.wp-block-post-title a' );
	await page.goto( '/en/shop/' );
	await expect( titles ).toHaveText( [ 'Mug', 'Notebook' ] );
	for ( const href of await titles.evaluateAll( ( links ) =>
		links.map( ( link ) => link.getAttribute( 'href' ) )
	) ) {
		expect( href ).toMatch( /\/en\/product\// );
	}
	await page.locator( 'a.wp-block-query-pagination-next, a.next' ).first().click();
	await expect( page ).toHaveURL( /\/en\/shop\/page\/2\/$/ );
	await expect( titles ).toHaveText( [ 'Pen', 'T-shirt' ] );
	await expect( page.locator( 'body' ) ).not.toContainText( 'Doar în română' );

	await page.goto( '/en/shop/?min_price=12&max_price=30' );
	await expect( titles ).toHaveText( [ 'Notebook', 'T-shirt' ] );

	// The default language lists its own products, the ro-only one included.
	await page.goto( '/magazin/page/3/' );
	await expect( titles ).toHaveText( [ 'Tricou' ] );
	await page.goto( '/magazin/page/2/' );
	await expect( titles ).toHaveText( [ 'Doar în română', 'Pix' ] );
} );

test( 'blocks: the Store API requests of the Cart block carry the page language', async ( {
	page,
} ) => {
	await addSimple( page, '/ru/product/kruzhka/' );

	await page.goto( '/ru/korzina/' );
	const item = page.locator( '.wc-block-cart-items__row' ).first();
	await expect( item ).toBeVisible();
	const request = nextCartUpdate( page );
	await item
		.locator( '.wc-block-components-quantity-selector__button--plus' )
		.click();
	const sent = await request;
	expect( sent.headers()[ 'x-devorba-lang' ] ).toBe( 'ru' );
	const response = await sent.response();
	const body = await response.json();
	// update-item answers with the cart, batch with a list of responses.
	const cart = Array.isArray( body.responses )
		? body.responses[ body.responses.length - 1 ].body
		: body;
	expect( cart.items[ 0 ].name ).toBe( 'Кружка' );
	expect( cart.items[ 0 ].quantity ).toBe( 2 );

	await page.goto( '/cos/' );
	await expect(
		page.locator( '.wc-block-cart-items__row' ).first()
	).toBeVisible();
	const roRequest = nextCartUpdate( page );
	await page
		.locator( '.wc-block-cart-items__row' )
		.first()
		.locator( '.wc-block-components-quantity-selector__button--minus' )
		.click();
	expect( ( await roRequest ).headers()[ 'x-devorba-lang' ] ).toBe( 'ro' );
} );

test( 'blocks: the middleware is not loaded on pages without the Cart or Checkout block', async ( {
	page,
} ) => {
	await page.goto( '/ru/product/kruzhka/' );
	expect(
		await page.evaluate( () => typeof window.devorbaStoreApi )
	).toBe( 'undefined' );
	await page.goto( '/en/cart/' );
	expect(
		await page.evaluate( () => typeof window.devorbaStoreApi )
	).toBe( 'undefined' );
	await page.goto( '/ru/korzina/' );
	expect(
		await page.evaluate( () => window.devorbaStoreApi )
	).toEqual( { lang: 'ru', header: 'X-DeVorba-Lang' } );
} );

test( 'the product lookup table is rewritten on this WooCommerce version (public method or the < 10.8 fallback)', async ( {}, testInfo ) => {
	// Runs on the site's PHP (7.4 on wp65, where WooCommerce 8.9 has no public method).
	const result = wpJson(
		testInfo,
		`global $wpdb;
		$id    = get_page_by_path( 'pix', OBJECT, 'product' )->ID;
		$store = \\WC_Data_Store::load( 'product' );
		$price = get_post_meta( $id, '_price', true );
		$read  = function () use ( $wpdb, $id ) {
			return $wpdb->get_var( $wpdb->prepare( "SELECT max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $id ) );
		};
		update_post_meta( $id, '_price', '7' );
		\\DeVorba\\Integrations\\Woocommerce\\Products::refresh_lookup( $id );
		$changed = $read();
		update_post_meta( $id, '_price', $price );
		\\DeVorba\\Integrations\\Woocommerce\\Products::refresh_lookup( $id );
		echo wp_json_encode( array(
			'public'   => $store->has_callable( 'refresh_product_lookup_table' ),
			'changed'  => (float) $changed,
			'restored' => (float) $read(),
			'price'    => (float) $price,
		) );`
	);
	if ( 'wp65' === testInfo.project.metadata.site ) {
		// The minimum WooCommerce: the fallback is the code path that ran.
		expect( result.public ).toBe( false );
	}
	expect( result.changed ).toBe( 7 );
	expect( result.restored ).toBe( result.price );
} );

test( 'translated product editor: the locked type and Virtual / Downloadable look disabled and are still posted', async ( {
	page,
	loginAs,
	allowConsoleError,
}, testInfo ) => {
	// Chrome's notice about the unload handlers of the classic editor (WordPress core).
	allowConsoleError( /Permissions policy violation: unload is not allowed/ );
	const id = wpJson(
		testInfo,
		`$ro = get_page_by_path( 'cana', OBJECT, 'product' );
		echo wp_json_encode( \\DeVorba\\Core\\Translations::translation( 'post_product', $ro->ID, 'en' ) );`
	);
	await loginAs( page, 'admin' );
	await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
	for ( const selector of [
		'select[name="product-type"]',
		'input[name="_virtual"]',
		'input[name="_downloadable"]',
		'input[name="_regular_price"]',
	] ) {
		const field = page.locator( `#woocommerce-product-data ${ selector }` );
		await expect( field ).toHaveAttribute( 'aria-disabled', 'true' );
		// Not disabled: WooCommerce's save still gets the value.
		await expect( field ).not.toHaveAttribute( 'disabled', /.*/ );
		const style = await field.evaluate( ( el ) => {
			const css = window.getComputedStyle( el );
			return { cursor: css.cursor, color: css.color };
		} );
		expect( style.cursor ).toBe( 'not-allowed' );
		expect( style.color ).toBe( 'rgba(44, 51, 56, 0.5)' );
	}
	const label = page.locator( '#woocommerce-product-data label[for="_virtual"]' );
	expect(
		await label.evaluate( ( el ) => window.getComputedStyle( el ).color )
	).toBe( 'rgba(44, 51, 56, 0.5)' );
	// A click does not change the box.
	const virtual = page.locator( '#woocommerce-product-data input[name="_virtual"]' );
	const before = await virtual.isChecked();
	await virtual.click( { force: true } );
	expect( await virtual.isChecked() ).toBe( before );
} );
