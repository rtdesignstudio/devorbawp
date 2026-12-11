/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getConfig } from '../store';

/**
 * One language whose WordPress translation is missing: why it matters, and a button that installs
 * the WordPress, plugin and theme translations of its locale (POST /language-packs).
 *
 * @param {Object}   props
 * @param {Object}   props.pack     { code, locale, name }.
 * @param {Function} props.onResult Called with the server's answer.
 */
function PackNotice( { pack, onResult } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const namespace = getConfig().restNamespace || 'devorba/v1';
	const install = () => {
		setBusy( true );
		setError( '' );
		apiFetch( {
			path: `/${ namespace }/language-packs`,
			method: 'POST',
			data: { locale: pack.locale },
		} )
			.then( ( response ) => onResult( pack, response ) )
			.catch( ( failure ) =>
				setError(
					( failure && failure.message ) ||
						__(
							'The translations could not be installed. Try again later.',
							'devorba'
						)
				)
			)
			.finally( () => setBusy( false ) );
	};
	return (
		<Notice status="warning" isDismissible={ false }>
			<p>
				{ sprintf(
					/* translators: %s: a language name. */
					__(
						'The WordPress translations for %s are not installed: on its pages, the texts of WordPress, the theme and plugins (search titles, dates, form messages) stay in English.',
						'devorba'
					),
					pack.name
				) }
			</p>
			<p>
				<Button
					variant="secondary"
					onClick={ install }
					isBusy={ busy }
					disabled={ busy }
				>
					{ sprintf(
						/* translators: %s: a language name. */
						__(
							'Install WordPress, plugin and theme translations for %s',
							'devorba'
						),
						pack.name
					) }
				</Button>
			</p>
			{ error && <p role="alert">{ error }</p> }
		</Notice>
	);
}

/**
 * What an install did, as sentences.
 *
 * @param {Object} result { installed, unavailable, failed }.
 * @return {string[]} Sentences.
 */
function resultLines( result ) {
	const lines = [];
	if ( result.installed && result.installed.length ) {
		lines.push(
			sprintf(
				/* translators: %s: comma-separated names (WordPress, plugins, themes). */
				__( 'Installed: %s.', 'devorba' ),
				result.installed.join( ', ' )
			)
		);
	}
	if ( result.unavailable && result.unavailable.length ) {
		lines.push(
			sprintf(
				/* translators: %s: comma-separated names of plugins or themes. */
				__(
					'No translations on WordPress.org (normal for plugins and themes not published there): %s.',
					'devorba'
				),
				result.unavailable.join( ', ' )
			)
		);
	}
	if ( result.unreachable ) {
		lines.push(
			__(
				'WordPress.org could not be reached. Check the connection of the site and try again later.',
				'devorba'
			)
		);
	}
	if ( result.failed && result.failed.length ) {
		lines.push(
			sprintf(
				/* translators: %s: comma-separated names. */
				__( 'Could not be installed: %s.', 'devorba' ),
				result.failed.join( ', ' )
			)
		);
	}
	return lines;
}

/**
 * The notices of the Languages section about missing WordPress translations, and the results of
 * the installs done from them.
 *
 * @param {Object}   props
 * @param {Object[]} props.packs    Missing packs (GET /settings languagePacks).
 * @param {Function} props.onChange Called with the new list of missing packs.
 */
export default function LanguagePacks( { packs, onChange } ) {
	const [ results, setResults ] = useState( [] );
	const onResult = ( pack, response ) => {
		setResults( ( current ) => [
			...current.filter( ( item ) => item.locale !== pack.locale ),
			{
				locale: pack.locale,
				name: pack.name,
				lines: resultLines( response ),
				ok: ! (
					response.unreachable ||
					( response.failed && response.failed.length )
				),
			},
		] );
		onChange(
			Array.isArray( response.languagePacks )
				? response.languagePacks
				: []
		);
	};
	if ( ! ( packs && packs.length ) && ! results.length ) {
		return null;
	}
	return (
		<div className="devorba-language-packs">
			{ results.map( ( result ) => (
				<Notice
					key={ result.locale }
					status={ result.ok ? 'success' : 'warning' }
					onRemove={ () =>
						setResults( ( current ) =>
							current.filter(
								( item ) => item.locale !== result.locale
							)
						)
					}
				>
					{ result.lines.map( ( line ) => (
						<p key={ line }>{ line }</p>
					) ) }
				</Notice>
			) ) }
			{ ( packs || [] ).map( ( pack ) => (
				<PackNotice
					key={ pack.locale }
					pack={ pack }
					onResult={ onResult }
				/>
			) ) }
		</div>
	);
}
