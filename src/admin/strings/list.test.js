/**
 * External dependencies
 */
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';

/**
 * Internal dependencies
 */
import Strings from '../screens/strings';
import {
	item,
	listRequests,
	mockApi,
	renderStrings,
	setup,
	sourcesResponse,
	urlQuery,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

setup();

/**
 * A status filter button.
 *
 * @param {RegExp} name Its name.
 * @return {Element} Button.
 */
function statusButton( name ) {
	return screen.getByRole( 'button', { name } );
}

describe( 'Strings list', () => {
	it( 'list: translations that are not shown have a notice and a filter', async () => {
		mockApi( {
			sources: { ...sourcesResponse(), unsafe: { ru: 3 } },
		} );
		await renderStrings( '&lang=en&source=theme:mytheme&s=x' );
		// Offered only in a language that has some.
		expect(
			screen.queryByRole( 'button', { name: /^Not shown/ } )
		).not.toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'button', { name: 'Show them' } ) );
		await waitFor( () =>
			expect( listRequests().pop() ).toEqual( {
				status: 'unsafe',
				lang: 'ru',
				where: 'all',
				page: '1',
				per_page: '50',
			} )
		);
		expect( statusButton( /^Not shown 3$/ ) ).toHaveAttribute(
			'aria-pressed',
			'true'
		);
		expect(
			screen.queryByRole( 'button', { name: 'Show them' } )
		).not.toBeInTheDocument();
		fireEvent.click( statusButton( /^All/ ) );
		await waitFor( () =>
			expect( listRequests().pop() ).toMatchObject( {
				status: 'all',
				where: 'front',
			} )
		);
	} );

	it( 'list: no notice and no filter when every translation is shown', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		expect(
			screen.queryByRole( 'button', { name: /^(Not shown|Show them)/ } )
		).not.toBeInTheDocument();
	} );

	it( 'list: changing status updates URL and request', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		expect( listRequests().pop() ).toEqual( {
			status: 'all',
			lang: 'ru',
			page: '1',
			per_page: '50',
			where: 'front',
		} );
		// Numbers from the sources, in the chosen language, read with their label.
		expect( statusButton( /^All 140$/ ) ).toBeInTheDocument();
		expect( statusButton( /^Untranslated 20$/ ) ).toBeInTheDocument();
		expect( statusButton( /^Translated 120$/ ) ).toBeInTheDocument();
		expect( statusButton( /^All/ ) ).toHaveAttribute(
			'aria-pressed',
			'true'
		);

		fireEvent.click( statusButton( /^Untranslated/ ) );
		await waitFor( () =>
			expect( listRequests().pop() ).toMatchObject( {
				status: 'untranslated',
				lang: 'ru',
				page: '1',
			} )
		);
		expect( urlQuery() ).toMatchObject( {
			page: 'devorba-strings',
			status: 'untranslated',
			lang: 'ru',
		} );
		expect( statusButton( /^Untranslated/ ) ).toHaveAttribute(
			'aria-pressed',
			'true'
		);

		// Back: the previous filter comes back, and its list.
		act( () => {
			window.history.back();
		} );
		await waitFor( () => expect( urlQuery().status ).toBeUndefined() );
		await waitFor( () =>
			expect( statusButton( /^All/ ) ).toHaveAttribute(
				'aria-pressed',
				'true'
			)
		);
	} );

	it( 'list: without a language, the first one with untranslated strings', async () => {
		mockApi();
		// English is complete, Russian is not.
		await renderStrings();
		expect( listRequests().pop() ).toMatchObject( { lang: 'ru' } );
		expect( urlQuery().lang ).toBe( 'ru' );
		expect(
			screen.getByRole( 'combobox', { name: 'Language' } )
		).toHaveValue( 'ru' );
	} );

	it( 'list: an Overview link lands on its filter', async () => {
		mockApi();
		await renderStrings( '&status=untranslated&lang=en' );
		expect( listRequests() ).toHaveLength( 1 );
		expect( listRequests()[ 0 ] ).toMatchObject( {
			status: 'untranslated',
			lang: 'en',
		} );
		expect( statusButton( /^Untranslated/ ) ).toHaveAttribute(
			'aria-pressed',
			'true'
		);
	} );

	it( 'list: search is sent once, after a pause, and kept in the URL', async () => {
		mockApi( {
			list: ( query ) =>
				'1' === query.per_page
					? {
							items: [],
							total: 'untranslated' === query.status ? 7 : 3,
					  }
					: { items: [ item( 1 ) ], total: 1 },
		} );
		await renderStrings( '&lang=ru' );
		const box = screen.getByRole( 'searchbox', {
			name: 'Search originals and translations',
		} );
		fireEvent.change( box, { target: { value: 'Ser' } } );
		fireEvent.change( box, { target: { value: 'Servicii' } } );
		// Not yet: the request waits for typing to stop.
		expect( listRequests() ).toHaveLength( 1 );
		await waitFor( () =>
			expect( listRequests().pop() ).toMatchObject( {
				search: 'Servicii',
				page: '1',
			} )
		);
		expect( listRequests() ).toHaveLength( 2 );
		expect( urlQuery().s ).toBe( 'Servicii' );
		// With a search the numbers come from the server.
		await waitFor( () =>
			expect( statusButton( /^Untranslated/ ) ).toHaveTextContent( '7' )
		);
	} );

	it( 'list: a search with URL characters survives the address bar and the request', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		const text = 'a&b#c+d=e%41';
		fireEvent.change(
			screen.getByRole( 'searchbox', {
				name: 'Search originals and translations',
			} ),
			{ target: { value: text } }
		);
		await waitFor( () =>
			expect( listRequests().pop() ).toMatchObject( { search: text } )
		);
		expect( urlQuery().s ).toBe( text );
	} );

	it( 'list: rows show the original, context, first location and flags', async () => {
		mockApi( {
			list: () => ( {
				items: [ item( 1, { en: 'One' } ) ],
				total: 1,
			} ),
		} );
		await renderStrings( '&lang=ru' );
		const row = screen
			.getByRole( 'button', { name: 'Original 1' } )
			.closest( 'tr' );
		expect( row ).toHaveTextContent( 'menu' );
		expect( row ).toHaveTextContent( 'header.php:1' );
		expect( row ).not.toHaveTextContent( 'footer.php:1' );
		expect( row ).toHaveTextContent( 'English: translated' );
		expect( row ).toHaveTextContent( 'Русский: not translated' );
	} );

	it( 'list: pages are loaded from the server, 50 at a time', async () => {
		mockApi( {
			list: ( query ) => ( {
				items: [ item( Number( query.page ) * 100 ) ],
				total: 120,
			} ),
		} );
		await renderStrings( '&lang=ru' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Next page' } ) );
		await waitFor( () =>
			expect( listRequests().pop() ).toMatchObject( { page: '2' } )
		);
		expect( urlQuery().p ).toBe( '2' );
		expect(
			await screen.findByRole( 'button', { name: 'Original 200' } )
		).toBeInTheDocument();
	} );

	it( 'list: a page past the end goes back to the last page', async () => {
		mockApi( {
			list: ( query ) =>
				'9' === query.page
					? { items: [], total: 60 }
					: { items: [ item( 51 ) ], total: 60 },
		} );
		await renderStrings( '&lang=ru&p=9' );
		await waitFor( () =>
			expect( listRequests().pop() ).toMatchObject( { page: '2' } )
		);
		expect( urlQuery().p ).toBe( '2' );
		expect(
			await screen.findByRole( 'button', { name: 'Original 51' } )
		).toBeInTheDocument();
	} );

	it( 'list: the search box takes at most 190 characters', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		expect(
			screen.getByRole( 'searchbox', {
				name: 'Search originals and translations',
			} )
		).toHaveAttribute( 'maxlength', '190' );
	} );

	it( 'list: an unknown source says so and offers every string', async () => {
		mockApi( {
			list: ( query ) => {
				if ( query.source ) {
					throw {
						code: 'devorba_invalid_source',
						message: 'There is no such source of strings.',
						data: { status: 400 },
					};
				}
				return { items: [ item( 1 ) ], total: 1 };
			},
		} );
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=devorba-strings&lang=ru&source=other%3Agone'
		);
		render( <Strings /> );
		const message = await screen.findByText(
			/There is no such source of strings./,
			{ selector: '.components-notice__content' }
		);
		fireEvent.click(
			within( message.closest( '.components-notice' ) ).getByRole(
				'button',
				{ name: 'Show all strings' }
			)
		);
		await waitFor( () => expect( urlQuery().source ).toBeUndefined() );
		expect(
			await screen.findByRole( 'button', { name: 'Original 1' } )
		).toBeInTheDocument();
	} );

	it( 'list: an integration source (woocommerce:settings) opens from its link', async () => {
		const sources = sourcesResponse();
		sources.groups[ 2 ].sources.push( {
			id: 'woocommerce:settings',
			label: 'WooCommerce → Settings',
			domains: [ 'admin_texts_woocommerce_cod_settings' ],
			count: 12,
			translated: { en: 3, ru: 2 },
		} );
		mockApi( { sources } );
		await renderStrings( '&lang=ru&source=woocommerce%3Asettings' );
		expect( listRequests()[ 0 ] ).toMatchObject( {
			source: 'woocommerce:settings',
		} );
		const link = screen.getByRole( 'link', {
			name: /WooCommerce → Settings/,
		} );
		expect( link ).toHaveAttribute( 'aria-current', 'page' );
		expect( link.getAttribute( 'href' ) ).toContain(
			'source=woocommerce%3Asettings'
		);
		expect(
			screen.queryByText( /There is no such source of strings./, {
				selector: '.components-notice__content',
			} )
		).not.toBeInTheDocument();
	} );

	it( 'list: the open row is marked as current', async () => {
		mockApi();
		await renderStrings( '&lang=ru&id=2' );
		await waitFor( () =>
			expect(
				document.querySelector( '[aria-current="true"]' )
			).toHaveTextContent( 'Original 2' )
		);
	} );

	it( 'list: on a narrow screen the first untranslated can be opened from the toolbar', async () => {
		window.matchMedia = ( query ) => ( {
			matches: true,
			media: query,
			addEventListener: () => {},
			removeEventListener: () => {},
			addListener: () => {},
			removeListener: () => {},
		} );
		mockApi();
		await renderStrings( '&lang=ru' );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Start with the first untranslated',
			} )
		);
		// The panel opens as a modal on the first string without Russian.
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Translate the string',
		} );
		expect( dialog ).toHaveTextContent( 'Original 1' );
	} );

	it( 'list: numbers of the default language follow a save', async () => {
		mockApi( {
			list: ( query ) =>
				'1' === query.per_page
					? {
							items: [],
							total: 'untranslated' === query.status ? 7 : 3,
					  }
					: { items: [ item( 1 ) ], total: 1 },
		} );
		await renderStrings( '&lang=ro' );
		await waitFor( () =>
			expect( statusButton( /^Untranslated 7$/ ) ).toBeInTheDocument()
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Original 1' } ) );
		const region = screen.getByRole( 'region', {
			name: 'Translate the string',
		} );
		fireEvent.change(
			within( region ).getByRole( 'textbox', { name: /Română/ } ),
			{ target: { value: 'Unu' } }
		);
		fireEvent.click(
			within( region ).getByRole( 'button', { name: 'Save' } )
		);
		await waitFor( () =>
			expect( statusButton( /^Untranslated 6$/ ) ).toBeInTheDocument()
		);
		expect( statusButton( /^Translated 4$/ ) ).toBeInTheDocument();
	} );

	it( 'list: front-end strings by default; admin-only ones on demand, with their own numbers', async () => {
		// A pilot migration: the theme's admin texts were counted as untranslated.
		mockApi( {
			list: ( query ) => ( {
				items:
					'admin' === query.where
						? [ { ...item( 7 ), adminOnly: true, where: 'auto' } ]
						: [ item( 1 ) ],
				total: 1,
			} ),
		} );
		await renderStrings( '&lang=ru' );
		expect( listRequests().pop().where ).toBe( 'front' );
		// The sources count front-end strings only: their numbers are used as they are.
		expect( statusButton( /^All 140$/ ) ).toBeInTheDocument();

		fireEvent.change( screen.getByRole( 'combobox', { name: 'Used in' } ), {
			target: { value: 'admin' },
		} );
		await waitFor( () =>
			expect( listRequests().pop().where ).toBe( 'admin' )
		);
		expect( urlQuery().where ).toBe( 'admin' );
		expect(
			await screen.findByText( 'Admin only', {
				selector: '.devorba-badge',
			} )
		).toBeInTheDocument();
	} );

	it( 'list: strings can be marked admin only or shown on the site', async () => {
		// The row actions menu (Ariakit) asks CSS.supports(), which jsdom lacks.
		const css = window.CSS;
		window.CSS = { ...( css || {} ), supports: () => false };
		const marks = [];
		mockApi( {
			list: () => ( {
				items: [ item( 1 ), { ...item( 2 ), adminOnly: true } ],
				total: 2,
			} ),
			other: ( request ) => {
				marks.push( request );
				return Promise.resolve( { updated: 1 } );
			},
		} );
		await renderStrings( '&lang=ru' );
		await screen.findByText( 'Original 1' );
		const rows = screen.getAllByRole( 'row' );
		const first = rows.find( ( row ) =>
			within( row ).queryByText( 'Original 1' )
		);
		fireEvent.click(
			within( first ).getByRole( 'button', { name: /Actions/ } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', {
				name: 'Mark as admin only',
			} )
		);
		await waitFor( () => expect( marks.length ).toBe( 1 ) );
		expect( marks[ 0 ].path ).toBe( '/devorba/v1/strings/where' );
		expect( marks[ 0 ].data ).toEqual( { ids: [ 1 ], where: 'admin' } );

		const second = screen
			.getAllByRole( 'row' )
			.find( ( row ) => within( row ).queryByText( 'Original 2' ) );
		fireEvent.click(
			within( second ).getByRole( 'button', { name: /Actions/ } )
		);
		expect(
			screen.queryByRole( 'menuitem', { name: 'Mark as admin only' } )
		).toBeNull();
		fireEvent.click(
			await screen.findByRole( 'menuitem', {
				name: 'Mark as shown on the site',
			} )
		);
		await waitFor( () => expect( marks.length ).toBe( 2 ) );
		expect( marks[ 1 ].data ).toEqual( { ids: [ 2 ], where: 'front' } );
		window.CSS = css;
	} );
} );
