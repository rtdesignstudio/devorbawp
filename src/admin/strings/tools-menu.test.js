/**
 * External dependencies
 */
import { fireEvent, screen, waitFor, within } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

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
	sourcesResponse,
	urlQuery,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

setup();

// The text of a notice (its spoken copy left out).
const NOTICE = '.components-notice__content';

/**
 * The delete requests sent (POST /strings/delete).
 *
 * @return {Object[]} Requests.
 */
function deleteRequests() {
	return requests( 'POST' ).filter(
		( request ) => '/devorba/v1/strings/delete' === request.path
	);
}

/**
 * Open the Tools menu.
 *
 * @return {Element} The menu.
 */
async function openTools() {
	fireEvent.click( screen.getByRole( 'button', { name: 'Tools' } ) );
	return screen.findByRole( 'menu' );
}

describe( 'Tools menu', () => {
	it( 'tools: hidden without canManage', async () => {
		window.devorbaAdmin = config( false );
		mockApi();
		await renderStrings( '&lang=ru' );
		expect( screen.queryByRole( 'button', { name: 'Tools' } ) ).toBeNull();
		// Nothing to select for deletion either (the Display panel's switches aside).
		expect(
			screen.queryAllByRole( 'checkbox', { name: /^(Select|Deselect) / } )
		).toHaveLength( 0 );
		// Translating still works.
		expect(
			screen.getByRole( 'button', { name: 'Original 1' } )
		).toBeInTheDocument();
	} );

	it( 'tools: delete the selected strings after confirming', async () => {
		mockApi( {
			other: ( request ) =>
				'/devorba/v1/strings/delete' === request.path
					? Promise.resolve( { deleted: 1 } )
					: Promise.resolve( {} ),
		} );
		await renderStrings( '&lang=ru' );
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Select Original 2' } )
		);
		const menu = await openTools();
		fireEvent.click(
			within( menu ).getByRole( 'menuitem', {
				name: /Delete the selected strings/,
			} )
		);
		const dialog = await screen.findByRole( 'dialog' );
		expect( dialog ).toHaveTextContent( 'cannot be undone' );
		expect( deleteRequests() ).toHaveLength( 0 );
		const before = listRequests().length;
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);
		await waitFor( () => expect( deleteRequests() ).toHaveLength( 1 ) );
		// A POST, not a DELETE: some hosts strip the body of a DELETE.
		expect( deleteRequests()[ 0 ] ).toMatchObject( {
			path: '/devorba/v1/strings/delete',
			method: 'POST',
			data: { ids: [ 2 ] },
		} );
		expect( requests( 'DELETE' ) ).toHaveLength( 0 );
		// The list is loaded again.
		await waitFor( () =>
			expect( listRequests().length ).toBeGreaterThan( before )
		);
	} );

	it( 'tools: scan the current source and offer its new strings', async () => {
		const lastScan = {
			time: 1765000000,
			source: 'theme:mytheme',
			new: [ 7, 8 ],
			count: 2,
		};
		mockApi( {
			other: ( request ) =>
				'/devorba/v1/strings/scan' === request.path
					? Promise.resolve( {
							summary: { mytheme: { new: 2, found: 30 } },
							new: 2,
							lastScan,
					  } )
					: Promise.resolve( {} ),
		} );
		await renderStrings( '&lang=ru&source=theme%3Amytheme' );
		const menu = await openTools();
		fireEvent.click(
			within( menu ).getByRole( 'menuitem', { name: /Scan Călinești/ } )
		);
		await waitFor( () =>
			expect( requests( 'POST' )[ 0 ] ).toMatchObject( {
				path: '/devorba/v1/strings/scan',
				data: { source: 'theme:mytheme' },
			} )
		);
		const notice = await screen.findByText( /The scan found 2 new strings/, {
			selector: NOTICE,
		} );
		fireEvent.click(
			within( notice.closest( '.components-notice' ) ).getByRole(
				'button',
				{ name: 'View the new strings' }
			)
		);
		await waitFor( () =>
			expect( listRequests().pop() ).toMatchObject( { new: '1' } )
		);
		expect( urlQuery().new ).toBe( '1' );
	} );

	it( 'tools: the last scan is announced on load', async () => {
		mockApi( {
			sources: sourcesResponse( {
				time: 1765000000,
				source: 'theme:mytheme',
				new: [ 7 ],
				count: 1,
			} ),
		} );
		await renderStrings( '&lang=ru' );
		expect(
			screen.getByText( /The last scan found 1 new string/, {
				selector: NOTICE,
			} )
		).toBeInTheDocument();
	} );

	it( 'tools: export a .po file of a domain and language', async () => {
		const blob = { size: 10 };
		mockApi( {
			other: ( request ) =>
				( request.path || '' ).startsWith( '/devorba/v1/strings/po' )
					? Promise.resolve( {
							ok: true,
							headers: {
								get: () =>
									'attachment; filename="mytheme-ru_RU.po"',
							},
							blob: () => Promise.resolve( blob ),
					  } )
					: Promise.resolve( {} ),
		} );
		window.URL.createObjectURL = jest.fn( () => 'blob:x' );
		window.URL.revokeObjectURL = jest.fn();
		const click = jest
			.spyOn( window.HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( () => {} );
		await renderStrings( '&lang=ru&source=theme%3Amytheme' );
		const menu = await openTools();
		fireEvent.click(
			within( menu ).getByRole( 'menuitem', { name: /Export a .po file/ } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		expect(
			within( dialog ).getByRole( 'combobox', { name: 'Text domain' } )
		).toHaveValue( 'mytheme' );
		expect(
			within( dialog ).getByRole( 'combobox', { name: 'Language' } )
		).toHaveValue( 'ru' );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Export' } )
		);
		await waitFor( () => expect( click ).toHaveBeenCalled() );
		const request = apiFetch.mock.calls
			.map( ( call ) => call[ 0 ] )
			.find( ( options ) =>
				( options.path || '' ).startsWith( '/devorba/v1/strings/po' )
			);
		expect( request ).toMatchObject( {
			path: '/devorba/v1/strings/po?domain=mytheme&lang=ru',
			parse: false,
		} );
		expect( window.URL.createObjectURL ).toHaveBeenCalledWith( blob );
		click.mockRestore();
	} );

	it( 'tools: import a .po file', async () => {
		mockApi( {
			list: () => ( { items: [ item( 1 ) ], total: 1 } ),
			other: ( request ) =>
				'/devorba/v1/strings/po' === request.path
					? Promise.resolve( {
							updated: 3,
							registered: 1,
							skipped: 2,
							unsafe: 0,
							notShown: [ '%s done' ],
							fewer: 2,
							unknown: [],
					  } )
					: Promise.resolve( {} ),
		} );
		await renderStrings( '&lang=ru' );
		const menu = await openTools();
		fireEvent.click(
			within( menu ).getByRole( 'menuitem', { name: /Import a .po file/ } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		const file = new window.File( [ 'msgid ""' ], 'x.po' );
		fireEvent.change( within( dialog ).getByLabelText( '.po file' ), {
			target: { files: [ file ] },
		} );
		fireEvent.click(
			within( dialog ).getByRole( 'checkbox', {
				name: 'Also register strings that do not exist yet',
			} )
		);
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Import' } )
		);
		await waitFor( () => expect( requests( 'POST' ) ).toHaveLength( 1 ) );
		const body = requests( 'POST' )[ 0 ].body;
		expect( body.get( 'po_file' ) ).toBe( file );
		expect( body.get( 'domain' ) ).toBe( 'mytheme' );
		expect( body.get( 'lang' ) ).toBe( 'ru' );
		expect( body.get( 'register_unknown' ) ).toBe( '1' );
		expect(
			await screen.findByText( /Import finished: 3 translations imported/, {
				selector: NOTICE,
			} )
		).toHaveTextContent(
			/1 imported translation is not shown on the site.*2 translations leave out a placeholder/
		);
	} );

	it( 'tools: a .po file over 2 MB is refused before sending', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		const menu = await openTools();
		fireEvent.click(
			within( menu ).getByRole( 'menuitem', { name: /Import a .po file/ } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		const big = new window.File(
			[ new Uint8Array( 2 * 1024 * 1024 + 1 ) ],
			'big.po'
		);
		fireEvent.change( within( dialog ).getByLabelText( '.po file' ), {
			target: { files: [ big ] },
		} );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Import' } )
		);
		expect( dialog ).toHaveTextContent( 'The file is larger than 2 MB.' );
		expect( requests( 'POST' ) ).toHaveLength( 0 );
	} );

	it( 'tools: deleting a string drops its unsaved draft', async () => {
		mockApi( {
			other: ( request ) =>
				'/devorba/v1/strings/delete' === request.path
					? Promise.resolve( { deleted: 1 } )
					: Promise.resolve( {} ),
		} );
		await renderStrings( '&lang=ru' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Original 2' } ) );
		const region = screen.getByRole( 'region', {
			name: 'Translate the string',
		} );
		fireEvent.change(
			within( region ).getByRole( 'textbox', { name: 'Русский' } ),
			{ target: { value: 'Два' } }
		);
		const before = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( before );
		expect( before.defaultPrevented ).toBe( true );
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Select Original 2' } )
		);
		const menu = await openTools();
		fireEvent.click(
			within( menu ).getByRole( 'menuitem', {
				name: /Delete the selected strings/,
			} )
		);
		const dialog = await screen.findByRole( 'dialog' );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);
		await waitFor( () => expect( deleteRequests() ).toHaveLength( 1 ) );
		await waitFor( () => {
			const after = new Event( 'beforeunload', { cancelable: true } );
			window.dispatchEvent( after );
			expect( after.defaultPrevented ).toBe( false );
		} );
	} );
} );
