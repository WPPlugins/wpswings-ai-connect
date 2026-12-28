/**
 * Developer tools: the Application Password callout and the setup-line builder.
 * The password stays in this component's state: it is never sent or stored.
 */
import { useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import CopyButton from '../../components/CopyButton';
import { basicCredentials, setupLine } from './setup-line';

export default function DevTools( { assistant, data } ) {
	const [ password, setPassword ] = useState( '' );
	const output = useRef( null );
	const typed = password.trim() !== '';
	const credentials = typed
		? basicCredentials( data.user_login, password )
		: '…';
	const line = setupLine( assistant, data.mcp_url, credentials );

	return (
		<>
			<div className="wps-ai-callout">
				<p className="wps-ai-callout__text">
					<strong>
						{ __(
							'Developer tools sign in with an Application Password.',
							'wpswings-ai-connect'
						) }
					</strong>{ ' ' }
					{ __(
						'It acts as your user, with your permissions, and skips the access request screen. It shows up under Connections, where you can revoke it.',
						'wpswings-ai-connect'
					) }
					{ ! data.app_passwords_available && (
						<>
							{ ' ' }
							{ __(
								'Application Passwords are not available for your account on this site.',
								'wpswings-ai-connect'
							) }
						</>
					) }
				</p>
				{ data.app_passwords_available && (
					<a
						className="wps-ai-button-outline"
						href={ data.profile_url }
					>
						{ __( 'Create Application Password', 'wpswings-ai-connect' ) }
					</a>
				) }
			</div>
			<div className="wps-ai-builder">
				<label
					htmlFor="wps-ai-app-password"
					className="wps-ai-builder__label"
				>
					{ __(
						'Paste the Application Password to build your setup line',
						'wpswings-ai-connect'
					) }
				</label>
				<input
					id="wps-ai-app-password"
					className="wps-ai-builder__input"
					type="password"
					autoComplete="off"
					spellCheck={ false }
					placeholder="xxxx xxxx xxxx xxxx xxxx xxxx"
					aria-describedby="wps-ai-app-password-hint"
					value={ password }
					onChange={ ( event ) => setPassword( event.target.value ) }
				/>
				<p
					id="wps-ai-app-password-hint"
					className="wps-ai-builder__hint"
				>
					{ __(
						'Built in your browser only. The password is never sent or stored.',
						'wpswings-ai-connect'
					) }
				</p>
				<div className="wps-ai-builder__row">
					<pre
						ref={ output }
						className="wps-ai-builder__line"
						aria-label={
							'cursor' === assistant
								? __(
										'Cursor setup for ~/.cursor/mcp.json',
										'wpswings-ai-connect'
									)
								: __( 'Claude Code setup command', 'wpswings-ai-connect' )
						}
					>
						<code>{ line }</code>
					</pre>
					<CopyButton
						text={ line }
						target={ output }
						variant="secondary"
						disabled={ ! typed }
					/>
				</div>
			</div>
		</>
	);
}
