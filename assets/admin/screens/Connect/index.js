/**
 * Connect screen: the MCP URL, hosting checks and a guide per assistant.
 */
import apiFetch from '@wordpress/api-fetch';
import { Notice, Spinner } from '@wordpress/components';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import CopyButton from '../../components/CopyButton';
import StatusChip from '../../components/StatusChip';
import { tabUrl } from '../../router';
import AgencyGuide from './AgencyGuide';
import assistants from './assistants';
import ChoiceCards from './ChoiceCards';
import DevTools from './DevTools';
import InfoPanel from './InfoPanel';
import Steps from './Steps';
import './connect.scss';

/**
 * Chips shown before any health check ran.
 *
 * @return {Array<Object>} Checks.
 */
function notRunChecks() {
	return [
		{ id: 'https', label: __( 'Public HTTPS', 'wpswings-ai-connect' ) },
		{
			id: 'auth_header',
			label: __( 'Authorization header', 'wpswings-ai-connect' ),
		},
		{
			id: 'well_known',
			label: __( 'Sign-in discovery', 'wpswings-ai-connect' ),
		},
	].map( ( check ) => ( { ...check, status: 'not_run' } ) );
}

export default function ConnectScreen( { config, headingRef, onNavigate } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ picked, setPicked ] = useState( 'claude' );
	const urlField = useRef( null );
	const choices = useMemo( assistants, [] );
	const current = choices.find( ( c ) => c.id === picked ) || choices[ 0 ];

	useEffect( () => {
		let live = true;
		apiFetch( { path: `/${ config.restBase }/connect` } )
			.then( ( response ) => live && setData( response ) )
			.catch(
				( e ) =>
					live &&
					setError(
						( e && e.message ) ||
							__(
								'The connection details could not be loaded.',
								'wpswings-ai-connect'
							)
					)
			);
		return () => {
			live = false;
		};
	}, [ config.restBase ] );

	const healthUrl = tabUrl( config.pageUrl, 'health' );
	const checks = data && data.checks.length ? data.checks : notRunChecks();

	return (
		<>
			<div className="wps-ai-admin__intro">
				<h1
					className="wps-ai-admin__title"
					tabIndex={ -1 }
					ref={ headingRef }
				>
					{ __( 'Connect an AI assistant', 'wpswings-ai-connect' ) }
				</h1>
				<p className="wps-ai-admin__lead">
					{ __(
						'Let Claude, ChatGPT or your coding tools work on this site. You approve every connection and can revoke it at any time.',
						'wpswings-ai-connect'
					) }
				</p>
			</div>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ ! data && ! error && <Spinner /> }

			{ data && ! data.is_https && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'This site is not on HTTPS. Claude.ai and ChatGPT need public HTTPS; developer tools work locally.',
						'wpswings-ai-connect'
					) }
				</Notice>
			) }

			{ data && (
				<>
					<section
						className="wps-ai-panel wps-ai-url"
						aria-labelledby="wps-ai-url-heading"
					>
						<h2
							id="wps-ai-url-heading"
							className="wps-ai-url__title"
						>
							{ __( 'Your MCP server URL', 'wpswings-ai-connect' ) }
						</h2>
						<div className="wps-ai-url__row">
							<input
								ref={ urlField }
								className="wps-ai-url__field"
								type="text"
								readOnly
								value={ data.mcp_url }
								aria-labelledby="wps-ai-url-heading"
								onFocus={ ( event ) => event.target.select() }
							/>
							<CopyButton
								text={ data.mcp_url }
								target={ urlField }
								label={ __( 'Copy URL', 'wpswings-ai-connect' ) }
								className="wps-ai-url__copy"
							/>
						</div>
						<div className="wps-ai-url__checks">
							{ checks.map( ( check ) => (
								<StatusChip
									key={ check.id }
									label={ check.label }
									status={ check.status }
								/>
							) ) }
							<a
								href={ healthUrl }
								className="wps-ai-url__health"
								onClick={ ( event ) => {
									if (
										0 !== event.button ||
										event.metaKey ||
										event.ctrlKey ||
										event.shiftKey ||
										event.altKey
									) {
										return;
									}
									event.preventDefault();
									onNavigate( 'health' );
								} }
							>
								{ __( 'View all health checks', 'wpswings-ai-connect' ) }
							</a>
						</div>
					</section>

					<div className="wps-ai-connect__columns">
						<section
							className="wps-ai-panel wps-ai-connect__guide"
							aria-labelledby="wps-ai-pick-heading"
						>
							<h2
								id="wps-ai-pick-heading"
								className="wps-ai-panel__title"
							>
								{ __( 'Choose your assistant', 'wpswings-ai-connect' ) }
							</h2>
							<ChoiceCards
								label={ __( 'Assistant', 'wpswings-ai-connect' ) }
								choices={ choices }
								value={ current.id }
								onChange={ setPicked }
							/>
							<Steps steps={ current.steps } />
							{ current.dev && (
								<DevTools
									assistant={ current.id }
									data={ data }
								/>
							) }
							<p className="wps-ai-connect__note">
								{ __(
									'Claude.ai and ChatGPT need this site on public HTTPS. Local sites work with developer tools only.',
									'wpswings-ai-connect'
								) }
							</p>
						</section>
						<InfoPanel />
					</div>

					{ data.connector_name && (
						<AgencyGuide
							connectorName={ data.connector_name }
							connectionsUrl={ tabUrl(
								config.pageUrl,
								'connections'
							) }
						/>
					) }
				</>
			) }
		</>
	);
}
