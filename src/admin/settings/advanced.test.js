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
			name: 'Adjust links to the current language',
		} );
		expect( adjust ).toHaveAccessibleDescription(
			/links that themes and plugins build to a page in another language/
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
		const request = await save( fireEvent );
		expect( request.data ).toEqual( {
			hreflang: 1,
			adjust_ids: 1,
			compat_wpml: 1,
			acf_options_fallback: 0,
			sync: { delete: 1 },
			strings_autoregister: 0,
			strings_autoregister_domains: [],
		} );
	} );
} );
