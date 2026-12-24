/**
 * External dependencies
 */
import { fireEvent, screen, waitFor } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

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

setup();

describe( 'Advanced section', () => {
	it( 'advanced: autoregister domains textarea splits lines', async () => {
		mockApi(
			settingsResponse( {
				strings_autoregister: 1,
				strings_autoregister_domains: [ 'my-theme' ],
			} )
		);
		await renderSettings( 'advanced' );
		const domains = screen.getByRole( 'textbox', {
			name: 'Text domains to register',
		} );
		expect( domains ).toHaveValue( 'my-theme' );
		fireEvent.change( domains, {
			target: { value: 'my-theme\n\n  other_plugin , third\n' },
		} );
		const request = await save( fireEvent );
		expect( request.path ).toBe( '/devorba/v1/settings/advanced' );
		expect( request.data.strings_autoregister_domains ).toEqual( [
			'my-theme',
			'other_plugin',
			'third',
		] );
		expect( request.data.strings_autoregister ).toBe( 1 );
	} );

	it( 'advanced: domains are only editable while automatic registration is on', async () => {
		mockApi();
		await renderSettings( 'advanced' );
		const domains = screen.getByRole( 'textbox', {
			name: 'Text domains to register',
		} );
		expect( domains ).toBeDisabled();
		fireEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Register strings automatically while pages are viewed',
			} )
		);
		expect( domains ).toBeEnabled();
	} );

	it( 'advanced: sends hreflang, adjust_ids, compat_wpml and sync.delete', async () => {
		mockApi();
		await renderSettings( 'advanced' );
		const adjust = screen.getByRole( 'checkbox', {
			name: 'Adjust links and IDs to the current language',
		} );
		expect( adjust ).toHaveAccessibleDescription(
			/a page, post or term of another language that themes and plugins name by its ID/
		);
		fireEvent.click( adjust );
		fireEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Delete translations together with the original',
			} )
		);
		const fallback = screen.getByRole( 'checkbox', {
			name: 'Fill empty option fields from the default language',
		} );
		expect( fallback ).toBeChecked();
		fireEvent.click( fallback );
		const perLanguage = screen.getByRole( 'checkbox', {
			name: 'ACF options pages: every language has its own values (as ACFML)',
		} );
		expect( perLanguage ).not.toBeChecked();
		fireEvent.click( perLanguage );
		const request = await save( fireEvent );
		expect( request.data ).toEqual( {
			hreflang: 1,
			latin_slugs: 1,
			untranslated: '404',
			adjust_ids: 1,
			compat_wpml: 1,
			acf_options_fallback: 0,
			acf_options_per_language: 1,
			sync: { delete: 1 },
			strings_autoregister: 0,
			strings_autoregister_domains: [],
		} );
	} );

	it( 'advanced: untranslated content is a 404 or a redirect', async () => {
		mockApi( settingsResponse( { untranslated: 'redirect' } ) );
		await renderSettings( 'advanced' );
		const choice = screen.getByRole( 'combobox', {
			name: 'Content that is not translated',
		} );
		expect( choice ).toHaveValue( 'redirect' );
		expect( choice ).toHaveAccessibleDescription(
			/redirected \(301\) to the page in the default language/
		);
		fireEvent.change( choice, { target: { value: '404' } } );
		expect( choice ).toHaveAccessibleDescription( /answers “Not found”/ );
		const request = await save( fireEvent );
		expect( request.path ).toBe( '/devorba/v1/settings/advanced' );
		expect( request.data.untranslated ).toBe( '404' );
	} );

	it( 'advanced: no product resync without WooCommerce', async () => {
		mockApi();
		await renderSettings( 'advanced' );
		expect(
			screen.queryByRole( 'button', { name: 'Resync products' } )
		).toBeNull();
	} );

	it( 'advanced: resync products runs the route in batches and shows the progress', async () => {
		const response = settingsResponse();
		response.catalog.woocommerce = true;
		const answers = [
			{ done: 50, remaining: 70 },
			{ done: 50, remaining: 20 },
			{ done: 20, remaining: 0 },
		];
		let resolveSecond;
		mockApi( response, ( options ) => {
			if ( '/devorba/v1/woo/resync' !== options.path ) {
				return Promise.resolve( { settings: response.settings } );
			}
			return Promise.resolve( answers.shift() );
		} );
		// The second answer waits, so the progress of the first one can be read.
		const original = apiFetch.getMockImplementation();
		let calls = 0;
		apiFetch.mockImplementation( ( options ) => {
			if ( '/devorba/v1/woo/resync' === options.path && 2 === ++calls ) {
				return new Promise( ( resolve ) => {
					resolveSecond = () => resolve( original( options ) );
				} );
			}
			return original( options );
		} );
		await renderSettings( 'advanced' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Resync products' } )
		);
		await screen.findByText( 'Resynced 50 of 120 products…' );
		expect(
			screen.getByRole( 'button', { name: 'Resync products' } )
		).toBeDisabled();
		resolveSecond();
		await screen.findByText( 'Done: 120 products resynced.' );
		const requests = posts().filter(
			( options ) => '/devorba/v1/woo/resync' === options.path
		);
		expect( requests.map( ( options ) => options.data ) ).toEqual( [
			{ start: true },
			{ start: false },
			{ start: false },
		] );
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Resync products' } )
			).toBeEnabled()
		);
	} );

	it( 'advanced: a failed resync shows the error', async () => {
		const response = settingsResponse();
		response.catalog.woocommerce = true;
		mockApi( response, ( options ) =>
			'/devorba/v1/woo/resync' === options.path
				? Promise.reject( { message: 'Server down' } )
				: Promise.resolve( { settings: response.settings } )
		);
		await renderSettings( 'advanced' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Resync products' } )
		);
		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'Server down'
		);
	} );

	it( 'advanced: a failed resync can be continued from where it stopped', async () => {
		const response = settingsResponse();
		response.catalog.woocommerce = true;
		let fail = true;
		mockApi( response, ( options ) => {
			if ( '/devorba/v1/woo/resync' !== options.path ) {
				return Promise.resolve( { settings: response.settings } );
			}
			if ( fail ) {
				fail = false;
				return Promise.reject( { message: 'Timeout' } );
			}
			return Promise.resolve( { done: 5, remaining: 0 } );
		} );
		await renderSettings( 'advanced' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Resync products' } )
		);
		await screen.findByRole( 'alert' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Continue the resync' } )
		);
		await screen.findByText( 'Done: 5 products resynced.' );
		const requests = posts().filter(
			( options ) => '/devorba/v1/woo/resync' === options.path
		);
		expect( requests.map( ( options ) => options.data ) ).toEqual( [
			{ start: true },
			{ start: false },
		] );
		expect(
			screen.queryByRole( 'button', { name: 'Continue the resync' } )
		).toBeNull();
	} );

	it( 'advanced: a resync running in another tab is reported, not repeated', async () => {
		const response = settingsResponse();
		response.catalog.woocommerce = true;
		mockApi( response, ( options ) =>
			'/devorba/v1/woo/resync' === options.path
				? Promise.resolve( { done: 0, remaining: 7, busy: true } )
				: Promise.resolve( { settings: response.settings } )
		);
		await renderSettings( 'advanced' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Resync products' } )
		);
		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'Another resync is running. Try again when it is done.'
		);
		expect(
			posts().filter(
				( options ) => '/devorba/v1/woo/resync' === options.path
			)
		).toHaveLength( 1 );
		expect(
			screen.getByRole( 'button', { name: 'Continue the resync' } )
		).toBeInTheDocument();
	} );

	it( 'advanced: an unfinished resync is offered to continue on load', async () => {
		const response = settingsResponse();
		response.catalog.woocommerce = true;
		response.catalog.woocommerceResume = true;
		mockApi( response, () => Promise.resolve( { done: 0, remaining: 0 } ) );
		await renderSettings( 'advanced' );
		expect(
			screen.getByRole( 'button', { name: 'Continue the resync' } )
		).toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'button', { name: 'Start again' } ) );
		await screen.findByText(
			'Nothing to resync: no product has a translation yet.'
		);
		expect( posts().pop().data ).toEqual( { start: true } );
	} );

	it( 'advanced: no resync with one language', async () => {
		const response = settingsResponse( { languages: [ 'ro' ] } );
		response.catalog.woocommerce = true;
		mockApi( response );
		await renderSettings( 'advanced' );
		expect(
			screen.queryByRole( 'button', { name: 'Resync products' } )
		).toBeNull();
		expect(
			screen.getByText(
				'Resync products becomes available once a second language is active.'
			)
		).toBeInTheDocument();
	} );

	it( 'advanced: continuing a resync that has nothing left says it finished', async () => {
		const response = settingsResponse();
		response.catalog.woocommerce = true;
		response.catalog.woocommerceResume = true;
		mockApi( response, () => Promise.resolve( { done: 0, remaining: 0 } ) );
		await renderSettings( 'advanced' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Continue the resync' } )
		);
		await screen.findByText( 'The resync is finished.' );
		expect(
			screen.queryByText(
				'Nothing to resync: no product has a translation yet.'
			)
		).toBeNull();
	} );
} );
