/**
 * Setup lines for developer tools, built in the browser only: the password never leaves the page.
 */

/**
 * A short server name for the MCP config, from the URL's host: example-store.com → example-store.
 *
 * @param {string} mcpUrl MCP server URL.
 * @return {string} Name.
 */
export function serverName( mcpUrl ) {
	let host = '';
	try {
		host = new URL( mcpUrl ).hostname.toLowerCase();
	} catch {
		return 'wordpress';
	}
	const parts = host.replace( /^www\./, '' ).split( '.' );
	if ( parts.length > 1 && ! /^\d+$/.test( parts[ parts.length - 1 ] ) ) {
		parts.pop();
	}
	const name = parts
		.join( '-' )
		.replace( /[^a-z0-9-]+/g, '-' )
		.replace( /^-+|-+$/g, '' );
	return name || 'wordpress';
}

/**
 * Base64 of "login:password" (UTF-8), the HTTP Basic credentials. Spaces in the password are dropped:
 * WordPress shows Application Passwords in groups but ignores the spaces.
 *
 * @param {string} login    User login.
 * @param {string} password Application Password.
 * @return {string} Base64.
 */
export function basicCredentials( login, password ) {
	const bytes = new TextEncoder().encode(
		`${ login }:${ password.replace( /\s+/g, '' ) }`
	);
	let binary = '';
	bytes.forEach( ( b ) => {
		binary += String.fromCharCode( b );
	} );
	return window.btoa( binary );
}

/**
 * The setup line for an assistant.
 *
 * @param {string} assistant   'claude-code' or 'cursor'.
 * @param {string} mcpUrl      MCP server URL.
 * @param {string} credentials Base64 credentials, or a placeholder.
 * @return {string} Command (Claude Code) or JSON for ~/.cursor/mcp.json (Cursor).
 */
export function setupLine( assistant, mcpUrl, credentials ) {
	const name = serverName( mcpUrl );
	const header = `Basic ${ credentials }`;
	if ( 'cursor' === assistant ) {
		return JSON.stringify(
			{
				mcpServers: {
					[ name ]: {
						url: mcpUrl,
						headers: { Authorization: header },
					},
				},
			},
			null,
			2
		);
	}
	return `claude mcp add --transport http ${ name } ${ mcpUrl } --header "Authorization: ${ header }"`;
}
