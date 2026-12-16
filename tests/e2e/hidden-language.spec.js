/**
 * Hidden languages (0.9.0), on both sites: with ru hidden (`wp devorba language hide ru`),
 * - a visitor asking for /ru/ is sent to / (302);
 * - the core sitemaps and the hreflang links leave ru out;
 * - an administrator still opens /ru/, with the admin bar label and noindex;
 * - turned off in Settings → Languages and saved, /ru/ answers visitors again.
 * ru is always shown again at the end (`wp devorba language show ru`).
 */
const { execFileSync } = require( 'child_process' );
const { test, expect } = require( './fixtures' );

/**
 * Run WP-CLI on the site of the project, on its own PHP (7.4 for wp65).
 *
 * @param {Object}   testInfo Playwright test info.
 * @param {string[]} args     WP-CLI arguments.
 * @return {string} Output.
 */
function wp( testInfo, args ) {
	const { php, wpPath } = testInfo.project.metadata;
	const bin = execFileSync( 'which', [ 'wp' ], { encoding: 'utf8' } ).trim();
	return execFileSync( php, [ bin, `--path=${ wpPath }`, ...args ], {
		encoding: 'utf8',
	} );
}

/**
 * Body of a page fetched as a visitor (no cookies), with its status.
 *
 * @param {import('@playwright/test').APIRequestContext} request Request context.
 * @param {string}                                       path    Path.
 * @return {Promise<{status: number, body: string}>} Status and body.
 */
async function visitor( request, path ) {
	const response = await request.get( path, { maxRedirects: 0 } );
	return { status: response.status(), body: await response.text() };
}

test( 'a hidden language: visitors are redirected, editors see it, Settings shows it again', async ( {
	page,
	request,
	loginAs,
}, testInfo ) => {
	wp( testInfo, [ 'devorba', 'language', 'show', 'ru' ] );
	// Shown: /ru/ answers and the home announces it.
	expect( ( await visitor( request, '/ru/' ) ).status ).toBe( 200 );
	expect( ( await visitor( request, '/' ) ).body ).toContain(
		'hreflang="ru"'
	);

	wp( testInfo, [ 'devorba', 'language', 'hide', 'ru' ] );
	try {
		// A visitor is sent to the default-language home.
		const redirected = await request.get( '/ru/', { maxRedirects: 0 } );
		expect( redirected.status() ).toBe( 302 );
		expect(
			new URL(
				redirected.headers().location,
				testInfo.project.use.baseURL
			).pathname
		).toBe( '/' );

		// Left out of the core sitemaps and of hreflang.
		const index = await visitor( request, '/wp-sitemap.xml' );
		expect( index.status ).toBe( 200 );
		expect( index.body ).not.toContain( '/ru/' );
		const pages = await visitor( request, '/wp-sitemap-posts-page-1.xml' );
		expect( pages.status ).toBe( 200 );
		expect( pages.body ).not.toContain( '/ru/' );
		const home = await visitor( request, '/' );
		expect( home.body ).toContain( 'hreflang="en"' );
		expect( home.body ).not.toContain( 'hreflang="ru"' );

		// An administrator opens it, with the label and noindex.
		await loginAs( page, 'admin' );
		const response = await page.goto( '/ru/' );
		expect( response.status() ).toBe( 200 );
		expect( new URL( page.url() ).pathname ).toBe( '/ru/' );
		await expect(
			page.locator( '#wp-admin-bar-devorba-hidden-language' )
		).toHaveCount( 1 );
		await expect( page.locator( 'meta[name="robots"]' ) ).toHaveAttribute(
			'content',
			/noindex/
		);

		// Settings → Languages: the switch of ru, off and saved, shows it to visitors again.
		await page.goto(
			'/wp-admin/admin.php?page=devorba-settings&section=languages'
		);
		const panel = page.getByRole( 'region', { name: 'Languages' } );
		const toggle = panel.getByRole( 'checkbox', {
			name: 'Hidden from visitors: Русский',
		} );
		await expect( toggle ).toBeChecked();
		await toggle.uncheck();
		await panel.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect(
			page.locator( '.components-snackbar', {
				hasText: 'Settings saved.',
			} )
		).toBeVisible();
		await expect( toggle ).not.toBeChecked();
		expect( ( await visitor( request, '/ru/' ) ).status ).toBe( 200 );
	} finally {
		wp( testInfo, [ 'devorba', 'language', 'show', 'ru' ] );
	}
} );
