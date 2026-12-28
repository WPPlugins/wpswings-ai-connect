/**
 * Opt-in anonymous weekly stats, at the foot of the Activity screen. Shown only once the
 * WPSwings stats service is live; says exactly what is sent.
 */
import apiFetch from '@wordpress/api-fetch';
import { ToggleControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default function Telemetry( { restBase } ) {
	const [ settings, setSettings ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ message, setMessage ] = useState( '' );
	const path = `/${ restBase }/settings`;

	useEffect( () => {
		apiFetch( { path } )
			.then( setSettings )
			.catch( () => {} );
	}, [ path ] );

	if ( ! settings || ! settings.telemetry_available ) {
		return null;
	}

	const change = ( on ) => {
		setBusy( true );
		setMessage( '' );
		apiFetch( { path, method: 'POST', data: { telemetry: on } } )
			.then( ( data ) => {
				setSettings( data );
				setMessage(
					data.telemetry
						? __(
								'Thank you. Stats are sent once a week.',
								'wpswings-ai-connect'
							)
						: __( 'Turned off. Nothing more is sent.', 'wpswings-ai-connect' )
				);
			} )
			.catch( ( e ) =>
				setMessage(
					( e && e.message ) || __( 'Could not save.', 'wpswings-ai-connect' )
				)
			)
			.finally( () => setBusy( false ) );
	};

	return (
		<section
			className="wps-ai-telemetry"
			aria-labelledby="wps-ai-telemetry-heading"
		>
			<h2
				id="wps-ai-telemetry-heading"
				className="wps-ai-telemetry__title"
			>
				{ __( 'Share anonymous stats', 'wpswings-ai-connect' ) }{ ' ' }
				<span className="wps-ai-telemetry__badge">
					{ __( 'Optional', 'wpswings-ai-connect' ) }
				</span>
			</h2>
			<p className="wps-ai-telemetry__desc">
				{ __(
					'Help WPSwings see how often AI connections work and what blocks them. Once a week, only this is sent:',
					'wpswings-ai-connect'
				) }
			</p>
			<ul className="wps-ai-telemetry__list">
				<li>
					{ __(
						'How many AI actions of the last 7 days succeeded, failed, were refused, rate limited, waited for approval or were undone. Counts only.',
						'wpswings-ai-connect'
					) }
				</li>
				<li>
					{ __(
						'The names of this plugin’s Health checks that do not pass, such as “Authorization header”, without their details.',
						'wpswings-ai-connect'
					) }
				</li>
				<li>
					{ __(
						'The versions of this plugin, WordPress and PHP.',
						'wpswings-ai-connect'
					) }
				</li>
			</ul>
			<p className="wps-ai-telemetry__desc">
				{ __(
					'Never your site address, content, users, AI apps or what they did. Like any request, it shows WPSwings your server’s IP address. Turning this off stops it at once.',
					'wpswings-ai-connect'
				) }
			</p>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __(
					'Send anonymous weekly stats to WPSwings',
					'wpswings-ai-connect'
				) }
				checked={ !! settings.telemetry }
				disabled={ busy }
				onChange={ change }
			/>
			<p className="wps-ai-telemetry__message" role="status">
				{ message }
			</p>
		</section>
	);
}
