/**
 * The admin shell: header, tab bar and the current screen.
 */
import { useEffect, useMemo, useRef } from '@wordpress/element';

import Header from './components/Header';
import NavTabs from './components/NavTabs';
import Placeholder from './components/Placeholder';
import ChatScreen from './screens/Chat';
import ActivityScreen from './screens/Activity';
import ApprovalsScreen from './screens/Approvals';
import ConnectScreen from './screens/Connect';
import ConnectionsScreen from './screens/Connections';
import HealthScreen from './screens/Health';
import PermissionsScreen from './screens/Permissions';
import { useTab } from './router';

const SCREENS = {
	chat: ChatScreen,
	activity: ActivityScreen,
	approvals: ApprovalsScreen,
	connect: ConnectScreen,
	connections: ConnectionsScreen,
	health: HealthScreen,
	permissions: PermissionsScreen,
};

export default function App( { config } ) {
	const ids = useMemo( () => config.tabs.map( ( t ) => t.id ), [ config ] );
	const [ tab, navigate ] = useTab( ids, config.pageUrl );
	const current = config.tabs.find( ( t ) => t.id === tab );
	const Screen = SCREENS[ tab ];
	const heading = useRef( null );
	const first = useRef( true );

	useEffect( () => {
		document.title = document.title.replace(
			/^[^‹]*‹/,
			`${ current.label } ‹`
		);
		// Move focus to the new screen's heading after a tab switch (not on first load).
		if ( first.current ) {
			first.current = false;
		} else if ( heading.current ) {
			heading.current.focus();
		}
	}, [ current ] );

	return (
		<div className="wps-ai-admin__shell">
			{ /* Plain divs: wp-admin already has the page's main landmark, and the app sits inside it. */ }
			<div className="wps-ai-admin__header">
				<Header
					brandName={ config.brandName }
					status={ config.status }
				/>
				<NavTabs
					tabs={ config.tabs }
					current={ tab }
					pageUrl={ config.pageUrl }
					onNavigate={ navigate }
				/>
			</div>
			<div className="wps-ai-admin__content">
				{ Screen ? (
					<Screen
						config={ config }
						headingRef={ heading }
						onNavigate={ navigate }
					/>
				) : (
					<Placeholder tab={ current } headingRef={ heading } />
				) }
			</div>
		</div>
	);
}
