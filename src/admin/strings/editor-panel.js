/**
 * WordPress dependencies
 */
import { Button, Notice, TextareaControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Flag from '../components/flag';
import { languageName } from '../store';
import { defaultLanguage, formatStatus, ownTranslation } from './state';

/**
 * The value a field shows: the draft when there is one, else the saved translation.
 *
 * @param {Object} item  A string.
 * @param {Object} draft lang => typed value (unsaved).
 * @param {string} lang  Language.
 * @return {string} Value.
 */
export function fieldValue( item, draft, lang ) {
	if ( draft && Object.prototype.hasOwnProperty.call( draft, lang ) ) {
		return draft[ lang ];
	}
	const saved = item.translations && item.translations[ lang ];
	return 'string' === typeof saved ? saved : '';
}

/**
 * The languages whose field differs from the saved translation, with their values: what POST
 * /strings/{id} receives ('' deletes a translation).
 *
 * @param {Object} item  A string.
 * @param {Object} draft lang => typed value.
 * @return {Object} lang => value.
 */
export function changedTranslations( item, draft ) {
	const changed = {};
	Object.keys( draft || {} ).forEach( ( lang ) => {
		if ( draft[ lang ] !== fieldValue( item, null, lang ) ) {
			changed[ lang ] = draft[ lang ];
		}
	} );
	return changed;
}

/**
 * The right column: the open string and a field per language.
 *
 * @param {Object}   props
 * @param {Object}   props.item     The open string (null: none).
 * @param {string[]} props.langs    Target languages, the default one last.
 * @param {string}   props.lang     The chosen language (focused when a string opens).
 * @param {Object}   props.draft    lang => typed value.
 * @param {Function} props.onChange ( lang, value ) => void.
 * @param {Function} props.onSave   Save the changed languages.
 * @param {Function} props.onNext   Open the next untranslated string; ( { save } ) saves first.
 * @param {boolean}  props.saving   A save is running.
 * @param {Object}   props.error    The failed save: { message, code, langs }.
 * @param {string}   props.loadError Why the next untranslated string could not be loaded.
 * @param {Object}   props.done     When nothing is left: { message, actions } (Notice actions).
 * @param {number}   props.focusKey Changes when the chosen language's field should get focus.
 * @param {boolean}  props.hideTitle The title is shown by a surrounding modal.
 */
export default function EditorPanel( {
	item,
	langs,
	lang,
	draft,
	onChange,
	onSave,
	onNext,
	saving,
	error,
	loadError,
	done,
	focusKey,
	hideTitle = false,
} ) {
	const ref = useRef( null );
	const [ fits, setFits ] = useState( true );

	// Sticky only while the whole panel fits in the window: a taller panel flows with the page,
	// so there is never a second scroll bar inside the screen.
	useEffect( () => {
		const node = ref.current;
		if ( ! node || 'undefined' === typeof window.ResizeObserver ) {
			return;
		}
		const measure = () =>
			// 48px: the admin bar and the sticky offset; 16px of room below.
			setFits( node.offsetHeight <= window.innerHeight - 64 );
		const observer = new window.ResizeObserver( measure );
		observer.observe( node );
		window.addEventListener( 'resize', measure );
		measure();
		return () => {
			observer.disconnect();
			window.removeEventListener( 'resize', measure );
		};
	}, [] );
	const defaultLang = defaultLanguage();

	useEffect( () => {
		if ( ! focusKey || ! ref.current ) {
			return;
		}
		const field = ref.current.querySelector(
			`textarea[data-lang="${ lang }"]`
		);
		if ( field ) {
			field.focus();
		}
	}, [ focusKey, lang ] );

	const changed = item ? changedTranslations( item, draft ) : {};
	const hasChanges = Object.keys( changed ).length > 0;
	const unsafe = !! error && 'devorba_unsafe_translation' === error.code;
	const locations = ( item && item.locations ) || [];
	// The language the original was written in: the default one unless the server says
	// otherwise ('' when it is not known, e.g. settings texts typed in any language).
	const originalLang =
		item && 'string' === typeof item.originalLang
			? item.originalLang
			: defaultLang;
	// Where the string is set, for texts the scan does not locate (a settings screen).
	const place = ( item && item.place ) || '';

	let body;
	if ( ! item ) {
		body = (
			<>
				<p className="devorba-strings__panel-empty">
					{ __(
						'Choose a string in the list to translate it.',
						'devorba'
					) }
				</p>
				{ ! done && (
					<Button
						variant="secondary"
						onClick={ () => onNext() }
						disabled={ saving }
						accessibleWhenDisabled
					>
						{ __( 'Start with the first untranslated', 'devorba' ) }
					</Button>
				) }
			</>
		);
	} else {
		body = (
			// Ctrl/Cmd+Enter in a field: save and open the next untranslated string.
			// eslint-disable-next-line jsx-a11y/no-static-element-interactions
			<div
				onKeyDown={ ( event ) => {
					if (
						'Enter' === event.key &&
						( event.ctrlKey || event.metaKey )
					) {
						event.preventDefault();
						if ( ! saving ) {
							onNext( { save: true } );
						}
					}
				} }
			>
				<div className="devorba-strings__original-text">
					<span className="devorba-strings__label">
						{ originalLang
							? sprintf(
									/* translators: %s: a language name. */
									__( 'Original (%s)', 'devorba' ),
									languageName( originalLang )
							  )
							: __( 'Original', 'devorba' ) }
					</span>
					<p>{ item.value }</p>
				</div>
				<dl className="devorba-strings__details">
					{ item.context && (
						<>
							<dt>{ __( 'Context', 'devorba' ) }</dt>
							<dd>{ item.context }</dd>
						</>
					) }
					<dt>{ __( 'Text domain', 'devorba' ) }</dt>
					<dd>
						<code>{ item.domain }</code>
					</dd>
					<dt>{ __( 'Where it appears', 'devorba' ) }</dt>
					<dd>
						{ place && <p>{ place }</p> }
						{ locations.length ? (
							<ul className="devorba-strings__locations">
								{ locations.map( ( location ) => (
									<li key={ location }>
										<code>{ location }</code>
									</li>
								) ) }
							</ul>
						) : (
							! place &&
							__(
								'Not known: the string was registered while pages were viewed.',
								'devorba'
							)
						) }
					</dd>
				</dl>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ unsafe
							? __( 'Not saved.', 'devorba' )
							: sprintf(
									/* translators: %s: the reason, e.g. "You are probably offline." */
									__( 'Not saved: %s', 'devorba' ),
									error.message ||
										__(
											'Check your connection and try again.',
											'devorba'
										)
							  ) }{ ' ' }
						{ __(
							'Your translation is still in the field.',
							'devorba'
						) }
					</Notice>
				) }
				{ langs.map( ( code ) => {
					const isDefault = code === defaultLang;
					const invalid =
						unsafe && ( error.langs || [] ).includes( code );
					const name = isDefault
						? sprintf(
								/* translators: %s: a language name. */
								__( '%s (default language)', 'devorba' ),
								languageName( code )
						  )
						: languageName( code );
					const emptied =
						'' === fieldValue( item, draft, code ) &&
						'' !== fieldValue( item, null, code );
					const notes = [];
					if ( invalid ) {
						notes.push(
							<span
								key="error"
								className="devorba-strings__field-error"
							>
								{ error.message }
							</span>
						);
					}
					if ( emptied ) {
						notes.push(
							__(
								'Empty: the translation will be removed when you save.',
								'devorba'
							)
						);
					}
					// Judged by the server for the saved translation: not while the field differs.
					const format = Object.prototype.hasOwnProperty.call(
						changed,
						code
					)
						? ''
						: formatStatus( item, code );
					if ( 'unsafe' === format ) {
						notes.push(
							<span
								key="format"
								className="devorba-strings__field-error"
							>
								{ __(
									'Saved, but not shown on the site: its placeholders (the codes replaced by a name or a number) ask for more values than the original gives, or one of them is not valid, and the page would stop with an error. The original text is shown instead.',
									'devorba'
								) }
							</span>
						);
					} else if ( 'fewer' === format ) {
						notes.push(
							__(
								'This translation leaves out a placeholder (a code replaced by a name or a number) of the original. Check that nothing is missing.',
								'devorba'
							)
						);
					}
					const own = ownTranslation( item, code );
					if ( own && '' === fieldValue( item, null, code ) ) {
						notes.push(
							sprintf(
								/* translators: %s: a translated text. */
								__(
									'Translated by the plugin or theme’s own file: “%s”. A translation saved here replaces it.',
									'devorba'
								),
								own
							)
						);
					}
					if ( isDefault ) {
						notes.push(
							__(
								'A translation into the default language replaces the original text on pages in that language.',
								'devorba'
							)
						);
					}
					const help = notes.length
						? notes.reduce(
								( all, note, i ) =>
									i ? [ ...all, ' ', note ] : [ note ],
								[]
						  )
						: undefined;
					return (
						<TextareaControl
							key={ code }
							__nextHasNoMarginBottom
							className="devorba-strings__field"
							label={
								<span className="devorba-strings__field-label">
									<Flag code={ code } size={ 18 } />
									{ name }
								</span>
							}
							rows={ 3 }
							value={ fieldValue( item, draft, code ) }
							onChange={ ( value ) => onChange( code, value ) }
							help={ help }
							aria-invalid={
								invalid || 'unsafe' === format
									? 'true'
									: undefined
							}
							data-lang={ code }
						/>
					);
				} ) }
				<div className="devorba-strings__actions">
					<Button
						variant="primary"
						onClick={ onSave }
						isBusy={ saving }
						disabled={ saving || ! hasChanges }
						accessibleWhenDisabled
					>
						{ __( 'Save', 'devorba' ) }
					</Button>
					<Button
						variant="secondary"
						onClick={ () => onNext( { save: true } ) }
						disabled={ saving }
						accessibleWhenDisabled
					>
						{ __( 'Next untranslated', 'devorba' ) }
					</Button>
				</div>
				<p className="devorba-strings__hint">
					{ __(
						'Next untranslated and Ctrl+Enter (⌘+Enter on a Mac) save your changes first.',
						'devorba'
					) }
				</p>
			</div>
		);
	}

	return (
		<section
			className={
				'devorba-panel devorba-panel--compact devorba-strings__panel' +
				( fits ? ' is-sticky' : '' )
			}
			aria-labelledby="devorba-strings-panel-title"
			ref={ ref }
		>
			<div
				className={
					hideTitle ? 'screen-reader-text' : 'devorba-panel__header'
				}
			>
				<h2
					id="devorba-strings-panel-title"
					className="devorba-panel__title devorba-strings__panel-title"
				>
					{ __( 'Translate the string', 'devorba' ) }
				</h2>
			</div>
			<div className="devorba-panel__body">
				{ loadError && (
					<Notice status="error" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: the reason, e.g. "You are probably offline." */
							__(
								'The next untranslated string could not be loaded: %s',
								'devorba'
							),
							loadError
						) }
					</Notice>
				) }
				{ done && (
					<Notice
						status="success"
						isDismissible={ false }
						actions={ done.actions || [] }
					>
						{ done.message }
					</Notice>
				) }
				{ body }
			</div>
		</section>
	);
}
