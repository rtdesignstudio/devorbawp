/**
 * External dependencies
 */
import { fireEvent, screen, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { reloadPage } from './reload';
import {
	CONFIG,
	mockApi,
	posts,
	renderSettings,
	save,
	settingsResponse,
	setup,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( './reload', () => ( { reloadPage: jest.fn() } ) );

setup();

const LABEL = 'Translate the WooCommerce shop';

/**
 * The config of a site with WooCommerce active and $translated translated shop items.
 *
 * @param {number} translated Translated shop items.
 */
function withWoocommerce( translated ) {
	window.devorbaAdmin = {
		...CONFIG,
		woocommerce: { active: true, translated },
	};
}

describe( 'Integrations section', () => {
	beforeEach( () => reloadPage.mockReset() );

	it( 'is not offered without WooCommerce', async () => {
		mockApi();
		await renderSettings( 'integrations' );
		expect(
			screen.queryByRole( 'link', { name: /Integrations/ } )
		).toBeNull();
		expect( screen.queryByRole( 'checkbox', { name: LABEL } ) ).toBeNull();
		// The URL named a section that is not there: the first one opens.
		expect(
			screen.getByRole( 'heading', { name: 'Languages' } )
		).toBeInTheDocument();
	} );

	it( 'the switch turns integrations.woocommerce on, with what it does', async () => {
		withWoocommerce( 0 );
		mockApi( settingsResponse( { integrations: { woocommerce: 0 } } ) );
		await renderSettings( 'integrations' );
		expect(
			screen.getByRole( 'link', { name: /Integrations/ } )
		).toBeInTheDocument();
		const toggle = screen.getByRole( 'checkbox', { name: LABEL } );
		expect( toggle ).not.toBeChecked();
		expect( toggle ).toHaveAccessibleDescription(
			'Products, categories, attributes, cart, checkout and emails in every language. Off: the shop stays in one language and DeVorbaWP loads none of its shop code.'
		);
		fireEvent.click( toggle );
		expect( toggle ).toBeChecked();
		const request = await save( fireEvent );
		expect( request.path ).toBe( '/devorba/v1/settings/integrations' );
		expect( request.data ).toEqual( { integrations: { woocommerce: 1 } } );
	} );

	it( 'turning it off without translated shop items asks nothing', async () => {
		withWoocommerce( 0 );
		mockApi( settingsResponse( { integrations: { woocommerce: 1 } } ) );
		await renderSettings( 'integrations' );
		const toggle = screen.getByRole( 'checkbox', { name: LABEL } );
		expect( toggle ).toBeChecked();
		fireEvent.click( toggle );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( toggle ).not.toBeChecked();
		const request = await save( fireEvent );
		expect( request.data ).toEqual( { integrations: { woocommerce: 0 } } );
	} );

	it( 'turning it off with translated shop items asks first', async () => {
		withWoocommerce( 12 );
		mockApi( settingsResponse( { integrations: { woocommerce: 1 } } ) );
		await renderSettings( 'integrations' );
		const toggle = screen.getByRole( 'checkbox', { name: LABEL } );
		fireEvent.click( toggle );
		const dialog = screen.getByRole( 'dialog' );
		expect( dialog ).toHaveTextContent(
			'12 translated shop items will stay saved, but products of every language will show together in the shop until you turn this back on.'
		);
		expect( dialog ).toHaveTextContent(
			'While it is off, sales and edits are not synced between languages. Turning it back on aligns each product’s stock to the smallest of its translations and resyncs the products.'
		);
		// The dialog says what it asks.
		expect(
			screen.getByRole( 'heading', {
				name: 'Turn off shop translation?',
			} )
		).toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'button', { name: 'Turn off' } ) );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		await waitFor( () => expect( reloadPage ).toHaveBeenCalledTimes( 1 ) );
	} );

	it( '"Turn off" saves the section right away, then reloads (no "Save changes" needed)', async () => {
		withWoocommerce( 12 );
		mockApi( settingsResponse( { integrations: { woocommerce: 1 } } ), () =>
			Promise.resolve(
				settingsResponse( { integrations: { woocommerce: 0 } } )
			)
		);
		await renderSettings( 'integrations' );
		fireEvent.click( screen.getByRole( 'checkbox', { name: LABEL } ) );
		expect( posts() ).toHaveLength( 0 );
		fireEvent.click( screen.getByRole( 'button', { name: 'Turn off' } ) );
		await waitFor( () => expect( posts() ).toHaveLength( 1 ) );
		expect( posts()[ 0 ].path ).toBe( '/devorba/v1/settings/integrations' );
		expect( posts()[ 0 ].data ).toEqual( {
			integrations: { woocommerce: 0 },
		} );
		await waitFor( () => expect( reloadPage ).toHaveBeenCalledTimes( 1 ) );
		expect( window.location.search ).toContain( 'section=integrations' );
	} );

	it( 'a failed "Turn off" stays unsaved, with the error, and does not reload', async () => {
		withWoocommerce( 12 );
		mockApi( settingsResponse( { integrations: { woocommerce: 1 } } ), () =>
			Promise.reject( { message: 'Nope' } )
		);
		await renderSettings( 'integrations' );
		const toggle = screen.getByRole( 'checkbox', { name: LABEL } );
		fireEvent.click( toggle );
		fireEvent.click( screen.getByRole( 'button', { name: 'Turn off' } ) );
		await waitFor( () =>
			expect(
				document.querySelector( '.components-snackbar' )
			).toHaveTextContent( 'Nope' )
		);
		expect( reloadPage ).not.toHaveBeenCalled();
		expect( toggle ).not.toBeChecked();
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeEnabled();
	} );

	it( 'Cancel keeps it on', async () => {
		withWoocommerce( 3 );
		mockApi( settingsResponse( { integrations: { woocommerce: 1 } } ) );
		await renderSettings( 'integrations' );
		const toggle = screen.getByRole( 'checkbox', { name: LABEL } );
		fireEvent.click( toggle );
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( toggle ).toBeChecked();
		expect( posts() ).toHaveLength( 0 );
		expect( reloadPage ).not.toHaveBeenCalled();
		// Nothing changed: nothing to save.
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeDisabled();
	} );

	it( 'a saved change reloads the page (other sections and the catalog follow the switch)', async () => {
		withWoocommerce( 0 );
		mockApi( settingsResponse( { integrations: { woocommerce: 0 } } ) );
		await renderSettings( 'integrations' );
		fireEvent.click( screen.getByRole( 'checkbox', { name: LABEL } ) );
		await save( fireEvent );
		expect( reloadPage ).toHaveBeenCalledTimes( 1 );
		// Reloaded on the same section.
		expect( window.location.search ).toContain( 'section=integrations' );
		// No "Settings saved." snackbar: the page is going away.
		expect( document.querySelector( '.components-snackbar' ) ).toBeNull();
	} );

	it( 'the reload after a save is not stopped by the unsaved-changes warning', async () => {
		let prevented = null;
		reloadPage.mockImplementation( () => {
			// What the browser does on reload: beforeunload, right away.
			const event = new window.Event( 'beforeunload', {
				cancelable: true,
			} );
			window.dispatchEvent( event );
			prevented = event.defaultPrevented;
		} );
		withWoocommerce( 0 );
		mockApi( settingsResponse( { integrations: { woocommerce: 0 } } ) );
		await renderSettings( 'integrations' );
		fireEvent.click( screen.getByRole( 'checkbox', { name: LABEL } ) );
		// Unsaved: leaving warns.
		const before = new window.Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( before );
		expect( before.defaultPrevented ).toBe( true );
		await save( fireEvent );
		await waitFor( () => expect( reloadPage ).toHaveBeenCalledTimes( 1 ) );
		expect( prevented ).toBe( false );
	} );

	it( 'a failed save does not reload', async () => {
		withWoocommerce( 0 );
		mockApi( settingsResponse( { integrations: { woocommerce: 0 } } ), () =>
			Promise.reject( { message: 'Nope' } )
		);
		await renderSettings( 'integrations' );
		fireEvent.click( screen.getByRole( 'checkbox', { name: LABEL } ) );
		await save( fireEvent );
		expect( reloadPage ).not.toHaveBeenCalled();
	} );

	it( 'saving another section does not reload', async () => {
		withWoocommerce( 0 );
		mockApi();
		await renderSettings( 'sync' );
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Publish date' } )
		);
		await save( fireEvent );
		expect( reloadPage ).not.toHaveBeenCalled();
	} );

	it( 'asks only when the saved value is on: on then off again in the draft asks nothing', async () => {
		withWoocommerce( 7 );
		mockApi( settingsResponse( { integrations: { woocommerce: 0 } } ) );
		await renderSettings( 'integrations' );
		const toggle = screen.getByRole( 'checkbox', { name: LABEL } );
		fireEvent.click( toggle );
		expect( toggle ).toBeChecked();
		fireEvent.click( toggle );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( toggle ).not.toBeChecked();
	} );
} );
