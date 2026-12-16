/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import {
	Button,
	ComboboxControl,
	TextControl,
	ToggleControl,
	VisuallyHidden,
	// Still experimental in @wordpress/components, and present in WordPress 6.5.
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalConfirmDialog as ConfirmDialog,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Flag from '../components/flag';
import { asMap, catalogLanguages, nativeName } from './utils';

/**
 * Maximum length of a language name (Settings::LANGUAGE_NAME_MAX).
 */
const NAME_MAX = 50;

/**
 * The draft of the section, from the saved settings.
 *
 * @param {Object} settings Settings.
 * @return {Object} Draft.
 */
function init( settings ) {
	const displayNames = {};
	Object.entries( asMap( settings.language_display_names ) ).forEach(
		( [ display, names ] ) => {
			displayNames[ display ] = asMap( names );
		}
	);
	return {
		languages: [ ...settings.languages ],
		defaultLanguage: settings.default_language,
		// In the order of the languages, as the switches keep it: the same set compares equal.
		hidden: settings.languages.filter( ( code ) =>
			( settings.hidden_languages || [] ).includes( code )
		),
		prefixDefault: settings.url && settings.url.prefix_default ? 1 : 0,
		names: asMap( settings.language_names ),
		displayNames,
	};
}

/**
 * $current with an empty value for every key of $saved it no longer has.
 *
 * @param {Object} saved   Saved map.
 * @param {Object} current Draft map.
 * @return {Object} Map to send.
 */
function withCleared( saved, current ) {
	const out = { ...current };
	Object.keys( asMap( saved ) ).forEach( ( key ) => {
		if ( ! ( key in out ) ) {
			out[ key ] = '';
		}
	} );
	return out;
}

/**
 * POST /settings/languages. The server merges language_names and language_display_names
 * (SettingsCatalog::apply()): a name sent empty is removed, a name not sent is kept. The full
 * maps go back, names of languages that are not active included, with the cleared names empty.
 * hidden_languages replaces the saved list: never the default language nor a removed one
 * (the server drops them too), in the order of the languages.
 *
 * @param {Object} draft    Draft.
 * @param {Object} settings Saved settings.
 * @return {Object} Request data.
 */
function payload( draft, settings ) {
	const savedDisplay = asMap( settings.language_display_names );
	const displayNames = {};
	Object.keys( { ...savedDisplay, ...draft.displayNames } ).forEach(
		( display ) => {
			displayNames[ display ] = withCleared(
				savedDisplay[ display ],
				asMap( draft.displayNames[ display ] )
			);
		}
	);
	return {
		languages: draft.languages,
		default_language: draft.defaultLanguage,
		hidden_languages: draft.languages.filter(
			( code ) =>
				code !== draft.defaultLanguage && draft.hidden.includes( code )
		),
		confirm_default: draft.defaultLanguage !== settings.default_language,
		url: { prefix_default: draft.prefixDefault },
		language_names: withCleared( settings.language_names, draft.names ),
		language_display_names: displayNames,
	};
}

/**
 * A copy of $list with the item at $from moved to $to.
 *
 * @param {Array}  list List.
 * @param {number} from Index.
 * @param {number} to   New index.
 * @return {Array} New list.
 */
function move( list, from, to ) {
	const out = [ ...list ];
	const [ item ] = out.splice( from, 1 );
	out.splice( to, 0, item );
	return out;
}

/**
 * Names of one language as shown on pages in the other active languages
 * (language_display_names[display][code], usually imported from WPML).
 *
 * @param {Object}   props
 * @param {string}   props.code     Language code.
 * @param {Object}   props.draft    Draft.
 * @param {Object}   props.known    catalogLanguages().
 * @param {Function} props.setDraft Draft setter.
 */
function OtherNames( { code, draft, known, setDraft } ) {
	const others = draft.languages.filter( ( other ) => other !== code );
	if ( ! others.length ) {
		return (
			<p className="devorba-languages__note">
				{ __(
					'Add another language to set how it names this one.',
					'devorba'
				) }
			</p>
		);
	}
	const set = ( display, value ) =>
		setDraft( ( current ) => {
			const all = { ...current.displayNames };
			const names = { ...asMap( all[ display ] ) };
			if ( '' === value ) {
				delete names[ code ];
			} else {
				names[ code ] = value;
			}
			if ( Object.keys( names ).length ) {
				all[ display ] = names;
			} else {
				delete all[ display ];
			}
			return { ...current, displayNames: all };
		} );
	return (
		<div className="devorba-languages__other-names">
			<p className="devorba-languages__note">
				{ sprintf(
					/* translators: %s: a language name. */
					__(
						'How the language switcher names %s on pages in each other language. Leave a field empty for the usual name.',
						'devorba'
					),
					nativeName( known, code )
				) }
			</p>
			{ others.map( ( display ) => {
				const fallback =
					'en' === display && known[ code ]
						? known[ code ].name
						: nativeName( known, code );
				return (
					<TextControl
						__next40pxDefaultSize
						key={ display }
						__nextHasNoMarginBottom
						label={ sprintf(
							/* translators: 1: a language name, 2: another language name. */
							__( '%1$s, as written in %2$s', 'devorba' ),
							nativeName( known, code ),
							nativeName( known, display )
						) }
						value={
							asMap( draft.displayNames[ display ] )[ code ] || ''
						}
						placeholder={ fallback }
						maxLength={ NAME_MAX }
						onChange={ ( value ) => set( display, value ) }
					/>
				);
			} ) }
		</div>
	);
}

/**
 * One active language: drag handle, flag, names, URL prefix and actions.
 *
 * @param {Object}   props
 * @param {string}   props.code          Language code.
 * @param {number}   props.index         Position in the list.
 * @param {Object}   props.draft         Draft.
 * @param {Object}   props.known         catalogLanguages().
 * @param {Function} props.setDraft      Draft setter.
 * @param {Function} props.moveTo        Moves a language: ( code, index ).
 * @param {Function} props.onMakeDefault Asks to make a language the default.
 * @param {Function} props.onRemove      Removes a language.
 * @param {Object}   props.drag          Drag and drop state and handlers.
 */
function LanguageRow( {
	code,
	index,
	draft,
	known,
	setDraft,
	moveTo,
	onMakeDefault,
	onRemove,
	drag,
} ) {
	const [ open, setOpen ] = useState( false );
	const name = nativeName( known, code );
	const language = known[ code ] || {};
	const isDefault = code === draft.defaultLanguage;
	const total = draft.languages.length;
	const prefix = isDefault && ! draft.prefixDefault ? '/' : `/${ code }/`;
	const panelId = `devorba-language-names-${ code }`;
	return (
		<li
			className={
				'devorba-languages__row' +
				( drag.dragging === code ? ' is-dragging' : '' ) +
				( drag.over === code && drag.dragging !== code
					? ' is-drop-target'
					: '' )
			}
			draggable={ drag.armed === code }
			onDragStart={ ( event ) => drag.start( event, code ) }
			onDragOver={ ( event ) => drag.over_( event, code ) }
			onDrop={ ( event ) => drag.drop( event, code ) }
			onDragEnd={ drag.end }
		>
			<div className="devorba-languages__main">
				<Button
					id={ `devorba-language-handle-${ code }` }
					className="devorba-languages__handle"
					icon="menu"
					size="small"
					label={ sprintf(
						/* translators: %s: a language name. */
						__( 'Reorder %s', 'devorba' ),
						name
					) }
					showTooltip={ false }
					aria-describedby="devorba-languages-reorder-hint"
					onMouseDown={ () => drag.arm( code ) }
					onMouseUp={ () => drag.arm( null ) }
					onKeyDown={ ( event ) => {
						if ( 'ArrowUp' === event.key && index > 0 ) {
							event.preventDefault();
							moveTo( code, index - 1 );
						} else if (
							'ArrowDown' === event.key &&
							index < total - 1
						) {
							event.preventDefault();
							moveTo( code, index + 1 );
						}
					} }
				/>
				<Flag code={ code } src={ language.flag } size={ 24 } />
				<div className="devorba-languages__identity">
					<h3 className="devorba-languages__name">{ name }</h3>
					<span className="devorba-languages__meta">
						{ language.name || code } · { code }
					</span>
				</div>
				{ isDefault && (
					<span className="devorba-badge">
						{ __( 'Default', 'devorba' ) }
					</span>
				) }
				<code
					className="devorba-languages__prefix"
					title={ __( 'Language prefix in the URL', 'devorba' ) }
				>
					{ prefix }
				</code>
				<div className="devorba-languages__actions">
					<Button
						icon="arrow-up-alt2"
						size="small"
						label={ sprintf(
							/* translators: %s: a language name. */
							__( 'Move %s up', 'devorba' ),
							name
						) }
						disabled={ 0 === index }
						onClick={ () => moveTo( code, index - 1 ) }
					/>
					<Button
						icon="arrow-down-alt2"
						size="small"
						label={ sprintf(
							/* translators: %s: a language name. */
							__( 'Move %s down', 'devorba' ),
							name
						) }
						disabled={ index === total - 1 }
						onClick={ () => moveTo( code, index + 1 ) }
					/>
					{ ! isDefault && (
						<Button
							variant="secondary"
							size="small"
							aria-label={ sprintf(
								/* translators: %s: a language name. */
								__( 'Make %s the default language', 'devorba' ),
								name
							) }
							onClick={ () => onMakeDefault( code ) }
						>
							{ __( 'Make default', 'devorba' ) }
						</Button>
					) }
					{ ! isDefault && (
						<Button
							icon="trash"
							size="small"
							isDestructive
							label={ sprintf(
								/* translators: %s: a language name. */
								__( 'Remove %s', 'devorba' ),
								name
							) }
							onClick={ () => onRemove( code ) }
						/>
					) }
				</div>
			</div>
			<div className="devorba-languages__details">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ sprintf(
						/* translators: %s: a language name. */
						__( 'Name shown for %s', 'devorba' ),
						name
					) }
					help={ sprintf(
						/* translators: %s: the built-in name of a language. */
						__(
							'How the language switchers and these screens name the language. Leave it empty to use “%s”.',
							'devorba'
						),
						name
					) }
					value={ draft.names[ code ] || '' }
					placeholder={ name }
					maxLength={ NAME_MAX }
					onChange={ ( value ) =>
						setDraft( ( current ) => {
							const names = { ...current.names };
							if ( '' === value ) {
								delete names[ code ];
							} else {
								names[ code ] = value;
							}
							return { ...current, names };
						} )
					}
				/>
				{ ! isDefault && (
					<ToggleControl
						__nextHasNoMarginBottom
						label={
							<>
								<span aria-hidden="true">
									{ __( 'Hidden from visitors', 'devorba' ) }
								</span>
								<VisuallyHidden>
									{ sprintf(
										/* translators: %s: a language name. */
										__(
											'Hidden from visitors: %s',
											'devorba'
										),
										name
									) }
								</VisuallyHidden>
							</>
						}
						help={ __(
							'Only editors see it on the site; visitors are sent to the default language. Left out of the switcher, sitemaps and hreflang.',
							'devorba'
						) }
						checked={ draft.hidden.includes( code ) }
						onChange={ ( on ) =>
							setDraft( ( current ) => ( {
								...current,
								// In the order of the languages: switching a language off
								// and on again gives the saved list back (no false
								// "unsaved changes").
								hidden: current.languages.filter( ( other ) =>
									other === code
										? on
										: current.hidden.includes( other )
								),
							} ) )
						}
					/>
				) }
				<Button
					variant="link"
					aria-expanded={ open }
					aria-controls={ panelId }
					onClick={ () => setOpen( ! open ) }
				>
					{ sprintf(
						/* translators: %s: a language name. */
						__( 'Names of %s in other languages', 'devorba' ),
						name
					) }
				</Button>
				{ open && (
					<div id={ panelId }>
						<OtherNames
							code={ code }
							draft={ draft }
							known={ known }
							setDraft={ setDraft }
						/>
					</div>
				) }
			</div>
		</li>
	);
}

/**
 * The Languages section.
 *
 * @param {Object}   props
 * @param {Object}   props.draft    Draft.
 * @param {Function} props.setDraft Draft setter.
 * @param {Object}   props.catalog  Catalog of GET /settings.
 */
function Edit( { draft, setDraft, catalog } ) {
	const known = catalogLanguages( catalog );
	const [ askDefault, setAskDefault ] = useState( null );
	const [ dragging, setDragging ] = useState( null );
	const [ over, setOver ] = useState( null );
	const [ armed, setArmed ] = useState( null );
	// The row whose handle gets the focus after the next render (its trigger moved or is gone).
	const focusAfterMove = useRef( null );

	useEffect( () => {
		if ( focusAfterMove.current ) {
			const handle = document.getElementById(
				`devorba-language-handle-${ focusAfterMove.current }`
			);
			focusAfterMove.current = null;
			if ( handle ) {
				handle.focus();
			}
		}
	} );

	const moveTo = ( code, to ) => {
		const from = draft.languages.indexOf( code );
		if ( from < 0 || to < 0 || to >= draft.languages.length ) {
			return;
		}
		focusAfterMove.current = code;
		setDraft( ( current ) => ( {
			...current,
			languages: move(
				current.languages,
				current.languages.indexOf( code ),
				to
			),
		} ) );
		speak(
			sprintf(
				/* translators: 1: a language name, 2: a position, 3: number of languages. */
				__( '%1$s moved to position %2$d of %3$d.', 'devorba' ),
				nativeName( known, code ),
				to + 1,
				draft.languages.length
			)
		);
	};

	const remove = ( code ) => {
		const index = draft.languages.indexOf( code );
		const rest = draft.languages.filter( ( other ) => other !== code );
		focusAfterMove.current =
			rest[ Math.min( index, rest.length - 1 ) ] || null;
		setDraft( ( current ) => ( {
			...current,
			languages: current.languages.filter( ( other ) => other !== code ),
		} ) );
		speak(
			sprintf(
				/* translators: %s: a language name. */
				__(
					'%s removed. Its content stays, but is hidden from the site until the language is added back. Save to apply.',
					'devorba'
				),
				nativeName( known, code )
			)
		);
	};

	const drag = {
		dragging,
		over,
		armed,
		arm: setArmed,
		start: ( event, code ) => {
			setDragging( code );
			if ( event.dataTransfer ) {
				event.dataTransfer.effectAllowed = 'move';
				event.dataTransfer.setData( 'text/plain', code );
			}
		},
		over_: ( event, code ) => {
			if ( null === dragging ) {
				return;
			}
			event.preventDefault();
			setOver( code );
		},
		drop: ( event, code ) => {
			event.preventDefault();
			if ( null !== dragging && dragging !== code ) {
				moveTo( dragging, draft.languages.indexOf( code ) );
			}
			setDragging( null );
			setOver( null );
			setArmed( null );
		},
		end: () => {
			setDragging( null );
			setOver( null );
			setArmed( null );
		},
	};

	const available = ( catalog.languages || [] )
		.filter( ( language ) => ! draft.languages.includes( language.code ) )
		.map( ( language ) => {
			// The name in the admin language is part of the label, so it can be searched.
			const names = [ language.native ];
			if (
				language.translated &&
				language.translated !== language.native &&
				language.translated !== language.name
			) {
				names.push( language.translated );
			}
			names.push( language.name );
			return {
				value: language.code,
				label: `${ names.join( ' — ' ) } (${ language.code })`,
			};
		} );

	const defaultName = nativeName( known, draft.defaultLanguage );

	return (
		<div className="devorba-languages">
			<p className="devorba-settings__intro">
				{ __(
					'The language switchers list the languages in this order. Drag a language to move it, or use its arrows.',
					'devorba'
				) }{ ' ' }
				{ __(
					'If you remove a language, its content stays, but is hidden from the site until the language is added back.',
					'devorba'
				) }
			</p>
			<p id="devorba-languages-reorder-hint" hidden>
				{ __(
					'Drag to reorder, or press the up and down arrow keys.',
					'devorba'
				) }
			</p>
			<ul
				className="devorba-languages__list"
				aria-label={ __( 'Active languages', 'devorba' ) }
			>
				{ draft.languages.map( ( code, index ) => (
					<LanguageRow
						key={ code }
						code={ code }
						index={ index }
						draft={ draft }
						known={ known }
						setDraft={ setDraft }
						moveTo={ moveTo }
						onMakeDefault={ setAskDefault }
						onRemove={ remove }
						drag={ drag }
					/>
				) ) }
			</ul>

			<div className="devorba-languages__add">
				<ComboboxControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Add a language', 'devorba' ) }
					help={ sprintf(
						/* translators: %d: number of languages that can be added. */
						_n(
							'Search %d language by its name in your language, its own name, its English name or its code.',
							'Search %d languages by their name in your language, their own name, their English name or their code.',
							available.length,
							'devorba'
						),
						available.length
					) }
					value={ null }
					options={ available }
					onChange={ ( code ) => {
						if ( ! code || draft.languages.includes( code ) ) {
							return;
						}
						setDraft( ( current ) => ( {
							...current,
							languages: [ ...current.languages, code ],
						} ) );
						speak(
							sprintf(
								/* translators: %s: a language name. */
								__( '%s added. Save to apply.', 'devorba' ),
								nativeName( known, code )
							)
						);
					} }
					__experimentalRenderItem={ ( { item } ) => {
						const language = known[ item.value ] || {};
						return (
							<span className="devorba-languages__option">
								<Flag
									code={ item.value }
									src={ language.flag }
									size={ 18 }
								/>
								<span>{ language.native }</span>
								<span className="devorba-languages__meta">
									{ language.translated &&
									language.translated !== language.native &&
									language.translated !== language.name
										? `${ language.translated } · `
										: '' }
									{ language.name } · { item.value }
								</span>
							</span>
						);
					} }
				/>
			</div>

			<ToggleControl
				__nextHasNoMarginBottom
				label={ __(
					'Add the language prefix to the default language too',
					'devorba'
				) }
				help={
					draft.prefixDefault
						? sprintf(
								/* translators: 1: a language name, 2: its code. */
								__(
									'Every address starts with its language, %1$s too: /%2$s/…',
									'devorba'
								),
								defaultName,
								draft.defaultLanguage
						  )
						: sprintf(
								/* translators: %s: a language name. */
								__(
									'Addresses in %s, the default language, have no prefix; the other languages have theirs, as shown above.',
									'devorba'
								),
								defaultName
						  )
				}
				checked={ !! draft.prefixDefault }
				onChange={ ( on ) =>
					setDraft( ( current ) => ( {
						...current,
						prefixDefault: on ? 1 : 0,
					} ) )
				}
			/>

			<ConfirmDialog
				isOpen={ null !== askDefault }
				onConfirm={ () => {
					// Its "Make default" button is gone: focus the row's handle.
					focusAfterMove.current = askDefault;
					// The default language is never hidden.
					setDraft( ( current ) => ( {
						...current,
						defaultLanguage: askDefault,
						hidden: current.hidden.filter(
							( other ) => other !== askDefault
						),
					} ) );
					setAskDefault( null );
				} }
				onCancel={ () => setAskDefault( null ) }
				confirmButtonText={ sprintf(
					/* translators: %s: a language name. */
					__( 'Make %s the default', 'devorba' ),
					nativeName( known, askDefault )
				) }
			>
				{ null !== askDefault &&
					sprintf(
						/* translators: %1$s: a language name. */
						__(
							'Make %1$s the default language? Its addresses will have no language prefix, unless the prefix is added to the default language too. Items that have no language yet will be treated as being in %1$s.',
							'devorba'
						),
						nativeName( known, askDefault )
					) }
			</ConfirmDialog>
		</div>
	);
}

export default {
	id: 'languages',
	title: () => __( 'Languages', 'devorba' ),
	description: () =>
		__(
			'Which languages the site has and how they appear in URLs.',
			'devorba'
		),
	init,
	payload,
	Edit,
};
