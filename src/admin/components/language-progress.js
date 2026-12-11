/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Flag from './flag';
import { languageName } from '../store';

/**
 * Whole percent of done in total, rounded down (100 only when nothing is missing).
 *
 * @param {number} done  Done.
 * @param {number} total Total.
 * @return {number} 0 to 100.
 */
export function percent( done, total ) {
	if ( total <= 0 ) {
		return 100;
	}
	return Math.min( 100, Math.max( 0, Math.floor( ( done * 100 ) / total ) ) );
}

/**
 * One language: flag, name, a progress bar with its percent, and optional extra content.
 * WordPress 6.5 has no public ProgressBar component, hence the small accessible bar.
 *
 * @param {Object}  props
 * @param {string}  props.code     Language code.
 * @param {number}  props.value    Percent, 0 to 100.
 * @param {Element} props.children Extra content (a link).
 */
export default function LanguageProgress( { code, value, children } ) {
	const name = languageName( code );
	const label = sprintf(
		/* translators: %d: a percentage. */
		__( '%d%%', 'devorba' ),
		value
	);
	return (
		<div className="devorba-language-progress">
			<span className="devorba-language-progress__name">
				<Flag code={ code } size={ 18 } />
				{ name }
			</span>
			<div
				className="devorba-progress"
				role="progressbar"
				aria-label={ name }
				aria-valuemin={ 0 }
				aria-valuemax={ 100 }
				aria-valuenow={ value }
				aria-valuetext={ label }
			>
				<div
					className="devorba-progress__indicator"
					style={ { width: `${ value }%` } }
				/>
			</div>
			<span className="devorba-language-progress__value">{ label }</span>
			{ children && (
				<span className="devorba-language-progress__extra">
					{ children }
				</span>
			) }
		</div>
	);
}
