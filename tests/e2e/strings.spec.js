/**
 * Strings: an editor translates a theme string and sees it on the site; a translator without
 * unfiltered_html is refused markup the original does not have, and keeps what was typed.
 */
const { test, expect } = require( './fixtures' );

test( 'editor translates an untranslated theme string, sees it on the front end under /en/', async ( {
	page,
	loginAs,
} ) => {
	// The editor's admin is in Romanian (bin/e2e-site.sh).
	await loginAs( page, 'editor' );
	await page.goto( '/en/' );
	await expect( page.locator( '#e2e-theme-text' ) ).toHaveText(
		'[e2e-theme:Bun venit pe site]'
	);

	await page.goto(
		'/wp-admin/admin.php?page=devorba-strings&status=untranslated&lang=en'
	);
	// The texts of the bundled DataViews list follow the user's language too (ruling P9): its
	// view options button is hidden (the Display menu replaces it) but still rendered.
	await expect(
		page.getByRole( 'button', {
			name: 'Opțiuni de afișare',
			includeHidden: true,
		} )
	).toBeAttached();
	// The Display menu, in the toolbar.
	await expect(
		page.getByRole( 'button', { name: 'Afișare', exact: true } )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Bun venit pe site' } ).click();
	const panel = page.getByRole( 'region', { name: 'Tradu textul' } );
	await expect( panel.getByText( 'Bun venit pe site' ) ).toBeVisible();
	await panel
		.getByRole( 'textbox', { name: 'English', exact: true } )
		.fill( 'Welcome to the site' );
	await panel
		.getByRole( 'button', { name: 'Salvează', exact: true } )
		.click();
	await expect(
		page.locator( '.components-snackbar', {
			hasText: 'Traducerea a fost salvată.',
		} )
	).toBeVisible();

	await page.goto( '/en/' );
	await expect( page.locator( '#e2e-theme-text' ) ).toHaveText(
		'[e2e-theme:Welcome to the site]'
	);
	// The default language keeps the original.
	await page.goto( '/' );
	await expect( page.locator( '#e2e-theme-text' ) ).toHaveText(
		'[e2e-theme:Bun venit pe site]'
	);
} );

test( 'translator without unfiltered_html cannot add markup and keeps the typed translation', async ( {
	page,
	loginAs,
	allowConsoleError,
} ) => {
	// The refused save answers 400, which the browser logs.
	allowConsoleError( /status of 400/ );
	await loginAs( page, 'translator' );
	await page.goto( '/wp-admin/admin.php?page=devorba-strings&lang=en' );
	await page.getByRole( 'button', { name: 'Text simplu' } ).click();
	const panel = page.getByRole( 'region', { name: 'Translate the string' } );
	const field = panel.getByRole( 'textbox', {
		name: 'English',
		exact: true,
	} );
	await field.fill( '<b>Plain</b> text' );
	await panel.getByRole( 'button', { name: 'Save', exact: true } ).click();

	await expect( panel.getByText( 'Not saved.' ) ).toBeVisible();
	await expect(
		panel.getByText( 'Your translation is still in the field.' )
	).toBeVisible();
	await expect( field ).toHaveValue( '<b>Plain</b> text' );

	// Nothing was written.
	await page.reload();
	await expect(
		page.getByRole( 'row', {
			name: /^Text simplu .*English: not translated/,
		} )
	).toBeVisible();
} );
