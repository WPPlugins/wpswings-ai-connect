/**
 * Tab bar: real links with aria-current; plain clicks switch without a reload.
 */
import { __ } from '@wordpress/i18n';

import { tabUrl } from '../router';

export default function NavTabs( { tabs, current, pageUrl, onNavigate } ) {
	const onClick = ( event, id ) => {
		// Let the browser handle new-tab and modified clicks.
		if (
			event.defaultPrevented ||
			event.button !== 0 ||
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey
		) {
			return;
		}
		event.preventDefault();
		onNavigate( id );
	};

	return (
		<nav
			className="wps-ai-admin__tabs"
			aria-label={ __( 'WPSwings AI Connect sections', 'wpswings-ai-connect' ) }
		>
			{ tabs.map( ( tab ) => (
				<a
					key={ tab.id }
					href={ tabUrl( pageUrl, tab.id ) }
					className="wps-ai-admin__tab"
					aria-current={ tab.id === current ? 'page' : undefined }
					onClick={ ( event ) => onClick( event, tab.id ) }
				>
					{ tab.label }
				</a>
			) ) }
		</nav>
	);
}
