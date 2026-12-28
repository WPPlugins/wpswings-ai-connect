/**
 * Screens that are not built yet.
 */
import { Card, CardBody } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function Placeholder( { tab, headingRef } ) {
	const message =
		'later' === tab.stage
			? __( 'Coming in 1.0', 'wpswings-ai-connect' )
			: __( 'Coming next', 'wpswings-ai-connect' );

	return (
		<>
			<h1
				className="wps-ai-admin__title"
				tabIndex={ -1 }
				ref={ headingRef }
			>
				{ tab.label }
			</h1>
			<Card className="wps-ai-admin__card">
				<CardBody>
					<p className="wps-ai-admin__placeholder">{ message }</p>
				</CardBody>
			</Card>
		</>
	);
}
