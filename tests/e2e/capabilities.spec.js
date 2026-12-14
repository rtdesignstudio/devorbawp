/**
 * Review Focus 2: an editor (no manage_options) sees only Strings, gets no way to the settings,
 * and every settings, statistics, tools or import route refuses them.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( './fixtures' );

/**
 * WordPress 7.2+ answers 404 for an admin page not registered for the user (before: 403).
 */
function refusedPageStatus( testInfo ) {
	const source = fs.readFileSync(
		path.join( testInfo.project.metadata.wpPath, 'wp-includes/version.php' ),
		'utf8'
	);
	const [ major, minor ] = source
		.match( /\$wp_version = '(\d+)\.(\d+)/ )
		.slice( 1 )
		.map( Number );
	return major > 7 || ( 7 === major && minor >= 2 ) ? 404 : 403;
}

test( 'editor sees only Texte and gets no settings link', async ( {
	page,
	loginAs,
	allowConsoleError,
}, testInfo ) => {
	const refused = refusedPageStatus( testInfo );
	// The refused requests below answer 403 (the admin pages: 404 on WordPress 7.2+), which the
	// browser logs.
	allowConsoleError( /status of 40[34]/ );
	// The editor's admin is in Romanian (bin/e2e-site.sh).
	await loginAs( page, 'editor' );
	await page.goto( '/wp-admin/admin.php?page=devorba-strings' );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Texte' } )
	).toBeVisible();

	// The DeVorbaWP menu opens on Strings, its only item (WordPress prints no submenu for a
	// single item).
	const menu = page.locator( '#toplevel_page_devorba-strings' );
	await expect( menu ).toBeVisible();
	await expect( menu.locator( '> a' ) ).toHaveAttribute(
		'href',
		/page=devorba-strings$/
	);
	await expect( menu.locator( '.wp-submenu a' ) ).toHaveCount( 0 );
	await expect(
		page.locator(
			'#adminmenu a[href*="page=devorba-settings"], #adminmenu a[href$="page=devorba"]'
		)
	).toHaveCount( 0 );
	// No link to the settings anywhere on the screen.
	await expect(
		page.locator( 'a[href*="page=devorba-settings"]' )
	).toHaveCount( 0 );

	// The pages of the administrators are refused.
	for ( const slug of [ 'devorba', 'devorba-settings', 'devorba-import' ] ) {
		const response = await page.goto(
			`/wp-admin/admin.php?page=${ slug }`
		);
		expect( response.status(), slug ).toBe( refused );
	}

	// And so are their REST routes (with the editor's own nonce).
	await page.goto( '/wp-admin/admin.php?page=devorba-strings' );
	const strings = await page.evaluate( () =>
		window.wp.apiFetch( { path: '/devorba/v1/strings?per_page=1' } )
	);
	const id = strings.items[ 0 ].id;
	const statuses = await page.evaluate( async ( stringId ) => {
		const requests = [
			[ 'GET', '/devorba/v1/settings' ],
			[ 'POST', '/devorba/v1/settings/advanced' ],
			[ 'GET', '/devorba/v1/stats' ],
			[
				'POST',
				'/devorba/v1/strings/scan',
				{ source: 'theme:twentytwentyfive' },
			],
			[ 'GET', '/devorba/v1/strings/po?domain=twentytwentyfive&lang=en' ],
			[ 'DELETE', `/devorba/v1/strings?ids[]=${ stringId }` ],
			[ 'POST', '/devorba/v1/strings/delete', { ids: [ stringId ] } ],
			[ 'GET', '/devorba/v1/import/state' ],
		];
		const out = {};
		for ( const [ method, path, data ] of requests ) {
			const response = await window.wp
				.apiFetch( {
					path,
					method,
					parse: false,
					data: 'POST' === method ? data || {} : undefined,
				} )
				.catch( ( error ) => error );
			out[ `${ method } ${ path.split( '?' )[ 0 ] }` ] = response.status;
		}
		return out;
	}, id );
	for ( const [ route, status ] of Object.entries( statuses ) ) {
		expect( status, route ).toBe( 403 );
	}

	// The string the delete was refused for is still there.
	const after = await page.evaluate(
		( stringId ) =>
			window.wp
				.apiFetch( { path: '/devorba/v1/strings?per_page=100' } )
				.then( ( response ) =>
					response.items.some( ( item ) => item.id === stringId )
				),
		id
	);
	expect( after ).toBe( true );
} );
