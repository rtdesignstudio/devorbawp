/**
 * WordPress dependencies
 */
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import App from './app';
import './style.scss';
// The styles of DataViews (field and string lists), in the app stylesheet so they get their RTL
// version; the script itself is loaded on demand.
import '@wordpress/dataviews/build-style/style.css';

const root = document.getElementById( 'devorba-admin' );
if ( root ) {
	createRoot( root ).render( <App screen={ root.dataset.screen } /> );
}
