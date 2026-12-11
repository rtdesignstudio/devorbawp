/**
 * Internal dependencies
 */
import Overview from './screens/overview';
import Settings from './screens/settings';
import Strings from './screens/strings';

/**
 * Screens of the admin app, by the data-screen value of the root element.
 */
const SCREENS = {
	overview: () => <Overview />,
	settings: () => <Settings />,
	strings: () => <Strings />,
};

/**
 * The admin app: picks the screen named by data-screen.
 *
 * @param {Object} props
 * @param {string} props.screen Screen name (overview, settings or strings).
 */
export default function App( { screen } ) {
	if ( ! Object.prototype.hasOwnProperty.call( SCREENS, screen ) ) {
		return null;
	}
	return (
		<div className={ `devorba-admin devorba-admin--${ screen }` }>
			{ SCREENS[ screen ]() }
		</div>
	);
}
