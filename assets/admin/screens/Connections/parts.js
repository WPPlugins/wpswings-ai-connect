/**
 * Small pieces of the Connections screen.
 */
import { Button } from '@wordpress/components';
import { dateI18n, humanTimeDiff } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';

const TILES = [
	[ '#f4e9e1', '#8a3b12' ],
	[ '#e2f1ec', '#0b5e3a' ],
	[ '#eeebff', '#3a22c4' ],
	[ '#e5f0fa', '#135e96' ],
	[ '#fbeaf0', '#9b1c4a' ],
];

/**
 * Colours of a letter tile, stable for a name.
 *
 * @param {string} name Name.
 * @return {string[]} Background and text colour.
 */
function tileColours( name ) {
	let sum = 0;
	for ( let i = 0; i < name.length; i++ ) {
		sum += name.charCodeAt( i );
	}
	return TILES[ sum % TILES.length ];
}

/**
 * "4 minutes ago", or "Never".
 *
 * @param {?string} iso ISO 8601 time.
 * @return {string} Text.
 */
export function lastUsed( iso ) {
	return iso ? humanTimeDiff( iso ) : __( 'Never', 'wpswings-ai-connect' );
}

/**
 * A short date such as "3 Dec".
 *
 * @param {?string} iso ISO 8601 time.
 * @return {string} Date.
 */
export function shortDate( iso ) {
	return iso ? dateI18n( 'j M', iso ) : '';
}

/**
 * "maya (Editor)".
 *
 * @param {Object} user User summary: display_name, role.
 * @return {string} Text.
 */
export function actsAs( user ) {
	return user.role
		? sprintf(
				/* translators: 1: user display name, 2: role name. */
				__( '%1$s (%2$s)', 'wpswings-ai-connect' ),
				user.display_name,
				user.role
			)
		: user.display_name;
}

/**
 * @param {Object}   props        Props.
 * @param {string}   props.name   Name.
 * @param {string}   props.detail Second line.
 * @param {string=}  props.tile   Tile text; defaults to the name's first letter.
 * @param {boolean=} props.dark   Dark tile (developer tools).
 */
export function NameCell( { name, detail, tile, dark } ) {
	const [ bg, fg ] = dark ? [ '#1d1b3a', '#ffb547' ] : tileColours( name );
	const letter = tile || Array.from( name.trim() )[ 0 ] || '?';
	return (
		<div className="wps-ai-name-cell">
			<span
				className={ `wps-ai-tile${ dark ? ' wps-ai-tile--mono' : '' }` }
				style={ { background: bg, color: fg } }
				aria-hidden="true"
			>
				{ letter.toUpperCase() }
			</span>
			<span className="wps-ai-name-cell__text">
				<span className="wps-ai-name-cell__name">{ name }</span>
				<span className="wps-ai-name-cell__detail">{ detail }</span>
			</span>
		</div>
	);
}

const SCOPES = [
	[ 'wps.read', () => __( 'Read', 'wpswings-ai-connect' ) ],
	[ 'wps.write', () => __( 'Write', 'wpswings-ai-connect' ) ],
	[ 'wps.admin', () => __( 'Admin', 'wpswings-ai-connect' ) ],
	[ 'wps.customers', () => __( 'Customers', 'wpswings-ai-connect' ) ],
];

/**
 * @param {Object}   props        Props.
 * @param {string[]} props.scopes Granted scopes.
 */
export function ScopePills( { scopes } ) {
	return (
		<ul className="wps-ai-pills">
			{ SCOPES.filter( ( [ id ] ) => scopes.includes( id ) ).map(
				( [ id, label ] ) => (
					<li
						key={ id }
						className={ `wps-ai-pill wps-ai-pill--${ id.replace(
							'wps.',
							''
						) }` }
					>
						{ label() }
					</li>
				)
			) }
		</ul>
	);
}

/**
 * @param {Object}     props          Props.
 * @param {string}     props.label    Accessible label, such as "Revoke Claude for admin".
 * @param {() => void} props.onClick  Click handler.
 * @param {boolean}    props.disabled Disabled.
 */
export function RevokeButton( { label, onClick, disabled } ) {
	return (
		<Button
			variant="secondary"
			isDestructive
			className="wps-ai-revoke"
			onClick={ onClick }
			disabled={ disabled }
			aria-label={ label }
		>
			{ __( 'Revoke', 'wpswings-ai-connect' ) }
		</Button>
	);
}

/**
 * @param {Object}  props          Props.
 * @param {string}  props.title    Title.
 * @param {Element} props.children Body.
 */
export function EmptyState( { title, children } ) {
	return (
		<div className="wps-ai-empty">
			<p className="wps-ai-empty__title">{ title }</p>
			{ children }
		</div>
	);
}
