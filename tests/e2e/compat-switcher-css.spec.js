/**
 * The stylesheet of the WPML-compatible switcher (assets/compat/wpml-ls.css) on a theme with
 * Bootstrap's element resets: found deformed on the first live migration (0.9.4).
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( './fixtures' );

const css = fs.readFileSync(
	path.join( __dirname, '../../assets/compat/wpml-ls.css' ),
	'utf8'
);
const RESET =
	'ol,ul,dl{margin-top:0;margin-bottom:1rem}ol,ul{padding-left:2rem}a{color:#0095fe;text-decoration:underline}img,svg{vertical-align:top}';

/**
 * A page with the theme's rules and the switcher, the compatibility stylesheet first or last.
 *
 * @param {string}  variant  list-vertical, list-horizontal or dropdown.
 * @param {string}  theme    CSS of the theme.
 * @param {boolean} themeLast Whether the theme's CSS comes after ours.
 */
function html( variant, theme, themeLast ) {
	const sheets = themeLast ? [ css, theme ] : [ theme, css ];
	const item = ( code, inner = '' ) =>
		`<li class="wpml-ls-item wpml-ls-item-${ code } ${
			inner ? 'wpml-ls-current-language' : ''
		}"><a href="#" class="wpml-ls-link ${
			inner ? 'wpml-ls-item-toggle' : ''
		}"><span class="wpml-ls-native">${ code }</span></a>${ inner }</li>`;
	const list =
		'dropdown' === variant
			? item( 'ro', `<ul class="wpml-ls-sub-menu">${ item( 'en' ) }</ul>` )
			: item( 'ro' ) + item( 'en' );
	return `<!doctype html><html><head>${ sheets
		.map( ( s ) => `<style>${ s }</style>` )
		.join(
			''
		) }</head><body><header class="top"><div class="wpml-ls wpml-ls-legacy-${ variant }"><ul>${ list }</ul></div></header></body></html>`;
}

const styles = ( page, selector ) =>
	page.locator( selector ).first().evaluate( ( el ) => {
		const c = window.getComputedStyle( el );
		return {
			padding: c.paddingLeft,
			margin: c.marginBottom,
			line: c.textDecorationLine,
			visibility: c.visibility,
		};
	} );

for ( const variant of [ 'list-vertical', 'list-horizontal', 'dropdown' ] ) {
	for ( const themeLast of [ false, true ] ) {
		test( `compat switcher, ${ variant }: element resets do not deform it (theme ${
			themeLast ? 'last' : 'first'
		})`, async ( { page } ) => {
			await page.setContent( html( variant, RESET, themeLast ) );
			const ul = await styles( page, '.wpml-ls > ul' );
			expect( ul.padding ).toBe( '0px' );
			expect( ul.margin ).toBe( '0px' );
			expect( ( await styles( page, '.wpml-ls a' ) ).line ).toBe( 'none' );
			if ( 'dropdown' === variant ) {
				const sub = page.locator( '.wpml-ls-sub-menu' );
				expect(
					( await styles( page, '.wpml-ls-sub-menu' ) ).padding
				).toBe( '0px' );
				await expect( sub ).toBeHidden();
				await page.locator( '.wpml-ls-item-toggle' ).hover();
				await expect( sub ).toBeVisible();
			}
		} );
	}
}

test( 'compat switcher: a theme rule with a class wins, even printed before ours', async ( {
	page,
} ) => {
	await page.setContent(
		html(
			'list-vertical',
			RESET + '.top a{padding-left:33px;text-decoration:underline}',
			false
		)
	);
	const a = await styles( page, '.wpml-ls a' );
	expect( a.padding ).toBe( '33px' );
	expect( a.line ).toBe( 'underline' );
} );

// Second pilot round of 0.9.5: a theme hides .wpml-ls-item (its menu items); WPML's own two-class
// rule kept the items of the list visible, and so must ours.
for ( const themeLast of [ false, true ] ) {
	test( `compat switcher: a one-class theme rule does not hide the list items (theme ${
		themeLast ? 'last' : 'first'
	})`, async ( { page } ) => {
		await page.setContent(
			html(
				'list-horizontal',
				'.wpml-ls-item{display:none;padding-left:15px}',
				themeLast
			)
		);
		await expect( page.locator( '.wpml-ls-item' ).first() ).toBeVisible();
		expect( ( await styles( page, '.wpml-ls-item' ) ).padding ).toBe(
			'0px'
		);
	} );
}

test( 'compat switcher: a two-class theme rule still hides a list item, even printed before ours', async ( {
	page,
} ) => {
	await page.setContent(
		html( 'list-horizontal', '.top .wpml-ls-item-en{display:none}', false )
	);
	await expect( page.locator( '.wpml-ls-item-en' ) ).toBeHidden();
	await expect( page.locator( '.wpml-ls-item-ro' ) ).toBeVisible();
} );

test( 'compat switcher: the open list is transparent, its links carry the background', async ( {
	page,
} ) => {
	const background = ( selector ) =>
		page
			.locator( selector )
			.first()
			.evaluate(
				( el ) => window.getComputedStyle( el ).backgroundColor
			);
	await page.setContent( html( 'dropdown', RESET, false ) );
	expect( await background( '.wpml-ls-sub-menu' ) ).toBe(
		'rgba(0, 0, 0, 0)'
	);
	expect( await background( '.wpml-ls-sub-menu a' ) ).toBe(
		'rgb(255, 255, 255)'
	);
	await page.setContent(
		html(
			'dropdown',
			'.wpml-ls-legacy-dropdown .wpml-ls-sub-menu a{background-color:#394ad9}',
			false
		)
	);
	expect( await background( '.wpml-ls-sub-menu a' ) ).toBe(
		'rgb(57, 74, 217)'
	);
} );
