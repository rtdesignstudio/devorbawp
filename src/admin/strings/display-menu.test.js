/**
 * External dependencies
 */
import { fireEvent, screen, waitFor, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import {
	config,
	item,
	listRequests,
	mockApi,
	renderStrings,
	requests,
	setup,
	urlQuery,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

setup();

/**
 * Open the Display menu.
 *
 * @return {Promise<Element>} Its options.
 */
async function display() {
	const toggle = screen.getByRole( 'button', { name: 'Display' } );
	if ( 'true' !== toggle.getAttribute( 'aria-expanded' ) ) {
		fireEvent.click( toggle );
	}
	return screen.findByRole( 'group', { name: 'Display options' } );
}

/**
 * The bulk bar, or null.
 *
 * @return {Element|null} The group.
 */
function bulkBar() {
	return screen.queryByRole( 'group', { name: 'Selected strings' } );
}

describe( 'Display menu', () => {
	it( 'display: a labelled toolbar button with density, page size and columns', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		const panel = await display();
		expect(
			within( panel ).getByRole( 'radio', { name: 'Balanced' } )
		).toBeChecked();
		expect(
			within( panel ).getByRole( 'radio', { name: '50' } )
		).toBeChecked();
		// Every page size can be chosen.
		for ( const size of [ '10', '20', '50', '100' ] ) {
			expect(
				within( panel ).getByRole( 'radio', { name: size } )
			).toBeEnabled();
		}
		// The original is always shown; the other columns can be hidden.
		expect(
			within( panel ).getByRole( 'checkbox', { name: 'Original' } )
		).toBeDisabled();
		expect(
			within( panel ).getByRole( 'checkbox', {
				name: 'Context and location',
			} )
		).toBeChecked();
	} );

	it( 'display: the page size drives the server pages, back to page 1, URL unchanged', async () => {
		mockApi( {
			list: () => ( { items: [ item( 1 ), item( 2 ) ], total: 240 } ),
		} );
		await renderStrings( '&lang=ru&p=3' );
		expect( listRequests().pop() ).toMatchObject( {
			page: '3',
			per_page: '50',
		} );
		fireEvent.click(
			within( await display() ).getByRole( 'radio', { name: '20' } )
		);
		await waitFor( () =>
			expect( listRequests().pop() ).toMatchObject( {
				page: '1',
				per_page: '20',
			} )
		);
		// The page size is not in the address; the page is back to 1.
		expect( urlQuery() ).not.toHaveProperty( 'per_page' );
		expect( urlQuery() ).not.toHaveProperty( 'p' );
		// The pages follow: 240 strings, 20 per page.
		expect( await screen.findByText( /of 12/i ) ).toBeInTheDocument();
	} );

	it( 'display: a hidden column leaves the table, and comes back', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		expect(
			screen.getByRole( 'columnheader', { name: /Translations/ } )
		).toBeInTheDocument();
		const toggle = within( await display() ).getByRole( 'checkbox', {
			name: 'Translations',
		} );
		fireEvent.click( toggle );
		await waitFor( () =>
			expect(
				screen.queryByRole( 'columnheader', { name: /Translations/ } )
			).toBeNull()
		);
		fireEvent.click(
			within( await display() ).getByRole( 'checkbox', {
				name: 'Translations',
			} )
		);
		expect(
			await screen.findByRole( 'columnheader', { name: /Translations/ } )
		).toBeInTheDocument();
	} );
} );

describe( 'Selection', () => {
	it( 'selection: labelled checkboxes and a bulk bar to delete or clear', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		expect( bulkBar() ).toBeNull();
		expect(
			screen.getByRole( 'checkbox', {
				name: 'Select all strings on this page',
			} )
		).toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Select Original 1' } )
		);
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Select Original 2' } )
		);
		const bar = bulkBar();
		expect( bar ).toHaveTextContent( '2 strings selected' );
		await waitFor( () =>
			expect(
				screen.getByRole( 'checkbox', {
					name: 'Deselect all strings on this page',
				} )
			).toBeChecked()
		);
		// Delete selected asks first (the same confirmation as the Tools menu).
		fireEvent.click(
			within( bar ).getByRole( 'button', { name: 'Delete selected' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		expect( dialog ).toHaveTextContent(
			'Delete 2 strings and their translations?'
		);
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Cancel' } )
		);
		expect( requests( 'POST' ) ).toHaveLength( 0 );
		// Clear selection empties it and the bar goes.
		fireEvent.click(
			within( bulkBar() ).getByRole( 'button', {
				name: 'Clear selection',
			} )
		);
		expect( bulkBar() ).toBeNull();
		expect(
			screen.getByRole( 'checkbox', { name: 'Select Original 1' } )
		).not.toBeChecked();
	} );

	it( 'selection: the Tools menu says how to select', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Tools' } ) );
		const menu = await screen.findByRole( 'menu' );
		expect( menu ).toHaveTextContent(
			'Select strings in the list to delete them.'
		);
	} );

	it( 'selection: editors get no checkboxes and no bulk bar', async () => {
		window.devorbaAdmin = config( false );
		mockApi();
		await renderStrings( '&lang=ru' );
		expect(
			screen.queryAllByRole( 'checkbox', { name: /^(Select|Deselect) / } )
		).toHaveLength( 0 );
		expect( bulkBar() ).toBeNull();
	} );
} );
