/**
 * Test helpers of the Strings screen (imported by the Jest tests only, never by the app).
 */
/* eslint-env jest */

/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import Strings from '../screens/strings';

export const ADMIN = 'http://example.test/wp-admin/';
const FLAGS = 'http://example.test/flags/';

/**
 * The config of an administrator ($canManage) or an editor.
 *
 * @param {boolean} canManage manage_options.
 * @return {Object} window.devorbaAdmin.
 */
export function config( canManage = true ) {
	return {
		screen: 'strings',
		restNamespace: 'devorba/v1',
		canManage,
		canTranslate: true,
		adminUrl: ADMIN,
		flagBase: FLAGS,
		languages: [
			{
				code: 'ro',
				name: 'Romanian',
				native: 'Română',
				flag: `${ FLAGS }ro.svg`,
				isDefault: true,
				prefix: '/',
			},
			{
				code: 'en',
				name: 'English',
				native: 'English',
				flag: `${ FLAGS }gb.svg`,
				isDefault: false,
				prefix: '/en/',
			},
			{
				code: 'ru',
				name: 'Russian',
				native: 'Русский',
				flag: `${ FLAGS }ru.svg`,
				isDefault: false,
				prefix: '/ru/',
			},
		],
	};
}

/**
 * A GET /strings/sources response (shape of DeVorba\Admin\Rest::get_sources()): every group,
 * maybe without sources; translated counts for the non-default languages only.
 *
 * @param {Object|null} lastScan The last scan.
 * @return {Object} Response.
 */
export function sourcesResponse( lastScan = null ) {
	return {
		groups: [
			{
				group: 'theme',
				label: 'Theme',
				sources: [
					{
						id: 'theme:mytheme',
						label: 'Călinești',
						domains: [ 'mytheme' ],
						count: 120,
						translated: { en: 120, ru: 100 },
					},
				],
			},
			{
				group: 'wordpress',
				label: 'WordPress',
				sources: [
					{
						id: 'wordpress:site',
						label: 'Site settings',
						domains: [ 'admin_texts_blogname', 'WP' ],
						count: 12,
						translated: { en: 12, ru: 12 },
					},
				],
			},
			{
				group: 'plugins',
				label: 'Plugins',
				sources: [
					{
						id: 'plugin:contact-form-7/wp-contact-form-7.php',
						label: 'Contact Form 7',
						domains: [ 'contact-form-7' ],
						count: 8,
						translated: { en: 8, ru: 8 },
					},
				],
			},
			{ group: 'other', label: 'Other', sources: [] },
		],
		lastScan,
	};
}

/**
 * A string as GET /strings returns it.
 *
 * @param {number} id           Id.
 * @param {Object} translations lang => value.
 * @return {Object} Item.
 */
export function item( id, translations = {} ) {
	return {
		id,
		domain: 'mytheme',
		context: 'menu',
		value: `Original ${ id }`,
		locations: [ `header.php:${ id }`, `footer.php:${ id }` ],
		translations,
	};
}

/**
 * The query of a GET request, as an object.
 *
 * @param {string} path apiFetch path.
 * @return {Object} Query arguments.
 */
export function queryOf( path ) {
	return Object.fromEntries( new URL( path, 'http://x.test' ).searchParams );
}

/**
 * Mock the REST API.
 *
 * @param {Object}   options
 * @param {Object}   options.sources GET /strings/sources.
 * @param {Function} options.list    ( query ) => GET /strings response (throw to fail).
 * @param {Function} options.save    ( request ) => Promise, for POST /strings/{id}.
 * @param {Function} options.other   ( request ) => Promise, for any other request.
 */
export function mockApi( {
	sources = sourcesResponse(),
	list = () => ( { items: [ item( 1 ), item( 2 ) ], total: 2 } ),
	save = ( request ) =>
		Promise.resolve( {
			...item( Number( request.path.split( '/' ).pop() ) ),
			translations: request.data.translations,
		} ),
	other = () => Promise.resolve( {} ),
} = {} ) {
	apiFetch.mockImplementation( ( request ) => {
		const path = request.path || '';
		if ( path === '/devorba/v1/strings/sources' ) {
			return Promise.resolve( sources );
		}
		if ( path.startsWith( '/devorba/v1/strings?' ) && ! request.method ) {
			// A list that throws answers with a rejection.
			return new Promise( ( resolve ) =>
				resolve( list( queryOf( path ) ) )
			);
		}
		if (
			/^\/devorba\/v1\/strings\/\d+$/.test( path ) &&
			'POST' === request.method
		) {
			return save( request );
		}
		return other( request );
	} );
}

/**
 * The GET /strings requests of the list sent so far (per_page=1 count requests left out).
 *
 * @return {Object[]} Query of each request.
 */
export function listRequests() {
	return apiFetch.mock.calls
		.map( ( call ) => call[ 0 ] )
		.filter(
			( request ) =>
				! request.method &&
				( request.path || '' ).startsWith( '/devorba/v1/strings?' )
		)
		.map( ( request ) => queryOf( request.path ) )
		.filter( ( query ) => '1' !== query.per_page );
}

/**
 * The requests with $method sent so far.
 *
 * @param {string} method HTTP method.
 * @return {Object[]} apiFetch options.
 */
export function requests( method ) {
	return apiFetch.mock.calls
		.map( ( call ) => call[ 0 ] )
		.filter( ( request ) => method === request.method );
}

/**
 * Render the Strings screen at $search and wait for the list (loaded on demand).
 *
 * @param {string} search Query string after page=devorba-strings.
 * @return {Object} render() result.
 */
export async function renderStrings( search = '' ) {
	window.history.replaceState(
		null,
		'',
		`/wp-admin/admin.php?page=devorba-strings${ search }`
	);
	const result = render( <Strings /> );
	await screen.findByRole( 'table' );
	return result;
}

/**
 * The query string of the address bar, as an object.
 *
 * @return {Object} Query arguments.
 */
export function urlQuery() {
	return Object.fromEntries(
		new URLSearchParams( window.location.search ).entries()
	);
}

/**
 * Setup shared by the Strings tests.
 *
 * @param {boolean} canManage manage_options.
 */
export function setup( canManage = true ) {
	beforeEach( () => {
		window.scrollTo = () => {};
		window.HTMLElement.prototype.scrollIntoView = () => {};
		if ( ! window.ResizeObserver ) {
			window.ResizeObserver = class {
				observe() {}
				unobserve() {}
				disconnect() {}
			};
		}
		// jsdom has no matchMedia: a wide screen (the narrow tests replace it).
		window.matchMedia = ( query ) => ( {
			matches: false,
			media: query,
			addEventListener: () => {},
			removeEventListener: () => {},
			addListener: () => {},
			removeListener: () => {},
		} );
		window.devorbaAdmin = config( canManage );
		apiFetch.mockReset();
	} );
	afterEach( () => {
		delete window.devorbaAdmin;
		act( () => {
			select( noticesStore )
				.getNotices()
				.forEach( ( notice ) =>
					dispatch( noticesStore ).removeNotice( notice.id )
				);
		} );
	} );
}
