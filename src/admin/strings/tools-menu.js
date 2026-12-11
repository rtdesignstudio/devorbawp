/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import {
	BaseControl,
	Button,
	CheckboxControl,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Modal,
	Notice,
	SelectControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { download, tool, trash, update, upload } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { languageName } from '../store';
import { allSources, restPath, targetLanguages } from './state';

/**
 * Largest .po file the server accepts (bytes).
 */
const MAX_PO_SIZE = 2 * 1024 * 1024;

/**
 * Whether a source can be scanned: the active theme (or its parent) or an installed plugin.
 *
 * @param {Object|null} source A source.
 * @return {boolean} Scannable.
 */
export function isScannable( source ) {
	return (
		!! source &&
		( 0 === source.id.indexOf( 'theme:' ) ||
			0 === source.id.indexOf( 'plugin:' ) )
	);
}

/**
 * The message of a failed request: the server's, else $fallback.
 *
 * @param {Object} error    apiFetch rejection.
 * @param {string} fallback Message.
 * @return {string} Message.
 */
export function errorMessage( error, fallback ) {
	return ( error && error.message ) || fallback;
}

/**
 * The text domains a .po file can be made for: those of the sources with strings, the current
 * source's first.
 *
 * @param {Object[]}    groups GET /strings/sources groups.
 * @param {Object|null} source The current source.
 * @return {string[]} Domains.
 */
function poDomains( groups, source ) {
	const domains = [];
	const add = ( domain ) => {
		if ( ! domains.includes( domain ) ) {
			domains.push( domain );
		}
	};
	if ( source && source.count ) {
		source.domains.forEach( add );
	}
	allSources( groups )
		.filter( ( item ) => item.count > 0 )
		.forEach( ( item ) => item.domains.forEach( add ) );
	return domains;
}

/**
 * The file name of a Content-Disposition header.
 *
 * @param {string} header Header value.
 * @return {string} File name ('' when missing).
 */
function fileName( header ) {
	const match = /filename="?([^";]+)"?/.exec( header || '' );
	return match ? match[ 1 ] : '';
}

/**
 * Export or import a .po file, for one text domain and one language.
 *
 * @param {Object}   props
 * @param {string}   props.mode     'export' or 'import'.
 * @param {string[]} props.domains  Text domains.
 * @param {string}   props.lang     Language chosen first.
 * @param {Function} props.onClose  Close the dialog.
 * @param {Function} props.onDone   Called with the import result.
 */
function PoDialog( { mode, domains, lang, onClose, onDone } ) {
	const [ domain, setDomain ] = useState( domains[ 0 ] || '' );
	const [ language, setLanguage ] = useState( lang );
	const [ file, setFile ] = useState( null );
	const [ registerUnknown, setRegisterUnknown ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const isImport = 'import' === mode;

	const exportFile = () => {
		const query = new URLSearchParams( { domain, lang: language } );
		return apiFetch( {
			path: restPath( `/strings/po?${ query.toString() }` ),
			parse: false,
		} )
			.then( ( response ) =>
				response.blob().then( ( blob ) => {
					const url = window.URL.createObjectURL( blob );
					const link = document.createElement( 'a' );
					link.href = url;
					link.download =
						fileName(
							response.headers.get( 'Content-Disposition' )
						) || `${ domain }-${ language }.po`;
					document.body.appendChild( link );
					link.click();
					link.remove();
					window.URL.revokeObjectURL( url );
					onClose();
				} )
			)
			.catch( ( failure ) => {
				// With parse: false a refused request rejects with the response itself.
				const read =
					failure && 'function' === typeof failure.json
						? failure.json().catch( () => ( {} ) )
						: Promise.resolve( failure );
				return read.then( ( body ) =>
					setError(
						errorMessage(
							body,
							__( 'The file could not be exported.', 'devorba' )
						)
					)
				);
			} );
	};

	const importFile = () => {
		const body = new window.FormData();
		body.append( 'po_file', file );
		body.append( 'domain', domain );
		body.append( 'lang', language );
		body.append( 'register_unknown', registerUnknown ? '1' : '0' );
		return apiFetch( {
			path: restPath( '/strings/po' ),
			method: 'POST',
			body,
		} ).then(
			( result ) => {
				onClose();
				onDone( result );
			},
			( failure ) =>
				setError(
					errorMessage(
						failure,
						__( 'The file could not be uploaded.', 'devorba' )
					)
				)
		);
	};

	const submit = ( event ) => {
		event.preventDefault();
		// Refused by the server anyway: say it before uploading.
		if ( isImport && file && file.size > MAX_PO_SIZE ) {
			setError( __( 'The file is larger than 2 MB.', 'devorba' ) );
			return;
		}
		setBusy( true );
		setError( '' );
		( isImport ? importFile() : exportFile() ).finally( () =>
			setBusy( false )
		);
	};

	return (
		<Modal
			title={
				isImport
					? __( 'Import a .po file', 'devorba' )
					: __( 'Export a .po file', 'devorba' )
			}
			onRequestClose={ onClose }
			size="medium"
		>
			<form className="devorba-strings__po" onSubmit={ submit }>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Text domain', 'devorba' ) }
					value={ domain }
					options={ domains.map( ( value ) => ( {
						value,
						label: value,
					} ) ) }
					onChange={ setDomain }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Language', 'devorba' ) }
					value={ language }
					options={ targetLanguages().map( ( code ) => ( {
						value: code,
						label: languageName( code ),
					} ) ) }
					onChange={ setLanguage }
				/>
				{ isImport && (
					<>
						<BaseControl
							__nextHasNoMarginBottom
							id="devorba-strings-po-file"
							label={ __( '.po file', 'devorba' ) }
							help={ __(
								'Maximum 2 MB. Entries that are empty or marked fuzzy are skipped.',
								'devorba'
							) }
						>
							<input
								id="devorba-strings-po-file"
								type="file"
								accept=".po"
								aria-describedby="devorba-strings-po-file__help"
								onChange={ ( event ) =>
									setFile(
										( event.target.files || [] )[ 0 ] ||
											null
									)
								}
							/>
						</BaseControl>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __(
								'Also register strings that do not exist yet',
								'devorba'
							) }
							checked={ registerUnknown }
							onChange={ setRegisterUnknown }
						/>
					</>
				) }
				<div className="devorba-strings__po-actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Cancel', 'devorba' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={
							busy || ! domain || ( isImport && ! file )
						}
					>
						{ isImport
							? __( 'Import', 'devorba' )
							: __( 'Export', 'devorba' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * The Tools menu (administrators only): scan, .po export and import, delete the selected strings.
 *
 * @param {Object}      props
 * @param {Object[]}    props.groups           GET /strings/sources groups.
 * @param {Object|null} props.source           The current source.
 * @param {string}      props.lang             The chosen language.
 * @param {number}      props.selected         Number of selected strings.
 * @param {Function}    props.onDeleteSelected Ask to delete the selected strings.
 * @param {Function}    props.onScanned        Called with the scan result.
 * @param {Function}    props.onImported       Called with the import result.
 * @param {Function}    props.onNotice         Called with { status, message } (null clears).
 */
export default function ToolsMenu( {
	groups,
	source,
	lang,
	selected,
	onDeleteSelected,
	onScanned,
	onImported,
	onNotice,
} ) {
	const [ dialog, setDialog ] = useState( '' );
	const [ scanning, setScanning ] = useState( false );
	const theme = ( groups.find( ( group ) => 'theme' === group.group ) || {
		sources: [],
	} ).sources[ 0 ];
	const target = isScannable( source ) ? source : theme;
	const domains = poDomains( groups, source );

	const scan = () => {
		setScanning( true );
		onNotice( {
			status: 'info',
			message: sprintf(
				/* translators: %s: a theme or plugin name. */
				__( 'Scanning %s… This can take a minute.', 'devorba' ),
				target.label
			),
		} );
		apiFetch( {
			path: restPath( '/strings/scan' ),
			method: 'POST',
			data: { source: target.id },
		} )
			.then( onScanned, ( failure ) =>
				onNotice( {
					status: 'error',
					message: errorMessage(
						failure,
						__( 'The scan failed.', 'devorba' )
					),
				} )
			)
			.finally( () => setScanning( false ) );
	};

	return (
		<>
			<DropdownMenu
				icon={ tool }
				label={ __( 'Tools', 'devorba' ) }
				text={ __( 'Tools', 'devorba' ) }
				toggleProps={ { variant: 'secondary', isBusy: scanning } }
				popoverProps={ { placement: 'bottom-end' } }
			>
				{ ( { onClose } ) => (
					<>
						<MenuGroup>
							<MenuItem
								icon={ update }
								disabled={ ! target || scanning }
								info={ __(
									'Finds the strings in the code and where each one appears.',
									'devorba'
								) }
								onClick={ () => {
									onClose();
									scan();
								} }
							>
								{ isScannable( source )
									? sprintf(
											/* translators: %s: a theme or plugin name. */
											__( 'Scan %s', 'devorba' ),
											source.label
									  )
									: __( 'Scan the active theme', 'devorba' ) }
							</MenuItem>
						</MenuGroup>
						<MenuGroup>
							<MenuItem
								icon={ download }
								disabled={ ! domains.length }
								onClick={ () => {
									onClose();
									setDialog( 'export' );
								} }
							>
								{ __( 'Export a .po file', 'devorba' ) }
							</MenuItem>
							<MenuItem
								icon={ upload }
								disabled={ ! domains.length }
								onClick={ () => {
									onClose();
									setDialog( 'import' );
								} }
							>
								{ __( 'Import a .po file', 'devorba' ) }
							</MenuItem>
						</MenuGroup>
						<MenuGroup>
							<MenuItem
								icon={ trash }
								isDestructive
								disabled={ ! selected }
								info={
									selected
										? undefined
										: __(
												'Select strings in the list to delete them.',
												'devorba'
										  )
								}
								onClick={ () => {
									onClose();
									onDeleteSelected();
								} }
							>
								{ selected
									? sprintf(
											/* translators: %d: number of strings. */
											_n(
												'Delete the selected strings (%d)',
												'Delete the selected strings (%d)',
												selected,
												'devorba'
											),
											selected
									  )
									: __(
											'Delete the selected strings',
											'devorba'
									  ) }
							</MenuItem>
						</MenuGroup>
					</>
				) }
			</DropdownMenu>
			{ dialog && (
				<PoDialog
					mode={ dialog }
					domains={ domains }
					lang={ lang }
					onClose={ () => setDialog( '' ) }
					onDone={ onImported }
				/>
			) }
		</>
	);
}
