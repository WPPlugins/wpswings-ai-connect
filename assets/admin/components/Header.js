/**
 * Logo mark, brand name, Beta pill and the status line.
 */
import { __ } from '@wordpress/i18n';

import StatusLine from './StatusLine';

export function LogoMark( { size = 32 } ) {
	return (
		<svg
			width={ size }
			height={ size }
			viewBox="0 0 28 28"
			aria-hidden="true"
			focusable="false"
		>
			<rect width="28" height="28" rx="8" fill="#4B32E0" />
			<path
				d="M7 18c3.2-7 10.8-7 14 0"
				stroke="#fff"
				strokeWidth="2.6"
				fill="none"
				strokeLinecap="round"
			/>
			<circle cx="20.5" cy="9" r="2.4" fill="#FFB547" />
		</svg>
	);
}

export default function Header( { brandName, status } ) {
	return (
		<div className="wps-ai-admin__brand-row">
			<LogoMark />
			<span className="wps-ai-admin__brand">{ brandName }</span>
			<span className="wps-ai-admin__pill">
				{ __( 'Beta', 'wpswings-ai-connect' ) }
			</span>
			<StatusLine status={ status } />
		</div>
	);
}
