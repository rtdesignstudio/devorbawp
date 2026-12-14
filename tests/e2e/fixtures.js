/**
 * Shared fixtures of the end-to-end tests.
 *
 * - `loginAs( page, role )` logs in as `admin`, `editor` (admin in Romanian) or `translator`
 *   (author without unfiltered_html, given the strings capability by tests/e2e/mu-plugin.php),
 *   with the passwords bin/e2e-site.sh generated for the site of the project.
 * - Every test fails when the browser logs an error or a warning (the known warnings are
 *   allowed: the `accessibleWhenDisabled` notice of development builds of wp-components, and
 *   WooCommerce's own wc.wcBlocksData dependency notice of its Cart block) or a
 *   page throws, and when PHP logged a notice, warning or error in wp-content/debug.log. A test
 *   that expects a failed request (the browser logs it as an error) allows it with
 *   `allowConsoleError( /pattern/ )`.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const base = require( '@playwright/test' );

const ALLOWED_WARNINGS = [
	/accessibleWhenDisabled/,
	// WooCommerce's own dependency check (WP_DEBUG), raised by its Cart block when the quantity
	// changes, with or without DeVorbaWP (no script of ours reads window.wc).
	/^\[WooCommerce\] An inline or unknown script accessed wc\.wcBlocksData without proper dependency declaration/,
];

/**
 * Users of the site of the current project (bin/e2e-site.sh writes them).
 *
 * @param {Object} testInfo Playwright test info.
 * @return {Object} { admin, editor, translator }: { user, password }.
 */
function users( testInfo ) {
	const file = path.join(
		__dirname,
		'../../.dev',
		`e2e-${ testInfo.project.metadata.site }-users.json`
	);
	return JSON.parse( fs.readFileSync( file, 'utf8' ) );
}

function debugLog( testInfo ) {
	return path.join(
		testInfo.project.metadata.wpPath,
		'wp-content/debug.log'
	);
}

const test = base.test.extend( {
	loginAs: async ( {}, use, testInfo ) => {
		const all = users( testInfo );
		await use( async ( page, role ) => {
			const account = all[ role ];
			await page.goto( '/wp-login.php' );
			await page.locator( '#user_login' ).fill( account.user );
			await page.locator( '#user_pass' ).fill( account.password );
			await Promise.all( [
				page.waitForURL( /\/wp-admin\/?/ ),
				page.locator( '#wp-submit' ).click(),
			] );
		} );
	},

	allowed: async ( {}, use ) => {
		await use( [] );
	},

	allowConsoleError: async ( { allowed }, use ) => {
		await use( ( pattern ) => allowed.push( pattern ) );
	},

	// Automatic: browser console and PHP log of every test.
	guard: [
		async ( { page, allowed }, use, testInfo ) => {
			const problems = [];
			page.on( 'console', ( message ) => {
				const type = message.type();
				if ( 'error' !== type && 'warning' !== type ) {
					return;
				}
				const text = message.text();
				const known = 'warning' === type ? ALLOWED_WARNINGS : allowed;
				if ( known.some( ( re ) => re.test( text ) ) ) {
					return;
				}
				problems.push(
					`console ${ type } on ${ page.url() }: ${ text }`
				);
			} );
			page.on( 'pageerror', ( error ) =>
				problems.push(
					`page error on ${ page.url() }: ${ error.message }`
				)
			);
			const log = debugLog( testInfo );
			const before = fs.existsSync( log ) ? fs.statSync( log ).size : 0;

			await use();

			const after = fs.existsSync( log )
				? fs.readFileSync( log ).subarray( before ).toString( 'utf8' )
				: '';
			base.expect( problems, 'no console error or warning' ).toEqual(
				[]
			);
			base.expect( after, 'no PHP notice in debug.log' ).toBe( '' );
		},
		{ auto: true },
	],
} );

module.exports = { test, expect: base.expect };
