/**
 * WordPress dependencies
 */
import { Button, Notice, Spinner, VisuallyHidden } from '@wordpress/components';
import { dateI18n, getSettings as getDateSettings } from '@wordpress/date';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Flag from '../components/flag';
import LanguageProgress, { percent } from '../components/language-progress';
import Panel, { PageHeader } from '../components/panel';
import { adminPage, getConfig, languageName, useApi } from '../store';

/**
 * A card of the Overview grid, a region named by its heading.
 *
 * @param {Object}  props
 * @param {string}  props.id       Heading id.
 * @param {string}  props.title    Heading.
 * @param {Element} props.children Body.
 */
function OverviewCard( { id, title, children } ) {
	return (
		<Panel
			className="devorba-overview__card"
			title={ title }
			titleId={ id }
		>
			{ children }
		</Panel>
	);
}

/**
 * Translated content per language (all translatable types together), with a link to a list that
 * still misses translations in that language.
 *
 * @param {Object} props
 * @param {Object} props.stats GET /stats.
 */
function ContentCard( { stats } ) {
	const title = __( 'Translated content', 'devorba' );
	if ( ! stats.languages.length ) {
		return (
			<OverviewCard id="devorba-overview-content" title={ title }>
				<p>
					{ __(
						'Only the default language is active: add a language to start translating.',
						'devorba'
					) }
				</p>
				<Button
					variant="secondary"
					href={ adminPage( 'devorba-settings' ) }
				>
					{ __( 'Add a language', 'devorba' ) }
				</Button>
			</OverviewCard>
		);
	}
	const total = stats.content.reduce( ( sum, row ) => sum + row.total, 0 );
	return (
		<OverviewCard id="devorba-overview-content" title={ title }>
			{ stats.languages.map( ( lang ) => {
				const done = stats.content.reduce(
					( sum, row ) => sum + ( row.translated[ lang ] || 0 ),
					0
				);
				const missing = stats.todo.find(
					( item ) =>
						'content_missing' === item.code && item.lang === lang
				);
				return (
					<LanguageProgress
						key={ lang }
						code={ lang }
						value={ percent( done, total ) }
					>
						{ missing && (
							<a
								href={ missing.link }
								aria-label={ sprintf(
									/* translators: %s: a language name. */
									__( 'See what is missing (%s)', 'devorba' ),
									languageName( lang )
								) }
							>
								{ __( 'See what is missing', 'devorba' ) }
							</a>
						) }
					</LanguageProgress>
				);
			} ) }
		</OverviewCard>
	);
}

/**
 * Untranslated strings per language and the way to the Strings screen, filtered on the language
 * that misses the most.
 *
 * @param {Object} props
 * @param {Object} props.stats GET /stats.
 */
function StringsCard( { stats } ) {
	const untranslated = stats.strings.untranslated || {};
	let worst = '';
	stats.languages.forEach( ( lang ) => {
		if (
			( untranslated[ lang ] || 0 ) > 0 &&
			( '' === worst || untranslated[ lang ] > untranslated[ worst ] )
		) {
			worst = lang;
		}
	} );
	const canTranslate = false !== getConfig().canTranslate;
	return (
		<OverviewCard
			id="devorba-overview-strings"
			title={ __( 'Strings', 'devorba' ) }
		>
			<p className="devorba-overview__note">
				{ __(
					'Texts of the theme, plugins and site settings.',
					'devorba'
				) }
			</p>
			{ stats.languages.length > 0 && (
				<ul className="devorba-overview__list">
					{ stats.languages.map( ( lang ) => {
						const n = untranslated[ lang ] || 0;
						return (
							<li
								key={ lang }
								className="devorba-overview__language"
							>
								<span className="devorba-language-progress__name">
									<Flag code={ lang } size={ 18 } />
									{ languageName( lang ) }
								</span>
								<span>
									{ n > 0
										? sprintf(
												/* translators: %d: number of strings. */
												_n(
													'%d untranslated string',
													'%d untranslated strings',
													n,
													'devorba'
												),
												n
										  )
										: __( 'All translated', 'devorba' ) }
								</span>
							</li>
						);
					} ) }
				</ul>
			) }
			{ canTranslate &&
				( worst ? (
					<Button
						variant="primary"
						href={ adminPage( 'devorba-strings', {
							status: 'untranslated',
							lang: worst,
						} ) }
					>
						{ __( 'Translate strings', 'devorba' ) }
					</Button>
				) : (
					<Button
						variant="secondary"
						href={ adminPage( 'devorba-strings' ) }
					>
						{ __( 'Open the strings', 'devorba' ) }
					</Button>
				) ) }
		</OverviewCard>
	);
}

/**
 * The generated to-do list.
 *
 * @param {Object} props
 * @param {Object} props.stats GET /stats.
 */
function TodoCard( { stats } ) {
	return (
		<OverviewCard
			id="devorba-overview-todo"
			title={ __( 'To do', 'devorba' ) }
		>
			{ stats.todo.length ? (
				<ul className="devorba-overview__todo">
					{ stats.todo.map( ( item, i ) => (
						<li key={ `${ item.code }-${ item.lang || i }` }>
							<a href={ item.link }>{ item.label }</a>
						</li>
					) ) }
				</ul>
			) : (
				<p>{ __( 'Nothing to do.', 'devorba' ) }</p>
			) }
		</OverviewCard>
	);
}

/**
 * State of the WPML import and the link to its report; only on a migrated site.
 *
 * @param {Object} props
 * @param {Object} props.state The import part of GET /stats.
 */
function ImportCard( { state } ) {
	let result = __( 'Finished.', 'devorba' );
	if ( true === state.reportOk ) {
		result = __( 'Finished, verification passed.', 'devorba' );
	} else if ( false === state.reportOk ) {
		result = __( 'Finished, the verification found problems.', 'devorba' );
	}
	return (
		<OverviewCard
			id="devorba-overview-import"
			title={ __( 'Import from WPML', 'devorba' ) }
		>
			<p>
				{ state.migratedAt > 0 &&
					sprintf(
						/* translators: %s: a date. */
						__( 'Migrated from WPML on %s.', 'devorba' ),
						dateI18n(
							getDateSettings().formats.date,
							state.migratedAt * 1000
						)
					) }{ ' ' }
				{ result }
			</p>
			<a href={ state.link }>{ __( 'See the report', 'devorba' ) }</a>
		</OverviewCard>
	);
}

/**
 * The Overview screen: translated content, strings, to-do list and, after a migration, the import.
 */
export default function Overview() {
	const { data, error, loading } = useApi( '/stats' );
	let body;
	if ( loading ) {
		body = (
			<div className="devorba-overview__loading">
				<Spinner />
				<VisuallyHidden as="span">
					{ __( 'Loading…', 'devorba' ) }
				</VisuallyHidden>
			</div>
		);
	} else if ( error ) {
		body = (
			<Notice status="error" isDismissible={ false }>
				{ error.message ||
					__(
						'The numbers could not be loaded. Reload the page to try again.',
						'devorba'
					) }
			</Notice>
		);
	} else {
		body = (
			<div className="devorba-overview">
				<ContentCard stats={ data } />
				<StringsCard stats={ data } />
				<TodoCard stats={ data } />
				{ data.import && data.import.migrated && (
					<ImportCard state={ data.import } />
				) }
			</div>
		);
	}
	return (
		<>
			<PageHeader
				title={ __( 'Overview', 'devorba' ) }
				subtitle={ __(
					'How far the translation of the site has come, and what is left to do.',
					'devorba'
				) }
			/>
			{ body }
		</>
	);
}
