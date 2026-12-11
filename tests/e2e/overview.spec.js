/**
 * Overview: the way to the strings goes to the untranslated ones of the language that misses the
 * most (ru: tests/e2e/setup.php translates two strings in en only).
 */
const { test, expect } = require( './fixtures' );

test( 'overview links to untranslated strings for the least complete language', async ( {
	page,
	loginAs,
} ) => {
	await loginAs( page, 'admin' );
	await page.goto( '/wp-admin/admin.php?page=devorba' );
	const card = page.getByRole( 'region', { name: 'Strings' } );
	await expect( card.getByRole( 'listitem' ) ).toHaveCount( 2 );

	await card.getByRole( 'link', { name: 'Translate strings' } ).click();
	await expect( page ).toHaveURL(
		/[?&]page=devorba-strings&status=untranslated&lang=ru$/
	);
	await expect(
		page.getByRole( 'button', { name: /^Untranslated/, pressed: true } )
	).toBeVisible();
	await expect(
		page.getByRole( 'combobox', { name: 'Language' } )
	).toHaveValue( 'ru' );
	// Only untranslated strings are listed: none is translated in ru.
	const rows = page.getByRole( 'table' ).getByRole( 'row', {
		name: /Русский: not translated/,
	} );
	await expect( rows.first() ).toBeVisible();
	await expect(
		page
			.getByRole( 'table' )
			.getByRole( 'row', { name: /Русский: translated/ } )
	).toHaveCount( 0 );
	await expect(
		page.getByRole( 'button', { name: 'Program de lucru' } )
	).toBeVisible();
} );
