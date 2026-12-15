/**
 * WordPress dependencies
 */
import {
	ToggleControl,
	// Still experimental in @wordpress/components, and present in WordPress 6.5.
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalConfirmDialog as ConfirmDialog,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getConfig } from '../store';
import { asMap } from './utils';

/**
 * WooCommerce as App::config() reports it: active, and the number of translated shop items.
 *
 * @return {Object} { active, translated }.
 */
function woocommerce() {
	const config = getConfig().woocommerce || {};
	return {
		active: !! config.active,
		translated: parseInt( config.translated, 10 ) || 0,
	};
}

/**
 * The draft: each integration switch, as 0 / 1.
 *
 * @param {Object} settings Settings.
 * @return {Object} Draft.
 */
function init( settings ) {
	const integrations = asMap( settings.integrations );
	return {
		integrations: { woocommerce: integrations.woocommerce ? 1 : 0 },
	};
}

/**
 * POST /settings/integrations.
 *
 * @param {Object} draft Draft.
 * @return {Object} Request data.
 */
function payload( draft ) {
	return { integrations: { ...draft.integrations } };
}

/**
 * The Integrations section: the WooCommerce switch. Turning off the saved "on" while shop items
 * are translated asks first (the shop then shows the products of every language together); "Turn
 * off" saves it right away (then the page reloads, as after "Save changes").
 *
 * @param {Object}   props
 * @param {Object}   props.draft     Draft.
 * @param {Function} props.setDraft  Draft setter.
 * @param {Function} props.saveDraft Save a draft now.
 * @param {Object}   props.settings  Saved settings.
 */
function Edit( { draft, setDraft, saveDraft, settings } ) {
	const [ confirming, setConfirming ] = useState( false );
	const { translated } = woocommerce();
	// Only turning off a saved "on" asks: the shop was translated until now.
	const savedOn = !! asMap( settings.integrations ).woocommerce;
	const set = ( on ) =>
		setDraft( ( current ) => ( {
			...current,
			integrations: { ...current.integrations, woocommerce: on ? 1 : 0 },
		} ) );
	return (
		<div className="devorba-switches">
			<ul className="devorba-switches__list">
				<li className="devorba-switches__row">
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Translate the WooCommerce shop',
							'devorba'
						) }
						help={ __(
							'Products, categories, attributes, cart, checkout and emails in every language. Off: the shop stays in one language and DeVorbaWP loads none of its shop code.',
							'devorba'
						) }
						checked={ !! draft.integrations.woocommerce }
						onChange={ ( on ) => {
							if ( ! on && savedOn && translated > 0 ) {
								setConfirming( true );
								return;
							}
							set( on );
						} }
					/>
				</li>
			</ul>
			<ConfirmDialog
				isOpen={ confirming }
				// Passed on to the Modal: a visible title, which also names the dialog.
				title={ __( 'Turn off shop translation?', 'devorba' ) }
				__experimentalHideHeader={ false }
				// The header's × button (it cancels too), named apart from the Cancel button.
				closeButtonLabel={ __( 'Close', 'devorba' ) }
				onConfirm={ () => {
					setConfirming( false );
					saveDraft( {
						...draft,
						integrations: { ...draft.integrations, woocommerce: 0 },
					} );
				} }
				onCancel={ () => setConfirming( false ) }
				confirmButtonText={ __( 'Turn off', 'devorba' ) }
				cancelButtonText={ __( 'Cancel', 'devorba' ) }
			>
				<p>
					{ sprintf(
						/* translators: %d: number of translated shop items (products, categories, attributes). */
						_n(
							'%d translated shop item will stay saved, but products of every language will show together in the shop until you turn this back on.',
							'%d translated shop items will stay saved, but products of every language will show together in the shop until you turn this back on.',
							translated,
							'devorba'
						),
						translated
					) }
				</p>
				<p>
					{ __(
						'While it is off, sales and edits are not synced between languages. Turning it back on aligns each product’s stock to the smallest of its translations and resyncs the products.',
						'devorba'
					) }
				</p>
			</ConfirmDialog>
		</div>
	);
}

export default {
	id: 'integrations',
	title: () => __( 'Integrations', 'devorba' ),
	description: () =>
		__(
			'Translation of other plugins, such as a WooCommerce shop.',
			'devorba'
		),
	// Only on a site with WooCommerce active (App::config()).
	available: () => woocommerce().active,
	// The switch loads or unloads the shop code: the other sections and the catalog (Content's
	// WooCommerce group, Resync products) change with it, so the page is reloaded after a save.
	reloadAfterSave: true,
	init,
	payload,
	Edit,
};
