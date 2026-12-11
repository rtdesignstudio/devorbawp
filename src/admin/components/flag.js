/**
 * Internal dependencies
 */
import { getLanguage } from '../store';

/**
 * The flag of a language (4:3): from `src` when given (a catalog language), else from
 * languages[].flag of the config (an active language). Decorative: the language name is always
 * written next to it.
 *
 * @param {Object} props
 * @param {string} props.code Language code.
 * @param {string} props.src  Flag URL, for a language that is not active yet.
 * @param {number} props.size Width in pixels.
 */
export default function Flag( { code, src, size = 18 } ) {
	const language = src ? null : getLanguage( code );
	const url = src || ( language && language.flag );
	if ( ! url ) {
		return null;
	}
	return (
		<img
			className="devorba-flag"
			src={ url }
			alt=""
			width={ size }
			height={ Math.round( ( size * 3 ) / 4 ) }
		/>
	);
}
