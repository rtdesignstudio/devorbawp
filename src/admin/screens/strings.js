/**
 * The Strings screen: sources on the left, the list of strings in the middle, the editor panel on
 * the right (a modal on narrow screens), and the Tools menu for administrators. The state lives in
 * the URL (see strings/state.js), so links from the Overview land on their filter and Back returns
 * to the previous place.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Modal,
	Notice,
	SearchControl,
	SelectControl,
	SnackbarList,
	Spinner,
	// Still experimental in @wordpress/components, and present in WordPress 6.5.
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalConfirmDialog as ConfirmDialog,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import { adminPage, getConfig, languageName } from '../store';
import SourcesPanel from '../strings/sources-panel';
import EditorPanel, { changedTranslations } from '../strings/editor-panel';
import ToolsMenu from '../strings/tools-menu';
import { PageHeader } from '../components/panel';
import DisplayMenu from '../strings/display-menu';
import {
	DEFAULT_LAYOUT,
	MAX_SEARCH,
	PER_PAGE,
	allSources,
	defaultLanguage,
	formatStatus,
	initialLanguage,
	isTranslated,
	listPath,
	readQuery,
	restPath,
	sourceNumbers,
	targetLanguages,
	writeQuery,
} from '../strings/state';

/**
 * Typing pause before a search is sent (ms).
 */
const SEARCH_DELAY = 300;

/**
 * Width below which the editor panel opens as a modal.
 */
const NARROW = '(max-width: 959px)';

/**
 * Load the list (DataViews), split from the main bundle.
 *
 * @return {Promise} The module.
 */
function loadList() {
	return import( /* webpackChunkName: "strings-list" */ '../strings/list' );
}

/**
 * Whether the window is narrower than NARROW.
 *
 * @return {boolean} Narrow.
 */
function useNarrow() {
	const query = useMemo(
		() =>
			'undefined' !== typeof window && window.matchMedia
				? window.matchMedia( NARROW )
				: null,
		[]
	);
	const [ narrow, setNarrow ] = useState( !! query && query.matches );
	useEffect( () => {
		if ( ! query ) {
			return;
		}
		const listener = () => setNarrow( query.matches );
		query.addEventListener( 'change', listener );
		return () => query.removeEventListener( 'change', listener );
	}, [ query ] );
	return narrow;
}

/**
 * Snackbars of the notices store (save confirmations).
 */
function Snackbars() {
	const notices = useSelect(
		( select ) => select( noticesStore ).getNotices(),
		[]
	);
	const { removeNotice } = useDispatch( noticesStore );
	const snackbars = useMemo(
		() => notices.filter( ( notice ) => 'snackbar' === notice.type ),
		[ notices ]
	);
	return (
		<SnackbarList
			className="devorba-strings__snackbars"
			notices={ snackbars }
			onRemove={ removeNotice }
		/>
	);
}

/**
 * The status filters, with their numbers.
 *
 * @param {Object}      props
 * @param {string}      props.current  Chosen status.
 * @param {Object|null} props.counts   { all, untranslated, translated } (null: unknown yet).
 * @param {number}      props.unsafe   Translations of the language that are not shown; the filter for
 *                                     them is offered only when there are any.
 * @param {Function}    props.onSelect Called with a status.
 */
function StatusFilter( { current, counts, unsafe, onSelect } ) {
	const choices = [
		[ 'all', __( 'All', 'devorba' ) ],
		[ 'untranslated', __( 'Untranslated', 'devorba' ) ],
		[ 'translated', __( 'Translated', 'devorba' ) ],
	];
	if ( unsafe || 'unsafe' === current ) {
		choices.push( [ 'unsafe', __( 'Not shown', 'devorba' ) ] );
	}
	const numbers = { ...( counts || {} ), unsafe };
	return (
		<div
			className="devorba-segmented devorba-strings__status"
			role="group"
			aria-label={ __( 'Status', 'devorba' ) }
		>
			{ choices.map( ( [ status, label ] ) => (
				<Button
					key={ status }
					className="devorba-segmented__item"
					variant="tertiary"
					isPressed={ status === current }
					onClick={ () => onSelect( status ) }
				>
					{ label }
					{ undefined !== numbers[ status ] && ' ' }
					{ undefined !== numbers[ status ] && (
						<span className="devorba-segmented__count devorba-strings__count">
							{ numbers[ status ] }
						</span>
					) }
				</Button>
			) ) }
		</div>
	);
}

/**
 * The Strings screen.
 */
export default function Strings() {
	const canManage = !! getConfig().canManage;
	const langs = useMemo( () => targetLanguages(), [] );
	const narrow = useNarrow();
	const { createSuccessNotice } = useDispatch( noticesStore );

	// The page size is part of the state (it shapes the requests) but not of the address.
	const [ query, setQuery ] = useState( () => ( {
		...readQuery(),
		perPage: PER_PAGE,
	} ) );
	const queryRef = useRef( query );
	queryRef.current = query;

	const [ sources, setSources ] = useState( null );
	const [ sourcesError, setSourcesError ] = useState( null );
	const [ sourcesRevision, setSourcesRevision ] = useState( 0 );
	const [ list, setList ] = useState( {
		key: '',
		items: [],
		total: 0,
		error: null,
	} );
	const listRef = useRef( list );
	listRef.current = list;
	const [ listLoading, setListLoading ] = useState( false );
	const [ revision, setRevision ] = useState( 0 );
	const revisionRef = useRef( revision );
	revisionRef.current = revision;
	const [ fetchedCounts, setFetchedCounts ] = useState( null );
	const [ Table, setTable ] = useState( null );
	const [ tableFailed, setTableFailed ] = useState( false );
	const [ searchText, setSearchText ] = useState( query.s );
	const [ cached, setCached ] = useState( null );
	const [ drafts, setDrafts ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ walking, setWalking ] = useState( false );
	const [ done, setDone ] = useState( null );
	const [ walkError, setWalkError ] = useState( '' );
	const [ focusKey, setFocusKey ] = useState( 0 );
	const [ selection, setSelection ] = useState( [] );
	const [ deleting, setDeleting ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ scanSeen, setScanSeen ] = useState( false );
	const [ layout, setLayout ] = useState( DEFAULT_LAYOUT );

	/**
	 * Change the state and the address bar.
	 *
	 * @param {Object}  patch State changes.
	 * @param {boolean} push  New history entry.
	 */
	const update = useCallback( ( patch, push = true ) => {
		const next = { ...queryRef.current, ...patch };
		queryRef.current = next;
		writeQuery( next, push );
		setQuery( next );
	}, [] );

	// Back and Forward.
	useEffect( () => {
		const restore = () => {
			const next = {
				...readQuery(),
				perPage: queryRef.current.perPage,
			};
			queryRef.current = next;
			setQuery( next );
			setSearchText( next.s );
			setDone( null );
		};
		window.addEventListener( 'popstate', restore );
		return () => window.removeEventListener( 'popstate', restore );
	}, [] );

	// The list component (DataViews), loaded on demand.
	useEffect( () => {
		let live = true;
		loadList().then(
			( module ) => live && setTable( () => module.default ),
			() => live && setTableFailed( true )
		);
		return () => {
			live = false;
		};
	}, [] );

	// The sources, their numbers and the last scan.
	useEffect( () => {
		let live = true;
		apiFetch( { path: restPath( '/strings/sources' ) } ).then(
			( response ) => {
				if ( live ) {
					setSources( response );
					setSourcesError( null );
				}
			},
			( error ) => live && setSourcesError( error || {} )
		);
		return () => {
			live = false;
		};
	}, [ sourcesRevision ] );

	const groups = useMemo(
		() => ( sources && sources.groups ) || [],
		[ sources ]
	);

	// Without a valid language in the URL: the first one with untranslated strings.
	useEffect( () => {
		if ( sources && ! langs.includes( query.lang ) && langs.length ) {
			update( { lang: initialLanguage( groups ) }, false );
		}
	}, [ sources, groups, langs, query.lang, update ] );

	const ready = !! sources && langs.includes( query.lang );
	const listKey = ready
		? `${ listPath( query, query.p ) }#${ revision }`
		: '';

	// One page of strings.
	useEffect( () => {
		if ( ! listKey || listRef.current.key === listKey ) {
			return;
		}
		let live = true;
		setListLoading( true );
		apiFetch( { path: listPath( queryRef.current, queryRef.current.p ) } )
			.then(
				( response ) =>
					live &&
					setList( {
						key: listKey,
						items: ( response && response.items ) || [],
						total: ( response && response.total ) || 0,
						error: null,
					} ),
				( error ) =>
					live &&
					setList( {
						key: listKey,
						items: [],
						total: 0,
						error: error || {},
					} )
			)
			.finally( () => live && setListLoading( false ) );
		return () => {
			live = false;
		};
	}, [ listKey ] );

	// A page past the end (a stale link, the last rows deleted): the last page instead.
	useEffect( () => {
		const last = Math.max( 1, Math.ceil( list.total / query.perPage ) );
		if (
			list.key &&
			! list.error &&
			! list.items.length &&
			query.p > last
		) {
			update( { p: last }, false );
		}
	}, [ list, query.p, query.perPage, update ] );

	// The numbers of the status filters: from the sources when they say it, else from the server.
	// The sources count the strings shown on the site only (admin-only ones aside).
	const derived =
		ready && ! query.s && ! query.isNew && 'front' === query.where
			? sourceNumbers( groups, query.source, query.lang )
			: null;
	const countsKey =
		ready && ! derived
			? `${ listPath( { ...query, status: 'all' }, 1, {
					perPage: 1,
			  } ) }#${ revision }`
			: '';
	useEffect( () => {
		if ( ! countsKey ) {
			return;
		}
		let live = true;
		setFetchedCounts( null );
		const count = ( status ) =>
			apiFetch( {
				path: listPath( queryRef.current, 1, { status, perPage: 1 } ),
			} ).then( ( response ) => ( response && response.total ) || 0 );
		Promise.all( [ count( 'untranslated' ), count( 'translated' ) ] ).then(
			( [ untranslated, translated ] ) =>
				live &&
				setFetchedCounts( {
					all: untranslated + translated,
					untranslated,
					translated,
				} ),
			() => {}
		);
		return () => {
			live = false;
		};
	}, [ countsKey ] );
	let counts = null;
	if ( derived ) {
		counts = {
			all: derived.count,
			translated: derived.translated,
			untranslated: Math.max( 0, derived.count - derived.translated ),
		};
	} else if ( countsKey ) {
		counts = fetchedCounts;
	}

	// The search, sent after a pause in typing.
	useEffect( () => {
		if ( searchText === queryRef.current.s ) {
			return;
		}
		const timer = setTimeout( () => {
			setSelection( [] );
			setDone( null );
			update( { s: searchText, p: 1 }, false );
		}, SEARCH_DELAY );
		return () => clearTimeout( timer );
	}, [ searchText, update ] );

	const current =
		list.items.find( ( item ) => item.id === query.id ) ||
		( cached && cached.id === query.id ? cached : null );
	const draft = current && drafts[ current.id ];
	const unsaved = useMemo(
		() =>
			Object.keys( drafts )
				.filter(
					( id ) =>
						Object.keys(
							changedTranslations(
								drafts[ id ].item,
								drafts[ id ].values
							)
						).length > 0
				)
				.map( Number ),
		[ drafts ]
	);
	const dirty = unsaved.length > 0;

	// Unsaved translations: leaving the page asks first.
	useEffect( () => {
		if ( ! dirty ) {
			return;
		}
		const warn = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	/**
	 * A filter changed: back to the first page, nothing selected.
	 *
	 * @param {Object} patch State changes.
	 */
	const filter = ( patch ) => {
		setSelection( [] );
		setDone( null );
		update( { ...patch, p: 1 }, true );
	};

	/**
	 * Open a string in the panel.
	 *
	 * @param {Object}  item  A string.
	 * @param {boolean} focus Focus the chosen language's field.
	 */
	const open = useCallback(
		( item, focus = true ) => {
			setCached( item );
			setDone( null );
			setWalkError( '' );
			update( { id: item.id }, false );
			if ( focus ) {
				setFocusKey( ( key ) => key + 1 );
			}
		},
		[ update ]
	);

	const close = () => {
		setCached( null );
		update( { id: 0 }, false );
	};

	/**
	 * Put a saved string in the list and in the numbers of its source.
	 *
	 * @param {Object} before The string before saving.
	 * @param {Object} after  The string as saved.
	 */
	const applySaved = ( before, after ) => {
		setList( ( previous ) => ( {
			...previous,
			items: previous.items.map( ( item ) =>
				item.id === after.id ? after : item
			),
		} ) );
		setCached( ( previous ) =>
			previous && previous.id === after.id ? after : previous
		);
		const owner = allSources( groups ).find( ( source ) =>
			( source.domains || [] ).includes( before.domain )
		);
		const changes = {};
		langs
			.filter( ( code ) => code !== defaultLanguage() )
			.forEach( ( code ) => {
				const delta =
					Number( isTranslated( after, code ) ) -
					Number( isTranslated( before, code ) );
				if ( delta ) {
					changes[ code ] = delta;
				}
			} );
		if ( owner && Object.keys( changes ).length ) {
			setSources( ( previous ) => ( {
				...previous,
				groups: previous.groups.map( ( group ) => ( {
					...group,
					sources: group.sources.map( ( source ) => {
						if ( source.id !== owner.id ) {
							return source;
						}
						const translated = { ...source.translated };
						Object.keys( changes ).forEach( ( code ) => {
							translated[ code ] =
								( translated[ code ] || 0 ) + changes[ code ];
						} );
						return { ...source, translated };
					} ),
				} ) ),
			} ) );
		}
		if ( countsKey ) {
			const lang = queryRef.current.lang;
			const delta =
				Number( isTranslated( after, lang ) ) -
				Number( isTranslated( before, lang ) );
			setFetchedCounts( ( previous ) =>
				previous && delta
					? {
							...previous,
							translated: previous.translated + delta,
							untranslated: previous.untranslated - delta,
					  }
					: previous
			);
		}
	};

	/**
	 * Save the changed languages of the open string.
	 *
	 * @return {Promise<boolean>} Whether the editor may move on: saved (or nothing changed), and no
	 *                            saved translation needs a correction to be shown.
	 */
	const save = () => {
		const item = current;
		if ( ! item ) {
			return Promise.resolve( false );
		}
		const values = ( drafts[ item.id ] && drafts[ item.id ].values ) || {};
		const changed = changedTranslations( item, values );
		if ( ! Object.keys( changed ).length ) {
			return Promise.resolve( true );
		}
		setSaving( true );
		setErrors( ( previous ) => ( { ...previous, [ item.id ]: null } ) );
		return apiFetch( {
			path: restPath( `/strings/${ item.id }` ),
			method: 'POST',
			data: { translations: changed },
		} )
			.then(
				( saved ) => {
					applySaved( item, saved );
					// The number of translations that are not shown changed.
					const wasUnsafe = Object.keys( changed ).filter(
						( code ) => 'unsafe' === formatStatus( item, code )
					);
					const isUnsafe = Object.keys( changed ).filter(
						( code ) => 'unsafe' === formatStatus( saved, code )
					);
					if ( wasUnsafe.join() !== isUnsafe.join() ) {
						setSourcesRevision( ( value ) => value + 1 );
					}
					setDrafts( ( previous ) => {
						const entry = previous[ item.id ];
						if ( ! entry ) {
							return previous;
						}
						const left = { ...entry.values };
						Object.keys( changed ).forEach( ( code ) => {
							if ( left[ code ] === changed[ code ] ) {
								delete left[ code ];
							}
						} );
						return {
							...previous,
							[ item.id ]: { item: saved, values: left },
						};
					} );
					createSuccessNotice(
						isUnsafe.length
							? __(
									'Translation saved, but it is not shown on the site: see the note under the field.',
									'devorba'
							  )
							: __( 'Translation saved.', 'devorba' ),
						{
							type: 'snackbar',
						}
					);
					return ! isUnsafe.length;
				},
				( error ) => {
					setErrors( ( previous ) => ( {
						...previous,
						[ item.id ]: {
							message: error && error.message,
							code: error && error.code,
							langs: Object.keys( changed ),
						},
					} ) );
					return false;
				}
			)
			.finally( () => setSaving( false ) );
	};

	/**
	 * Show $item in the list as filtered by $status: the server serves the page that holds it
	 * (GET /strings?at=), which becomes the current page; then open it. Nothing changes when the
	 * editor opened another string, or changed the filter or the page, while the request ran:
	 * what they chose stays.
	 *
	 * @param {Object} item   A string.
	 * @param {string} status Status filter to show it in.
	 * @param {Object} origin Screen state the move starts from (default: the current one).
	 * @return {Promise<boolean>} Whether the string was shown.
	 */
	const jumpTo = async ( item, status, origin = queryRef.current ) => {
		const before = origin;
		const target = { ...before, status };
		const response = await apiFetch( {
			path: listPath( target, 1, { at: item.id } ),
		} );
		const now = queryRef.current;
		if (
			now.id !== before.id ||
			listPath( now, now.p ) !== listPath( before, before.p )
		) {
			return false;
		}
		const page = ( response && response.page ) || 1;
		listRef.current = {
			key: `${ listPath( target, page ) }#${ revisionRef.current }`,
			items: ( response && response.items ) || [],
			total: ( response && response.total ) || 0,
			error: null,
		};
		setList( listRef.current );
		setSelection( [] );
		update(
			{ p: page, status },
			page !== before.p || status !== before.status
		);
		open(
			listRef.current.items.find( ( row ) => row.id === item.id ) || item
		);
		return true;
	};

	/**
	 * Open the next string without a translation in the chosen language, in the list order:
	 * further down the page without a request, else the one the server finds after the page
	 * (GET /strings?status=untranslated&after=, one string), shown on its page (?at=). Two
	 * requests at most; at the end, say that everything is done.
	 *
	 * @param {Object}  options
	 * @param {boolean} options.save Save the open string first (moves on only when saved).
	 */
	const goNext = async ( { save: saveFirst = false } = {} ) => {
		// The string the walk starts from: opening another one meanwhile ends the walk.
		const startId = queryRef.current.id;
		if ( saveFirst && ! ( await save() ) ) {
			return;
		}
		if ( queryRef.current.id !== startId ) {
			return;
		}
		const state = queryRef.current;
		const lang = state.lang;
		const { items } = listRef.current;
		const index = items.findIndex( ( item ) => item.id === state.id );
		setWalkError( '' );
		setDone( null );
		const nextOnPage = items
			.slice( index + 1 )
			.find( ( item ) => ! isTranslated( item, lang ) );
		if ( nextOnPage ) {
			open( nextOnPage );
			return;
		}
		const after = items.length ? items[ items.length - 1 ].id : state.id;
		const untranslated = { ...state, status: 'untranslated' };
		const first = () =>
			apiFetch( { path: listPath( untranslated, 1, { perPage: 1 } ) } );
		setWalking( true );
		try {
			const found = after
				? await apiFetch( {
						path: listPath( untranslated, 1, {
							perPage: 1,
							after,
						} ),
				  } )
				: await first();
			if ( queryRef.current.id !== startId ) {
				return;
			}
			const nextItem = ( ( found && found.items ) || [] )[ 0 ];
			if ( nextItem ) {
				// Translated would not show it: the walk goes on in Untranslated.
				await jumpTo(
					nextItem,
					[ 'translated', 'unsafe' ].includes( state.status )
						? 'untranslated'
						: state.status,
					state
				);
				return;
			}
			const left = after ? await first() : found;
			const remaining = ( left && left.total ) || 0;
			const firstLeft = ( ( left && left.items ) || [] )[ 0 ];
			if ( ! remaining || ! firstLeft ) {
				setDone( {
					message: sprintf(
						/* translators: %s: a language name. */
						__(
							'Everything in this list is translated into %s. Choose another source or language to go on.',
							'devorba'
						),
						languageName( lang )
					),
				} );
				return;
			}
			setDone( {
				message: sprintf(
					/* translators: 1: number of strings, 2: a language name. */
					_n(
						'No untranslated strings after this one. %1$d string of this list is still not translated into %2$s.',
						'No untranslated strings after this one. %1$d strings of this list are still not translated into %2$s.',
						remaining,
						'devorba'
					),
					remaining,
					languageName( lang )
				),
				actions: [
					{
						label: __( 'Go to the first one', 'devorba' ),
						onClick: () =>
							jumpTo(
								firstLeft,
								[ 'translated', 'unsafe' ].includes(
									state.status
								)
									? 'untranslated'
									: state.status
							).catch( ( error ) =>
								setWalkError(
									( error && error.message ) ||
										__(
											'Check your connection and try again.',
											'devorba'
										)
								)
							),
					},
				],
			} );
		} catch ( error ) {
			setWalkError(
				( error && error.message ) ||
					__( 'Check your connection and try again.', 'devorba' )
			);
		} finally {
			setWalking( false );
		}
	};

	const reload = () => {
		setRevision( ( value ) => value + 1 );
		setSourcesRevision( ( value ) => value + 1 );
	};

	const viewNew = () => {
		setNotice( null );
		setScanSeen( true );
		filter( { isNew: true, source: '', status: 'all', s: '' } );
		setSearchText( '' );
	};

	const deleteStrings = () => {
		const ids = deleting;
		setDeleting( null );
		apiFetch( {
			// POST /strings/delete rather than DELETE /strings: some hosts and firewalls
			// block a DELETE or strip its body.
			path: restPath( '/strings/delete' ),
			method: 'POST',
			data: { ids },
		} ).then(
			( response ) => {
				const deleted = ( response && response.deleted ) || 0;
				createSuccessNotice(
					sprintf(
						/* translators: %d: number of strings. */
						_n(
							'%d string deleted.',
							'%d strings deleted.',
							deleted,
							'devorba'
						),
						deleted
					),
					{ type: 'snackbar' }
				);
				setSelection( [] );
				setDrafts( ( previous ) => {
					const left = { ...previous };
					ids.forEach( ( id ) => delete left[ id ] );
					return left;
				} );
				setErrors( ( previous ) => {
					const left = { ...previous };
					ids.forEach( ( id ) => delete left[ id ] );
					return left;
				} );
				if ( ids.includes( queryRef.current.id ) ) {
					close();
				}
				reload();
			},
			( error ) =>
				setNotice( {
					status: 'error',
					message:
						( error && error.message ) ||
						__( 'The strings could not be deleted.', 'devorba' ),
				} )
		);
	};

	const onScanned = ( result ) => {
		setScanSeen( true );
		const found = ( result && result.new ) || 0;
		setNotice( {
			status: 'success',
			message: sprintf(
				/* translators: %d: number of strings. */
				_n(
					'The scan found %d new string.',
					'The scan found %d new strings.',
					found,
					'devorba'
				),
				found
			),
			actions: found
				? [
						{
							label: __( 'View the new strings', 'devorba' ),
							onClick: viewNew,
						},
				  ]
				: [],
		} );
		reload();
	};

	const onImported = ( result ) => {
		const unknown = ( result.unknown || [] ).length;
		let message = sprintf(
			/* translators: 1: translations imported, 2: strings registered, 3: entries skipped, 4: entries that matched no string. */
			__(
				'Import finished: %1$d translations imported, %2$d strings registered, %3$d entries skipped, %4$d entries matched no string.',
				'devorba'
			),
			result.updated || 0,
			result.registered || 0,
			result.skipped || 0,
			unknown
		);
		if ( result.unsafe ) {
			message +=
				' ' +
				sprintf(
					/* translators: %d: number of translations. */
					_n(
						'%d translation was not imported: it contains a quote ("), < or > that the original text does not have.',
						'%d translations were not imported: they contain a quote ("), < or > that the original text does not have.',
						result.unsafe,
						'devorba'
					),
					result.unsafe
				);
		}
		const notShown = ( result.notShown || [] ).length;
		if ( notShown ) {
			message +=
				' ' +
				sprintf(
					/* translators: %d: number of translations. */
					_n(
						'%d imported translation is not shown on the site: its placeholders do not match the original.',
						'%d imported translations are not shown on the site: their placeholders do not match the original.',
						notShown,
						'devorba'
					),
					notShown
				);
		}
		if ( result.fewer ) {
			message +=
				' ' +
				sprintf(
					/* translators: %d: number of translations. */
					_n(
						'%d translation leaves out a placeholder of the original.',
						'%d translations leave out a placeholder of the original.',
						result.fewer,
						'devorba'
					),
					result.fewer
				);
		}
		setNotice( { status: notShown ? 'warning' : 'success', message } );
		reload();
	};

	const onDelete = useCallback( ( ids ) => setDeleting( ids ), [] );

	/**
	 * Mark strings as admin only or front end (POST /strings/where), then reload the list and
	 * the numbers.
	 *
	 * @param {number[]} ids   Strings.
	 * @param {string}   where admin | front.
	 */
	const setWhere = ( ids, where ) =>
		apiFetch( {
			path: restPath( '/strings/where' ),
			method: 'POST',
			data: { ids, where },
		} ).then(
			( response ) => {
				const updated = ( response && response.updated ) || 0;
				createSuccessNotice(
					sprintf(
						'admin' === where
							? /* translators: %d: number of strings. */
							  _n(
									'%d string marked as admin only: it is left out of the untranslated numbers.',
									'%d strings marked as admin only: they are left out of the untranslated numbers.',
									updated,
									'devorba'
							  )
							: /* translators: %d: number of strings. */
							  _n(
									'%d string marked as shown on the site.',
									'%d strings marked as shown on the site.',
									updated,
									'devorba'
							  ),
						updated
					),
					{ type: 'snackbar' }
				);
				setSelection( [] );
				reload();
			},
			( error ) =>
				setNotice( {
					status: 'error',
					message:
						( error && error.message ) ||
						__( 'The strings could not be marked.', 'devorba' ),
				} )
		);
	const onChangePerPage = useCallback(
		( perPage ) => {
			setSelection( [] );
			update( { perPage, p: 1 }, false );
		},
		[ update ]
	);
	const onChangePage = useCallback(
		( page ) => {
			setSelection( [] );
			update( { p: page }, true );
		},
		[ update ]
	);

	// Nothing to translate into.
	if ( ! langs.some( ( code ) => code !== defaultLanguage() ) ) {
		return (
			<>
				<PageHeader title={ __( 'Strings', 'devorba' ) } />
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Activate at least one language besides the default one to translate strings.',
						'devorba'
					) }{ ' ' }
					{ canManage && (
						<a href={ adminPage( 'devorba-settings' ) }>
							{ __( 'Open the settings', 'devorba' ) }
						</a>
					) }
				</Notice>
			</>
		);
	}

	const source =
		allSources( groups ).find( ( item ) => item.id === query.source ) ||
		null;
	const lastScan = sources && sources.lastScan;
	const unsafe = ( sources && sources.unsafe ) || {};
	const unsafeLangs = langs.filter( ( code ) => unsafe[ code ] );
	const unsafeTotal = unsafeLangs.reduce(
		( sum, code ) => sum + unsafe[ code ],
		0
	);
	const totalStrings = allSources( groups ).reduce(
		( sum, item ) => sum + ( item.count || 0 ),
		0
	);
	const error = current ? errors[ current.id ] : null;

	let listBody;
	if ( tableFailed ) {
		listBody = (
			<Notice status="error" isDismissible={ false }>
				{ __(
					'The list of strings could not be loaded. Reload the page to try again.',
					'devorba'
				) }
			</Notice>
		);
	} else if ( list.error && 'devorba_invalid_source' === list.error.code ) {
		listBody = (
			<Notice
				status="warning"
				isDismissible={ false }
				actions={ [
					{
						label: __( 'Show all strings', 'devorba' ),
						onClick: () => filter( { source: '' } ),
					},
				] }
			>
				{ list.error.message }
			</Notice>
		);
	} else if ( list.error ) {
		listBody = (
			<Notice status="error" isDismissible={ false }>
				{ list.error.message ||
					__(
						'The strings could not be loaded. Reload the page to try again.',
						'devorba'
					) }
			</Notice>
		);
	} else if ( ! Table || ! list.key ) {
		listBody = (
			<Spinner
				role="img"
				aria-label={ __( 'Loading strings', 'devorba' ) }
			/>
		);
	} else {
		listBody = (
			<Table
				items={ list.items }
				total={ list.total }
				page={ query.p }
				isLoading={ listLoading }
				langs={ langs }
				currentId={ query.id }
				unsaved={ unsaved }
				onOpen={ open }
				onChangePage={ onChangePage }
				canSelect={ canManage }
				selection={ selection }
				onChangeSelection={ setSelection }
				onDelete={ onDelete }
				onSetWhere={ setWhere }
				layout={ layout }
				perPage={ query.perPage }
				onChangeLayout={ setLayout }
			/>
		);
	}

	const panel = (
		<EditorPanel
			item={ current }
			langs={ langs }
			lang={ query.lang }
			draft={ draft ? draft.values : null }
			onChange={ ( code, value ) =>
				setDrafts( ( previous ) => ( {
					...previous,
					[ current.id ]: {
						item:
							( previous[ current.id ] &&
								previous[ current.id ].item ) ||
							current,
						values: {
							...( previous[ current.id ]
								? previous[ current.id ].values
								: {} ),
							[ code ]: value,
						},
					},
				} ) )
			}
			onSave={ () => save() }
			onNext={ goNext }
			saving={ saving || walking }
			error={ error }
			loadError={ walkError }
			done={ done }
			focusKey={ focusKey }
			hideTitle={ narrow }
		/>
	);

	return (
		<>
			<PageHeader
				title={ __( 'Strings', 'devorba' ) }
				subtitle={ __(
					'The texts of the theme, the plugins and WordPress, translated into each language.',
					'devorba'
				) }
				actions={
					canManage &&
					sources && (
						<ToolsMenu
							groups={ groups }
							source={ source }
							lang={ query.lang }
							selected={ selection.length }
							onDeleteSelected={ () =>
								setDeleting( selection.map( Number ) )
							}
							onScanned={ onScanned }
							onImported={ onImported }
							onNotice={ setNotice }
						/>
					)
				}
			/>
			<div className="devorba-strings__notices">
				{ notice && (
					<Notice
						status={ notice.status }
						actions={ notice.actions || [] }
						onRemove={ () => setNotice( null ) }
					>
						{ notice.message }
					</Notice>
				) }
				{ lastScan &&
					lastScan.count > 0 &&
					! scanSeen &&
					! query.isNew && (
						<Notice
							status="info"
							actions={ [
								{
									label: __(
										'View the new strings',
										'devorba'
									),
									onClick: viewNew,
								},
							] }
							onRemove={ () => setScanSeen( true ) }
						>
							{ sprintf(
								/* translators: %d: number of strings. */
								_n(
									'The last scan found %d new string.',
									'The last scan found %d new strings.',
									lastScan.count,
									'devorba'
								),
								lastScan.count
							) }
						</Notice>
					) }
				{ unsafeTotal > 0 && 'unsafe' !== query.status && (
					<Notice
						status="warning"
						isDismissible={ false }
						actions={ [
							{
								label: __( 'Show them', 'devorba' ),
								onClick: () => {
									setSearchText( '' );
									filter( {
										status: 'unsafe',
										lang: unsafeLangs.includes( query.lang )
											? query.lang
											: unsafeLangs[ 0 ],
										source: '',
										where: 'all',
										s: '',
										isNew: false,
									} );
								},
							},
						] }
					>
						{ sprintf(
							/* translators: 1: number of translations, 2: comma-separated language names. */
							_n(
								'%1$d translation is not shown on the site, because its placeholders do not match the original and the page would stop with an error (%2$s). The original text is shown instead.',
								'%1$d translations are not shown on the site, because their placeholders do not match the original and the page would stop with an error (%2$s). The original text is shown instead.',
								unsafeTotal,
								'devorba'
							),
							unsafeTotal,
							unsafeLangs.map( languageName ).join( ', ' )
						) }
					</Notice>
				) }
				{ query.isNew && (
					<Notice
						status="info"
						isDismissible={ false }
						actions={ [
							{
								label: __( 'Show all strings', 'devorba' ),
								onClick: () => filter( { isNew: false } ),
							},
						] }
					>
						{ __(
							'Only the strings found by the last scan are shown.',
							'devorba'
						) }
					</Notice>
				) }
				{ sources && 0 === totalStrings && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'No strings found. Scan the theme or enable auto-registration to collect strings.',
							'devorba'
						) }
					</Notice>
				) }
			</div>
			{ sourcesError && (
				<Notice status="error" isDismissible={ false }>
					{ sourcesError.message ||
						__(
							'The strings could not be loaded. Reload the page to try again.',
							'devorba'
						) }
				</Notice>
			) }
			{ ! sources && ! sourcesError && (
				<Spinner
					role="img"
					aria-label={ __( 'Loading strings', 'devorba' ) }
				/>
			) }
			{ sources && (
				<div className="devorba-strings">
					<SourcesPanel
						groups={ groups }
						current={ query.source }
						lang={ query.lang }
						onSelect={ ( id ) => filter( { source: id } ) }
					/>
					<div className="devorba-panel devorba-strings__main">
						<div className="devorba-panel__toolbar devorba-strings__toolbar">
							<StatusFilter
								current={ query.status }
								counts={ counts }
								unsafe={ unsafe[ query.lang ] }
								onSelect={ ( status ) =>
									filter( {
										status,
										// Their number covers every source and admin-only strings.
										...( 'unsafe' === status && {
											where: 'all',
											source: '',
										} ),
										...( 'unsafe' === query.status &&
											'unsafe' !== status && {
												where: 'front',
											} ),
									} )
								}
							/>
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								className="devorba-strings__where"
								label={ __( 'Used in', 'devorba' ) }
								value={ query.where }
								options={ [
									{
										value: 'front',
										label: __( 'Front end', 'devorba' ),
									},
									{
										value: 'admin',
										label: __( 'Admin only', 'devorba' ),
									},
									{
										value: 'all',
										label: __(
											'Front end and admin',
											'devorba'
										),
									},
								] }
								onChange={ ( where ) => filter( { where } ) }
							/>
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								className="devorba-strings__language"
								label={ __( 'Language', 'devorba' ) }
								value={ query.lang }
								options={ langs.map( ( code ) => ( {
									value: code,
									label:
										code === defaultLanguage()
											? sprintf(
													/* translators: %s: a language name. */
													__(
														'%s (default language)',
														'devorba'
													),
													languageName( code )
											  )
											: languageName( code ),
								} ) ) }
								onChange={ ( lang ) => filter( { lang } ) }
							/>
							<SearchControl
								__nextHasNoMarginBottom
								className="devorba-strings__search"
								label={ __(
									'Search originals and translations',
									'devorba'
								) }
								placeholder={ __(
									'Search originals and translations',
									'devorba'
								) }
								value={ searchText }
								onChange={ ( value ) =>
									setSearchText(
										( value || '' ).slice( 0, MAX_SEARCH )
									)
								}
								maxLength={ MAX_SEARCH }
							/>
							<DisplayMenu
								layout={ layout }
								perPage={ query.perPage }
								onChangeLayout={ setLayout }
								onChangePerPage={ onChangePerPage }
							/>
							{ narrow && ! current && (
								<Button
									variant="secondary"
									onClick={ () => goNext() }
									disabled={ walking }
									accessibleWhenDisabled
								>
									{ __(
										'Start with the first untranslated',
										'devorba'
									) }
								</Button>
							) }
						</div>
						{ canManage && selection.length > 0 && (
							<div
								className="devorba-strings__bulk"
								role="group"
								aria-label={ __(
									'Selected strings',
									'devorba'
								) }
							>
								<span
									className="devorba-strings__bulk-count"
									aria-live="polite"
								>
									{ sprintf(
										/* translators: %d: number of strings. */
										_n(
											'%d string selected',
											'%d strings selected',
											selection.length,
											'devorba'
										),
										selection.length
									) }
								</span>
								<Button
									variant="secondary"
									isDestructive
									onClick={ () =>
										setDeleting( selection.map( Number ) )
									}
								>
									{ __( 'Delete selected', 'devorba' ) }
								</Button>
								<Button
									variant="tertiary"
									onClick={ () => setSelection( [] ) }
								>
									{ __( 'Clear selection', 'devorba' ) }
								</Button>
							</div>
						) }
						<div className="devorba-strings__list">
							{ listBody }
						</div>
					</div>
					{ ! narrow && panel }
				</div>
			) }
			{ narrow && ( current || done || walkError ) && (
				<Modal
					title={ __( 'Translate the string', 'devorba' ) }
					onRequestClose={ () => {
						setDone( null );
						setWalkError( '' );
						close();
					} }
					className="devorba-strings__modal"
				>
					{ panel }
				</Modal>
			) }
			<ConfirmDialog
				isOpen={ !! deleting }
				onConfirm={ deleteStrings }
				onCancel={ () => setDeleting( null ) }
				confirmButtonText={ __( 'Delete', 'devorba' ) }
				cancelButtonText={ __( 'Cancel', 'devorba' ) }
			>
				{ deleting &&
					sprintf(
						/* translators: %d: number of strings. */
						_n(
							'Delete %d string and its translations? This cannot be undone.',
							'Delete %d strings and their translations? This cannot be undone.',
							deleting.length,
							'devorba'
						),
						deleting.length
					) }
			</ConfirmDialog>
			<Snackbars />
		</>
	);
}
