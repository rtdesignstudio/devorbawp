/**
 * Settings → Language switcher: how to put the switcher on the site (block, shortcode, PHP function,
 * menu item), with copy buttons for the code.
 */

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import { Button } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import {
	createInterpolateElement,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

export const SHORTCODE = '[devorba_switcher]';
export const PHP = '<?php echo devorba_language_switcher(); ?>';
export const MENU_URL = '#devorba-switcher';

/**
 * Copy $text through a selected, hidden textarea (pages served over plain HTTP have no Clipboard
 * API, and it may refuse).
 *
 * @param {string} text Text.
 * @return {boolean} Whether the browser copied it.
 */
function copyWithSelection( text ) {
	const area = document.createElement( 'textarea' );
	area.value = text;
	area.setAttribute( 'readonly', '' );
	area.style.position = 'fixed';
	area.style.opacity = '0';
	document.body.appendChild( area );
	area.select();
	let copied = false;
	try {
		copied = !! document.execCommand( 'copy' );
	} catch ( error ) {
		copied = false;
	} finally {
		document.body.removeChild( area );
	}
	return copied;
}

/**
 * Put $text on the clipboard: the Clipboard API, else (missing or refused) a selected textarea.
 *
 * @param {string} text Text.
 * @return {Promise<boolean>} Whether it was copied.
 */
function copyText( text ) {
	const { clipboard } = window.navigator;
	if ( clipboard && clipboard.writeText ) {
		return Promise.resolve()
			.then( () => clipboard.writeText( text ) )
			.then(
				() => true,
				() => copyWithSelection( text )
			);
	}
	return Promise.resolve( copyWithSelection( text ) );
}

let codeIds = 0;

/**
 * A line of code with a Copy button. The button is named by its visible text and described by the
 * code; "Copied" is also announced.
 *
 * @param {Object} props
 * @param {string} props.code The code.
 */
function CopyCode( { code } ) {
	const [ copied, setCopied ] = useState( false );
	const [ id ] = useState( () => `devorba-switcher-code-${ ++codeIds }` );
	const timer = useRef( null );
	const live = useRef( true );
	const { createErrorNotice } = useDispatch( noticesStore );
	useEffect(
		() => () => {
			live.current = false;
			clearTimeout( timer.current );
		},
		[]
	);
	const copy = () =>
		copyText( code ).then( ( done ) => {
			if ( ! live.current ) {
				return;
			}
			if ( ! done ) {
				createErrorNotice(
					__(
						'The code could not be copied. Select it and copy it yourself.',
						'devorba'
					),
					{ type: 'snackbar' }
				);
				return;
			}
			setCopied( true );
			speak( __( 'Copied', 'devorba' ) );
			clearTimeout( timer.current );
			timer.current = setTimeout( () => setCopied( false ), 2000 );
		} );
	return (
		<div className="devorba-switcher-settings__code">
			<code id={ id }>{ code }</code>
			<Button
				variant="secondary"
				size="compact"
				aria-describedby={ id }
				onClick={ copy }
			>
				{ copied ? __( 'Copied', 'devorba' ) : __( 'Copy', 'devorba' ) }
			</Button>
		</div>
	);
}

/**
 * One way of adding the switcher.
 *
 * @param {Object}  props
 * @param {string}  props.title    Title.
 * @param {Element} props.children Explanation.
 */
function Way( { title, children } ) {
	return (
		<li className="devorba-switcher-settings__way">
			<h4 className="devorba-switcher-settings__way-title">{ title }</h4>
			{ children }
		</li>
	);
}

/**
 * The how-to.
 *
 * @param {Object} props
 * @param {Object} props.theme catalog.theme: { blockTheme, menus, menusUrl }.
 */
export default function HowTo( { theme = {} } ) {
	const known = 'boolean' === typeof theme.blockTheme;
	const classic = ! known || theme.menus;
	const blocks = ! known || theme.blockTheme;
	return (
		<>
			<p className="devorba-settings__intro">
				{ __(
					'The switcher links each language to the translation of the page being read (or to the home page of a language that has none). Put it wherever visitors look for it:',
					'devorba'
				) }
			</p>
			<ul className="devorba-switcher-settings__ways">
				<Way title={ __( 'Block', 'devorba' ) }>
					<p>
						{ __(
							'In the editor, the Site Editor (for example in the header) or Appearance → Widgets, add the Language switcher block. Its sidebar can change its look for that place only.',
							'devorba'
						) }
					</p>
				</Way>
				<Way title={ __( 'Shortcode', 'devorba' ) }>
					<p>
						{ __(
							'In any text, widget or page builder. Attributes change its look for that place: style="dropdown", flags="0", names="both", current="0", skip_missing="1".',
							'devorba'
						) }
					</p>
					<CopyCode code={ SHORTCODE } />
				</Way>
				<Way title={ __( 'PHP, in a theme template', 'devorba' ) }>
					<p>
						{ __(
							"The same options as an array: devorba_language_switcher( array( 'style' => 'dropdown' ) ).",
							'devorba'
						) }
					</p>
					<CopyCode code={ PHP } />
				</Way>
				<Way title={ __( 'Menu item', 'devorba' ) }>
					{ classic && (
						<p>
							{ createInterpolateElement(
								__(
									'In <menus>Appearance → Menus</menus>, open the “Language switcher” box and add it to a menu. On the site it becomes the languages: a link for each one (list), or the current language with the others in its submenu (dropdown).',
									'devorba'
								),
								{
									menus:
										theme.menus && theme.menusUrl ? (
											// The text is given by the translation.
											// eslint-disable-next-line jsx-a11y/anchor-has-content
											<a href={ theme.menusUrl } />
										) : (
											<strong />
										),
								}
							) }
						</p>
					) }
					{ blocks && (
						<p>
							{ __(
								'In a block theme: in the Site Editor, add a Custom Link to the Navigation block, with this address. It becomes the languages the same way.',
								'devorba'
							) }
						</p>
					) }
					<p>
						{ __(
							'Its dropdown opens the way the theme’s menus do; in a block theme, as set in the Navigation block (“Open on click”), not by the setting below.',
							'devorba'
						) }
					</p>
					<CopyCode code={ MENU_URL } />
				</Way>
			</ul>
			<p className="devorba-switcher-settings__note">
				{ __(
					'All of them look as set below, unless a block or a shortcode sets its own look.',
					'devorba'
				) }
			</p>
		</>
	);
}
