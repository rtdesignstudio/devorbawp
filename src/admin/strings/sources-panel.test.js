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
	listRequests,
	mockApi,
	renderStrings,
	setup,
	urlQuery,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

setup();

/**
 * The left column.
 *
 * @return {Element} The sources navigation.
 */
function sources() {
	return screen.getByRole( 'navigation', { name: 'Sources of strings' } );
}

describe( 'Sources panel', () => {
	it( 'sources: groups and counts render', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		const nav = sources();
		// Groups with sources, in order; an empty group is left out.
		expect(
			within( nav )
				.getAllByRole( 'heading' )
				.map( ( heading ) => heading.textContent )
		).toEqual( [ 'Theme', 'WordPress', 'Plugins' ] );
		const theme = within( nav ).getByRole( 'link', { name: /Călinești/ } );
		expect( theme ).toHaveTextContent( '120' );
		// Progress in the chosen language: 100 of 120 in Russian.
		expect(
			within( theme ).getByRole( 'progressbar', {
				name: 'Translated into Русский',
			} )
		).toHaveAttribute( 'aria-valuenow', '83' );
		// Every source together.
		const all = within( nav ).getByRole( 'link', { name: /All strings/ } );
		expect( all ).toHaveTextContent( '140' );
		expect( all ).toHaveAttribute( 'aria-current', 'page' );
		expect(
			within( nav ).getByRole( 'link', { name: /Contact Form 7/ } )
		).toHaveTextContent( '8' );
	} );

	it( 'sources: choosing a source filters the list, its id encoded', async () => {
		mockApi();
		await renderStrings( '&lang=ru&p=3' );
		fireEvent.click(
			within( sources() ).getByRole( 'link', { name: /Contact Form 7/ } )
		);
		const id = 'plugin:contact-form-7/wp-contact-form-7.php';
		await waitFor( () =>
			expect( listRequests().pop() ).toMatchObject( {
				source: id,
				page: '1',
			} )
		);
		// ':' and '/' are encoded in the request and in the address bar.
		const paths = apiFetch.mock.calls.map( ( call ) => call[ 0 ].path );
		expect( paths.pop() ).toContain(
			'source=plugin%3Acontact-form-7%2Fwp-contact-form-7.php'
		);
		expect( window.location.search ).toContain(
			'source=plugin%3Acontact-form-7%2Fwp-contact-form-7.php'
		);
		expect( urlQuery() ).toMatchObject( { source: id } );
		expect( urlQuery().p ).toBeUndefined();
		expect(
			within( sources() ).getByRole( 'link', { name: /Contact Form 7/ } )
		).toHaveAttribute( 'aria-current', 'page' );
	} );
} );
