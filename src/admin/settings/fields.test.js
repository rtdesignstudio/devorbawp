/**
 * External dependencies
 */
import {
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';

/**
 * Internal dependencies
 */
import fields from './fields';
import {
	mockApi,
	renderSettings,
	save,
	settingsResponse,
	setup,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

setup();

/**
 * Render the Fields section and wait for its list (loaded on demand).
 *
 * @param {Object} response GET /settings.
 */
async function renderFields( response = settingsResponse() ) {
	mockApi( response );
	await renderSettings( 'fields' );
	await screen.findByRole( 'combobox', { name: 'Mode of price' } );
}

/**
 * The table row of a field key.
 *
 * @param {string} key Meta key.
 * @return {Element} Row.
 */
function row( key ) {
	return screen
		.getByRole( 'combobox', { name: `Mode of ${ key }` } )
		.closest( 'tr' );
}

describe( 'Fields section', () => {
	it( 'fields: mode change sends fields[key]', async () => {
		await renderFields();
		const views = screen.getByRole( 'combobox', { name: 'Mode of views' } );
		expect( views ).toHaveValue( '' );
		fireEvent.change( views, { target: { value: 'translate' } } );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeEnabled();

		const request = await save( fireEvent );
		expect( request.path ).toBe( '/devorba/v1/settings/fields' );
		// Merged per key on the server: only the changed key is sent.
		expect( request.data ).toEqual( { fields: { views: 'translate' } } );
	} );

	it( 'fields: Inherit removes the setting of the key', async () => {
		await renderFields();
		const price = screen.getByRole( 'combobox', { name: 'Mode of price' } );
		expect( price ).toHaveValue( 'copy' );
		// The inherited mode and where it comes from are named in the option.
		expect(
			within( price ).getByRole( 'option', {
				name: 'Inherit: Translate (from the theme or plugin configuration)',
			} )
		).toHaveValue( '' );
		fireEvent.change( price, { target: { value: '' } } );
		// The row now says where the mode comes from without the setting.
		expect( row( 'price' ) ).toHaveTextContent(
			'Theme or plugin configuration'
		);
		const request = await save( fireEvent );
		expect( request.data ).toEqual( { fields: { price: '' } } );
	} );

	it( 'fields: shows the source of each mode', async () => {
		await renderFields();
		expect( row( 'price' ) ).toHaveTextContent( 'Set here' );
		expect( row( 'subtitle' ) ).toHaveTextContent( 'ACF field' );
		expect( row( 'views' ) ).toHaveTextContent( 'Default' );
		// A key matched by a pattern set here inherits it.
		expect( row( 'zz_note' ) ).toHaveTextContent( 'Set here (zz_*)' );
		expect(
			screen.getByRole( 'combobox', { name: 'Mode of zz_note' } )
		).toHaveValue( '' );
	} );

	it( 'fields: a key matched by a pattern follows the pattern as it is edited', async () => {
		await renderFields();
		const pattern = screen.getByRole( 'combobox', {
			name: 'Mode of zz_*',
		} );
		fireEvent.change( pattern, { target: { value: 'ignore' } } );
		const note = screen.getByRole( 'combobox', {
			name: 'Mode of zz_note',
		} );
		expect(
			within( note ).getByRole( 'option', {
				name: 'Inherit: Ignore (from zz_*, set here)',
			} )
		).toHaveValue( '' );
		const request = await save( fireEvent );
		expect( request.data ).toEqual( { fields: { 'zz_*': 'ignore' } } );
	} );

	it( 'fields: search by key', async () => {
		await renderFields();
		fireEvent.change( screen.getByRole( 'searchbox' ), {
			target: { value: 'sub' },
		} );
		await waitFor( () =>
			expect(
				screen.queryByRole( 'combobox', { name: 'Mode of price' } )
			).toBeNull()
		);
		expect(
			screen.getByRole( 'combobox', { name: 'Mode of subtitle' } )
		).toBeInTheDocument();
	} );

	it( 'fields: filter by mode', async () => {
		await renderFields();
		// The mode filter is always shown, as a chip above the list.
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Mode', pressed: false } )
		);
		const choices = await screen.findByRole( 'listbox' );
		fireEvent.click(
			within( choices ).getByRole( 'option', { name: 'Ignore' } )
		);
		await waitFor( () =>
			expect(
				screen.queryByRole( 'combobox', { name: 'Mode of price' } )
			).toBeNull()
		);
		expect(
			screen.getByRole( 'combobox', { name: 'Mode of subtitle' } )
		).toBeInTheDocument();
	} );

	it( 'fields: the list loading has an accessible label', async () => {
		render(
			<fields.Edit
				draft={ {} }
				setDraft={ () => {} }
				catalog={ settingsResponse().catalog }
			/>
		);
		// Until its chunk arrives.
		expect(
			screen.getByRole( 'img', { name: 'Loading fields' } )
		).toBeInTheDocument();
		await screen.findByRole( 'combobox', { name: 'Mode of price' } );
		expect(
			screen.queryByRole( 'img', { name: 'Loading fields' } )
		).toBeNull();
	} );

	it( 'fields: says when the list is truncated', async () => {
		const response = settingsResponse();
		response.catalog.fields.truncated = true;
		await renderFields( response );
		expect(
			screen.getByText( /Only the first 500 custom fields are listed/, {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
	} );
} );
