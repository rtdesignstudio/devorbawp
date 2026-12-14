/**
 * End-to-end tests of the admin (tests/e2e/), with Playwright, on two WordPress sites that
 * bin/e2e-site.sh rebuilds from scratch on every run (see that script):
 * - latest: the latest WordPress (.dev/e2e, port 8898);
 * - wp65: WordPress 6.5 on PHP 7.4 (.dev/wp65, port 8897), the minimum versions. Every spec runs
 *   there too; wp65.spec.js runs only there.
 *
 * Run with `npx playwright test` (needs `npx playwright install chromium` once).
 */
const path = require( 'path' );
const { defineConfig, devices } = require( '@playwright/test' );

const SITES = {
	// php: the PHP of the site (same defaults as bin/e2e-site.sh), for WP-CLI calls of the tests.
	latest: {
		port: 8898,
		wpPath: path.join( __dirname, '.dev/e2e' ),
		php: process.env.DEVORBA_PHP || 'php',
	},
	wp65: {
		port: 8897,
		wpPath: path.join( __dirname, '.dev/wp65' ),
		php:
			process.env.DEVORBA_PHP74 ||
			'/Applications/MAMP/bin/php/php7.4.33/bin/php',
	},
};

module.exports = defineConfig( {
	testDir: 'tests/e2e',
	outputDir: '.dev/e2e-results',
	// One site per project, shared by its tests: run them one after the other.
	workers: 1,
	fullyParallel: false,
	forbidOnly: true,
	retries: 0,
	timeout: 60 * 1000,
	reporter: [ [ 'list' ] ],
	use: {
		...devices[ 'Desktop Chrome' ],
		viewport: { width: 1440, height: 1000 },
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: Object.entries( SITES ).map( ( [ name, site ] ) => ( {
		name,
		testIgnore: 'wp65' === name ? undefined : /wp65\.spec\.js/,
		metadata: { site: name, wpPath: site.wpPath, php: site.php },
		use: { baseURL: `http://127.0.0.1:${ site.port }` },
	} ) ),
	webServer: Object.entries( SITES ).map( ( [ name, site ] ) => ( {
		command: `bash bin/e2e-site.sh serve ${ name }`,
		url: `http://127.0.0.1:${ site.port }/wp-login.php`,
		// The first run downloads WordPress 6.5.
		timeout: 5 * 60 * 1000,
		reuseExistingServer: false,
		stdout: 'ignore',
		stderr: 'pipe',
	} ) ),
} );
