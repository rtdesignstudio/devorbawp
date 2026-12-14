/**
 * Settings: every section saves on its own and the saved values come back after a reload.
 */
const { test, expect } = require( './fixtures' );

/**
 * Open a section of the Settings screen and wait for its form.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          id    Section id.
 * @param {string}                          title Section heading.
 * @return {import('@playwright/test').Locator} The section's panel.
 */
async function openSection( page, id, title ) {
	await page.goto(
		`/wp-admin/admin.php?page=devorba-settings&section=${ id }`
	);
	const panel = page.getByRole( 'region', { name: title } );
	await expect(
		panel.getByRole( 'heading', { level: 2, name: title } )
	).toBeVisible();
	return panel;
}

async function save( page, panel ) {
	await panel.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect(
		page.locator( '.components-snackbar', { hasText: 'Settings saved.' } )
	).toBeVisible();
	await expect(
		panel.getByRole( 'button', { name: 'Save changes' } )
	).toBeDisabled();
}

// Each section: [ id, title, change( panel ), check( panel ) ].
const SECTIONS = [
	[
		'languages',
		'Languages',
		async ( panel ) =>
			panel
				.getByRole( 'textbox', { name: 'Name shown for Română' } )
				.fill( 'Română (RO)' ),
		async ( panel ) =>
			expect(
				panel.getByRole( 'textbox', { name: 'Name shown for Română' } )
			).toHaveValue( 'Română (RO)' ),
	],
	[
		'content',
		'Content',
		async ( panel ) =>
			panel
				.getByRole( 'textbox', {
					name: 'Slug of Categories in English',
				} )
				.fill( 'topic' ),
		async ( panel ) =>
			expect(
				panel.getByRole( 'textbox', {
					name: 'Slug of Categories in English',
				} )
			).toHaveValue( 'topic' ),
	],
	[
		'fields',
		'Fields',
		// Searched: on the latest site the WooCommerce fields fill the first pages.
		async ( panel ) => {
			await panel
				.getByRole( 'searchbox', { name: 'Search fields' } )
				.fill( 'e2e_field' );
			await panel
				.getByRole( 'combobox', { name: 'Mode of e2e_field' } )
				.selectOption( { label: 'Translate' } );
		},
		async ( panel ) => {
			await panel
				.getByRole( 'searchbox', { name: 'Search fields' } )
				.fill( 'e2e_field' );
			await expect(
				panel.getByRole( 'combobox', { name: 'Mode of e2e_field' } )
			).toHaveValue( 'translate' );
		},
	],
	[
		'sync',
		'Synchronization',
		async ( panel ) =>
			panel.getByRole( 'checkbox', { name: 'Publish date' } ).uncheck(),
		async ( panel ) =>
			expect(
				panel.getByRole( 'checkbox', { name: 'Publish date' } )
			).not.toBeChecked(),
	],
	[
		'switcher',
		'Language switcher',
		async ( panel ) => {
			// The DeVorbaWP switcher...
			const own = panel.getByRole( 'region', {
				name: 'Appearance of the DeVorbaWP switcher',
			} );
			await own
				.getByRole( 'combobox', { name: 'Layout' } )
				.selectOption( { label: 'Dropdown' } );
			await own.getByRole( 'checkbox', { name: 'Show flags' } ).uncheck();
			// ...and the one of themes made for WPML.
			const compat = panel.getByRole( 'region', {
				name: 'WPML compatibility',
			} );
			await compat
				.getByRole( 'combobox', { name: 'Layout' } )
				.selectOption( { label: 'Vertical list' } );
			await compat
				.getByRole( 'checkbox', { name: 'Show flags' } )
				.check();
		},
		async ( panel ) => {
			const own = panel.getByRole( 'region', {
				name: 'Appearance of the DeVorbaWP switcher',
			} );
			await expect(
				own.getByRole( 'combobox', { name: 'Layout' } )
			).toHaveValue( 'dropdown' );
			await expect(
				own.getByRole( 'checkbox', { name: 'Show flags' } )
			).not.toBeChecked();
			const compat = panel.getByRole( 'region', {
				name: 'WPML compatibility',
			} );
			await expect(
				compat.getByRole( 'combobox', { name: 'Layout' } )
			).toHaveValue( 'list_vertical' );
			await expect(
				compat.getByRole( 'checkbox', { name: 'Show flags' } )
			).toBeChecked();
		},
	],
	[
		'advanced',
		'Advanced',
		async ( panel ) => {
			await panel
				.getByRole( 'checkbox', {
					name: 'Delete translations together with the original',
				} )
				.check();
			await panel
				.getByRole( 'checkbox', {
					name: 'Register strings automatically while pages are viewed',
				} )
				.check();
			await panel
				.getByRole( 'textbox', { name: 'Text domains to register' } )
				.fill( 'e2e-domain' );
		},
		async ( panel ) => {
			await expect(
				panel.getByRole( 'checkbox', {
					name: 'Delete translations together with the original',
				} )
			).toBeChecked();
			await expect(
				panel.getByRole( 'checkbox', {
					name: 'Register strings automatically while pages are viewed',
				} )
			).toBeChecked();
			await expect(
				panel.getByRole( 'textbox', {
					name: 'Text domains to register',
				} )
			).toHaveValue( 'e2e-domain' );
		},
	],
];

test( 'admin saves every settings section and reloads with the same values', async ( {
	page,
	loginAs,
} ) => {
	await loginAs( page, 'admin' );

	for ( const [ id, title, change, check ] of SECTIONS ) {
		const panel = await openSection( page, id, title );
		await change( panel );
		await save( page, panel );
		await page.reload();
		await expect(
			panel.getByRole( 'heading', { level: 2, name: title } )
		).toBeVisible();
		await check( panel );
		await expect(
			panel.getByRole( 'button', { name: 'Save changes' } )
		).toBeDisabled();
	}

	// No section wiped another one's values.
	for ( const [ id, title, , check ] of SECTIONS ) {
		await check( await openSection( page, id, title ) );
	}
} );
