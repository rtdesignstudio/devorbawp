/**
 * External dependencies
 */
import {
	act,
	cleanup,
	fireEvent,
	screen,
	waitFor,
	within,
} from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import {
	item,
	mockApi,
	queryOf,
	renderStrings,
	requests,
	setup,
	urlQuery,
} from './testing';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

setup();

/**
 * The editor panel.
 *
 * @return {Element} Panel.
 */
function panel() {
	return screen.getByRole( 'region', { name: 'Translate the string' } );
}

/**
 * Open a string of the list in the panel.
 *
 * @param {string} original Its original text.
 */
async function open( original ) {
	fireEvent.click( screen.getByRole( 'button', { name: original } ) );
	await waitFor( () => expect( panel() ).toHaveTextContent( original ) );
}

/**
 * Click "Next untranslated" in the panel.
 */
function next() {
	fireEvent.click(
		within( panel() ).getByRole( 'button', { name: 'Next untranslated' } )
	);
}

/**
 * Every GET /strings request sent so far (counts included), as query objects.
 *
 * @return {Object[]} Queries.
 */
function getRequests() {
	return apiFetch.mock.calls
		.map( ( call ) => call[ 0 ] )
		.filter(
			( request ) =>
				! request.method &&
				( request.path || '' ).startsWith( '/devorba/v1/strings?' )
		)
		.map( ( request ) => queryOf( request.path ) );
}

/**
 * A translation field of the panel.
 *
 * @param {RegExp|string} name Its label.
 * @return {Element} Textarea.
 */
function field( name ) {
	return within( panel() ).getByRole( 'textbox', { name } );
}

describe( 'Editor panel', () => {
	it( 'editor: shows the original, its context, every location and a field per language', async () => {
		mockApi( {
			list: () => ( {
				items: [ item( 1, { en: 'One' } ) ],
				total: 1,
			} ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		expect( urlQuery().id ).toBe( '1' );
		expect( panel() ).toHaveTextContent( 'menu' );
		expect( panel() ).toHaveTextContent( 'header.php:1' );
		expect( panel() ).toHaveTextContent( 'footer.php:1' );
		expect( field( 'English' ) ).toHaveValue( 'One' );
		expect( field( 'Русский' ) ).toHaveValue( '' );
		// The default language last, with what its translation does.
		const fields = within( panel() ).getAllByRole( 'textbox' );
		expect( fields[ 2 ] ).toBe( field( /Română/ ) );
		expect( field( /Română/ ) ).toHaveAccessibleDescription(
			'A translation into the default language replaces the original text on pages in that language.'
		);
	} );

	it( "editor: a translation from the plugin's own file is shown as a hint and counts as translated", async () => {
		mockApi( {
			list: () => ( {
				items: [ { ...item( 1 ), own: { ru: 'Принять' } } ],
				total: 1,
			} ),
		} );
		await renderStrings( '&lang=ru' );
		expect(
			screen.getByTitle( 'Русский: translated by its own file' )
		).toBeInTheDocument();
		await open( 'Original 1' );
		expect( field( 'Русский' ) ).toHaveValue( '' );
		expect( field( 'Русский' ) ).toHaveAccessibleDescription(
			'Translated by the plugin or theme’s own file: “Принять”. A translation saved here replaces it.'
		);
	} );

	it( 'editor: a text of unknown language says only "Original", and where it appears', async () => {
		mockApi( {
			list: () => ( {
				items: [
					{
						...item( 1 ),
						domain: 'admin_texts_woocommerce_cod_settings',
						locations: [],
						originalLang: '',
						place: 'WooCommerce → Settings → Payments → Cash on delivery',
					},
					{ ...item( 2 ), originalLang: 'en' },
				],
				total: 2,
			} ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		expect( panel() ).toHaveTextContent( /Original\s*Original 1/ );
		expect( panel() ).not.toHaveTextContent( 'Original (Română)' );
		expect( panel() ).toHaveTextContent(
			'WooCommerce → Settings → Payments → Cash on delivery'
		);
		expect( panel() ).not.toHaveTextContent( 'Not known' );
		await open( 'Original 2' );
		expect( panel() ).toHaveTextContent( 'Original (English)' );
	} );

	it( 'editor: a string without its language is in the default language', async () => {
		mockApi( {
			list: () => ( { items: [ item( 1 ) ], total: 1 } ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		expect( panel() ).toHaveTextContent( 'Original (Română)' );
	} );

	it( 'editor: save sends only changed languages', async () => {
		// The server answers with the string as stored: every translation.
		let stored = { en: 'One' };
		mockApi( {
			list: () => ( {
				items: [ item( 1, stored ), item( 2 ) ],
				total: 2,
			} ),
			save: ( request ) => {
				stored = { ...stored, ...request.data.translations };
				Object.keys( stored ).forEach(
					( code ) => '' === stored[ code ] && delete stored[ code ]
				);
				return Promise.resolve( item( 1, stored ) );
			},
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		fireEvent.change( field( 'Русский' ), {
			target: { value: 'Один' },
		} );
		fireEvent.click(
			within( panel() ).getByRole( 'button', { name: 'Save' } )
		);
		await waitFor( () => expect( requests( 'POST' ) ).toHaveLength( 1 ) );
		const request = requests( 'POST' )[ 0 ];
		expect( request.path ).toBe( '/devorba/v1/strings/1' );
		expect( request.data ).toEqual( { translations: { ru: 'Один' } } );
		// The row now shows the language as translated.
		await waitFor( () =>
			expect(
				screen
					.getByRole( 'button', { name: 'Original 1' } )
					.closest( 'tr' )
			).toHaveTextContent( 'Русский: translated' )
		);
		// Clearing a translation sends it empty (deleted on the server).
		fireEvent.change( field( 'English' ), { target: { value: '' } } );
		fireEvent.click(
			within( panel() ).getByRole( 'button', { name: 'Save' } )
		);
		await waitFor( () => expect( requests( 'POST' ) ).toHaveLength( 2 ) );
		expect( requests( 'POST' )[ 1 ].data ).toEqual( {
			translations: { en: '' },
		} );
		await waitFor( () =>
			expect(
				screen
					.getByRole( 'button', { name: 'Original 1' } )
					.closest( 'tr' )
			).toHaveTextContent( 'English: not translated' )
		);
	} );

	it( 'editor: failed save keeps typed value and shows error', async () => {
		const message =
			'This translation contains a quote or markup that the original text does not have.';
		let fail = {
			code: 'devorba_unsafe_translation',
			message,
			data: { status: 400 },
		};
		mockApi( {
			list: () => ( { items: [ item( 1 ) ], total: 1 } ),
			save: () => Promise.reject( fail ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		fireEvent.change( field( 'Русский' ), {
			target: { value: 'Один <b>' },
		} );
		fireEvent.click(
			within( panel() ).getByRole( 'button', { name: 'Save' } )
		);
		// The server's reason, next to the field, and the text is still there.
		await waitFor( () =>
			expect( field( 'Русский' ) ).toHaveAccessibleDescription(
				expect.stringContaining( message )
			)
		);
		expect( field( 'Русский' ) ).toHaveValue( 'Один <b>' );
		expect( field( 'Русский' ) ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( field( 'English' ) ).not.toHaveAttribute(
			'aria-invalid',
			'true'
		);

		// A dropped connection: a message in the panel, the text kept.
		fail = { code: 'fetch_error', message: 'You are probably offline.' };
		fireEvent.click(
			within( panel() ).getByRole( 'button', { name: 'Save' } )
		);
		await waitFor( () =>
			expect( panel() ).toHaveTextContent( 'You are probably offline.' )
		);
		expect( panel() ).toHaveTextContent(
			'Your translation is still in the field.'
		);
		expect( field( 'Русский' ) ).toHaveValue( 'Один <b>' );
		// Still unsaved: leaving the page asks first.
		const leave = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( leave );
		expect( leave.defaultPrevented ).toBe( true );
	} );

	it( 'editor: a translation that cannot be shown is saved, says why, and the walk stays on it', async () => {
		mockApi( {
			list: () => ( { items: [ item( 1 ), item( 2 ) ], total: 2 } ),
			save: ( request ) =>
				Promise.resolve( {
					...item( 1, request.data.translations ),
					format: { ru: 'unsafe' },
				} ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		fireEvent.change( field( 'Русский' ), { target: { value: '%s %s' } } );
		next();
		await waitFor( () =>
			expect( field( 'Русский' ) ).toHaveAccessibleDescription(
				expect.stringContaining( 'not shown on the site' )
			)
		);
		expect( panel() ).toHaveTextContent( 'Original 1' );
		expect( field( 'Русский' ) ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( screen.getByRole( 'table' ) ).toHaveTextContent(
			'Translation not shown'
		);
		expect( screen.getByRole( 'table' ) ).toHaveTextContent(
			'Русский: translated, but not shown'
		);
		// Typing hides the note about the saved text; the walk goes on when nothing is changed.
		fireEvent.change( field( 'Русский' ), { target: { value: '%s' } } );
		expect( field( 'Русский' ) ).not.toHaveAttribute(
			'aria-invalid',
			'true'
		);
		fireEvent.change( field( 'Русский' ), { target: { value: '%s %s' } } );
		next();
		await waitFor( () =>
			expect( panel() ).toHaveTextContent( 'Original 2' )
		);
	} );

	it( 'editor: a translation that leaves out a placeholder gets a note, not an error', async () => {
		mockApi( {
			list: () => ( {
				items: [
					{ ...item( 1, { ru: 'Один' } ), format: { ru: 'fewer' } },
				],
				total: 1,
			} ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		expect( field( 'Русский' ) ).toHaveAccessibleDescription(
			expect.stringContaining( 'leaves out a placeholder' )
		);
		expect( field( 'Русский' ) ).not.toHaveAttribute(
			'aria-invalid',
			'true'
		);
		expect( screen.getByRole( 'table' ) ).not.toHaveTextContent(
			'Translation not shown'
		);
	} );

	it( 'editor: next untranslated selects the next row and loads next page at the end', async () => {
		mockApi( {
			list: ( query ) => {
				if ( query.after ) {
					// The server's next untranslated string after the given one.
					return '3' === query.after
						? { items: [ item( 5 ) ], total: 1, page: 1 }
						: { items: [], total: 0, page: 1 };
				}
				if ( '1' === query.per_page ) {
					return { items: [], total: 0, page: 1 };
				}
				if ( query.at || '2' === query.page ) {
					return {
						items: [
							item( 4, { ru: 'Четыре' } ),
							item( 5 ),
							item( 6, { ru: 'Шесть' } ),
						],
						total: 53,
						page: 2,
					};
				}
				return {
					items: [ item( 1 ), item( 2, { ru: 'Два' } ), item( 3 ) ],
					total: 53,
					page: 1,
				};
			},
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		// The next row without a Russian translation (2 has one): no request.
		const before = getRequests().length;
		next();
		await waitFor( () => expect( urlQuery().id ).toBe( '3' ) );
		expect( panel() ).toHaveTextContent( 'Original 3' );
		expect( getRequests() ).toHaveLength( before );
		// The end of the page: the server names the next one, then serves its page.
		next();
		await waitFor( () => expect( urlQuery().id ).toBe( '5' ) );
		const sent = getRequests().slice( before );
		expect( sent ).toHaveLength( 2 );
		expect( sent[ 0 ] ).toMatchObject( {
			status: 'untranslated',
			lang: 'ru',
			after: '3',
			per_page: '1',
		} );
		// The page that holds it, in the list as filtered (All).
		expect( sent[ 1 ] ).toMatchObject( { status: 'all', at: '5' } );
		expect( urlQuery().p ).toBe( '2' );
		expect( urlQuery().status ).toBeUndefined();
		expect( panel() ).toHaveTextContent( 'Original 5' );
		// The field of the chosen language is ready for typing.
		await waitFor( () => expect( field( 'Русский' ) ).toHaveFocus() );
		// The very end: two requests at most, then the message.
		const atEnd = getRequests().length;
		next();
		expect(
			await within( panel() ).findByText(
				/Everything in this list is translated into Русский/
			)
		).toBeInTheDocument();
		expect( getRequests().length - atEnd ).toBeLessThanOrEqual( 2 );
	} );

	it( 'editor: next untranslated under the Untranslated filter lands on the page the server says', async () => {
		mockApi( {
			list: ( query ) => {
				if ( query.after ) {
					return { items: [ item( 60 ) ], total: 1, page: 1 };
				}
				if ( query.at ) {
					// Translated strings left the filter: 60 is on page 1 now.
					return {
						items: [ item( 1 ), item( 60 ) ],
						total: 2,
						page: 1,
					};
				}
				return {
					items: [ item( 1 ), item( 3 ) ],
					total: 52,
					page: 1,
				};
			},
		} );
		await renderStrings( '&lang=ru&status=untranslated' );
		await open( 'Original 3' );
		fireEvent.change( field( 'Русский' ), { target: { value: 'Три' } } );
		fireEvent.keyDown( field( 'Русский' ), {
			key: 'Enter',
			ctrlKey: true,
		} );
		await waitFor( () => expect( urlQuery().id ).toBe( '60' ) );
		expect( getRequests().pop() ).toMatchObject( {
			status: 'untranslated',
			at: '60',
		} );
		expect( urlQuery().p ).toBeUndefined();
		expect( urlQuery().status ).toBe( 'untranslated' );
		expect(
			screen.getByRole( 'button', { name: 'Original 60' } )
		).toBeInTheDocument();
	} );

	it( 'editor: under the Translated filter, next untranslated switches to Untranslated', async () => {
		mockApi( {
			list: ( query ) => {
				if ( query.after ) {
					return { items: [ item( 9 ) ], total: 1, page: 1 };
				}
				if ( query.at ) {
					return { items: [ item( 9 ) ], total: 1, page: 1 };
				}
				return {
					items: [ item( 1, { ru: 'Один' } ) ],
					total: 1,
					page: 1,
				};
			},
		} );
		await renderStrings( '&lang=ru&status=translated' );
		await open( 'Original 1' );
		next();
		await waitFor( () => expect( urlQuery().id ).toBe( '9' ) );
		expect( urlQuery().status ).toBe( 'untranslated' );
	} );

	it( 'editor: at the end with skipped strings, offers to start again', async () => {
		mockApi( {
			list: ( query ) => {
				if ( query.after ) {
					return { items: [], total: 0, page: 1 };
				}
				if ( '1' === query.per_page ) {
					return {
						items: [ item( 1 ) ],
						total: 'untranslated' === query.status ? 1 : 0,
						page: 1,
					};
				}
				return { items: [ item( 1 ) ], total: 1, page: 1 };
			},
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		next();
		expect(
			await within( panel() ).findByText(
				/No untranslated strings after this one/
			)
		).toBeInTheDocument();
	} );

	it( 'editor: the Next button saves the changes first, and stays when that fails', async () => {
		let fail = true;
		mockApi( {
			list: () => ( { items: [ item( 1 ), item( 2 ) ], total: 2 } ),
			save: ( request ) =>
				fail
					? Promise.reject( {
							code: 'fetch_error',
							message: 'You are probably offline.',
					  } )
					: Promise.resolve( {
							...item( 1 ),
							translations: request.data.translations,
					  } ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		fireEvent.change( field( 'Русский' ), { target: { value: 'Один' } } );
		next();
		await waitFor( () =>
			expect( panel() ).toHaveTextContent( 'You are probably offline.' )
		);
		expect( urlQuery().id ).toBe( '1' );
		expect( field( 'Русский' ) ).toHaveValue( 'Один' );
		fail = false;
		next();
		await waitFor( () => expect( urlQuery().id ).toBe( '2' ) );
		expect( requests( 'POST' ) ).toHaveLength( 2 );
	} );

	it( 'editor: a failed Ctrl+Enter save stays on the row', async () => {
		mockApi( {
			list: () => ( { items: [ item( 1 ), item( 2 ) ], total: 2 } ),
			save: () =>
				Promise.reject( {
					code: 'rest_cookie_invalid_nonce',
					message: 'Cookie check failed',
				} ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		fireEvent.change( field( 'Русский' ), { target: { value: 'Один' } } );
		fireEvent.keyDown( field( 'Русский' ), {
			key: 'Enter',
			ctrlKey: true,
		} );
		await waitFor( () =>
			expect( panel() ).toHaveTextContent( 'Cookie check failed' )
		);
		expect( urlQuery().id ).toBe( '1' );
		expect( field( 'Русский' ) ).toHaveValue( 'Один' );
	} );

	it( 'editor: drafts survive a row switch and are marked in the list', async () => {
		mockApi( {
			list: () => ( { items: [ item( 1 ), item( 2 ) ], total: 2 } ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		fireEvent.change( field( 'Русский' ), { target: { value: 'Один' } } );
		const row = () =>
			screen
				.getByRole( 'button', { name: 'Original 1' } )
				.closest( 'tr' );
		expect( row() ).toHaveTextContent( 'Unsaved changes' );
		await open( 'Original 2' );
		expect( field( 'Русский' ) ).toHaveValue( '' );
		expect( row() ).toHaveTextContent( 'Unsaved changes' );
		await open( 'Original 1' );
		expect( field( 'Русский' ) ).toHaveValue( 'Один' );
		expect( requests( 'POST' ) ).toHaveLength( 0 );
	} );

	it( 'editor: clicking another row while saving keeps that row open', async () => {
		let resolve;
		mockApi( {
			list: () => ( {
				items: [ item( 1 ), item( 2 ), item( 3 ) ],
				total: 3,
			} ),
			save: () =>
				new Promise( ( done ) => {
					resolve = () =>
						done( { ...item( 1 ), translations: { ru: 'Один' } } );
				} ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		fireEvent.change( field( 'Русский' ), { target: { value: 'Один' } } );
		fireEvent.keyDown( field( 'Русский' ), {
			key: 'Enter',
			ctrlKey: true,
		} );
		await waitFor( () => expect( requests( 'POST' ) ).toHaveLength( 1 ) );
		await open( 'Original 3' );
		await act( async () => resolve() );
		// The save went through, but the walk does not take the editor away from row 3.
		await waitFor( () =>
			expect(
				screen
					.getByRole( 'button', { name: 'Original 1' } )
					.closest( 'tr' )
			).toHaveTextContent( 'Русский: translated' )
		);
		expect( urlQuery().id ).toBe( '3' );
	} );

	it( 'editor: a failed load of the next string says so, even with no string open', async () => {
		mockApi( {
			list: ( query ) => {
				if ( query.after || '1' === query.per_page ) {
					throw {
						code: 'fetch_error',
						message: 'You are probably offline.',
					};
				}
				return { items: [ item( 1, { ru: 'Один' } ) ], total: 1 };
			},
		} );
		await renderStrings( '&lang=ru' );
		fireEvent.click(
			within( panel() ).getByRole( 'button', {
				name: 'Start with the first untranslated',
			} )
		);
		expect(
			await within( panel() ).findByText(
				/The next untranslated string could not be loaded: You are probably offline./
			)
		).toBeInTheDocument();
		expect( panel() ).not.toHaveTextContent( 'Not saved' );
	} );

	it( 'editor: an emptied field says the translation will be removed', async () => {
		mockApi( {
			list: () => ( { items: [ item( 1, { en: 'One' } ) ], total: 1 } ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		fireEvent.change( field( 'English' ), { target: { value: '' } } );
		expect( field( 'English' ) ).toHaveAccessibleDescription(
			'Empty: the translation will be removed when you save.'
		);
		// Save stays reachable by keyboard while it cannot be used.
		fireEvent.change( field( 'English' ), { target: { value: 'One' } } );
		expect(
			within( panel() ).getByRole( 'button', { name: 'Save' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'editor: a row opened while the next page loads stays open', async () => {
		let release;
		mockApi( {
			list: ( query ) => {
				if ( query.after ) {
					return { items: [ item( 60 ) ], total: 1, page: 1 };
				}
				if ( query.at ) {
					// The page of 60 arrives after the editor opened another row.
					return new Promise( ( done ) => {
						release = () =>
							done( {
								items: [ item( 60 ) ],
								total: 51,
								page: 2,
							} );
					} );
				}
				return { items: [ item( 1 ), item( 2 ) ], total: 51, page: 1 };
			},
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 2' );
		next();
		await waitFor( () => expect( release ).toBeDefined() );
		await open( 'Original 1' );
		await act( async () => release() );
		expect( urlQuery().id ).toBe( '1' );
		expect( urlQuery().p ).toBeUndefined();
		expect( panel() ).toHaveTextContent( 'Original 1' );
		expect(
			screen.getByRole( 'button', { name: 'Original 2' } )
		).toBeInTheDocument();
	} );

	it( 'editor: "Go to the first one" leaves a row opened meanwhile open', async () => {
		let release;
		mockApi( {
			list: ( query ) => {
				if ( query.after ) {
					return { items: [], total: 0, page: 1 };
				}
				if ( query.at ) {
					return new Promise( ( done ) => {
						release = () =>
							done( {
								items: [ item( 70 ) ],
								total: 51,
								page: 2,
							} );
					} );
				}
				if ( '1' === query.per_page ) {
					return { items: [ item( 70 ) ], total: 1, page: 1 };
				}
				return { items: [ item( 1 ), item( 2 ) ], total: 51, page: 1 };
			},
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 2' );
		next();
		fireEvent.click(
			await within( panel() ).findByRole( 'button', {
				name: 'Go to the first one',
			} )
		);
		await waitFor( () => expect( release ).toBeDefined() );
		await open( 'Original 1' );
		await act( async () => release() );
		expect( urlQuery().id ).toBe( '1' );
		expect( urlQuery().p ).toBeUndefined();
		expect( panel() ).toHaveTextContent( 'Original 1' );
	} );

	it( 'editor: a filter changed while the next page loads is kept', async () => {
		let release;
		mockApi( {
			list: ( query ) => {
				if ( query.after ) {
					return { items: [ item( 60 ) ], total: 1, page: 1 };
				}
				if ( query.at ) {
					return new Promise( ( done ) => {
						release = () =>
							done( {
								items: [ item( 60 ) ],
								total: 51,
								page: 2,
							} );
					} );
				}
				return { items: [ item( 1 ), item( 2 ) ], total: 51, page: 1 };
			},
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 2' );
		next();
		await waitFor( () => expect( release ).toBeDefined() );
		fireEvent.change( screen.getByRole( 'searchbox' ), {
			target: { value: 'Orig' },
		} );
		await waitFor( () => expect( urlQuery().s ).toBe( 'Orig' ) );
		const id = urlQuery().id;
		await act( async () => release() );
		expect( urlQuery().s ).toBe( 'Orig' );
		expect( urlQuery().id ).toBe( id );
		expect( urlQuery().p ).toBeUndefined();
	} );

	it( 'editor: Ctrl+Enter saves and moves on', async () => {
		mockApi( {
			list: () => ( {
				items: [ item( 1 ), item( 2 ) ],
				total: 2,
			} ),
		} );
		await renderStrings( '&lang=ru' );
		await open( 'Original 1' );
		fireEvent.change( field( 'Русский' ), {
			target: { value: 'Один' },
		} );
		fireEvent.keyDown( field( 'Русский' ), {
			key: 'Enter',
			ctrlKey: true,
		} );
		await waitFor( () => expect( urlQuery().id ).toBe( '2' ) );
		expect( requests( 'POST' )[ 0 ].data ).toEqual( {
			translations: { ru: 'Один' },
		} );
	} );

	it( 'panel: sticky only while it fits in the window', async () => {
		mockApi();
		await renderStrings( '&lang=ru' );
		const panel = screen.getByRole( 'region', {
			name: 'Translate the string',
		} );
		// jsdom lays nothing out: a 0px panel fits.
		expect( panel ).toHaveClass( 'is-sticky' );
		cleanup();
		const height = jest
			.spyOn( window.HTMLElement.prototype, 'offsetHeight', 'get' )
			.mockReturnValue( window.innerHeight + 200 );
		await renderStrings( '&lang=ru' );
		expect(
			screen.getByRole( 'region', { name: 'Translate the string' } )
		).not.toHaveClass( 'is-sticky' );
		height.mockRestore();
	} );
} );
