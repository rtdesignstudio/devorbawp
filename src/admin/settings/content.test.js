/**
 * External dependencies
 */
import { fireEvent, screen, within } from '@testing-library/react';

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

	/**
	 * A response whose catalog has the WooCommerce types (SettingsCatalog::catalog() with
	 * WooCommerce active): product, its categories and tags, and an attribute taxonomy that
	 * follows products.
	 *
	 * @param {Object} overrides Settings overrides.
	 */
	function wooResponse( overrides = {} ) {
		const response = settingsResponse( overrides );
		const catalog = response.catalog;
		catalog.postTypes = catalog.postTypes.map( ( object ) =>
			'product' === object.name
				? { ...object, group: 'woocommerce', slug: 'product' }
				: { ...object, group: '', slug: object.name }
		);
		catalog.taxonomies = [
			{
				name: 'category',
				label: 'Categories',
				rewrite: true,
				config: null,
				group: '',
				slug: 'category',
			},
			{
				name: 'product_cat',
				label: 'Product categories',
				rewrite: true,
				config: 1,
				group: 'woocommerce',
				slug: 'product-category',
			},
			{
				name: 'product_tag',
				label: 'Product tags',
				rewrite: true,
				config: 1,
				group: 'woocommerce',
				slug: 'product-tag',
			},
			{
				name: 'pa_marime',
				label: 'Mărime',
				rewrite: false,
				config: null,
				group: 'woocommerce',
				slug: 'pa_marime',
				follows: 'product',
			},
		];
		return response;
	}

	it( 'content: WooCommerce types are in a group of their own', async () => {
		mockApi( wooResponse() );
		await renderSettings( 'content' );

		const woo = screen.getByRole( 'region', { name: 'WooCommerce' } );
		[
			/^Products/,
			/^Product categories/,
			/^Product tags/,
			/^Mărime/,
		].forEach( ( name ) => {
			expect(
				within( woo ).getByRole( 'checkbox', { name } )
			).toBeInTheDocument();
		} );
		const types = screen.getByRole( 'region', { name: 'Content types' } );
		expect(
			within( types ).queryByRole( 'checkbox', { name: /^Products/ } )
		).toBeNull();
		expect(
			within( types ).getByRole( 'checkbox', { name: /^Pages/ } )
		).toBeInTheDocument();
		const taxonomies = screen.getByRole( 'region', {
			name: 'Taxonomies',
		} );
		expect(
			within( taxonomies ).queryByRole( 'checkbox', {
				name: /^Product categories/,
			} )
		).toBeNull();
	} );

	it( 'content: without WooCommerce types there is no WooCommerce group', async () => {
		mockApi();
		await renderSettings( 'content' );
		expect(
			screen.queryByRole( 'region', { name: 'WooCommerce' } )
		).toBeNull();
	} );

	it( 'content: the slug hint is the URL base, not the type name', async () => {
		mockApi( wooResponse() );
		await renderSettings( 'content' );
		const categories = screen.getByRole( 'checkbox', {
			name: /^Product categories/,
		} );
		expect( categories ).toHaveAccessibleName(
			'Product categories product-category'
		);
		expect(
			screen.getByText( /“product-category” in the default language/ )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'textbox', {
				name: 'Slug of Product categories in English',
			} )
		).toHaveAttribute( 'placeholder', 'product-category' );
	} );

	it( 'content: an attribute taxonomy follows products until it is set', async () => {
		mockApi( wooResponse() );
		await renderSettings( 'content' );
		const size = screen.getByRole( 'checkbox', { name: /^Mărime/ } );
		expect( size ).toBeChecked();
		expect( size ).toBeDisabled();
		expect( size ).toHaveAccessibleDescription(
			'It follows Products: translated when they are translated.'
		);

		// Products turned off: the attribute follows.
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Override the configuration for Products',
			} )
		);
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: /^Products/ } )
		);
		expect( size ).not.toBeChecked();

		// Its own choice.
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Override the configuration for Mărime',
			} )
		);
		expect( size ).toBeEnabled();
		fireEvent.click( size );
		expect( size ).toBeChecked();
		expect( size ).toHaveAccessibleDescription(
			'It follows Products: translated when they are translated. This setting overrides it.'
		);
		const request = await save( fireEvent );
		expect( request.data.post_types.product ).toBe( 0 );
		expect( request.data.taxonomies ).toEqual( { pa_marime: 1 } );
	} );

	it( 'content: with the shop switch off, a note replaces the shop types', async () => {
		const response = settingsResponse();
		response.catalog.shopOff = true;
		mockApi( response );
		await renderSettings( 'content' );
		expect(
			screen.getByText(
				'Shop content is translated when WooCommerce translation is on (Settings → Integrations).'
			)
		).toBeInTheDocument();
	} );

	it( 'content: no shop note while the switch is on', async () => {
		mockApi();
		await renderSettings( 'content' );
		expect(
			screen.queryByText( /Shop content is translated when/ )
		).toBeNull();
	} );
} );
