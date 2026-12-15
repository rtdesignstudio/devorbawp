/**
 * The WooCommerce switch (0.8.0), on both sites (skipped where bin/e2e-site.sh found no WooCommerce):
 * - off, an administrator sees the offer to turn shop translation on, and "Not now" hides it;
 * - on from Settings → Integrations, /en/shop/ is the product archive in English;
 * - off again ("Turn off" in the titled confirmation saves right away), /en/shop/ is a plain page,
 *   with no product of the shop;
 * - each change says so once after the reload; the offer's "Turn on" too, without a URL flag.
 * The switch is always turned on again at the end (woo.spec.js and bin/woo-perf.sh need it on).
 * Settings → Integrations saving without a leave dialog is covered by settings.spec.js.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { execFileSync } = require( 'child_process' );
const { test, expect } = require( './fixtures' );

const OFFER = 'DeVorbaWP found WooCommerce. Turn on shop translation?';
const SWITCH = 'Translate the WooCommerce shop';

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
 * Run WP-CLI on the site of the project, on its own PHP (7.4 for wp65).
 *
 * @param {Object}   testInfo Playwright test info.
 * @param {string[]} args     WP-CLI arguments.
 * @return {string} Output.
 */
function wp( testInfo, args ) {
	const { php, wpPath } = testInfo.project.metadata;
	const bin = execFileSync( 'which', [ 'wp' ], { encoding: 'utf8' } ).trim();
	return execFileSync( php, [ bin, `--path=${ wpPath }`, ...args ], {
		encoding: 'utf8',
	} );
}

const ON_DONE =
	'Shop translation is on. DeVorbaWP prepares the shop in the background.';
const OFF_DONE =
	'Shop translation is off. Products of every language now show together in the shop.';

/**
 * Flip the switch on Settings → Integrations: on with "Save changes", off with the confirmation's
 * "Turn off", which saves right away. Either way the page reloads on the same section, with a
 * one-time message that says what changed.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {boolean}                         on   New value.
 */
async function saveSwitch( page, on ) {
	await page.goto(
		'/wp-admin/admin.php?page=devorba-settings&section=integrations'
	);
	const toggle = page.getByRole( 'checkbox', { name: SWITCH } );
	await expect( toggle ).toBeChecked( { checked: ! on } );
	const loaded = page.waitForEvent( 'load' );
	if ( on ) {
		await toggle.check();
		await expect( toggle ).toBeChecked();
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
	} else {
		await toggle.click();
		// The e2e shop has translated items: turning off asks first, and "Turn off" saves.
		const confirm = page.getByRole( 'dialog', {
			name: 'Turn off shop translation?',
		} );
		await expect( confirm ).toBeVisible();
		await confirm.getByRole( 'button', { name: 'Turn off' } ).click();
	}
	await loaded;
	await expect( page.getByRole( 'checkbox', { name: SWITCH } ) ).toBeChecked(
		{ checked: on }
	);
	await expect(
		page.locator( '.notice-success', { hasText: on ? ON_DONE : OFF_DONE } )
	).toBeVisible();
	// Once: a reload does not show it again.
	await page.reload();
	await expect( page.getByRole( 'checkbox', { name: SWITCH } ) ).toBeChecked(
		{ checked: on }
	);
	await expect( page.getByText( on ? ON_DONE : OFF_DONE ) ).toHaveCount( 0 );
}

test( 'the WooCommerce switch: offer, Not now, on and off from Settings', async ( {
	page,
	loginAs,
}, testInfo ) => {
	// Off, as on a site that never turned it on: turning it off dismisses the offer, so the
	// dismissal is removed too.
	wp( testInfo, [ 'devorba', 'integration', 'woocommerce', 'off', '--yes' ] );
	wp( testInfo, [ 'option', 'delete', 'devorba_woo_offer_dismissed' ] );
	try {
		await loginAs( page, 'admin' );

		// The offer, and "Not now" hides it for good.
		await page.goto( '/wp-admin/index.php' );
		const offer = page.locator( '.notice', { hasText: OFFER } );
		await expect( offer ).toBeVisible();
		await offer.getByRole( 'link', { name: 'Not now' } ).click();
		await expect( page ).toHaveURL( /\/wp-admin\/(index\.php)?$/ );
		await expect( page.getByText( OFFER ) ).toHaveCount( 0 );
		await page.reload();
		await expect( page.getByText( OFFER ) ).toHaveCount( 0 );

		// On: /en/shop/ is the product archive in English.
		await saveSwitch( page, true );
		await page.goto( '/en/shop/' );
		await expect(
			page.getByRole( 'link', { name: 'Mug', exact: true } ).first()
		).toHaveAttribute( 'href', /\/en\/product\/mug\/$/ );

		// Off (confirmed): /en/shop/ is no longer the translated shop.
		await saveSwitch( page, false );
		await page.goto( '/en/shop/' );
		await expect(
			page.getByRole( 'heading', { level: 1, name: 'Shop' } )
		).toBeVisible();
		await expect( page.locator( 'a[href*="/en/product/"]' ) ).toHaveCount(
			0
		);
		await expect(
			page.getByRole( 'link', { name: 'Mug', exact: true } )
		).toHaveCount( 0 );
	} finally {
		wp( testInfo, [ 'devorba', 'integration', 'woocommerce', 'on' ] );
	}
	// On again: the shop is back in English.
	await page.goto( '/en/shop/' );
	await expect(
		page.getByRole( 'link', { name: 'Mug', exact: true } ).first()
	).toBeVisible();
} );

test( 'the offer\'s "Turn on" says so once, with no flag in the URL', async ( {
	page,
	loginAs,
}, testInfo ) => {
	wp( testInfo, [ 'devorba', 'integration', 'woocommerce', 'off', '--yes' ] );
	wp( testInfo, [ 'option', 'delete', 'devorba_woo_offer_dismissed' ] );
	try {
		await loginAs( page, 'admin' );
		await page.goto( '/wp-admin/index.php' );
		const offer = page.locator( '.notice', { hasText: OFFER } );
		await offer.getByRole( 'link', { name: 'Turn on' } ).click();
		await expect( page ).toHaveURL( /\/wp-admin\/(index\.php)?$/ );
		expect( page.url() ).not.toContain( 'devorba_woo' );
		await expect(
			page.locator( '.notice-success', { hasText: ON_DONE } )
		).toBeVisible();
		await expect( page.getByText( OFFER ) ).toHaveCount( 0 );
		await page.reload();
		await expect( page.getByText( ON_DONE ) ).toHaveCount( 0 );
	} finally {
		wp( testInfo, [ 'devorba', 'integration', 'woocommerce', 'on' ] );
	}
} );
