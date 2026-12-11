/**
 * External dependencies
 */
import { act, fireEvent, screen, within } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import {
	findSnackbar,
	mockApi,
	renderSettings,
	save,
	settingsResponse,
	setup,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( {
	...jest.requireActual( '@wordpress/a11y' ),
	speak: jest.fn(),
} ) );

setup();

/**
 * The Copy button of a line of code in the how-to.
 *
 * @param {string} code The code.
 * @return {Element} Its button.
 */
function copyButton( code ) {
	return screen
		.getByText( code, { selector: 'code' } )
		.closest( '.devorba-switcher-settings__code' )
		.querySelector( 'button' );
}

/**
 * The WPML compatibility part of the section.
 *
 * @return {Element} Its region.
 */
function compat() {
	return screen.getByRole( 'region', { name: 'WPML compatibility' } );
}

/**
 * The preview's switcher markup (WPML compatibility).
 *
 * @return {Element} div.wpml-ls.
 */
function preview() {
	return compat().querySelector(
		'.devorba-switcher-settings__preview .wpml-ls'
	);
}

/**
 * The Appearance part of the section.
 *
 * @return {Element} Its region.
 */
function appearance() {
	return screen.getByRole( 'region', {
		name: 'Appearance of the DeVorbaWP switcher',
	} );
}

/**
 * The preview of the DeVorbaWP switcher.
 *
 * @return {Element} nav.devorba-switcher.
 */
function ownPreview() {
	return appearance().querySelector(
		'.devorba-switcher-settings__preview nav.devorba-switcher'
	);
}

describe( 'Language switcher section', () => {
	it( 'switcher: imported dropdown_click/both is shown selected and saved unchanged', async () => {
		mockApi(
			settingsResponse( {
				compat_switcher_template: 'dropdown_click',
				compat_switcher_names: 'both',
				compat_switcher_current: 0,
				compat_switcher_flags: 1,
				compat_skip_missing: 0,
				language_display_names: { ro: { en: 'Engleză' } },
			} )
		);
		await renderSettings( 'switcher' );

		const template = within( compat() ).getByRole( 'combobox', {
			name: 'Layout',
		} );
		expect( template ).toHaveValue( 'dropdown_click' );
		expect( template.selectedOptions[ 0 ] ).toHaveTextContent(
			'Dropdown, WPML “click” variant'
		);
		const names = within( compat() ).getByRole( 'combobox', {
			name: 'Language names',
		} );
		expect( names ).toHaveValue( 'both' );
		expect(
			within( compat() ).getByRole( 'checkbox', { name: 'Show flags' } )
		).toBeChecked();
		expect(
			within( compat() ).getByRole( 'checkbox', {
				name: 'Show the current language',
			} )
		).not.toBeChecked();

		// The preview is the markup the site prints for these values.
		const markup = preview();
		expect( markup ).toHaveClass(
			'wpml-ls-statics-shortcode_actions',
			'wpml-ls',
			'wpml-ls-legacy-dropdown',
			'wpml-ls-legacy-dropdown-click'
		);
		const toggle = markup.querySelector( '.wpml-ls-item-toggle' );
		expect( toggle ).toHaveAttribute(
			'aria-label',
			'Current language: Română'
		);
		expect( toggle.querySelector( 'img.wpml-ls-flag' ) ).toHaveAttribute(
			'src',
			'http://example.test/flags/ro.svg'
		);
		const english = markup.querySelector(
			'.wpml-ls-sub-menu .wpml-ls-item-en a'
		);
		expect( english ).toHaveTextContent( 'English (Engleză)' );
		expect( english.querySelector( '.wpml-ls-native' ) ).toHaveAttribute(
			'lang',
			'en'
		);

		// Nothing changed: nothing to save.
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeDisabled();
		// Another change saves the imported values as they are.
		fireEvent.click(
			within( compat() ).getByRole( 'checkbox', {
				name: 'Hide languages without a translation',
			} )
		);
		const request = await save( fireEvent );
		expect( request.path ).toBe( '/devorba/v1/settings/switcher' );
		expect( request.data ).toEqual( {
			switcher_layout: 'list',
			switcher_dropdown_open: 'click',
			switcher_flags: 1,
			switcher_names: 'native',
			switcher_current: 1,
			switcher_skip_missing: 0,
			compat_switcher_template: 'dropdown_click',
			compat_switcher_current: 0,
			compat_switcher_names: 'both',
			compat_switcher_flags: 1,
			compat_skip_missing: 1,
		} );
	} );

	it( 'switcher: an empty template is shown as the default list and saved as empty', async () => {
		mockApi( settingsResponse( { compat_switcher_names: 'none' } ) );
		await renderSettings( 'switcher' );
		const template = within( compat() ).getByRole( 'combobox', {
			name: 'Layout',
		} );
		expect( template ).toHaveValue( '' );
		expect( template.selectedOptions[ 0 ] ).toHaveTextContent(
			'Default (horizontal list)'
		);
		expect( preview() ).toHaveClass( 'wpml-ls-legacy-list-horizontal' );
		// Names "none" without flags falls back to the native names, as on the site.
		expect( preview() ).toHaveTextContent( 'Română' );

		fireEvent.click(
			within( compat() ).getByRole( 'checkbox', { name: 'Show flags' } )
		);
		// Flags only: the flag's alt text names the language.
		expect( preview() ).not.toHaveTextContent( 'Română' );
		expect(
			preview().querySelector( '.wpml-ls-item-en img' )
		).toHaveAttribute( 'alt', 'English' );
		const request = await save( fireEvent );
		expect( request.data.compat_switcher_template ).toBe( '' );
		expect( request.data.compat_switcher_names ).toBe( 'none' );
	} );

	it( 'switcher: preview hides current language when compat_switcher_current=0', async () => {
		mockApi(
			settingsResponse( {
				compat_switcher_template: 'list_vertical',
				compat_switcher_current: 0,
			} )
		);
		await renderSettings( 'switcher' );
		expect( preview() ).toHaveClass( 'wpml-ls-legacy-list-vertical' );
		expect( preview().querySelector( '.wpml-ls-item-ro' ) ).toBeNull();
		const english = preview().querySelector( '.wpml-ls-item-en' );
		expect( english ).toHaveClass(
			'wpml-ls-first-item',
			'wpml-ls-last-item'
		);

		fireEvent.click(
			within( compat() ).getByRole( 'checkbox', {
				name: 'Show the current language',
			} )
		);
		const romanian = preview().querySelector( '.wpml-ls-item-ro' );
		expect( romanian ).toHaveClass(
			'wpml-ls-current-language',
			'wpml-ls-first-item'
		);
		expect( romanian.querySelector( 'a' ) ).toHaveAttribute(
			'aria-current',
			'page'
		);

		// Seen by a visitor reading in English, English is the current language.
		fireEvent.change(
			within( compat() ).getByRole( 'combobox', { name: 'Preview in' } ),
			{ target: { value: 'en' } }
		);
		expect( preview().querySelector( '.wpml-ls-item-en' ) ).toHaveClass(
			'wpml-ls-current-language'
		);
		// The preview language is not a setting.
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeEnabled();
		const request = await save( fireEvent );
		expect( request.data.compat_switcher_current ).toBe( 1 );
		expect( request.data ).not.toHaveProperty( 'preview' );
	} );

	it( 'switcher: the preview is a picture, out of the page landmarks and tab order', async () => {
		mockApi( settingsResponse() );
		await renderSettings( 'switcher' );
		const container = compat().querySelector(
			'.devorba-switcher-settings__preview'
		);
		expect( preview() ).toHaveAttribute( 'role', 'navigation' );
		expect( container ).toHaveAttribute( 'inert' );
		expect( container ).toHaveAttribute( 'aria-hidden', 'true' );
		// No second "Language Switcher" navigation landmark on the page.
		expect(
			screen.queryByRole( 'navigation', { name: 'Language Switcher' } )
		).toBeNull();
		// The dropdown is shown open, since it cannot be clicked.
		fireEvent.change(
			within( compat() ).getByRole( 'combobox', { name: 'Layout' } ),
			{
				target: { value: 'dropdown' },
			}
		);
		expect(
			compat().querySelector(
				'.devorba-switcher-settings__preview .wpml-ls-current-language'
			)
		).toHaveClass( 'is-open' );
	} );

	it( 'switcher: explains every way to add the switcher, with copy buttons', async () => {
		const writeText = jest.fn( () => Promise.resolve() );
		Object.defineProperty( window.navigator, 'clipboard', {
			value: { writeText },
			configurable: true,
		} );
		mockApi( settingsResponse() );
		await renderSettings( 'switcher' );
		const howto = screen.getByRole( 'region', {
			name: 'Add the switcher to your site',
		} );
		expect( howto ).toHaveTextContent( 'Language switcher block' );
		expect( howto ).toHaveTextContent( '[devorba_switcher]' );
		expect( howto ).toHaveTextContent(
			'<?php echo devorba_language_switcher(); ?>'
		);
		expect( howto ).toHaveTextContent( '#devorba-switcher' );

		// The visible label is the accessible name; the code describes the button.
		const shortcode = copyButton( '[devorba_switcher]' );
		expect( shortcode ).toHaveAccessibleName( 'Copy' );
		expect( shortcode ).not.toHaveAttribute( 'aria-label' );
		expect( shortcode ).toHaveAccessibleDescription( '[devorba_switcher]' );
		await act( async () => {
			fireEvent.click( shortcode );
		} );
		expect( writeText ).toHaveBeenLastCalledWith( '[devorba_switcher]' );
		expect( shortcode ).toHaveTextContent( 'Copied' );
		expect( speak ).toHaveBeenLastCalledWith( 'Copied' );
		await act( async () => {
			fireEvent.click(
				copyButton( '<?php echo devorba_language_switcher(); ?>' )
			);
		} );
		expect( writeText ).toHaveBeenLastCalledWith(
			'<?php echo devorba_language_switcher(); ?>'
		);

		// A classic theme: the menu item is added in Appearance > Menus.
		expect(
			within( howto ).getByRole( 'link', { name: 'Appearance → Menus' } )
		).toHaveAttribute(
			'href',
			'http://example.test/wp-admin/nav-menus.php'
		);
		// Copying is not a setting.
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeDisabled();
		delete window.navigator.clipboard;
	} );

	it( 'switcher: a block theme is told to use a navigation link', async () => {
		const response = settingsResponse();
		response.catalog.theme = {
			blockTheme: true,
			menus: false,
			menusUrl: 'http://example.test/wp-admin/nav-menus.php',
		};
		mockApi( response );
		await renderSettings( 'switcher' );
		const howto = screen.getByRole( 'region', {
			name: 'Add the switcher to your site',
		} );
		expect( howto ).toHaveTextContent( 'Navigation block' );
		expect(
			within( howto ).queryByRole( 'link', {
				name: 'Appearance → Menus',
			} )
		).toBeNull();
	} );

	it( 'switcher: the appearance settings, with a live preview of the site markup', async () => {
		mockApi( settingsResponse() );
		await renderSettings( 'switcher' );
		const part = within( appearance() );
		expect( part.getByRole( 'combobox', { name: 'Layout' } ) ).toHaveValue(
			'list'
		);
		expect(
			part.getByRole( 'combobox', { name: 'Language names' } )
		).toHaveValue( 'native' );
		expect(
			part.getByRole( 'checkbox', { name: 'Show flags' } )
		).toBeChecked();
		expect(
			part.getByRole( 'checkbox', { name: 'Show the current language' } )
		).toBeChecked();
		expect(
			part.getByRole( 'checkbox', {
				name: 'Hide languages without a translation',
			} )
		).not.toBeChecked();

		// The preview is the markup of Switcher::render() for these values.
		expect( ownPreview() ).toHaveClass(
			'devorba-switcher',
			'devorba-switcher--list'
		);
		const items = ownPreview().querySelectorAll(
			'.devorba-switcher__item'
		);
		expect( items ).toHaveLength( 2 );
		expect( items[ 0 ] ).toHaveClass( 'is-active' );
		expect( items[ 0 ].querySelector( 'a' ) ).toHaveAttribute(
			'aria-current',
			'true'
		);
		expect(
			items[ 1 ].querySelector( 'img.devorba-switcher__flag' )
		).toHaveAttribute( 'src', 'http://example.test/flags/gb.svg' );
		expect( items[ 1 ] ).toHaveTextContent( 'English' );

		// Live: a dropdown without flags, names in both forms, read in English.
		fireEvent.change( part.getByRole( 'combobox', { name: 'Layout' } ), {
			target: { value: 'dropdown' },
		} );
		fireEvent.click( part.getByRole( 'checkbox', { name: 'Show flags' } ) );
		fireEvent.change(
			part.getByRole( 'combobox', { name: 'Language names' } ),
			{ target: { value: 'both' } }
		);
		fireEvent.change(
			part.getByRole( 'combobox', { name: 'Preview in' } ),
			{
				target: { value: 'en' },
			}
		);
		expect( ownPreview() ).toHaveClass( 'devorba-switcher--dropdown' );
		expect(
			ownPreview().querySelector( 'summary.devorba-switcher__summary' )
		).toHaveTextContent( 'English' );
		expect( ownPreview().querySelector( 'img' ) ).toBeNull();
		const romanian = ownPreview().querySelector(
			'.devorba-switcher__item:not(.is-active)'
		);
		expect( romanian ).toHaveTextContent( 'Română (Romanian)' );
		expect(
			romanian.querySelector( '.devorba-switcher__name' )
		).toHaveAttribute( 'lang', 'ro' );

		// The current language off: left out of the list.
		fireEvent.change( part.getByRole( 'combobox', { name: 'Layout' } ), {
			target: { value: 'list' },
		} );
		fireEvent.click(
			part.getByRole( 'checkbox', { name: 'Show the current language' } )
		);
		expect(
			ownPreview().querySelectorAll( '.devorba-switcher__item' )
		).toHaveLength( 1 );
		fireEvent.click(
			part.getByRole( 'checkbox', {
				name: 'Hide languages without a translation',
			} )
		);

		const request = await save( fireEvent );
		expect( request.path ).toBe( '/devorba/v1/settings/switcher' );
		expect( request.data ).toEqual( {
			switcher_layout: 'list',
			switcher_dropdown_open: 'click',
			switcher_flags: 0,
			switcher_names: 'both',
			switcher_current: 0,
			switcher_skip_missing: 1,
			compat_switcher_template: '',
			compat_switcher_current: 1,
			compat_switcher_names: 'native',
			compat_switcher_flags: 0,
			compat_skip_missing: 1,
		} );
	} );

	it( 'switcher: the preview of the DeVorbaWP switcher is a picture too', async () => {
		mockApi( settingsResponse() );
		await renderSettings( 'switcher' );
		const container = appearance().querySelector(
			'.devorba-switcher-settings__preview'
		);
		expect( container ).toHaveAttribute( 'inert' );
		expect( container ).toHaveAttribute( 'aria-hidden', 'true' );
		expect(
			screen.queryByRole( 'navigation', { name: 'Language' } )
		).toBeNull();
	} );

	it( 'switcher: the WPML compatibility part is shown only when the compatibility is on', async () => {
		mockApi( settingsResponse( { compat_wpml: 0 } ) );
		await renderSettings( 'switcher' );
		expect(
			screen.queryByRole( 'region', { name: 'WPML compatibility' } )
		).toBeNull();
		// Its settings are kept as they are.
		fireEvent.click(
			within( appearance() ).getByRole( 'checkbox', {
				name: 'Show flags',
			} )
		);
		const request = await save( fireEvent );
		expect( request.data ).toMatchObject( {
			switcher_flags: 0,
			compat_switcher_template: '',
			compat_switcher_names: 'native',
			compat_skip_missing: 1,
		} );
	} );

	it( 'switcher: copying falls back to a selected text when the clipboard refuses', async () => {
		const writeText = jest.fn( () => Promise.reject( new Error( 'no' ) ) );
		Object.defineProperty( window.navigator, 'clipboard', {
			value: { writeText },
			configurable: true,
		} );
		document.execCommand = jest.fn( () => true );
		speak.mockClear();
		mockApi( settingsResponse() );
		await renderSettings( 'switcher' );
		const button = copyButton( '#devorba-switcher' );
		await act( async () => {
			fireEvent.click( button );
		} );
		expect( writeText ).toHaveBeenCalledWith( '#devorba-switcher' );
		expect( document.execCommand ).toHaveBeenCalledWith( 'copy' );
		expect( button ).toHaveTextContent( 'Copied' );
		expect( speak ).toHaveBeenCalledWith( 'Copied' );
		// The helper textarea is gone.
		expect( document.querySelector( 'textarea' ) ).toBeNull();
		delete window.navigator.clipboard;
		delete document.execCommand;
	} );

	it( 'switcher: when nothing could be copied, it says so', async () => {
		document.execCommand = jest.fn( () => false );
		speak.mockClear();
		mockApi( settingsResponse() );
		await renderSettings( 'switcher' );
		const button = copyButton( '[devorba_switcher]' );
		await act( async () => {
			fireEvent.click( button );
		} );
		expect( button ).toHaveTextContent( 'Copy' );
		expect( button ).not.toHaveTextContent( 'Copied' );
		expect( speak ).not.toHaveBeenCalledWith( 'Copied' );
		await findSnackbar( 'could not be copied' );
		delete document.execCommand;
	} );

	it( 'switcher: its headings and notes use the section classes', async () => {
		mockApi( settingsResponse() );
		await renderSettings( 'switcher' );
		const section = document.querySelector( '.devorba-switcher-settings' );
		expect(
			section.querySelector( '[class*="devorba-switches__"]' )
		).toBeNull();
		expect(
			section.querySelectorAll(
				'.devorba-switcher-settings__preview-title'
			)
		).toHaveLength( 2 );
		expect(
			section.querySelectorAll( '.devorba-switcher-settings__note' )
				.length
		).toBeGreaterThan( 0 );
	} );

	it( 'switcher: how the dropdown opens is asked only for the dropdown', async () => {
		mockApi( settingsResponse() );
		await renderSettings( 'switcher' );
		const part = within( appearance() );
		expect(
			part.queryByRole( 'combobox', { name: 'Dropdown opens' } )
		).toBeNull();
		fireEvent.change( part.getByRole( 'combobox', { name: 'Layout' } ), {
			target: { value: 'dropdown' },
		} );
		const opens = part.getByRole( 'combobox', { name: 'Dropdown opens' } );
		expect( opens ).toHaveValue( 'click' );
		expect(
			Array.from( opens.options ).map( ( option ) => option.textContent )
		).toEqual( [ 'On click', 'On hover' ] );
		// Menus follow their own setting, and the help says so.
		expect( appearance() ).toHaveTextContent(
			'Menu items open the way the theme’s menus do'
		);
		expect( ownPreview() ).not.toHaveClass( 'devorba-switcher--hover' );
		fireEvent.change( opens, { target: { value: 'hover' } } );
		expect( ownPreview() ).toHaveClass(
			'devorba-switcher--dropdown',
			'devorba-switcher--hover'
		);
		const request = await save( fireEvent );
		expect( request.data ).toMatchObject( {
			switcher_layout: 'dropdown',
			switcher_dropdown_open: 'hover',
		} );
	} );

	it( 'switcher: a saved hover dropdown is shown as such', async () => {
		mockApi(
			settingsResponse( {
				switcher_layout: 'dropdown',
				switcher_dropdown_open: 'hover',
			} )
		);
		await renderSettings( 'switcher' );
		expect(
			within( appearance() ).getByRole( 'combobox', {
				name: 'Dropdown opens',
			} )
		).toHaveValue( 'hover' );
		const howto = screen.getByRole( 'region', {
			name: 'Add the switcher to your site',
		} );
		expect( howto ).toHaveTextContent(
			'Its dropdown opens the way the theme’s menus do'
		);
	} );

	it( 'switcher: short codes as language names, with the full name kept for assistive technology', async () => {
		mockApi( settingsResponse() );
		await renderSettings( 'switcher' );
		const part = within( appearance() );
		const names = part.getByRole( 'combobox', { name: 'Language names' } );
		expect(
			Array.from( names.options ).map( ( option ) => option.value )
		).toEqual( [ 'native', 'current', 'both', 'code' ] );
		fireEvent.change( names, { target: { value: 'code' } } );
		expect( names.selectedOptions[ 0 ] ).toHaveTextContent(
			'Short code (Ro, En)'
		);
		const links = ownPreview().querySelectorAll(
			'.devorba-switcher__item a'
		);
		expect( links[ 0 ] ).toHaveTextContent( 'Ro' );
		expect( links[ 0 ] ).not.toHaveTextContent( 'Română' );
		// The accessible name starts with the visible text (WCAG 2.5.3).
		expect( links[ 0 ] ).toHaveAttribute( 'aria-label', 'Ro – Română' );
		expect( links[ 0 ] ).toHaveAttribute( 'title', 'Română' );
		expect( links[ 0 ] ).toHaveAttribute( 'lang', 'ro' );
		expect( links[ 1 ] ).toHaveTextContent( 'En' );
		// The WPML-compatible switcher has no such choice.
		expect(
			Array.from(
				within( compat() ).getByRole( 'combobox', {
					name: 'Language names',
				} ).options
			).map( ( option ) => option.value )
		).not.toContain( 'code' );
		const request = await save( fireEvent );
		expect( request.data.switcher_names ).toBe( 'code' );
	} );

	it( 'switcher: short codes that would be the same keep their region', async () => {
		const response = settingsResponse( {
			languages: [ 'pt', 'pt-br' ],
			default_language: 'pt',
		} );
		response.catalog.languages.push(
			{
				code: 'pt',
				name: 'Portuguese (Portugal)',
				native: 'Português',
				locale: 'pt_PT',
				rtl: false,
				flag: '',
			},
			{
				code: 'pt-br',
				name: 'Portuguese (Brazil)',
				native: 'Português do Brasil',
				locale: 'pt_BR',
				rtl: false,
				flag: '',
			}
		);
		mockApi( response );
		await renderSettings( 'switcher' );
		fireEvent.change(
			within( appearance() ).getByRole( 'combobox', {
				name: 'Language names',
			} ),
			{ target: { value: 'code' } }
		);
		const links = ownPreview().querySelectorAll(
			'.devorba-switcher__item a'
		);
		expect(
			Array.from( links ).map( ( a ) => a.textContent.trim() )
		).toEqual( [ 'Pt', 'Pt-BR' ] );
	} );
} );
