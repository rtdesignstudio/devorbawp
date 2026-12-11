/**
 * External dependencies
 */
import { fireEvent, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { mockApi, renderSettings, save, setup } from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

setup();

describe( 'Synchronization section', () => {
	it( 'sync: each option is a switch with a description, and saves its flag', async () => {
		mockApi();
		await renderSettings( 'sync' );
		const date = screen.getByRole( 'checkbox', { name: 'Publish date' } );
		expect( date ).toBeChecked();
		expect( date ).toHaveAccessibleDescription( /date/ );
		const media = screen.getByRole( 'checkbox', {
			name: 'Copy media files for each language',
		} );
		expect( media ).toBeChecked();
		// Both choices are explained: off (the default) shares one media item.
		expect( media ).toHaveAccessibleDescription(
			/Off \(the default\): every language uses the same media item/
		);
		// Deleting together with the original is in Advanced, not here.
		expect(
			screen.queryByRole( 'checkbox', { name: /Delete/ } )
		).toBeNull();

		fireEvent.click( date );
		fireEvent.click( media );
		const request = await save( fireEvent );
		expect( request.path ).toBe( '/devorba/v1/settings/sync' );
		expect( request.data ).toEqual( {
			sync: {
				parent: 1,
				template: 1,
				menu_order: 1,
				date: 0,
				format: 1,
				sticky: 1,
				comment_status: 1,
				taxonomies: 1,
			},
			media_duplicate: 0,
		} );
	} );
} );
