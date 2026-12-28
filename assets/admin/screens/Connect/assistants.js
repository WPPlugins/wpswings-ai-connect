/**
 * The assistants on the Connect screen and their steps.
 */
import { __ } from '@wordpress/i18n';

/**
 * Assistants in display order. dev: signs in with an Application Password.
 *
 * @return {Array<Object>} Assistants.
 */
export default function assistants() {
	const oauth = __( 'Sign in with OAuth', 'wpswings-ai-connect' );
	const appPassword = __( 'Application Password', 'wpswings-ai-connect' );
	return [
		{
			id: 'claude',
			name: __( 'Claude.ai', 'wpswings-ai-connect' ),
			how: oauth,
			dev: false,
			steps: [
				__(
					'Open Settings › Connectors in Claude and add a custom connector.',
					'wpswings-ai-connect'
				),
				__(
					'Paste your MCP server URL and name it after this site.',
					'wpswings-ai-connect'
				),
				__(
					'Sign in to this site when asked, then approve the access request.',
					'wpswings-ai-connect'
				),
			],
		},
		{
			id: 'chatgpt',
			name: __( 'ChatGPT', 'wpswings-ai-connect' ),
			how: oauth,
			dev: false,
			steps: [
				__(
					'Open the connector settings in ChatGPT and add a new connector.',
					'wpswings-ai-connect'
				),
				__(
					'Paste your MCP server URL and choose OAuth sign-in.',
					'wpswings-ai-connect'
				),
				__(
					'Sign in to this site when asked, then approve the access request.',
					'wpswings-ai-connect'
				),
			],
		},
		{
			id: 'claude-code',
			name: __( 'Claude Code', 'wpswings-ai-connect' ),
			how: appPassword,
			dev: true,
			steps: [
				__(
					'Create an Application Password for your user (button below).',
					'wpswings-ai-connect'
				),
				__(
					'Add this site as an MCP server with the URL and the password.',
					'wpswings-ai-connect'
				),
				__(
					'Check the connection in Claude Code; the tools list should load.',
					'wpswings-ai-connect'
				),
			],
		},
		{
			id: 'cursor',
			name: __( 'Cursor', 'wpswings-ai-connect' ),
			how: appPassword,
			dev: true,
			steps: [
				__(
					'Create an Application Password for your user (button below).',
					'wpswings-ai-connect'
				),
				__(
					'In Cursor settings, add an MCP server with the URL and the password.',
					'wpswings-ai-connect'
				),
				__(
					'Reload Cursor and check that the tools list loads.',
					'wpswings-ai-connect'
				),
			],
		},
	];
}
