/**
 * External dependencies
 */
import { screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { mockApi, renderSettings, setup } from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

// The chunk of the field list fails to load (a deploy replaced it, the network dropped).
jest.mock( './fields-table', () => {
	throw new Error( 'ChunkLoadError' );
} );

setup();

describe( 'Fields section without its list', () => {
	it( 'fields: a list that fails to load says so', async () => {
		mockApi();
		await renderSettings( 'fields' );
		expect(
			await screen.findByText(
				'The list of fields could not be loaded. Reload the page to try again.',
				{ selector: '.components-notice__content' }
			)
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'img', { name: 'Loading fields' } )
		).toBeNull();
	} );
} );
