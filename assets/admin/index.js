/**
 * Admin app entry: mounts the shell into the menu page.
 */
import { createRoot } from '@wordpress/element';

import App from './App';
import './admin.scss';

const root = document.getElementById( 'wps-ai-admin' );
if ( root && window.wpsAiAdmin ) {
	createRoot( root ).render( <App config={ window.wpsAiAdmin } /> );
}
