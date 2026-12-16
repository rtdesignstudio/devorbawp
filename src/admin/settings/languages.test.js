/**
 * External dependencies
 */
import { fireEvent, screen, waitFor, within } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import {
	mockApi,
	posts,
	renderSettings,
	save,
	settingsResponse,
	setup,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

setup();

/**
 * The rows of the language list, in order (their headings name them).
 */
function rowNames() {
	const list = screen.getByRole( 'list', { name: 'Active languages' } );
	return within( list )
		.getAllByRole( 'heading', { level: 3 } )
		.map( ( heading ) => heading.textContent );
}

describe( 'Languages section', () => {
	it( 'languages: reorder changes order in the saved payload', async () => {
		mockApi();
		await renderSettings();
		expect( rowNames() ).toEqual( [ 'Română', 'English' ] );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Move English up' } )
		);
		expect( rowNames() ).toEqual( [ 'English', 'Română' ] );

		// The drag handle moves the row with the arrow keys too.
		const handle = screen.getByRole( 'button', {
			name: 'Reorder Română',
		} );
		fireEvent.keyDown( handle, { key: 'ArrowUp' } );
		expect( rowNames() ).toEqual( [ 'Română', 'English' ] );
		fireEvent.keyDown( handle, { key: 'ArrowDown' } );
		expect( rowNames() ).toEqual( [ 'English', 'Română' ] );

		const request = await save( fireEvent );
		expect( request.path ).toBe( '/devorba/v1/settings/languages' );
		expect( request.data.languages ).toEqual( [ 'en', 'ro' ] );
		expect( request.data.default_language ).toBe( 'ro' );
		expect( request.data.confirm_default ).toBe( false );
	} );

	it( 'languages: reorder by dragging a row', async () => {
		mockApi();
		await renderSettings();
		const rows = within(
			screen.getByRole( 'list', { name: 'Active languages' } )
		).getAllByRole( 'listitem' );
		fireEvent.dragStart( rows[ 1 ] );
		fireEvent.dragOver( rows[ 0 ] );
		fireEvent.drop( rows[ 0 ] );
		expect( rowNames() ).toEqual( [ 'English', 'Română' ] );
	} );

	it( 'languages: changing default requires confirmation', async () => {
		mockApi();
		await renderSettings();

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Make English the default language',
			} )
		);
		let dialog = screen.getByRole( 'dialog' );
		expect( dialog ).toHaveTextContent(
			'Items that have no language yet will be treated as being in English.'
		);
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Cancel' } )
		);
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		// Nothing changed: Română is still the default.
		expect(
			screen.getByRole( 'button', {
				name: 'Make English the default language',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeDisabled();

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Make English the default language',
			} )
		);
		dialog = screen.getByRole( 'dialog' );
		fireEvent.click(
			within( dialog ).getByRole( 'button', {
				name: 'Make English the default',
			} )
		);
		expect(
			screen.getByRole( 'button', {
				name: 'Make Română the default language',
			} )
		).toBeInTheDocument();

		const request = await save( fireEvent );
		expect( request.data.default_language ).toBe( 'en' );
		expect( request.data.confirm_default ).toBe( true );
	} );

	it( 'languages: add language from combobox', async () => {
		mockApi();
		await renderSettings();

		const input = screen.getByRole( 'combobox', {
			name: 'Add a language',
		} );
		fireEvent.focus( input );
		fireEvent.change( input, { target: { value: 'Rom' } } );
		// Active languages are not offered.
		expect( screen.queryByRole( 'option', { name: /Română/ } ) ).toBeNull();

		fireEvent.change( input, { target: { value: 'Fra' } } );
		const option = await screen.findByRole( 'option', {
			name: /Français/,
		} );
		expect( option ).toHaveTextContent( 'French' );
		fireEvent.click( option );
		expect( rowNames() ).toEqual( [ 'Română', 'English', 'Français' ] );

		const request = await save( fireEvent );
		expect( request.data.languages ).toEqual( [ 'ro', 'en', 'fr' ] );
	} );

	it( 'languages: a language is found by its name in the admin language too', async () => {
		// A pilot migration: "Rusă" found nothing on a Romanian admin.
		mockApi();
		await renderSettings();
		const input = screen.getByRole( 'combobox', {
			name: 'Add a language',
		} );
		fireEvent.focus( input );
		fireEvent.change( input, { target: { value: 'Rusă' } } );
		const option = await screen.findByRole( 'option', {
			name: /Русский/,
		} );
		expect( option ).toHaveTextContent( 'Rusă' );
		fireEvent.click( option );
		expect( rowNames() ).toEqual( [ 'Română', 'English', 'Русский' ] );
	} );

	it( 'languages: removing a language keeps it out of the payload, not its names', async () => {
		mockApi();
		await renderSettings();
		expect(
			screen.queryByRole( 'button', { name: 'Remove Română' } )
		).toBeNull();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Remove English' } )
		);
		expect( rowNames() ).toEqual( [ 'Română' ] );
		const request = await save( fireEvent );
		expect( request.data.languages ).toEqual( [ 'ro' ] );
		// The full maps go back, names of inactive languages included (the server merges them).
		expect( request.data.language_names ).toEqual( { ru: 'Rusă' } );
		expect( request.data.language_display_names ).toEqual( {
			en: { ro: 'Romanian' },
		} );
	} );

	it( 'languages: after Remove, focus goes to a neighbouring row and the removal is announced', async () => {
		mockApi( settingsResponse( { languages: [ 'ro', 'en', 'ru' ] } ) );
		await renderSettings();
		expect(
			screen.getByText( /its content stays, but is hidden from the site/ )
		).toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Remove English' } )
		);
		expect( rowNames() ).toEqual( [ 'Română', 'Русский' ] );
		expect(
			screen.getByRole( 'button', { name: 'Reorder Русский' } )
		).toHaveFocus();
		expect( speak ).toHaveBeenCalledWith(
			'English removed. Its content stays, but is hidden from the site until the language is added back. Save to apply.'
		);

		// The last row: focus goes to the row above.
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Remove Русский' } )
		);
		expect(
			screen.getByRole( 'button', { name: 'Reorder Română' } )
		).toHaveFocus();
	} );

	it( 'languages: after a default change, focus goes to the new default row', async () => {
		mockApi();
		await renderSettings();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Make English the default language',
			} )
		);
		fireEvent.click(
			within( screen.getByRole( 'dialog' ) ).getByRole( 'button', {
				name: 'Make English the default',
			} )
		);
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Reorder English' } )
			).toHaveFocus()
		);
	} );

	it( 'languages: the name field is labelled with the native name of the language', async () => {
		mockApi();
		await renderSettings();

		expect(
			screen.getByRole( 'textbox', { name: 'Name shown for Română' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'textbox', { name: 'Name shown for Romanian' } )
		).not.toBeInTheDocument();
	} );

	it( 'languages: names, names in other languages and the default prefix are saved', async () => {
		mockApi();
		await renderSettings();

		fireEvent.change(
			screen.getByRole( 'textbox', { name: 'Name shown for English' } ),
			{ target: { value: 'Engleză' } }
		);
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Names of Română in other languages',
			} )
		);
		const other = screen.getByRole( 'textbox', {
			name: 'Română, as written in English',
		} );
		expect( other ).toHaveValue( 'Romanian' );
		fireEvent.change( other, { target: { value: 'Romanian (RO)' } } );
		fireEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Add the language prefix to the default language too',
			} )
		);

		const request = await save( fireEvent );
		expect( request.data.language_names ).toEqual( {
			ru: 'Rusă',
			en: 'Engleză',
		} );
		expect( request.data.language_display_names ).toEqual( {
			en: { ro: 'Romanian (RO)' },
		} );
		expect( request.data.url ).toEqual( { prefix_default: 1 } );
	} );

	it( 'languages: a cleared name is sent empty, so the server (which merges) removes it', async () => {
		mockApi();
		await renderSettings();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Names of Română in other languages',
			} )
		);
		fireEvent.change(
			screen.getByRole( 'textbox', {
				name: 'Română, as written in English',
			} ),
			{ target: { value: '' } }
		);
		const request = await save( fireEvent );
		expect( request.data.language_names ).toEqual( { ru: 'Rusă' } );
		expect( request.data.language_display_names ).toEqual( {
			en: { ro: '' },
		} );
	} );

	it( 'languages: the hidden switch is on every row but the default one', async () => {
		mockApi( settingsResponse( { languages: [ 'ro', 'en', 'ru' ] } ) );
		await renderSettings();
		const rows = within(
			screen.getByRole( 'list', { name: 'Active languages' } )
		).getAllByRole( 'listitem' );
		expect(
			within( rows[ 0 ] ).queryByRole( 'checkbox', {
				name: /Hidden from visitors/,
			} )
		).toBeNull();
		expect(
			within( rows[ 1 ] ).getByRole( 'checkbox', {
				name: /Hidden from visitors/,
			} )
		).not.toBeChecked();
		expect(
			within( rows[ 2 ] ).getByRole( 'checkbox', {
				name: /Hidden from visitors/,
			} )
		).toBeInTheDocument();
		expect(
			screen.getAllByText(
				'Only editors see it on the site; visitors are sent to the default language. Left out of the switcher, sitemaps and hreflang.'
			)
		).toHaveLength( 2 );
	} );

	it( 'languages: the hidden switch adds and removes the code in hidden_languages', async () => {
		mockApi(
			settingsResponse( {
				languages: [ 'ro', 'en', 'ru' ],
				hidden_languages: [ 'en' ],
			} )
		);
		await renderSettings();
		const toggle = ( name ) =>
			screen.getByRole( 'checkbox', {
				name: `Hidden from visitors: ${ name }`,
			} );
		expect( toggle( 'English' ) ).toBeChecked();
		fireEvent.click( toggle( 'Русский' ) );
		expect( toggle( 'Русский' ) ).toBeChecked();
		fireEvent.click( toggle( 'English' ) );
		expect( toggle( 'English' ) ).not.toBeChecked();

		const request = await save( fireEvent );
		expect( request.data.hidden_languages ).toEqual( [ 'ru' ] );
	} );

	it( 'languages: turning a hidden switch off and on again leaves no unsaved change', async () => {
		mockApi(
			settingsResponse( {
				languages: [ 'ro', 'en', 'ru' ],
				hidden_languages: [ 'en', 'ru' ],
			} )
		);
		await renderSettings();
		const toggle = screen.getByRole( 'checkbox', {
			name: 'Hidden from visitors: English',
		} );
		fireEvent.click( toggle );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeEnabled();
		fireEvent.click( toggle );
		expect( toggle ).toBeChecked();
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeDisabled();
	} );

	it( 'languages: a hidden language made the default leaves hidden_languages', async () => {
		mockApi( settingsResponse( { hidden_languages: [ 'en' ] } ) );
		await renderSettings();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Make English the default language',
			} )
		);
		fireEvent.click(
			within( screen.getByRole( 'dialog' ) ).getByRole( 'button', {
				name: 'Make English the default',
			} )
		);
		// The new default has no switch; the former default has one, off.
		expect(
			screen.queryByRole( 'checkbox', {
				name: 'Hidden from visitors: English',
			} )
		).toBeNull();
		expect(
			screen.getByRole( 'checkbox', {
				name: 'Hidden from visitors: Română',
			} )
		).not.toBeChecked();

		const request = await save( fireEvent );
		expect( request.data.default_language ).toBe( 'en' );
		expect( request.data.hidden_languages ).toEqual( [] );
	} );

	it( 'languages: a hidden language removed from the list leaves the payload', async () => {
		mockApi(
			settingsResponse( {
				languages: [ 'ro', 'en', 'ru' ],
				hidden_languages: [ 'en', 'ru' ],
			} )
		);
		await renderSettings();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Remove English' } )
		);
		const request = await save( fireEvent );
		expect( request.data.languages ).toEqual( [ 'ro', 'ru' ] );
		expect( request.data.hidden_languages ).toEqual( [ 'ru' ] );
	} );

	it( 'shows the URL prefix of each language', async () => {
		mockApi(
			settingsResponse( {
				url: { mode: 'directory', prefix_default: 0 },
			} )
		);
		await renderSettings();
		const list = screen.getByRole( 'list', { name: 'Active languages' } );
		const rows = within( list ).getAllByRole( 'listitem' );
		expect( rows[ 0 ] ).toHaveTextContent( 'Default' );
		expect( within( rows[ 0 ] ).getByText( '/' ) ).toBeInTheDocument();
		expect( within( rows[ 1 ] ).getByText( '/en/' ) ).toBeInTheDocument();
		await waitFor( () => expect( posts() ).toHaveLength( 0 ) );
	} );
} );

describe( 'Language packs', () => {
	it( 'offers to install the translations of a language and reports the result', async () => {
		mockApi(
			{
				...settingsResponse(),
				languagePacks: [
					{ code: 'ru', locale: 'ru_RU', name: 'Русский' },
				],
			},
			( options ) =>
				Promise.resolve( {
					installed: [ 'WordPress', 'Contact Form 7' ],
					unavailable: [ 'BiscuitWP' ],
					failed: [],
					languagePacks: [],
					path: options.path,
				} )
		);
		await renderSettings();
		expect(
			screen.getByText(
				/The WordPress translations for Русский are not installed/
			)
		).toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Install WordPress, plugin and theme translations for Русский',
			} )
		);
		expect(
			await screen.findByText( 'Installed: WordPress, Contact Form 7.' )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'No translations on WordPress.org (normal for plugins and themes not published there): BiscuitWP.'
			)
		).toBeInTheDocument();
		expect( posts()[ 0 ].path ).toBe( '/devorba/v1/language-packs' );
		expect( posts()[ 0 ].data ).toEqual( { locale: 'ru_RU' } );
		expect(
			screen.queryByRole( 'button', { name: /Install WordPress/ } )
		).toBeNull();
	} );

	it( 'says when WordPress.org could not be reached', async () => {
		mockApi(
			{
				...settingsResponse(),
				languagePacks: [
					{ code: 'ru', locale: 'ru_RU', name: 'Русский' },
				],
			},
			() =>
				Promise.resolve( {
					installed: [],
					unavailable: [],
					failed: [ 'WordPress' ],
					unreachable: true,
					languagePacks: [
						{ code: 'ru', locale: 'ru_RU', name: 'Русский' },
					],
				} )
		);
		await renderSettings();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Install WordPress, plugin and theme translations for Русский',
			} )
		);
		expect(
			await screen.findByText(
				'WordPress.org could not be reached. Check the connection of the site and try again later.'
			)
		).toBeInTheDocument();
	} );

	it( 'shows nothing when every language pack is installed', async () => {
		mockApi( { ...settingsResponse(), languagePacks: [] } );
		await renderSettings();
		expect(
			screen.queryByRole( 'button', { name: /Install WordPress/ } )
		).toBeNull();
	} );
} );
