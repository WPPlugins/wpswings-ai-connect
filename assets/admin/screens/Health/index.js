/**
 * Health screen: hosting checks, failing and warning ones first, each with its fix.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, Spinner } from '@wordpress/components';
import { humanTimeDiff } from '@wordpress/date';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { CheckRow, OutsideCheck, ScoreBanner } from './parts';
import './health.scss';

const ORDER = { fail: 0, warn: 1, pass: 2 };

export default function HealthScreen( { config, headingRef } ) {
	const [ health, setHealth ] = useState( null );
	const [ busy, setBusy ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ done, setDone ] = useState( '' );
	const [ fixing, setFixing ] = useState( '' );
	const [ , setTick ] = useState( 0 );

	const load = useCallback(
		( refresh ) => {
			setBusy( true );
			setError( '' );
			return apiFetch( {
				path: `/${ config.restBase }/health${
					refresh ? '?refresh=1' : ''
				}`,
			} )
				.then( setHealth )
				.catch( ( e ) =>
					setError(
						( e && e.message ) ||
							__( 'The checks could not be run.', 'wpswings-ai-connect' )
					)
				)
				.finally( () => setBusy( false ) );
		},
		[ config.restBase ]
	);

	useEffect( () => {
		load( false );
	}, [ load ] );

	// Run a check's fix action; the answer carries fresh results.
	const fix = ( id ) => {
		setFixing( id );
		setError( '' );
		setDone( '' );
		apiFetch( {
			path: `/${ config.restBase }/health/fix`,
			method: 'POST',
			data: { check: id },
		} )
			.then( ( result ) => {
				setHealth( result );
				setDone( result.message );
			} )
			.catch( ( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The fix could not be run.', 'wpswings-ai-connect' )
				)
			)
			.finally( () => setFixing( '' ) );
	};

	// Keep "Last run N minutes ago" current.
	useEffect( () => {
		const timer = setInterval( () => setTick( ( t ) => t + 1 ), 30000 );
		return () => clearInterval( timer );
	}, [] );

	const checks = health
		? [ ...health.checks ].sort(
				( a, b ) => ORDER[ a.status ] - ORDER[ b.status ]
			)
		: [];

	return (
		<>
			<div className="wps-ai-page-header">
				<div className="wps-ai-page-header__text">
					<h1
						className="wps-ai-admin__title"
						tabIndex={ -1 }
						ref={ headingRef }
					>
						{ __( 'Health', 'wpswings-ai-connect' ) }
					</h1>
					<p className="wps-ai-admin__lead">
						{ __(
							'Most connection problems come from hosting. Each check says what to fix.',
							'wpswings-ai-connect'
						) }
					</p>
				</div>
				{ health && (
					<span className="wps-ai-health__last">
						{ sprintf(
							/* translators: %s: time since the checks ran, such as "3 minutes ago". */
							__( 'Last run %s', 'wpswings-ai-connect' ),
							humanTimeDiff( health.run_at )
						) }
					</span>
				) }
				<Button
					variant="secondary"
					className="wps-ai-health__rerun"
					onClick={ () => load( true ) }
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
				>
					{ busy
						? __( 'Running checks…', 'wpswings-ai-connect' )
						: __( 'Run checks again', 'wpswings-ai-connect' ) }
				</Button>
			</div>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ done && (
				<Notice status="success" isDismissible={ false }>
					{ done }
				</Notice>
			) }

			{ ! health && busy && (
				<p className="wps-ai-health__loading">
					<Spinner />
					{ __( 'Running checks…', 'wpswings-ai-connect' ) }
				</p>
			) }

			{ health && (
				<>
					<ScoreBanner
						passed={ health.passed }
						total={ health.total }
						checks={ health.checks }
					/>
					<section
						className="wps-ai-checks"
						aria-labelledby="wps-ai-checks-heading"
						aria-busy={ busy }
					>
						<h2
							id="wps-ai-checks-heading"
							className="screen-reader-text"
						>
							{ __( 'Checks', 'wpswings-ai-connect' ) }
						</h2>
						<ul className="wps-ai-checks__list">
							{ checks.map( ( check ) => (
								<CheckRow
									key={ check.id }
									check={ check }
									onFix={ fix }
									fixing={ fixing === check.id }
									disabled={ busy || '' !== fixing }
								/>
							) ) }
						</ul>
					</section>
				</>
			) }

			<OutsideCheck
				available={ !! config.probe }
				restBase={ config.restBase }
			/>
		</>
	);
}
