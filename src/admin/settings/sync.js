/**
 * WordPress dependencies
 */
import { ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { asMap } from './utils';

/**
 * The flags of the `sync` setting this section shows (SettingsCatalog::SYNC_FLAGS; `delete` is
 * in Advanced), with their label and what they do.
 *
 * @return {Object[]} { flag, label, help }.
 */
function flags() {
	return [
		{
			flag: 'parent',
			label: __( 'Parent page', 'devorba' ),
			help: __(
				'When the parent of the original changes, each translation gets the translation of the new parent in its language, when there is one.',
				'devorba'
			),
		},
		{
			flag: 'template',
			label: __( 'Page template', 'devorba' ),
			help: __(
				'Translations use the same page template as the original.',
				'devorba'
			),
		},
		{
			flag: 'menu_order',
			label: __( 'Order', 'devorba' ),
			help: __(
				'The order number of the original (used to sort pages) is copied to its translations.',
				'devorba'
			),
		},
		{
			flag: 'date',
			label: __( 'Publish date', 'devorba' ),
			help: __(
				'When the publish date of the original changes, its translations get the same date.',
				'devorba'
			),
		},
		{
			flag: 'format',
			label: __( 'Post format', 'devorba' ),
			help: __(
				'Translations use the same post format (standard, gallery, video and so on) as the original.',
				'devorba'
			),
		},
		{
			flag: 'sticky',
			label: __( 'Sticky posts', 'devorba' ),
			help: __(
				'Making the original sticky, or not, does the same to its translations.',
				'devorba'
			),
		},
		{
			flag: 'comment_status',
			label: __( 'Comments open or closed', 'devorba' ),
			help: __(
				'Opening or closing comments on the original does the same on its translations.',
				'devorba'
			),
		},
		{
			flag: 'taxonomies',
			label: __( 'Categories, tags and other terms', 'devorba' ),
			help: __(
				'Terms added to or removed from the original are added to or removed from its translations, as their translation in each language when the taxonomy is translated.',
				'devorba'
			),
		},
	];
}

/**
 * The draft: each flag and media_duplicate, as 0 / 1.
 *
 * @param {Object} settings Settings.
 * @return {Object} Draft.
 */
function init( settings ) {
	const sync = asMap( settings.sync );
	const draft = {
		sync: {},
		media_duplicate: settings.media_duplicate ? 1 : 0,
	};
	flags().forEach( ( { flag } ) => {
		draft.sync[ flag ] = sync[ flag ] ? 1 : 0;
	} );
	return draft;
}

/**
 * POST /settings/sync: every flag of the section (a flag that is not sent keeps its value).
 *
 * @param {Object} draft Draft.
 * @return {Object} Request data.
 */
function payload( draft ) {
	return { sync: { ...draft.sync }, media_duplicate: draft.media_duplicate };
}

/**
 * The Synchronization section.
 *
 * @param {Object}   props
 * @param {Object}   props.draft    Draft.
 * @param {Function} props.setDraft Draft setter.
 */
function Edit( { draft, setDraft } ) {
	const setFlag = ( flag, on ) =>
		setDraft( ( current ) => ( {
			...current,
			sync: { ...current.sync, [ flag ]: on ? 1 : 0 },
		} ) );
	return (
		<div className="devorba-switches">
			<p className="devorba-settings__intro">
				{ __(
					'When you save an original, the changes to what is turned on here are copied to its translations. Saving a translation never changes the original.',
					'devorba'
				) }
			</p>
			<ul className="devorba-switches__list">
				{ flags().map( ( { flag, label, help } ) => (
					<li key={ flag } className="devorba-switches__row">
						<ToggleControl
							__nextHasNoMarginBottom
							label={ label }
							help={ help }
							checked={ !! draft.sync[ flag ] }
							onChange={ ( on ) => setFlag( flag, on ) }
						/>
					</li>
				) ) }
			</ul>
			<h3 className="devorba-switches__title">
				{ __( 'Media', 'devorba' ) }
			</h3>
			<ul className="devorba-switches__list">
				<li className="devorba-switches__row">
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Copy media files for each language',
							'devorba'
						) }
						help={ __(
							'Off (the default): every language uses the same media item, listed once in the media library, with the same title, caption and alternative text. On: each new upload, and each image of a post you duplicate, gets a copy in every other language: the same file, as a separate item whose title, caption and alternative text can be translated.',
							'devorba'
						) }
						checked={ !! draft.media_duplicate }
						onChange={ ( on ) =>
							setDraft( ( current ) => ( {
								...current,
								media_duplicate: on ? 1 : 0,
							} ) )
						}
					/>
				</li>
			</ul>
		</div>
	);
}

export default {
	id: 'sync',
	title: () => __( 'Synchronization', 'devorba' ),
	description: () =>
		__(
			'What is copied from an original to its translations when you save it.',
			'devorba'
		),
	init,
	payload,
	Edit,
};
