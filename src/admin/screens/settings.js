/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Notice,
	SnackbarList,
	Spinner,
	VisuallyHidden,
	// Still experimental in @wordpress/components, and present in WordPress 6.5.
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalConfirmDialog as ConfirmDialog,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import { adminPage, getConfig } from '../store';
import Panel, { PageHeader } from '../components/panel';
import languages from '../settings/languages';
import content from '../settings/content';
import fields from '../settings/fields';
import sync from '../settings/sync';
import integrations from '../settings/integrations';
import switcher from '../settings/switcher';
import advanced from '../settings/advanced';
import LanguagePacks from '../settings/language-packs';
import { sameValue } from '../settings/utils';
import { reloadPage } from '../settings/reload';

/**
 * The sections, in menu order. Each one: { id, title(), description(), init( settings, catalog )
 * => draft, payload( draft, settings, catalog ) => POST data, Edit, available()?, reloadAfterSave? }. Edit gets
 * { draft, setDraft, saveDraft( draft ), settings, catalog }. The draft is
 * what the section edits; the section is "changed" when it differs from init() of the saved
 * settings. A section whose available() is false is left out (Integrations without WooCommerce).
 */
const ALL_SECTIONS = [
	languages,
	content,
	fields,
	sync,
	integrations,
	switcher,
	advanced,
];

/**
 * The sections this site shows.
 *
 * @return {Object[]} Sections.
 */
function availableSections() {
	return ALL_SECTIONS.filter(
		( section ) => ! section.available || section.available()
	);
}

const PAGE = 'devorba-settings';

/**
 * The section named by ?section= of the current URL, or the first one.
 *
 * @return {Object} A section.
 */
function sectionFromUrl() {
	const id = new URLSearchParams( window.location.search ).get( 'section' );
	const sections = availableSections();
	return sections.find( ( section ) => section.id === id ) || sections[ 0 ];
}

/**
 * Point the address bar at a section, so a reload or a copied link opens it.
 *
 * @param {string} id Section id.
 */
function sectionToUrl( id ) {
	const url = new URL( window.location.href );
	url.searchParams.set( 'section', id );
	window.history.replaceState( window.history.state, '', url.toString() );
}

/**
 * The left menu: each section with the sentence that says what it does.
 *
 * @param {Object}   props
 * @param {string}   props.current  Id of the open section.
 * @param {Function} props.onSelect Called with a section id.
 */
function SectionNav( { current, onSelect } ) {
	return (
		<nav
			className="devorba-panel devorba-panel--compact devorba-settings__nav"
			aria-label={ __( 'Settings sections', 'devorba' ) }
		>
			<ul className="devorba-panel__body devorba-nav-list">
				{ availableSections().map( ( section ) => {
					const isCurrent = section.id === current;
					return (
						<li key={ section.id }>
							<a
								href={ adminPage( PAGE, {
									section: section.id,
								} ) }
								className={
									'devorba-nav-list__item' +
									( isCurrent ? ' is-current' : '' )
								}
								aria-current={ isCurrent ? 'page' : undefined }
								onClick={ ( event ) => {
									if (
										event.metaKey ||
										event.ctrlKey ||
										event.shiftKey ||
										0 !== ( event.button || 0 )
									) {
										return; // A new tab or window: let the browser open it.
									}
									event.preventDefault();
									onSelect( section.id );
								} }
							>
								<span className="devorba-nav-list__label">
									{ section.title() }
								</span>
								<span className="devorba-nav-list__description">
									{ section.description() }
								</span>
							</a>
						</li>
					);
				} ) }
			</ul>
		</nav>
	);
}

/**
 * Snackbars of the notices store (save confirmations and errors).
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
			className="devorba-settings__snackbars"
			notices={ snackbars }
			onRemove={ removeNotice }
		/>
	);
}

/**
 * The Settings screen: sections on the left, the open one on the right, saved on its own.
 */
export default function Settings() {
	const [ data, setData ] = useState( null );
	const [ loadError, setLoadError ] = useState( null );
	const [ section, setSection ] = useState( sectionFromUrl );
	const [ edit, setEdit ] = useState( { base: null, value: null } );
	const [ saving, setSaving ] = useState( false );
	const [ leaving, setLeaving ] = useState( null );
	// A save of a section with reloadAfterSave: reload once the saved settings are in (no
	// unsaved changes, so the leave warning is gone).
	const [ reloadPending, setReloadPending ] = useState( false );
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const namespace = getConfig().restNamespace || 'devorba/v1';

	useEffect( () => {
		let live = true;
		apiFetch( { path: `/${ namespace }/settings` } ).then(
			( response ) => live && setData( response ),
			( error ) => live && setLoadError( error || {} )
		);
		return () => {
			live = false;
		};
	}, [ namespace ] );

	// The draft starts from the saved settings each time the section or the settings change.
	const initial = useMemo(
		() => ( data ? section.init( data.settings, data.catalog ) : null ),
		[ data, section ]
	);
	const draft = edit.base === initial ? edit.value : initial;
	const setDraft = useCallback(
		( update ) =>
			setEdit( ( previous ) => {
				const current =
					previous.base === initial ? previous.value : initial;
				return {
					base: initial,
					value:
						'function' === typeof update
							? update( current )
							: update,
				};
			} ),
		[ initial ]
	);
	const changed = null !== initial && ! sameValue( draft, initial );

	useEffect( () => {
		if ( ! changed ) {
			return;
		}
		const warn = ( event ) => {
			event.preventDefault();
			// Older browsers show the dialog only when returnValue is set.
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ changed ] );

	useEffect( () => {
		if ( reloadPending && ! changed ) {
			// The URL keeps ?section=, so the same section opens again.
			reloadPage();
		}
	}, [ reloadPending, changed ] );

	const open = ( id ) => {
		const next = availableSections().find( ( item ) => item.id === id );
		setLeaving( null );
		setEdit( { base: null, value: null } );
		setSection( next );
		sectionToUrl( id );
	};

	const select = ( id ) => {
		if ( id === section.id ) {
			return;
		}
		if ( changed ) {
			setLeaving( id );
			return;
		}
		open( id );
	};

	/**
	 * Save the open section: its draft, or $next (a section that saves a change right away, such
	 * as Integrations' "Turn off", which becomes the draft first: a failed save leaves it unsaved).
	 *
	 * @param {Object} [next] Draft to save instead of the current one.
	 */
	const save = ( next ) => {
		const toSave = undefined === next ? draft : next;
		if ( undefined !== next ) {
			setDraft( next );
		}
		setSaving( true );
		apiFetch( {
			path: `/${ namespace }/settings/${ section.id }`,
			method: 'POST',
			data: section.payload( toSave, data.settings, data.catalog ),
		} )
			.then( ( response ) => {
				setData( ( previous ) => ( {
					...previous,
					settings: response.settings,
					// The Languages save answers with the languages whose WordPress translation is missing.
					languagePacks: Array.isArray( response.languagePacks )
						? response.languagePacks
						: previous.languagePacks,
				} ) );
				if ( section.reloadAfterSave ) {
					// No snackbar: the page reloads right away.
					setReloadPending( true );
					return;
				}
				createSuccessNotice( __( 'Settings saved.', 'devorba' ), {
					type: 'snackbar',
				} );
			} )
			.catch( ( error ) => {
				createErrorNotice(
					( error && error.message ) ||
						__(
							'The settings could not be saved. Check your connection and try again.',
							'devorba'
						),
					{ type: 'snackbar', explicitDismiss: true }
				);
			} )
			.finally( () => setSaving( false ) );
	};

	let body;
	if ( loadError ) {
		body = (
			<Notice status="error" isDismissible={ false }>
				{ loadError.message ||
					__(
						'The settings could not be loaded. Reload the page to try again.',
						'devorba'
					) }
			</Notice>
		);
	} else if ( ! data ) {
		body = (
			<div className="devorba-settings__loading">
				<Spinner />
				<VisuallyHidden as="span">
					{ __( 'Loading…', 'devorba' ) }
				</VisuallyHidden>
			</div>
		);
	} else {
		const Edit = section.Edit;
		const leavingSection = availableSections().find(
			( item ) => item.id === leaving
		);
		body = (
			<div className="devorba-settings">
				<SectionNav current={ section.id } onSelect={ select } />
				<Panel
					className="devorba-settings__panel"
					title={ section.title() }
					titleId="devorba-settings-section-title"
					description={ section.description() }
					footer={
						<>
							{ changed && (
								<span className="devorba-settings__changed">
									{ __(
										'You have unsaved changes.',
										'devorba'
									) }
								</span>
							) }
							<Button
								variant="tertiary"
								onClick={ () =>
									setEdit( { base: null, value: null } )
								}
								disabled={ ! changed || saving }
							>
								{ __( 'Discard changes', 'devorba' ) }
							</Button>
							<Button
								variant="primary"
								onClick={ () => save() }
								isBusy={ saving }
								disabled={ ! changed || saving }
							>
								{ __( 'Save changes', 'devorba' ) }
							</Button>
						</>
					}
				>
					{ 'languages' === section.id && (
						<LanguagePacks
							packs={ data.languagePacks || [] }
							onChange={ ( packs ) =>
								setData( ( previous ) => ( {
									...previous,
									languagePacks: packs,
								} ) )
							}
						/>
					) }
					{ /* Read-only while saving: the answer replaces the draft, so an edit typed meanwhile would be lost. */ }
					<fieldset
						className="devorba-settings__fields"
						disabled={ saving }
						aria-busy={ saving }
					>
						<Edit
							draft={ draft }
							setDraft={ setDraft }
							saveDraft={ save }
							settings={ data.settings }
							catalog={ data.catalog }
						/>
					</fieldset>
				</Panel>
				<ConfirmDialog
					isOpen={ !! leavingSection }
					onConfirm={ () => open( leaving ) }
					onCancel={ () => setLeaving( null ) }
					confirmButtonText={ __(
						'Leave without saving',
						'devorba'
					) }
					cancelButtonText={ __( 'Stay', 'devorba' ) }
				>
					{ leavingSection &&
						sprintf(
							/* translators: 1: a settings section, 2: another settings section. */
							__(
								'You have unsaved changes in %1$s. Open %2$s without saving them?',
								'devorba'
							),
							section.title(),
							leavingSection.title()
						) }
				</ConfirmDialog>
			</div>
		);
	}

	return (
		<>
			<PageHeader
				title={ __( 'Settings', 'devorba' ) }
				subtitle={ __(
					'Languages, translatable content and how the site switches between them.',
					'devorba'
				) }
			/>
			{ body }
			<Snackbars />
		</>
	);
}
