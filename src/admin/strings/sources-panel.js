/**
 * WordPress dependencies
 */
import { VisuallyHidden } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { percent } from '../components/language-progress';
import { adminPage, languageName } from '../store';
import { allSources, defaultLanguage } from './state';

/**
 * One source: its name, number of strings and, for a non-default language, a small progress bar.
 *
 * @param {Object}   props
 * @param {string}   props.id         Source id ('' for all sources).
 * @param {string}   props.label      Name.
 * @param {number}   props.count      Strings.
 * @param {number}   props.translated Translated into props.lang (null: no bar).
 * @param {string}   props.lang       Language of the bar.
 * @param {boolean}  props.isCurrent  The chosen source.
 * @param {Function} props.onSelect   Called with the id.
 */
function SourceLink( {
	id,
	label,
	count,
	translated,
	lang,
	isCurrent,
	onSelect,
} ) {
	const value = null === translated ? null : percent( translated, count );
	return (
		<a
			href={ adminPage( 'devorba-strings', id ? { source: id } : {} ) }
			className={
				'devorba-nav-list__item devorba-strings__source' +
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
				onSelect( id );
			} }
		>
			<span className="devorba-nav-list__label devorba-strings__source-label">
				{ label }
			</span>
			<span className="devorba-nav-list__count devorba-strings__source-count">
				<span aria-hidden="true">{ count }</span>
				<VisuallyHidden>
					{ sprintf(
						/* translators: %d: number of strings. */
						_n( '%d string', '%d strings', count, 'devorba' ),
						count
					) }
				</VisuallyHidden>
			</span>
			{ null !== value && (
				<span
					className="devorba-progress devorba-nav-list__progress devorba-strings__source-progress"
					role="progressbar"
					aria-label={ sprintf(
						/* translators: %s: a language name. */
						__( 'Translated into %s', 'devorba' ),
						languageName( lang )
					) }
					aria-valuemin={ 0 }
					aria-valuemax={ 100 }
					aria-valuenow={ value }
					aria-valuetext={ sprintf(
						/* translators: %d: a percentage. */
						__( '%d%%', 'devorba' ),
						value
					) }
				>
					<span
						className="devorba-progress__indicator"
						style={ { width: `${ value }%` } }
					/>
				</span>
			) }
		</a>
	);
}

/**
 * The left column: every source with strings, by group (Theme, WordPress, Plugins, Other).
 *
 * @param {Object}   props
 * @param {Object[]} props.groups   GET /strings/sources groups.
 * @param {string}   props.current  Chosen source id ('' for all).
 * @param {string}   props.lang     Chosen language.
 * @param {Function} props.onSelect Called with a source id.
 */
export default function SourcesPanel( { groups, current, lang, onSelect } ) {
	const withBar = !! lang && lang !== defaultLanguage();
	const translatedOf = ( source ) =>
		withBar
			? ( source.translated && source.translated[ lang ] ) || 0
			: null;
	const sources = allSources( groups );
	const total = sources.reduce(
		( sum, source ) => sum + ( source.count || 0 ),
		0
	);
	const totalTranslated = withBar
		? sources.reduce( ( sum, source ) => sum + translatedOf( source ), 0 )
		: null;
	return (
		<div className="devorba-panel devorba-panel--compact devorba-strings__sources">
			<div className="devorba-panel__header">
				<h2 className="devorba-panel__title">
					{ __( 'Sources', 'devorba' ) }
				</h2>
			</div>
			<nav
				className="devorba-panel__body devorba-strings__sources-nav"
				aria-label={ __( 'Sources of strings', 'devorba' ) }
			>
				<ul className="devorba-nav-list">
					<li>
						<SourceLink
							id=""
							label={ __( 'All strings', 'devorba' ) }
							count={ total }
							translated={ totalTranslated }
							lang={ lang }
							isCurrent={ ! current }
							onSelect={ onSelect }
						/>
					</li>
				</ul>
				{ groups
					.filter(
						( group ) => group.sources && group.sources.length
					)
					.map( ( group ) => (
						<div key={ group.group }>
							<h3 className="devorba-nav-list__group">
								{ group.label }
							</h3>
							<ul className="devorba-nav-list">
								{ group.sources.map( ( source ) => (
									<li key={ source.id }>
										<SourceLink
											id={ source.id }
											label={ source.label }
											count={ source.count || 0 }
											translated={ translatedOf(
												source
											) }
											lang={ lang }
											isCurrent={ source.id === current }
											onSelect={ onSelect }
										/>
									</li>
								) ) }
							</ul>
						</div>
					) ) }
			</nav>
		</div>
	);
}
