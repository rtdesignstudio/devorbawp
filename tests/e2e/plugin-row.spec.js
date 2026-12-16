/**
 * Plugins screen: the DeVorbaWP row has "Settings" first, "Check for updates" and "View details", which opens
 * WordPress's plugin information window with the sections built from the plugin's own files
 * (no request leaves the site, except the images of the Screenshots tab from the plugin's site).
 */
const { test, expect } = require( './fixtures' );

test( 'the plugin row links to Settings and opens the details window', async ( {
	page,
	loginAs,
	baseURL,
} ) => {
	// Requests the browser sends off the site (the admin bar avatar from Gravatar aside, and the
	// images of the Screenshots tab, loaded from the plugin's own site, as WordPress.org's are).
	const outside = [];
	page.on( 'request', ( request ) => {
		const url = request.url();
		if (
			! url.startsWith( baseURL ) &&
			! /^(data|blob|about):/.test( url ) &&
			! /^https?:\/\/([a-z0-9]+\.)?gravatar\.com\//.test( url ) &&
			! (
				'image' === request.resourceType() &&
				/^https:\/\/devorba\.rt\.md\/assets\/shots\/[a-z0-9-]+\.webp$/.test(
					url
				)
			)
		) {
			outside.push( url );
		}
	} );
	await loginAs( page, 'admin' );
	await page.goto( '/wp-admin/plugins.php' );
	const row = page
		.locator( 'tr[data-plugin="devorbawp/devorbawp.php"]' )
		.first();

	const first = row.locator( '.row-actions a' ).first();
	await expect( first ).toHaveText( 'Settings' );
	await expect( first ).toHaveAttribute(
		'href',
		/admin\.php\?page=devorba-settings$/
	);

	const details = row.getByRole( 'link', {
		name: 'More information about DeVorbaWP',
	} );
	await expect( details ).toHaveText( 'View details' );
	await details.click();

	const frame = page.frameLocator( '#TB_iframeContent' );
	await expect( frame.locator( '#plugin-information-title' ) ).toContainText(
		'DeVorbaWP'
	);
	await expect( frame.locator( '#section-description' ) ).toContainText(
		'DeVorbaWP makes a WordPress site multilingual.'
	);
	const tabs = frame.locator( '#plugin-information-tabs a' );
	await expect( tabs ).toHaveText( [
		'Description',
		'Installation',
		'FAQ',
		'Screenshots',
		'Changelog',
	] );

	await tabs.filter( { hasText: 'FAQ' } ).click();
	await expect( frame.locator( '#section-faq' ) ).toContainText(
		'Does it translate WooCommerce?'
	);
	await tabs.filter( { hasText: 'Changelog' } ).click();
	await expect( frame.locator( '#section-changelog h4' ).first() ).toHaveText(
		/^\d+\.\d+\.\d+ – \d{4}-\d{2}-\d{2}$/
	);

	await frame.locator( '#plugin-information-content' ).waitFor();
	expect( outside ).toEqual( [] );
} );

test( 'clicking Settings opens the DeVorbaWP Settings screen', async ( {
	page,
	loginAs,
} ) => {
	await loginAs( page, 'admin' );
	await page.goto( '/wp-admin/plugins.php' );
	await page
		.locator( 'tr[data-plugin="devorbawp/devorbawp.php"] .row-actions a' )
		.first()
		.click();
	await expect( page ).toHaveURL( /page=devorba-settings/ );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Settings' } )
	).toBeVisible();
} );

test( 'Check for updates reports back on the Plugins screen', async ( {
	page,
	loginAs,
} ) => {
	await loginAs( page, 'admin' );
	await page.goto( '/wp-admin/plugins.php' );
	const links = page.locator(
		'tr[data-plugin="devorbawp/devorbawp.php"] .row-actions a'
	);
	await expect( links.nth( 1 ) ).toHaveText( 'Check for updates' );
	await links.nth( 1 ).click();
	await expect( page ).toHaveURL(
		/\/wp-admin\/plugins\.php\?devorba_update=/
	);
	// Offline: a copy without update keys says so and asks nothing; with the keys, the update
	// server cannot be reached (tests/e2e/mu-plugin.php).
	await expect(
		page.locator( '.notice', {
			hasText: 'DeVorbaWP could not check for updates:',
		} )
	).toContainText( /no update keys|could not be reached/ );
} );

/**
 * Run PHP on the site of the project (WP-CLI eval, on the site's own PHP) and return what it
 * printed, parsed as JSON.
 *
 * @param {Object} testInfo Playwright test info.
 * @param {string} code     PHP code that echoes JSON.
 * @return {*} Decoded output.
 */
function wpJson( testInfo, code ) {
	const { execFileSync } = require( 'child_process' );
	const { php, wpPath } = testInfo.project.metadata;
	const wp = execFileSync( 'which', [ 'wp' ], { encoding: 'utf8' } ).trim();
	return JSON.parse(
		execFileSync( php, [ wp, `--path=${ wpPath }`, 'eval', code ], {
			encoding: 'utf8',
		} )
	);
}

test( 'right after "Updated!" the row still shows View details once', async ( {
	page,
	loginAs,
}, testInfo ) => {
	// An update known to WordPress (the update transient, as after a check), so the row has the
	// "update now" link and core's own "View details". The update itself is answered here (the
	// update-plugin AJAX request): WordPress does not redraw the row, it only changes its version.
	wpJson(
		testInfo,
		`$t = get_site_transient( 'update_plugins' );
		update_option( 'devorba_e2e_saved_update_plugins', $t ? $t : 'none', false );
		$t = $t ? $t : (object) array( 'last_checked' => time(), 'checked' => array(), 'response' => array(), 'no_update' => array(), 'translations' => array() );
		$t->response['devorbawp/devorbawp.php'] = (object) array( 'id' => 'devorba.rt.md/devorbawp', 'slug' => 'devorbawp', 'plugin' => 'devorbawp/devorbawp.php', 'new_version' => '99.0.0', 'url' => 'https://devorba.rt.md/', 'package' => 'https://github.com/rtdesignstudio/devorbawp/releases/download/v99.0.0/devorbawp.zip' );
		unset( $t->no_update['devorbawp/devorbawp.php'] );
		set_site_transient( 'update_plugins', $t );
		echo wp_json_encode( true );`
	);
	try {
		await page.route( '**/wp-admin/admin-ajax.php', async ( route ) => {
			const body = route.request().postData() || '';
			if ( ! /(^|&)action=update-plugin(&|$)/.test( body ) ) {
				return route.continue();
			}
			const version = await page
				.locator( 'tr[data-plugin="devorbawp/devorbawp.php"] .plugin-version-author-uri' )
				.first()
				.innerText();
			return route.fulfill( {
				contentType: 'application/json',
				body: JSON.stringify( {
					success: true,
					data: {
						update: 'plugin',
						slug: 'devorbawp',
						oldVersion: version.match( /Version [^ |]+/ )[ 0 ],
						newVersion: 'Version 99.0.0',
						plugin: 'devorbawp/devorbawp.php',
						pluginName: 'DeVorbaWP',
					},
				} ),
			} );
		} );
		await loginAs( page, 'admin' );
		await page.goto( '/wp-admin/plugins.php' );
		const row = page.locator(
			'tr.active[data-plugin="devorbawp/devorbawp.php"]:not(.plugin-update-tr)'
		);
		const details = row.getByRole( 'link', {
			name: 'More information about DeVorbaWP',
		} );
		await expect( details ).toHaveCount( 1 );

		await page
			.locator( 'tr.plugin-update-tr[data-plugin="devorbawp/devorbawp.php"] .update-link' )
			.click();
		await expect(
			page.locator(
				'tr.plugin-update-tr[data-plugin="devorbawp/devorbawp.php"] .update-message'
			)
		).toContainText( 'Updated!' );
		await expect( row.locator( '.plugin-version-author-uri' ) ).toContainText(
			'Version 99.0.0'
		);
		await expect( details ).toHaveCount( 1 );
	} finally {
		wpJson(
			testInfo,
			`$t = get_option( 'devorba_e2e_saved_update_plugins' );
			if ( 'none' === $t ) { delete_site_transient( 'update_plugins' ); } else { set_site_transient( 'update_plugins', $t ); }
			delete_option( 'devorba_e2e_saved_update_plugins' );
			echo wp_json_encode( true );`
		);
	}
} );
