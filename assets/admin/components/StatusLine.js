/**
 * "Server ready · N AI clients connected".
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export default function StatusLine( { status } ) {
	const ready = status ? status.ready : null;
	const clients = status ? status.clients_connected : 0;

	let state = 'unknown';
	let label = __( 'Not checked yet', 'wpswings-ai-connect' );
	if ( true === ready ) {
		state = 'ready';
		label = __( 'Server ready', 'wpswings-ai-connect' );
	} else if ( false === ready ) {
		state = 'attention';
		label = __( 'Needs attention', 'wpswings-ai-connect' );
	}

	const connected = sprintf(
		/* translators: %d: number of connected AI clients. */
		_n(
			'%d AI client connected',
			'%d AI clients connected',
			clients,
			'wpswings-ai-connect'
		),
		clients
	);

	return (
		<p className="wps-ai-admin__status">
			<span
				className={ `wps-ai-admin__dot wps-ai-admin__dot--${ state }` }
				aria-hidden="true"
			/>
			{ label } · { connected }
		</p>
	);
}
