/**
 * Fixes from a pilot migration, in the browser: the Content help says what each switch does, the
 * Languages section offers the missing WordPress translations (no click: it would download), and
 * the Strings screen filters admin-only strings.
 */
const { test, expect } = require( './fixtures' );

test.beforeEach( async ( { page, loginAs } ) => {
	await loginAs( page, 'admin' );
} );

test( 'content help states what each switch does', async ( { page } ) => {
	await page.goto(
		'/wp-admin/admin.php?page=devorba-settings&section=content'
	);
	const posts = page.getByRole( 'checkbox', { name: /^Posts/ } );
	await expect( posts ).toBeChecked();
	await expect( posts ).toHaveAccessibleDescription(
		'Translated: each item can have a version in every language.'
	);
	await expect(
		page.getByRole( 'button', {
			name: 'Follow the configuration for Posts',
		} )
	).toHaveCount( 0 );
} );

test( 'languages offer the WordPress translations that are missing', async ( {
	page,
} ) => {
	await page.goto(
		'/wp-admin/admin.php?page=devorba-settings&section=languages'
	);
	await expect(
		page.getByRole( 'button', {
			name: 'Install WordPress, plugin and theme translations for Русский',
		} )
	).toBeVisible();
	// The notice is also spoken (a11y live region): read the one on the screen.
	await expect(
		page
			.locator( '#devorba-admin' )
			.getByText(
				/The WordPress translations for Русский are not installed/
			)
	).toBeVisible();
} );

test( 'strings: the "Used in" filter lists admin-only strings on demand', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/admin.php?page=devorba-strings' );
	const where = page.getByRole( 'combobox', { name: 'Used in' } );
	await expect( where ).toHaveValue( 'front' );
	await expect(
		page.getByRole( 'button', { name: 'Bun venit pe site' } )
	).toBeVisible();
	await where.selectOption( 'admin' );
	await expect( page ).toHaveURL( /[?&]where=admin/ );
	// No string of the e2e site is admin only.
	await expect(
		page.getByRole( 'button', { name: 'Bun venit pe site' } )
	).toHaveCount( 0 );
} );
