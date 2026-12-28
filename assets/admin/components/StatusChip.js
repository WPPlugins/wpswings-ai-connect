/**
 * A health check as a small chip: pass, warn, fail or not run.
 */
import { __ } from '@wordpress/i18n';

const ICONS = {
	pass: '✓',
	warn: '!',
	fail: '✕',
	not_run: '–',
};

/**
 * Words for a status, for screen readers.
 *
 * @param {string} status Status.
 * @return {string} Text.
 */
function statusText( status ) {
	switch ( status ) {
		case 'pass':
			return __( 'passed', 'wpswings-ai-connect' );
		case 'warn':
			return __( 'warning', 'wpswings-ai-connect' );
		case 'fail':
			return __( 'failed', 'wpswings-ai-connect' );
		default:
			return __( 'not checked yet', 'wpswings-ai-connect' );
	}
}

export default function StatusChip( { label, status } ) {
	const known = ICONS[ status ] ? status : 'not_run';
	return (
		<span
			className={ `wps-ai-chip wps-ai-chip--${ known.replace(
				'_',
				'-'
			) }` }
		>
			<span aria-hidden="true">{ ICONS[ known ] }</span>
			{ label }
			<span className="screen-reader-text">
				{ ', ' + statusText( known ) }
			</span>
		</span>
	);
}
