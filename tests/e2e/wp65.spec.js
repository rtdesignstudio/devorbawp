/**
 * Review Focus 4: on WordPress 6.5 exactly (the minimum), the bundled @wordpress/dataviews works
 * with the wp-components WordPress ships. Runs only in the wp65 project (playwright.config.js);
 * the fixtures fail a test on any console error or warning and on any PHP notice.
 */
const { test, expect } = require( './fixtures' );

const SECTIONS = [
	[ 'languages', 'Languages' ],
	[ 'content', 'Content' ],
	[ 'fields', 'Fields' ],
	[ 'sync', 'Synchronization' ],
	[ 'switcher', 'Language switcher' ],
	[ 'advanced', 'Advanced' ],
];

test.beforeEach( async ( { page, loginAs } ) => {
	await loginAs( page, 'admin' );
	await page.goto( '/wp-admin/about.php' );
	await expect( page.locator( '.about__header-title' ) ).toContainText(
		'6.5'
	);
} );

test( 'strings screen loads on WordPress 6.5 without console errors', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/admin.php?page=devorba-strings' );
	// The DataViews list (a lazily loaded chunk) and its toolbar.
	await expect(
		page.getByRole( 'button', { name: 'Bun venit pe site' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: 'Display', exact: true } )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Display', exact: true } ).click();
	await expect(
		page.getByRole( 'radio', { name: '20', exact: true } )
	).toBeEnabled();
	await page.keyboard.press( 'Escape' );
	// The translation panel.
	await page.getByRole( 'button', { name: 'Bun venit pe site' } ).click();
	await expect(
		page
			.getByRole( 'region', { name: 'Translate the string' } )
			.getByRole( 'textbox', { name: 'English', exact: true } )
	).toBeVisible();
} );

test( 'overview and every settings section load on WordPress 6.5 without console errors', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/admin.php?page=devorba' );
	await expect(
		page.getByRole( 'region', { name: 'Translated content' } )
	).toBeVisible();

	for ( const [ id, title ] of SECTIONS ) {
		await page.goto(
			`/wp-admin/admin.php?page=devorba-settings&section=${ id }`
		);
		await expect(
			page.getByRole( 'heading', { level: 2, name: title } )
		).toBeVisible();
	}
	// Fields lazily loads DataViews: its list is there (searched: the WooCommerce fields fill
	// the first pages).
	await page.goto(
		'/wp-admin/admin.php?page=devorba-settings&section=fields'
	);
	await page
		.getByRole( 'searchbox', { name: 'Search fields' } )
		.fill( 'e2e_field' );
	await expect(
		page.getByRole( 'combobox', { name: 'Mode of e2e_field' } )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Add filter' } ).click();
	await expect(
		page.getByRole( 'menu', { name: 'Add filter' } )
	).toBeVisible();
	await page.keyboard.press( 'Escape' );
} );
