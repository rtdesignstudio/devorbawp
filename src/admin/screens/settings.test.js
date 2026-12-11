/**
 * External dependencies
 */
import { act, fireEvent, render, screen, within } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import Settings from './settings';
import {
	findSnackbar,
	mockApi,
	renderSettings,
	save,
	settingsResponse,
	setup,
} from '../settings/testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

setup();

/**
 * Edit a setting of the Languages section (the name shown for English).
 */
function editSomething() {
	fireEvent.change(
		screen.getByRole( 'textbox', { name: 'Name shown for English' } ),
		{ target: { value: 'Engleză' } }
	);
}

describe( 'Settings screen', () => {
	it( 'lists the sections, each with what it does, and opens the one in the URL', async () => {
		mockApi();
		await renderSettings( 'content' );
		const nav = screen.getByRole( 'navigation', {
			name: 'Settings sections',
		} );
		const links = within( nav ).getAllByRole( 'link' );
		expect( links.map( ( a ) => a.getAttribute( 'href' ) ) ).toEqual( [
			'http://example.test/wp-admin/admin.php?page=devorba-settings&section=languages',
			'http://example.test/wp-admin/admin.php?page=devorba-settings&section=content',
			'http://example.test/wp-admin/admin.php?page=devorba-settings&section=fields',
			'http://example.test/wp-admin/admin.php?page=devorba-settings&section=sync',
			'http://example.test/wp-admin/admin.php?page=devorba-settings&section=switcher',
			'http://example.test/wp-admin/admin.php?page=devorba-settings&section=advanced',
		] );
		expect( links[ 1 ] ).toHaveAttribute( 'aria-current', 'page' );
		expect( links[ 0 ] ).toHaveTextContent(
			'Which languages the site has and how they appear in URLs.'
		);
		expect(
			screen.getByRole( 'heading', { level: 2, name: 'Content' } )
		).toBeInTheDocument();

		fireEvent.click( links[ 0 ] );
		expect(
			screen.getByRole( 'heading', { level: 2, name: 'Languages' } )
		).toBeInTheDocument();
		expect( window.location.search ).toBe(
			'?page=devorba-settings&section=languages'
		);
	} );

	it( 'settings: leaving with unsaved changes warns', async () => {
		mockApi();
		await renderSettings( 'languages' );

		// Nothing changed: leaving the page is not held back.
		let event = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( false );

		editSomething();
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeEnabled();

		event = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( true );

		// Another section: a confirmation first.
		fireEvent.click( screen.getByRole( 'link', { name: /^Content/ } ) );
		const dialog = screen.getByRole( 'dialog' );
		expect( dialog ).toHaveTextContent( 'unsaved changes' );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Stay' } )
		);
		expect(
			screen.getByRole( 'heading', { level: 2, name: 'Languages' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'textbox', { name: 'Name shown for English' } )
		).toHaveValue( 'Engleză' );

		fireEvent.click( screen.getByRole( 'link', { name: /^Content/ } ) );
		fireEvent.click(
			within( screen.getByRole( 'dialog' ) ).getByRole( 'button', {
				name: 'Leave without saving',
			} )
		);
		expect(
			screen.getByRole( 'heading', { level: 2, name: 'Content' } )
		).toBeInTheDocument();
		event = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( false );
	} );

	it( 'confirms a save with a snackbar and starts again from the saved settings', async () => {
		const saved = settingsResponse( {
			language_names: { ru: 'Rusă', en: 'Engleză' },
		} ).settings;
		mockApi( settingsResponse(), () =>
			Promise.resolve( { settings: saved } )
		);
		await renderSettings( 'languages' );
		editSomething();
		await save( fireEvent );
		expect( await findSnackbar( 'Settings saved.' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeDisabled();
		expect(
			screen.getByRole( 'textbox', { name: 'Name shown for English' } )
		).toHaveValue( 'Engleză' );
	} );

	it( 'shows a failed save in a snackbar and keeps the changes', async () => {
		mockApi( settingsResponse(), () =>
			Promise.reject( {
				code: 'devorba_slug_duplicate',
				message:
					'Nothing was saved. Two translated slugs in the same language are identical.',
			} )
		);
		await renderSettings( 'languages' );
		editSomething();
		await save( fireEvent );
		expect(
			await findSnackbar(
				'Nothing was saved. Two translated slugs in the same language are identical.'
			)
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'textbox', { name: 'Name shown for English' } )
		).toHaveValue( 'Engleză' );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeEnabled();
	} );

	it( 'says so when the settings cannot be loaded', async () => {
		apiFetch.mockRejectedValue( {
			message: 'Sorry, you are not allowed to do that.',
		} );
		render( <Settings /> );
		const notice = await screen.findByText(
			'Sorry, you are not allowed to do that.',
			{ selector: '.components-notice__content' }
		);
		expect( notice ).toBeInTheDocument();
	} );

	it( 'disables the section while a save is in flight', async () => {
		let answer;
		mockApi( settingsResponse(), () => {
			return new Promise( ( resolve ) => {
				answer = resolve;
			} );
		} );
		await renderSettings( 'languages' );
		editSomething();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		const field = screen.getByRole( 'textbox', {
			name: 'Name shown for English',
		} );
		expect( field ).toBeDisabled();
		expect(
			screen.getByRole( 'button', { name: 'Move English up' } )
		).toBeDisabled();
		await act( async () => {
			answer( { settings: settingsResponse().settings } );
		} );
		expect( field ).toBeEnabled();
	} );
} );
