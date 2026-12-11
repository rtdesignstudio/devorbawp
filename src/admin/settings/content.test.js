/**
 * External dependencies
 */
import { fireEvent, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import {
	mockApi,
	renderSettings,
	save,
	settingsResponse,
	setup,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

setup();

describe( 'Content section', () => {
	it( 'content: toggling a post type sends post_types[type]=0', async () => {
		mockApi();
		await renderSettings( 'content' );

		const pages = screen.getByRole( 'checkbox', { name: /^Pages/ } );
		expect( pages ).toBeChecked();
		fireEvent.click( pages );
		expect( pages ).not.toBeChecked();

		const request = await save( fireEvent );
		expect( request.path ).toBe( '/devorba/v1/settings/content' );
		expect( request.data.post_types.page ).toBe( 0 );
	} );

	it( 'content: sends the full post_types and taxonomies maps (the server replaces them)', async () => {
		// SettingsCatalog::apply() resets every public type missing from the map to "follow the
		// configuration": the explicit values the user did not touch must be sent back.
		mockApi(
			settingsResponse( {
				post_types: { post: 1, page: 1, book: 0 },
				taxonomies: { category: 1 },
			} )
		);
		await renderSettings( 'content' );
		fireEvent.click( screen.getByRole( 'checkbox', { name: /^Pages/ } ) );

		const request = await save( fireEvent );
		expect( request.data.post_types ).toEqual( {
			post: 1,
			page: 0,
			book: 0,
		} );
		expect( request.data.taxonomies ).toEqual( { category: 1 } );
	} );

	it( 'content: XML-locked type is disabled with reason', async () => {
		mockApi();
		await renderSettings( 'content' );

		const products = screen.getByRole( 'checkbox', { name: /^Products/ } );
		expect( products ).toBeDisabled();
		expect( products ).toBeChecked();
		expect( products ).toHaveAccessibleDescription(
			/language configuration file \(wpml-config\.xml\)/
		);
		const productCats = screen.getByRole( 'checkbox', {
			name: /^Product categories/,
		} );
		expect( productCats ).toBeDisabled();
		expect( productCats ).not.toBeChecked();

		// Saving keeps them following the configuration: they are not in the maps.
		fireEvent.click( screen.getByRole( 'checkbox', { name: /^Pages/ } ) );
		let request = await save( fireEvent );
		expect( request.data.post_types ).not.toHaveProperty( 'product' );
		expect( request.data.taxonomies ).not.toHaveProperty( 'product_cat' );

		// The configuration can still be overridden, as on the old screen, and followed again.
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Override the configuration for Products',
			} )
		);
		expect( products ).toBeEnabled();
		expect( products ).toHaveAccessibleDescription(
			/This setting agrees with it/
		);
		fireEvent.click( products );
		expect( products ).not.toBeChecked();
		expect( products ).toHaveAccessibleDescription(
			/This setting overrides it/
		);
		request = await save( fireEvent );
		expect( request.data.post_types.product ).toBe( 0 );
	} );

	it( 'content: an overridden type can follow the configuration again', async () => {
		mockApi(
			settingsResponse( { post_types: { post: 1, page: 1, product: 0 } } )
		);
		await renderSettings( 'content' );
		const products = screen.getByRole( 'checkbox', { name: /^Products/ } );
		expect( products ).toBeEnabled();
		expect( products ).not.toBeChecked();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Follow the configuration for Products',
			} )
		);
		expect( products ).toBeDisabled();
		expect( products ).toBeChecked();
		const request = await save( fireEvent );
		expect( request.data.post_types ).toEqual( { post: 1, page: 1 } );
	} );

	it( 'content: translated slugs per language for translatable types with URLs', async () => {
		mockApi( settingsResponse( { taxonomies: { category: 1 } } ) );
		await renderSettings( 'content' );

		// Books are not translated: no slug fields, and their stored slugs are not sent.
		expect(
			screen.queryByRole( 'textbox', {
				name: 'Slug of Books in English',
			} )
		).toBeNull();
		// Posts have no URL base of their own: no slug fields.
		expect(
			screen.queryByRole( 'textbox', {
				name: 'Slug of Posts in English',
			} )
		).toBeNull();

		fireEvent.change(
			screen.getByRole( 'textbox', {
				name: 'Slug of Categories in English',
			} ),
			{ target: { value: 'topics' } }
		);
		const request = await save( fireEvent );
		expect( request.data.slugs ).toEqual( {
			post_type: { product: { en: '' } },
			taxonomy: { category: { en: 'topics' } },
		} );
	} );

	it( 'content: clearing a typed slug leaves no unsaved change', async () => {
		mockApi( settingsResponse( { taxonomies: { category: 1 } } ) );
		await renderSettings( 'content' );
		const field = screen.getByRole( 'textbox', {
			name: 'Slug of Categories in English',
		} );
		fireEvent.change( field, { target: { value: 'x' } } );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeEnabled();
		fireEvent.change( field, { target: { value: '' } } );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeDisabled();
	} );

	it( 'content: the help of a type the configuration does not mention states what it does', async () => {
		// A pilot migration: Posts were on (and translated) while the help said "following the
		// configuration means it is not translated", next to a "Follow the configuration" link.
		mockApi();
		await renderSettings( 'content' );
		const posts = screen.getByRole( 'checkbox', { name: /^Posts/ } );
		expect( posts ).toBeChecked();
		expect( posts ).toHaveAccessibleDescription(
			'Translated: each item can have a version in every language.'
		);
		// The switch alone decides: there is no configuration to follow.
		expect(
			screen.queryByRole( 'button', {
				name: 'Follow the configuration for Posts',
			} )
		).toBeNull();
		fireEvent.click( posts );
		expect( posts ).toHaveAccessibleDescription(
			'Not translated: its items are the same in every language.'
		);
		expect(
			screen.queryByRole( 'button', {
				name: 'Follow the configuration for Books',
			} )
		).toBeNull();
	} );

	it( 'content: "Follow the configuration" only when it would change the type', async () => {
		mockApi(
			settingsResponse( { post_types: { post: 1, page: 1, product: 1 } } )
		);
		await renderSettings( 'content' );
		const products = screen.getByRole( 'checkbox', { name: /^Products/ } );
		expect( products ).toBeChecked();
		expect( products ).toHaveAccessibleDescription(
			/sets it as translated\. This setting agrees with it\./
		);
		expect(
			screen.queryByRole( 'button', {
				name: 'Follow the configuration for Products',
			} )
		).toBeNull();
		fireEvent.click( products );
		expect( products ).toHaveAccessibleDescription(
			/This setting overrides it/
		);
		expect(
			screen.getByRole( 'button', {
				name: 'Follow the configuration for Products',
			} )
		).toBeInTheDocument();
	} );

	it( 'content: non-Latin slugs are shown decoded and sent back byte-identical when untouched', async () => {
		const encoded = '%d0%ba%d0%bd%d0%b8%d0%b3%d0%b8';
		mockApi(
			settingsResponse( {
				post_types: { post: 1, page: 1, book: 1 },
				slugs: {
					post_type: { book: { en: encoded } },
					taxonomy: [],
				},
				taxonomies: { category: 1 },
			} )
		);
		await renderSettings( 'content' );
		expect(
			screen.getByRole( 'textbox', { name: 'Slug of Books in English' } )
		).toHaveValue( 'книги' );
		// A malformed value is shown as stored.
		fireEvent.change(
			screen.getByRole( 'textbox', {
				name: 'Slug of Categories in English',
			} ),
			{ target: { value: 'topics' } }
		);
		const request = await save( fireEvent );
		expect( request.data.slugs.post_type.book.en ).toBe( encoded );
	} );
	it( 'content: retyping the decoded stored slug leaves no unsaved change, and typed text is shown as typed', async () => {
		const encoded = '%d0%ba%d0%bd%d0%b8%d0%b3%d0%b8';
		mockApi(
			settingsResponse( {
				post_types: { post: 1, page: 1, book: 1 },
				slugs: {
					post_type: { book: { en: encoded } },
					taxonomy: [],
				},
			} )
		);
		await renderSettings( 'content' );
		const field = screen.getByRole( 'textbox', {
			name: 'Slug of Books in English',
		} );
		const saveButton = screen.getByRole( 'button', {
			name: 'Save changes',
		} );
		fireEvent.change( field, { target: { value: 'книгиx' } } );
		expect( saveButton ).toBeEnabled();
		fireEvent.change( field, { target: { value: 'книги' } } );
		expect( field ).toHaveValue( 'книги' );
		expect( saveButton ).toBeDisabled();

		// Percent signs typed by the user are not decoded back at them.
		fireEvent.change( field, { target: { value: 'a%41b' } } );
		expect( field ).toHaveValue( 'a%41b' );
		const request = await save( fireEvent );
		expect( request.data.slugs.post_type.book.en ).toBe( 'a%41b' );
	} );
} );
