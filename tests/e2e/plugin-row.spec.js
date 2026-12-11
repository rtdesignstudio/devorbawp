/**
 * Plugins screen: the DeVorbaWP row has "Settings" first, "Check for updates" and "View details", which opens
 * WordPress's plugin information window with the sections built from the plugin's own files
 * (no request leaves the site).
 */
const { test, expect } = require( './fixtures' );

test( 'the plugin row links to Settings and opens the details window', async ( {
	page,
	loginAs,
	baseURL,
} ) => {
	// Requests the browser sends off the site (the admin bar avatar from Gravatar aside).
	const outside = [];
	page.on( 'request', ( request ) => {
		const url = request.url();
		if (
			! url.startsWith( baseURL ) &&
			! /^(data|blob|about):/.test( url ) &&
			! /^https?:\/\/([a-z0-9]+\.)?gravatar\.com\//.test( url )
		) {
			outside.push( url );
		}
	} );
	await loginAs( page, 'admin' );
	await page.goto( '/wp-admin/plugins.php' );
	const row = page
		.locator( 'tr[data-plugin="devorbawp/devorbawp.php"]' )
		.first();

	const first = row.locator( '.row-actions a' ).first();
	await expect( first ).toHaveText( 'Settings' );
	await expect( first ).toHaveAttribute(
		'href',
		/admin\.php\?page=devorba-settings$/
	);

	const details = row.getByRole( 'link', {
		name: 'More information about DeVorbaWP',
	} );
	await expect( details ).toHaveText( 'View details' );
	await details.click();

	const frame = page.frameLocator( '#TB_iframeContent' );
	await expect( frame.locator( '#plugin-information-title' ) ).toContainText(
		'DeVorbaWP'
	);
	await expect( frame.locator( '#section-description' ) ).toContainText(
		'DeVorbaWP makes a WordPress site multilingual.'
	);
	const tabs = frame.locator( '#plugin-information-tabs a' );
	await expect( tabs ).toHaveText( [
		'Description',
		'Installation',
		'FAQ',
		'Changelog',
	] );

	await tabs.filter( { hasText: 'FAQ' } ).click();
	await expect( frame.locator( '#section-faq' ) ).toContainText(
		'Does it translate WooCommerce?'
	);
	await tabs.filter( { hasText: 'Changelog' } ).click();
	await expect( frame.locator( '#section-changelog h4' ).first() ).toHaveText(
		/^\d+\.\d+\.\d+ – \d{4}-\d{2}-\d{2}$/
	);

	await frame.locator( '#plugin-information-content' ).waitFor();
	expect( outside ).toEqual( [] );
} );

test( 'clicking Settings opens the DeVorbaWP Settings screen', async ( {
	page,
	loginAs,
} ) => {
	await loginAs( page, 'admin' );
	await page.goto( '/wp-admin/plugins.php' );
	await page
		.locator( 'tr[data-plugin="devorbawp/devorbawp.php"] .row-actions a' )
		.first()
		.click();
	await expect( page ).toHaveURL( /page=devorba-settings/ );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Settings' } )
	).toBeVisible();
} );

test( 'Check for updates reports back on the Plugins screen', async ( {
	page,
	loginAs,
} ) => {
	await loginAs( page, 'admin' );
	await page.goto( '/wp-admin/plugins.php' );
	const links = page.locator(
		'tr[data-plugin="devorbawp/devorbawp.php"] .row-actions a'
	);
	await expect( links.nth( 1 ) ).toHaveText( 'Check for updates' );
	await links.nth( 1 ).click();
	await expect( page ).toHaveURL(
		/\/wp-admin\/plugins\.php\?devorba_update=/
	);
	// Offline: a copy without update keys says so and asks nothing; with the keys, the update
	// server cannot be reached (tests/e2e/mu-plugin.php).
	await expect(
		page.locator( '.notice', {
			hasText: 'DeVorbaWP could not check for updates:',
		} )
	).toContainText( /no update keys|could not be reached/ );
} );
