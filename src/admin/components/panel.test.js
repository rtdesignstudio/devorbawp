/**
 * External dependencies
 */
import { render, screen, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Panel, { PageHeader, classNames } from './panel';

describe( 'Panel', () => {
	it( 'is a region named by its title, with the description and footer', () => {
		render(
			<Panel
				title="Languages"
				titleId="test-title"
				description="Which languages the site has."
				actions={ <button type="button">Add</button> }
				footer={ <button type="button">Save</button> }
			>
				<p>Body</p>
			</Panel>
		);
		const region = screen.getByRole( 'region', { name: 'Languages' } );
		expect( region ).toHaveClass( 'devorba-panel' );
		expect(
			within( region ).getByRole( 'heading', { level: 2 } )
		).toHaveTextContent( 'Languages' );
		expect(
			within( region ).getByText( 'Which languages the site has.' )
		).toHaveClass( 'devorba-panel__description' );
		expect( within( region ).getByText( 'Body' ).parentElement ).toHaveClass(
			'devorba-panel__body'
		);
		expect(
			within( region ).getByRole( 'button', { name: 'Add' } ).parentElement
		).toHaveClass( 'devorba-panel__actions' );
		expect(
			within( region ).getByRole( 'button', { name: 'Save' } ).parentElement
		).toHaveClass( 'devorba-panel__footer' );
	} );

	it( 'without a title: only the body, and no region name', () => {
		const { container } = render(
			<Panel as="div" compact className="extra">
				Body
			</Panel>
		);
		const panel = container.firstChild;
		expect( panel.tagName ).toBe( 'DIV' );
		expect( panel ).toHaveClass(
			'devorba-panel',
			'devorba-panel--compact',
			'extra'
		);
		expect( panel ).not.toHaveAttribute( 'aria-labelledby' );
		expect( screen.queryByRole( 'heading' ) ).not.toBeInTheDocument();
		expect(
			container.querySelector( '.devorba-panel__footer' )
		).not.toBeInTheDocument();
	} );
} );

describe( 'PageHeader', () => {
	it( 'renders the page title, the subtitle and the actions', () => {
		render(
			<PageHeader
				title="Strings"
				subtitle="Texts of the site."
				actions={ <button type="button">Tools</button> }
			/>
		);
		expect(
			screen.getByRole( 'heading', { level: 1, name: 'Strings' } )
		).toBeInTheDocument();
		expect( screen.getByText( 'Texts of the site.' ) ).toHaveClass(
			'devorba-page-header__subtitle'
		);
		expect(
			screen.getByRole( 'button', { name: 'Tools' } ).parentElement
		).toHaveClass( 'devorba-page-header__actions' );
	} );

	it( 'leaves out an empty subtitle and no actions', () => {
		const { container } = render( <PageHeader title="Strings" /> );
		expect(
			container.querySelector( '.devorba-page-header__subtitle' )
		).not.toBeInTheDocument();
		expect(
			container.querySelector( '.devorba-page-header__actions' )
		).not.toBeInTheDocument();
	} );
} );

describe( 'classNames', () => {
	it( 'joins the names and leaves out the empty ones', () => {
		expect( classNames( 'a', false, null, undefined, '', 'b' ) ).toBe(
			'a b'
		);
	} );
} );
