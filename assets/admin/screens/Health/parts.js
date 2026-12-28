/**
 * Pieces of the Health screen.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Text with `inline code` between backticks, rendered as code. Never renders HTML.
 *
 * @param {Object} props      Props.
 * @param {string} props.text Text.
 */
export function RichText( { text } ) {
	return text.split( '`' ).map( ( part, i ) =>
		// Odd parts were between backticks.
		i % 2 ? (
			<code key={ i } className="wps-ai-code">
				{ part }
			</code>
		) : (
			part
		)
	);
}

/**
 * The visible state of a check: pass, warn, fail or untested.
 *
 * @param {Object} check Check.
 * @return {string} State.
 */
export function stateOf( check ) {
	if ( check.untested ) {
		return 'untested';
	}
	return check.status;
}

const ICONS = {
	pass: '✓',
	warn: '!',
	fail: '✕',
	untested: '?',
};

/**
 * @param {Object} props       Props.
 * @param {string} props.state pass, warn, fail or untested.
 */
export function StatusIcon( { state } ) {
	const labels = {
		pass: __( 'Passed', 'wpswings-ai-connect' ),
		warn: __( 'Warning', 'wpswings-ai-connect' ),
		fail: __( 'Failed', 'wpswings-ai-connect' ),
		untested: __( 'Could not test', 'wpswings-ai-connect' ),
	};
	return (
		<span
			className={ `wps-ai-status-icon wps-ai-status-icon--${ state }` }
			role="img"
			aria-label={ labels[ state ] }
		>
			<span aria-hidden="true">{ ICONS[ state ] }</span>
		</span>
	);
}

/**
 * @param {Object}   props        Props.
 * @param {number}   props.passed Checks passed.
 * @param {number}   props.total  Checks run.
 * @param {Object[]} props.checks Checks.
 */
export function ScoreBanner( { passed, total, checks } ) {
	const failed = checks.filter( ( c ) => 'fail' === c.status ).length;
	const warned = checks.filter( ( c ) => 'warn' === c.status ).length;

	let title = __( 'Assistants can connect', 'wpswings-ai-connect' );
	let detail = __( 'All checks passed.', 'wpswings-ai-connect' );
	if ( failed ) {
		title = __( 'Assistants cannot connect yet', 'wpswings-ai-connect' );
		detail =
			1 === failed
				? __( 'Fix the failed check below.', 'wpswings-ai-connect' )
				: sprintf(
						/* translators: %d: number of failed checks. */
						__( 'Fix the %d failed checks below.', 'wpswings-ai-connect' ),
						failed
					);
	} else if ( warned ) {
		detail =
			1 === warned
				? __( 'One warning below may block some requests.', 'wpswings-ai-connect' )
				: sprintf(
						/* translators: %d: number of warnings. */
						__(
							'%d warnings below may block some requests.',
							'wpswings-ai-connect'
						),
						warned
					);
	}

	let state = 'pass';
	if ( failed ) {
		state = 'fail';
	} else if ( warned ) {
		state = 'warn';
	}

	return (
		<div
			className={ `wps-ai-score wps-ai-score--${ state }` }
			role="status"
		>
			<div className="wps-ai-score__number">
				{ passed }
				<span className="wps-ai-score__total">/{ total }</span>
				<span className="screen-reader-text">
					{ sprintf(
						/* translators: 1: checks passed, 2: checks run. */
						__( '%1$d of %2$d checks passed.', 'wpswings-ai-connect' ),
						passed,
						total
					) }
				</span>
			</div>
			<div className="wps-ai-score__text">
				<p className="wps-ai-score__title">{ title }</p>
				<p className="wps-ai-score__detail">{ detail }</p>
			</div>
		</div>
	);
}

/**
 * @param {Object}               props          Props.
 * @param {Object}               props.check    Check result.
 * @param {(id: string) => void} props.onFix    Runs the check's fix action.
 * @param {boolean}              props.fixing   This check's fix is running.
 * @param {boolean}              props.disabled Another request is running.
 */
export function CheckRow( { check, onFix, fixing, disabled } ) {
	const state = stateOf( check );
	return (
		<li className={ `wps-ai-check wps-ai-check--${ state }` }>
			<StatusIcon state={ state } />
			<div className="wps-ai-check__body">
				<h3 className="wps-ai-check__title">{ check.title }</h3>
				{ check.message && (
					<p className="wps-ai-check__message">
						<RichText text={ check.message } />
					</p>
				) }
				{ 'pass' !== check.status && check.fix && (
					<div className="wps-ai-fix">
						<p className="wps-ai-fix__text">
							<strong>{ __( 'Fix:', 'wpswings-ai-connect' ) }</strong>{ ' ' }
							<RichText text={ check.fix } />
						</p>
						{ check.details.map( ( detail ) => (
							<div
								key={ detail.title }
								className="wps-ai-fix__detail"
							>
								<p className="wps-ai-fix__detail-title">
									{ detail.title }
								</p>
								<p className="wps-ai-fix__detail-text">
									{ detail.text }
								</p>
								{ detail.code && (
									<pre className="wps-ai-fix__code">
										<code>{ detail.code }</code>
									</pre>
								) }
							</div>
						) ) }
						{ check.action && onFix && (
							<Button
								variant="secondary"
								className="wps-ai-fix__action"
								onClick={ () => onFix( check.id ) }
								isBusy={ fixing }
								disabled={ disabled }
								accessibleWhenDisabled
							>
								{ check.action }
							</Button>
						) }
					</div>
				) }
			</div>
		</li>
	);
}

/**
 * The outside check: off until a checker address is set, then run on request only.
 *
 * @param {Object}  props           Props.
 * @param {boolean} props.available A checker address is set.
 * @param {string}  props.restBase  REST base of the admin endpoints.
 */
export function OutsideCheck( { available, restBase } ) {
	const [ result, setResult ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const run = () => {
		setBusy( true );
		setError( '' );
		apiFetch( { path: `/${ restBase }/health/probe`, method: 'POST' } )
			.then( setResult )
			.catch( ( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The outside check could not be run.', 'wpswings-ai-connect' )
				)
			)
			.finally( () => setBusy( false ) );
	};

	let label = __( 'Run outside check', 'wpswings-ai-connect' );
	if ( busy ) {
		label = __( 'Checking from outside…', 'wpswings-ai-connect' );
	} else if ( result ) {
		label = __( 'Run outside check again', 'wpswings-ai-connect' );
	}

	return (
		<section
			className="wps-ai-outside"
			aria-labelledby="wps-ai-outside-heading"
			aria-busy={ busy }
		>
			<div className="wps-ai-outside__head">
				<div className="wps-ai-outside__text">
					<h2
						id="wps-ai-outside-heading"
						className="wps-ai-outside__title"
					>
						{ __( 'Check from outside your network', 'wpswings-ai-connect' ) }{ ' ' }
						<span className="wps-ai-outside__badge">
							{ __( 'Optional', 'wpswings-ai-connect' ) }
						</span>
					</h2>
					<p className="wps-ai-outside__desc">
						{ __(
							'Self-tests can’t see a firewall in front of your site. This sends only your site’s MCP address to a WPSwings checker, which tries to reach it the way an AI client would. Nothing else is sent.',
							'wpswings-ai-connect'
						) }
					</p>
				</div>
				<div className="wps-ai-outside__action">
					{ available ? (
						<Button
							variant="secondary"
							onClick={ run }
							isBusy={ busy }
							disabled={ busy }
							accessibleWhenDisabled
						>
							{ label }
						</Button>
					) : (
						<>
							<Button
								variant="secondary"
								disabled
								accessibleWhenDisabled
								aria-describedby="wps-ai-outside-soon"
							>
								{ label }
							</Button>
							<span
								id="wps-ai-outside-soon"
								className="wps-ai-outside__soon"
							>
								{ __( 'Coming in 1.0', 'wpswings-ai-connect' ) }
							</span>
						</>
					) }
				</div>
			</div>
			<div role="status" className="wps-ai-outside__result">
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ result && ! busy && (
					<ul className="wps-ai-checks__list">
						<CheckRow check={ result } />
					</ul>
				) }
			</div>
		</section>
	);
}
