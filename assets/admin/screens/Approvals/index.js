/**
 * Approvals screen: AI requests that wait for an administrator, with Approve and Deny.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { dateI18n, getSettings, humanTimeDiff } from '@wordpress/date';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

import DataTable from '../../components/DataTable';
import './approvals.scss';

const PER_PAGE = 20;

/**
 * Words for a job status.
 *
 * @param {string} status Status.
 * @return {string} Text.
 */
export function jobStatusLabel( status ) {
	switch ( status ) {
		case 'pending':
			return __( 'Waiting', 'wpswings-ai-connect' );
		case 'running':
			return __( 'Running', 'wpswings-ai-connect' );
		case 'approved':
			return __( 'Approved and done', 'wpswings-ai-connect' );
		case 'failed':
			return __( 'Approved, but failed', 'wpswings-ai-connect' );
		case 'denied':
			return __( 'Denied', 'wpswings-ai-connect' );
		case 'expired':
			return __( 'Expired', 'wpswings-ai-connect' );
		default:
			return status;
	}
}

function When( { iso } ) {
	if ( ! iso ) {
		return null;
	}
	return (
		<time
			dateTime={ iso }
			title={ dateI18n( getSettings().formats.datetime, iso ) }
		>
			{ humanTimeDiff( iso ) }
		</time>
	);
}

/**
 * Why an approved job failed, from its result.
 *
 * @param {Object} item Job.
 * @return {string} Message, or ''.
 */
export function failureMessage( item ) {
	const error = item && item.result && item.result.error;
	return error && error.message ? String( error.message ) : '';
}

export default function ApprovalsScreen( { config, headingRef } ) {
	// The email links to ?job=<id>; that job may already be decided, so start on all requests.
	const focusJob =
		typeof window !== 'undefined'
			? new URLSearchParams( window.location.search ).get( 'job' )
			: null;
	const [ status, setStatus ] = useState( focusJob ? 'all' : 'pending' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ busy, setBusy ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ confirm, setConfirm ] = useState( null );
	const [ deciding, setDeciding ] = useState( '' );
	const noticeRef = useRef( null );
	const base = `/${ config.restBase }/approvals`;

	const load = useCallback( () => {
		setBusy( true );
		setError( '' );
		return apiFetch( {
			path: addQueryArgs( base, { status, page, per_page: PER_PAGE } ),
		} )
			.then( ( response ) => {
				setData( response );
				// Deciding the last request on the last page leaves that page empty:
				// move to the last page that still has requests.
				const last = Math.max(
					1,
					Math.ceil( ( response.total || 0 ) / PER_PAGE )
				);
				if ( 0 === response.items.length && page > last ) {
					setPage( last );
				}
			} )
			.catch( ( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The requests could not be loaded.', 'wpswings-ai-connect' )
				)
			)
			.finally( () => setBusy( false ) );
	}, [ base, status, page ] );

	useEffect( () => {
		load();
	}, [ load ] );

	useEffect( () => {
		if ( notice && noticeRef.current ) {
			noticeRef.current.focus();
		}
	}, [ notice ] );

	const decide = ( item, decision ) => {
		setDeciding( item.job_id );
		setConfirm( null );
		setNotice( null );
		apiFetch( {
			path: `${ base }/${ item.job_id }`,
			method: 'POST',
			data: { decision },
		} )
			.then( ( result ) => {
				const done = result.item || item;
				const why =
					'failed' === done.status ? failureMessage( done ) : '';
				setNotice( {
					status: 'failed' === done.status ? 'warning' : 'success',
					text:
						sprintf(
							/* translators: 1: what was asked, 2: the outcome, such as "Denied". */
							__( '%1$s: %2$s.', 'wpswings-ai-connect' ),
							done.summary,
							jobStatusLabel( done.status )
						) + ( why ? ' ' + why : '' ),
				} );
			} )
			.catch( ( e ) =>
				setNotice( {
					status: 'error',
					text:
						( e && e.message ) ||
						__( 'The decision failed.', 'wpswings-ai-connect' ),
				} )
			)
			.finally( () => {
				setDeciding( '' );
				load();
			} );
	};

	const columns = [
		{ key: 'action', label: __( 'Request', 'wpswings-ai-connect' ) },
		{ key: 'user', label: __( 'Asked by', 'wpswings-ai-connect' ) },
		{ key: 'client', label: __( 'AI app', 'wpswings-ai-connect' ) },
		{ key: 'created', label: __( 'Asked', 'wpswings-ai-connect' ) },
		{ key: 'state', label: __( 'Status', 'wpswings-ai-connect' ) },
		{
			key: 'decide',
			label: __( 'Decision', 'wpswings-ai-connect' ),
			hidden: true,
			align: 'end',
		},
	];

	const cell = ( item, key ) => {
		switch ( key ) {
			case 'action':
				return (
					<>
						<strong>{ item.tool_label }</strong>
						<span className="wps-ai-approvals__summary">
							{ item.summary }
						</span>
						{ item.input && (
							<details className="wps-ai-approvals__request">
								<summary>
									{ __( 'Full request', 'wpswings-ai-connect' ) }
								</summary>
								<pre>{ item.input }</pre>
							</details>
						) }
					</>
				);
			case 'user':
				return item.user.display_name;
			case 'client':
				return item.client.name;
			case 'created':
				return <When iso={ item.created_at } />;
			case 'state':
				return (
					<>
						<span
							className={ `wps-ai-approvals__status is-${ item.status }` }
						>
							{ jobStatusLabel( item.status ) }
						</span>
						{ 'pending' === item.status && (
							<span className="wps-ai-approvals__meta">
								{ sprintf(
									/* translators: %s: time until the request expires, such as "in 2 days". */
									__( 'Expires %s', 'wpswings-ai-connect' ),
									humanTimeDiff( item.expires_at )
								) }
							</span>
						) }
						{ 'failed' === item.status &&
							failureMessage( item ) && (
								<span className="wps-ai-approvals__meta">
									{ failureMessage( item ) }
								</span>
							) }
						{ item.decided_by_name && (
							<span className="wps-ai-approvals__meta">
								{ sprintf(
									/* translators: %s: administrator's name. */
									__( 'by %s', 'wpswings-ai-connect' ),
									item.decided_by_name
								) }
							</span>
						) }
					</>
				);
			case 'decide':
				if ( 'pending' !== item.status ) {
					return null;
				}
				return (
					<span className="wps-ai-approvals__buttons">
						<Button
							variant="primary"
							isBusy={ deciding === item.job_id }
							disabled={ '' !== deciding }
							accessibleWhenDisabled
							onClick={ () => setConfirm( item ) }
							aria-label={ sprintf(
								/* translators: %s: what was asked. */
								__( 'Approve: %s', 'wpswings-ai-connect' ),
								item.summary
							) }
						>
							{ __( 'Approve', 'wpswings-ai-connect' ) }
						</Button>
						<Button
							variant="secondary"
							disabled={ '' !== deciding }
							accessibleWhenDisabled
							onClick={ () => decide( item, 'deny' ) }
							aria-label={ sprintf(
								/* translators: %s: what was asked. */
								__( 'Deny: %s', 'wpswings-ai-connect' ),
								item.summary
							) }
						>
							{ __( 'Deny', 'wpswings-ai-connect' ) }
						</Button>
					</span>
				);
			default:
				return null;
		}
	};

	const rows = data
		? [ ...data.items ].sort(
				( a, b ) =>
					a.job_id === focusJob ? -1 : b.job_id === focusJob ? 1 : 0 // eslint-disable-line no-nested-ternary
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
						{ __( 'Approvals', 'wpswings-ai-connect' ) }
					</h1>
					<p className="wps-ai-admin__lead">
						{ __(
							'Risky actions wait here for an administrator. Approving runs the action straight away, as the person who asked.',
							'wpswings-ai-connect'
						) }
					</p>
				</div>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Show', 'wpswings-ai-connect' ) }
					value={ status }
					options={ [
						{
							value: 'pending',
							label: __( 'Waiting', 'wpswings-ai-connect' ),
						},
						{
							value: 'all',
							label: __( 'All requests', 'wpswings-ai-connect' ),
						},
					] }
					onChange={ ( value ) => {
						setPage( 1 );
						setStatus( value );
					} }
				/>
			</div>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ notice && (
				<div ref={ noticeRef } tabIndex={ -1 }>
					<Notice status={ notice.status } isDismissible={ false }>
						{ notice.text }
					</Notice>
				</div>
			) }

			{ ! data && busy && (
				<p className="wps-ai-approvals__loading">
					<Spinner />
					{ __( 'Loading…', 'wpswings-ai-connect' ) }
				</p>
			) }

			{ data &&
				focusJob &&
				1 === page &&
				'all' === status &&
				! data.items.some( ( item ) => item.job_id === focusJob ) && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'The request from your email is not among the newest requests. Use Older to find it.',
							'wpswings-ai-connect'
						) }
					</Notice>
				) }

			{ data && (
				// Not named: the table region below carries the heading's name, so the screen has one
				// landmark called "<n> requests waiting", not two (axe landmark-unique, WAIC-106).
				<section aria-busy={ busy }>
					<h2
						id="wps-ai-approvals-heading"
						className="wps-ai-approvals__count"
						aria-live="polite"
					>
						{ sprintf(
							/* translators: %s: number of requests waiting. */
							_n(
								'%s request waiting',
								'%s requests waiting',
								data.pending,
								'wpswings-ai-connect'
							),
							data.pending.toLocaleString()
						) }
					</h2>
					{ 0 === data.items.length ? (
						<p className="wps-ai-approvals__empty">
							{ 'pending' === status
								? __(
										'Nothing is waiting. Requests appear here when an AI app asks for an action that needs approval.',
										'wpswings-ai-connect'
									)
								: __( 'No requests yet.', 'wpswings-ai-connect' ) }
						</p>
					) : (
						<DataTable
							label="wps-ai-approvals-heading"
							columns={ columns }
							rows={ rows }
							rowKey={ ( item ) => item.job_id }
							cell={ cell }
						/>
					) }
					{ data.total > PER_PAGE && (
						<nav
							className="wps-ai-approvals__pages"
							aria-label={ __( 'Approval pages', 'wpswings-ai-connect' ) }
						>
							<Button
								variant="secondary"
								disabled={ page <= 1 || busy }
								accessibleWhenDisabled
								onClick={ () => setPage( page - 1 ) }
							>
								{ __( 'Newer', 'wpswings-ai-connect' ) }
							</Button>
							<span>
								{ sprintf(
									/* translators: 1: current page, 2: number of pages. */
									__( 'Page %1$d of %2$d', 'wpswings-ai-connect' ),
									page,
									Math.ceil( data.total / PER_PAGE )
								) }
							</span>
							<Button
								variant="secondary"
								disabled={
									page >=
										Math.ceil( data.total / PER_PAGE ) ||
									busy
								}
								accessibleWhenDisabled
								onClick={ () => setPage( page + 1 ) }
							>
								{ __( 'Older', 'wpswings-ai-connect' ) }
							</Button>
						</nav>
					) }
				</section>
			) }

			{ confirm && (
				<Modal
					title={ __( 'Approve this request?', 'wpswings-ai-connect' ) }
					onRequestClose={ () => setConfirm( null ) }
					size="medium"
				>
					<p>
						{ sprintf(
							/* translators: 1: what was asked, 2: user display name, 3: AI app name. */
							__(
								'%1$s will run now, as %2$s, for %3$s. You cannot take this back from here.',
								'wpswings-ai-connect'
							),
							confirm.summary,
							confirm.user.display_name,
							confirm.client.name
						) }
					</p>
					{ confirm.input && (
						<>
							<p className="wps-ai-approvals__request-label">
								{ __( 'The request:', 'wpswings-ai-connect' ) }
							</p>
							<pre className="wps-ai-approvals__request-text">
								{ confirm.input }
							</pre>
						</>
					) }
					<div className="wps-ai-approvals__modal-buttons">
						<Button
							variant="tertiary"
							onClick={ () => setConfirm( null ) }
						>
							{ __( 'Cancel', 'wpswings-ai-connect' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => decide( confirm, 'approve' ) }
						>
							{ __( 'Approve and run', 'wpswings-ai-connect' ) }
						</Button>
					</div>
				</Modal>
			) }
		</>
	);
}
