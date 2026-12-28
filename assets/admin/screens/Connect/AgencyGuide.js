/**
 * Connect screen: a short hint and setup guide for people who look after many sites.
 *
 * @since 0.1.0
 */
import { useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import CopyButton from '../../components/CopyButton';

/**
 * Agency setup guide.
 *
 * @param {Object} props                Props.
 * @param {string} props.connectorName  Suggested connector name for this site.
 * @param {string} props.connectionsUrl URL of the Connections screen.
 */
export default function AgencyGuide( { connectorName, connectionsUrl } ) {
	const nameField = useRef( null );

	return (
		<section
			className="wps-ai-panel wps-ai-agency"
			aria-labelledby="wps-ai-agency-heading"
		>
			<h2 id="wps-ai-agency-heading" className="wps-ai-panel__title">
				{ __( 'Looking after many client sites?', 'wpswings-ai-connect' ) }
			</h2>
			<p className="wps-ai-agency__lead">
				{ __(
					'Connect each site on its own. Every client site keeps its own consent, permissions, approvals and activity log.',
					'wpswings-ai-connect'
				) }
			</p>
			<details className="wps-ai-agency__details">
				<summary className="wps-ai-agency__summary">
					{ __( 'Agency setup guide', 'wpswings-ai-connect' ) }
				</summary>
				<ol className="wps-ai-agency__steps">
					<li>
						{ __(
							'On each client site, give every staff member their own WordPress user with only the role they need. Each person connects with their own account, so the activity log shows who did what.',
							'wpswings-ai-connect'
						) }
					</li>
					<li>
						<span>
							{ __(
								'Name the connector in Claude or ChatGPT after the site, so you can tell your connections apart. For this site:',
								'wpswings-ai-connect'
							) }
						</span>
						<span className="wps-ai-agency__name-row">
							<input
								ref={ nameField }
								className="wps-ai-agency__name"
								type="text"
								readOnly
								value={ connectorName }
								aria-label={ __(
									'Suggested connector name',
									'wpswings-ai-connect'
								) }
								onFocus={ ( event ) => event.target.select() }
							/>
							<CopyButton
								text={ connectorName }
								target={ nameField }
								variant="secondary"
								label={ __( 'Copy name', 'wpswings-ai-connect' ) }
							/>
						</span>
					</li>
					<li>
						{ __(
							'In each chat, switch on only the sites it needs. Fewer connected sites means fewer tools to choose from and less chance of a change on the wrong site.',
							'wpswings-ai-connect'
						) }
					</li>
					<li>
						{ __(
							'When a contract ends, revoke the connection on the client site and remove your staff users there.',
							'wpswings-ai-connect'
						) }{ ' ' }
						<a href={ connectionsUrl }>
							{ __( 'Open Connections', 'wpswings-ai-connect' ) }
						</a>
					</li>
				</ol>
			</details>
		</section>
	);
}
