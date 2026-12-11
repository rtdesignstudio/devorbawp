/**
 * The DeVorbaWP switcher as a dropdown that opens on hover ([devorba_switcher style="dropdown"
 * open="hover"] on /selector/, tests/e2e/setup.php): the mouse, the keyboard and Escape.
 */
const { test, expect } = require( './fixtures' );

/**
 * The switcher's parts.
 *
 * @param {Object} page Playwright page.
 */
function switcher( page ) {
	const nav = page.locator( 'nav.devorba-switcher--hover' );
	return {
		nav,
		details: nav.locator( 'details' ),
		summary: nav.locator( 'summary' ),
		links: nav.locator( '.devorba-switcher__list a' ),
	};
}

test( 'hover dropdown: opens under the mouse, closes after it leaves; a click keeps it open', async ( {
	page,
} ) => {
	await page.goto( '/selector/' );
	const { details, summary, links } = switcher( page );
	await expect( details ).not.toHaveAttribute( 'open', '' );
	await expect( summary ).toHaveAttribute( 'aria-expanded', 'false' );

	await summary.hover();
	await expect( details ).toHaveAttribute( 'open', '' );
	await expect( summary ).toHaveAttribute( 'aria-expanded', 'true' );
	await expect( links.first() ).toBeVisible();

	// A click on the button of the menu the mouse opened keeps it open; the next one closes it.
	await summary.click();
	await expect( details ).toHaveAttribute( 'open', '' );
	await summary.click();
	await expect( details ).not.toHaveAttribute( 'open', '' );
	// Closed by a click, it stays closed while the mouse is still over it.
	await page.mouse.move( 5, 5 );

	await summary.hover();
	await expect( details ).toHaveAttribute( 'open', '' );
	await page.mouse.move( 5, 5 );
	await expect( details ).not.toHaveAttribute( 'open', '' );
	await expect( summary ).toHaveAttribute( 'aria-expanded', 'false' );

	if ( process.env.DEVORBA_SHOTS && 'latest' === test.info().project.name ) {
		await summary.hover();
		await expect( links.first() ).toBeVisible();
		const box = await page
			.locator( 'nav.devorba-switcher--hover' )
			.boundingBox();
		await page.screenshot( {
			path: '.dev/screens/switcher-dropdown-hover.png',
			clip: {
				x: 0,
				y: Math.max( 0, box.y - 60 ),
				width: 900,
				height: 260,
			},
		} );
	}
} );

test( 'hover dropdown: the keyboard focus opens it, Escape closes it', async ( {
	page,
} ) => {
	await page.goto( '/selector/' );
	const { details, summary, links } = switcher( page );
	// Tab until the switcher's button has the focus.
	for ( let i = 0; i < 40; i++ ) {
		await page.keyboard.press( 'Tab' );
		if (
			await summary.evaluate(
				( el ) => el === el.ownerDocument.activeElement
			)
		) {
			break;
		}
	}
	await expect( summary ).toBeFocused();
	await expect( details ).toHaveAttribute( 'open', '' );
	await expect( summary ).toHaveAttribute( 'aria-expanded', 'true' );

	// Its links are next in the tab order.
	await page.keyboard.press( 'Tab' );
	await expect( links.first() ).toBeFocused();

	await page.keyboard.press( 'Escape' );
	await expect( details ).not.toHaveAttribute( 'open', '' );
	await expect( summary ).toBeFocused();
	await expect( summary ).toHaveAttribute( 'aria-expanded', 'false' );

	// Enter opens it again; leaving it with the keyboard closes it.
	await page.keyboard.press( 'Enter' );
	await expect( details ).toHaveAttribute( 'open', '' );
	await summary.evaluate( ( el ) => el.blur() );
	await expect( details ).not.toHaveAttribute( 'open', '' );
} );

test.describe( 'on a touch screen', () => {
	test.use( { hasTouch: true } );

	test( 'hover dropdown: a tap opens it and another tap closes it', async ( {
		page,
	} ) => {
		await page.goto( '/selector/' );
		const { details, summary } = switcher( page );
		await summary.tap();
		await expect( details ).toHaveAttribute( 'open', '' );
		await expect( summary ).toHaveAttribute( 'aria-expanded', 'true' );
		await summary.tap();
		await expect( details ).not.toHaveAttribute( 'open', '' );
	} );
} );

test( 'hover dropdown: a switcher added after the page loaded works too', async ( {
	page,
} ) => {
	await page.goto( '/selector/' );
	// A copy, as AJAX, a page builder or a popup would add it (without the "ready" mark).
	await page.evaluate( () => {
		const nav = document.querySelector( 'nav.devorba-switcher--hover' );
		const copy = nav.cloneNode( true );
		copy.removeAttribute( 'data-devorba-ready' );
		copy.querySelector( 'summary' ).removeAttribute( 'aria-expanded' );
		copy.id = 'later';
		document.body.appendChild( copy );
	} );
	const nav = page.locator( '#later' );
	const details = nav.locator( 'details' );
	const summary = nav.locator( 'summary' );
	await expect( summary ).toHaveAttribute( 'aria-expanded', 'false' );
	await summary.hover();
	await expect( details ).toHaveAttribute( 'open', '' );
	await expect( summary ).toHaveAttribute( 'aria-expanded', 'true' );
	await page.keyboard.press( 'Escape' );
	await page.mouse.move( 5, 5 );
	await expect( details ).not.toHaveAttribute( 'open', '' );
} );
