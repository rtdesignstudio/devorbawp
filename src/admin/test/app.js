/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import App from '../app';

// The screens load their data: keep the requests pending.
jest.mock( '@wordpress/api-fetch', () =>
	jest.fn( () => new Promise( () => {} ) )
);

describe( 'App', () => {
	it.each( [
		[ 'overview', 'Overview' ],
		[ 'settings', 'Settings' ],
		[ 'strings', 'Strings' ],
	] )( 'renders the title of the %s screen', async ( name, title ) => {
		render( <App screen={ name } /> );
		expect(
			screen.getByRole( 'heading', { level: 1, name: title } )
		).toBeInTheDocument();
		// The Strings screen loads its list on demand: let it arrive.
		await act( () => new Promise( ( resolve ) => setTimeout( resolve ) ) );
	} );

	it( 'renders nothing for an unknown screen', () => {
		const { container } = render( <App screen="nope" /> );
		expect( container ).toBeEmptyDOMElement();
	} );
} );
