/**
 * External dependencies
 */
import { render, screen, waitFor, within } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import Overview from './overview';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const ADMIN = 'http://example.test/wp-admin/';

const CONFIG = {
	screen: 'overview',
	restNamespace: 'devorba/v1',
	canManage: true,
	canTranslate: true,
	adminUrl: ADMIN,
	flagBase: 'http://example.test/flags/',
	languages: [
		{
			code: 'ro',
			name: 'Romanian',
			native: 'Română',
			flag: 'http://example.test/flags/ro.svg',
			isDefault: true,
			prefix: '/',
		},
		{
			code: 'en',
			name: 'English',
			native: 'English',
			flag: 'http://example.test/flags/gb.svg',
			isDefault: false,
			prefix: '/en/',
		},
		{
			code: 'ru',
			name: 'Russian',
			native: 'Русский',
			flag: 'http://example.test/flags/ru.svg',
			isDefault: false,
			prefix: '/ru/',
		},
	],
};

/**
 * A GET /stats payload (shape of DeVorba\Admin\Stats::get()).
 *
 * @param {Object} importState Overrides of the import part.
 */
function stats( importState = {} ) {
	return {
		languages: [ 'en', 'ru' ],
		content: [
			{
				kind: 'post_type',
				name: 'page',
				label: 'Pages',
				total: 20,
				translated: { en: 20, ru: 15 },
				link: `${ ADMIN }edit.php?post_type=page`,
			},
			{
				kind: 'post_type',
				name: 'post',
				label: 'Posts',
				total: 30,
				translated: { en: 28, ru: 15 },
				link: `${ ADMIN }edit.php`,
			},
		],
		strings: { total: 200, untranslated: { en: 41, ru: 63 } },
		todo: [
			{
				code: 'content_missing',
				label: '2 items have no translation in English.',
				link: `${ ADMIN }edit.php`,
				lang: 'en',
				count: 2,
			},
			{
				code: 'content_missing',
				label: '20 items have no translation in Russian.',
				link: `${ ADMIN }edit.php?post_type=page`,
				lang: 'ru',
				count: 20,
			},
			{
				code: 'new_strings',
				label: '3 new strings found by the last scan.',
				link: `${ ADMIN }admin.php?page=devorba-strings&new=1`,
				count: 3,
			},
		],
		import: {
			migrated: false,
			migratedAt: 0,
			inProgress: false,
			done: false,
			step: '',
			reportOk: null,
			link: `${ ADMIN }admin.php?page=devorba-import`,
			...importState,
		},
	};
}

beforeEach( () => {
	window.devorbaAdmin = CONFIG;
	apiFetch.mockReset();
} );

afterEach( () => {
	delete window.devorbaAdmin;
} );

describe( 'Overview', () => {
	it( 'renders progress per language from stats', async () => {
		apiFetch.mockResolvedValue( stats() );
		render( <Overview /> );

		const content = await screen.findByRole( 'region', {
			name: 'Translated content',
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/devorba/v1/stats',
		} );

		const bars = within( content ).getAllByRole( 'progressbar' );
		expect( bars ).toHaveLength( 2 );
		// en: 48 of 50, ru: 30 of 50.
		expect( bars[ 0 ] ).toHaveAttribute( 'aria-valuenow', '96' );
		expect( bars[ 0 ] ).toHaveAccessibleName( 'English' );
		expect( bars[ 0 ] ).toHaveAttribute( 'aria-valuetext', '96%' );
		expect( bars[ 1 ] ).toHaveAttribute( 'aria-valuenow', '60' );
		expect( bars[ 1 ] ).toHaveAccessibleName( 'Русский' );
		expect( within( content ).getByText( '96%' ) ).toBeInTheDocument();
		expect( within( content ).getByText( '60%' ) ).toBeInTheDocument();
		// The default language is not a translation target.
		expect( within( content ).queryByText( 'Română' ) ).toBeNull();

		const flags = content.querySelectorAll( 'img.devorba-flag' );
		expect( flags ).toHaveLength( 2 );
		expect( flags[ 0 ] ).toHaveAttribute(
			'src',
			'http://example.test/flags/gb.svg'
		);
		expect( flags[ 0 ] ).toHaveAttribute( 'width', '18' );

		const missing = within( content ).getAllByRole( 'link', {
			name: /See what is missing/,
		} );
		expect( missing[ 0 ] ).toHaveAccessibleName(
			'See what is missing (English)'
		);
		expect( missing[ 1 ] ).toHaveAccessibleName(
			'See what is missing (Русский)'
		);
		expect( missing.map( ( a ) => a.getAttribute( 'href' ) ) ).toEqual( [
			`${ ADMIN }edit.php`,
			`${ ADMIN }edit.php?post_type=page`,
		] );

		const strings = screen.getByRole( 'region', { name: 'Strings' } );
		expect(
			within( strings ).getByText( '41 untranslated strings' )
		).toBeInTheDocument();
		expect(
			within( strings ).getByText( '63 untranslated strings' )
		).toBeInTheDocument();
		expect(
			within( strings ).getByRole( 'link', { name: 'Translate strings' } )
		).toHaveAttribute(
			'href',
			`${ ADMIN }admin.php?page=devorba-strings&status=untranslated&lang=ru`
		);

		const todo = screen.getByRole( 'region', { name: 'To do' } );
		expect(
			within( todo ).getByRole( 'link', {
				name: '3 new strings found by the last scan.',
			} )
		).toHaveAttribute(
			'href',
			`${ ADMIN }admin.php?page=devorba-strings&new=1`
		);
		expect( within( todo ).getAllByRole( 'listitem' ) ).toHaveLength( 3 );
	} );

	it( 'shows the import card only when migrated', async () => {
		apiFetch.mockResolvedValue( stats() );
		const { unmount } = render( <Overview /> );
		await screen.findByRole( 'region', { name: 'Translated content' } );
		expect(
			screen.queryByRole( 'region', { name: 'Import from WPML' } )
		).toBeNull();
		unmount();

		apiFetch.mockResolvedValue(
			stats( {
				migrated: true,
				migratedAt: Date.UTC( 2026, 11, 10, 12 ) / 1000,
				done: true,
				step: 'done',
				reportOk: true,
			} )
		);
		render( <Overview /> );
		const card = await screen.findByRole( 'region', {
			name: 'Import from WPML',
		} );
		expect(
			within( card ).getByText( /Finished, verification passed\./ )
		).toBeInTheDocument();
		expect(
			within( card ).getByRole( 'link', { name: 'See the report' } )
		).toHaveAttribute( 'href', `${ ADMIN }admin.php?page=devorba-import` );
	} );

	it( 'shows a spinner while loading and the error when the stats fail', async () => {
		let reject;
		apiFetch.mockReturnValue(
			new Promise( ( resolve, no ) => {
				reject = no;
			} )
		);
		render( <Overview /> );
		expect(
			screen.getByRole( 'heading', { level: 1, name: 'Overview' } )
		).toBeInTheDocument();
		expect( screen.getByText( 'Loading…' ) ).toBeInTheDocument();
		reject( {
			code: 'rest_forbidden',
			message: 'Sorry, you are not allowed to do that.',
		} );
		await waitFor( () =>
			expect(
				document.querySelector( '.components-notice.is-error' )
			).toHaveTextContent( 'Sorry, you are not allowed to do that.' )
		);
		expect( screen.queryByText( 'Loading…' ) ).toBeNull();
	} );

	it( 'asks to add a language when no language is translated into', async () => {
		apiFetch.mockResolvedValue( {
			...stats(),
			languages: [],
			content: [],
			strings: { total: 0, untranslated: {} },
			todo: [],
		} );
		render( <Overview /> );
		const content = await screen.findByRole( 'region', {
			name: 'Translated content',
		} );
		expect(
			within( content ).getByRole( 'link', { name: 'Add a language' } )
		).toHaveAttribute(
			'href',
			`${ ADMIN }admin.php?page=devorba-settings`
		);
		expect(
			within( screen.getByRole( 'region', { name: 'To do' } ) ).getByText(
				'Nothing to do.'
			)
		).toBeInTheDocument();
	} );
} );
