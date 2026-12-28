/**
 * Activity screen: every tool call AI assistants made, newest first, with filters.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { dateI18n, getSettings, humanTimeDiff } from '@wordpress/date';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

import DataTable from '../../components/DataTable';
import Retention from './Retention';
import Telemetry from './Telemetry';
import './activity.scss';

const EMPTY = {
	user_id: '',
	client_id: '',
	tool: '',
	status: '',
	since: '',
	until: '',
	search: '',
};

/**
 * Words for an entry status.
 *
 * @param {string} status Status.
 * @return {string} Text.
 */
export function statusLabel( status ) {
	switch ( status ) {
		case 'ok':
			return __( 'Done', 'wpswings-ai-connect' );
		case 'error':
			return __( 'Failed', 'wpswings-ai-connect' );
		case 'denied':
			return __( 'Not allowed', 'wpswings-ai-connect' );
		case 'rate_limited':
			return __( 'Too many requests', 'wpswings-ai-connect' );
		case 'pending':
			return __( 'Waiting for approval', 'wpswings-ai-connect' );
		case 'undone':
			return __( 'Undone', 'wpswings-ai-connect' );
		default:
			return status;
	}
}

/**
 * Query arguments for the endpoint from the filter form. Dates are sent as plain days; the server
 * reads them in the site time zone.
 *
 * @param {Object} filters Filter values.
 * @param {number} page    Page.
 * @return {Object} Arguments.
 */
export function queryArgs( filters, page ) {
	const args = { page, per_page: 20 };
	Object.keys( filters ).forEach( ( key ) => {
		if ( '' !== filters[ key ] ) {
			args[ key ] = filters[ key ];
		}
	} );
	return args;
}

function options( list, anyLabel, labelOf ) {
	return [
		{ value: '', label: anyLabel },
		...( list || [] ).map( ( item ) => ( {
			value: String( item.id ),
			label: labelOf ? labelOf( item ) : item.name,
		} ) ),
	];
}

export default function ActivityScreen( { config, headingRef } ) {
	const [ filters, setFilters ] = useState( EMPTY );
	const [ applied, setApplied ] = useState( EMPTY );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ busy, setBusy ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	const [ undoing, setUndoing ] = useState( null );
	const [ undoBusy, setUndoBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const noticeRef = useRef( null );

	useEffect( () => {
		if ( notice && noticeRef.current ) {
			noticeRef.current.focus();
		}
	}, [ notice ] );

	const undo = ( target ) => {
		const row = target || undoing;
		setUndoBusy( true );
		setNotice( null );
		apiFetch( {
			path: `/${ config.restBase }/activity/${ row.request_id }/undo`,
			method: 'POST',
		} )
			.then( ( result ) => {
				const reverted = ( result && result.undone ) || [];
				const failed = ( result && result.failed ) || [];
				const remaining = ( result && result.remaining ) || 0;
				if ( remaining > 0 ) {
					// A large bulk job is undone over several requests.
					setNotice( {
						status: 'info',
						text:
							sprintf(
								/* translators: 1: number of changes undone now, 2: what the change was. */
								_n(
									'Undid %1$d change: %2$s.',
									'Undid %1$d changes: %2$s.',
									reverted.length,
									'wpswings-ai-connect'
								),
								reverted.length,
								row.summary
							) +
							' ' +
							sprintf(
								/* translators: %d: number of changes still to undo. */
								_n(
									'%d change is left.',
									'%d changes are left.',
									remaining,
									'wpswings-ai-connect'
								),
								remaining
							),
						cont: row,
					} );
					return;
				}
				if ( failed.length ) {
					setNotice( {
						status: 'warning',
						text:
							sprintf(
								/* translators: 1: changes undone, 2: all changes, 3: what the change was. */
								__(
									'Undid %1$d of %2$d changes: %3$s.',
									'wpswings-ai-connect'
								),
								reverted.length,
								reverted.length + failed.length,
								row.summary
							) +
							' ' +
							failed[ 0 ].message,
					} );
					return;
				}
				setNotice( {
					status: 'success',
					text:
						reverted.length > 1
							? sprintf(
									/* translators: 1: what the change was, 2: number of changes. */
									__(
										'Undone: %1$s (%2$d changes).',
										'wpswings-ai-connect'
									),
									row.summary,
									reverted.length
								)
							: sprintf(
									/* translators: %s: what the change was. */
									__( 'Undone: %s.', 'wpswings-ai-connect' ),
									row.summary
								),
				} );
			} )
			.catch( ( e ) =>
				setNotice( {
					status: 'error',
					text:
						( e && e.message ) ||
						__( 'The change could not be undone.', 'wpswings-ai-connect' ),
				} )
			)
			.finally( () => {
				setUndoBusy( false );
				setUndoing( null );
				setReload( ( n ) => n + 1 );
			} );
	};

	useEffect( () => {
		setBusy( true );
		setError( '' );
		apiFetch( {
			path: addQueryArgs(
				`/${ config.restBase }/activity`,
				queryArgs( applied, page )
			),
		} )
			.then( setData )
			.catch( ( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The activity could not be loaded.', 'wpswings-ai-connect' )
				)
			)
			.finally( () => setBusy( false ) );
	}, [ config.restBase, applied, page, reload ] );

	const set = ( key ) => ( value ) =>
		setFilters( ( f ) => ( { ...f, [ key ]: value } ) );

	const apply = ( event ) => {
		event.preventDefault();
		setPage( 1 );
		setApplied( filters );
	};

	const reset = () => {
		setFilters( EMPTY );
		setPage( 1 );
		setApplied( EMPTY );
	};

	const f = data ? data.filters : {};
	const columns = [
		{ key: 'when', label: __( 'When', 'wpswings-ai-connect' ) },
		{ key: 'tool', label: __( 'Action', 'wpswings-ai-connect' ) },
		{ key: 'summary', label: __( 'What happened', 'wpswings-ai-connect' ) },
		{ key: 'client', label: __( 'AI app', 'wpswings-ai-connect' ) },
		{ key: 'user', label: __( 'Acting as', 'wpswings-ai-connect' ) },
		{ key: 'status', label: __( 'Result', 'wpswings-ai-connect' ) },
		{
			key: 'undo',
			label: __( 'Undo', 'wpswings-ai-connect' ),
			hidden: true,
			align: 'end',
		},
	];

	// A bulk job's start and end rows share a request: only its oldest row on the page offers Undo.
	const undoRows = new Set();
	if ( data ) {
		const oldest = {};
		data.items.forEach( ( item ) => {
			if (
				item.request_id &&
				( ! oldest[ item.request_id ] ||
					item.id < oldest[ item.request_id ] )
			) {
				oldest[ item.request_id ] = item.id;
			}
		} );
		Object.values( oldest ).forEach( ( id ) => undoRows.add( id ) );
	}

	const cell = ( row, key ) => {
		switch ( key ) {
			case 'when':
				return (
					<time
						dateTime={ row.created_at }
						title={ dateI18n(
							getSettings().formats.datetime,
							row.created_at
						) }
					>
						{ humanTimeDiff( row.created_at ) }
					</time>
				);
			case 'tool':
				return row.tool_label;
			case 'summary':
				return row.summary;
			case 'client':
				return row.client.name;
			case 'user':
				return row.user.display_name;
			case 'status':
				return (
					<span
						className={ `wps-ai-activity__status is-${ row.status.replace(
							'_',
							'-'
						) }` }
					>
						{ statusLabel( row.status ) }
					</span>
				);
			case 'undo':
				return row.can_undo && undoRows.has( row.id ) ? (
					<Button
						variant="secondary"
						size="compact"
						onClick={ () => setUndoing( row ) }
						aria-label={ sprintf(
							/* translators: %s: what the change was. */
							__( 'Undo: %s', 'wpswings-ai-connect' ),
							row.summary
						) }
					>
						{ __( 'Undo', 'wpswings-ai-connect' ) }
					</Button>
				) : null;
			default:
				return null;
		}
	};

	return (
		<>
			<div className="wps-ai-page-header">
				<div className="wps-ai-page-header__text">
					<h1
						className="wps-ai-admin__title"
						tabIndex={ -1 }
						ref={ headingRef }
					>
						{ __( 'Activity', 'wpswings-ai-connect' ) }
					</h1>
					<p className="wps-ai-admin__lead">
						{ __(
							'Every action AI assistants took on this site, newest first.',
							'wpswings-ai-connect'
						) }
					</p>
				</div>
				<Retention restBase={ config.restBase } />
			</div>

			<form
				className="wps-ai-activity__filters"
				onSubmit={ apply }
				aria-label={ __( 'Filter activity', 'wpswings-ai-connect' ) }
			>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'AI app', 'wpswings-ai-connect' ) }
					value={ filters.client_id }
					options={ options(
						f.clients,
						__( 'All AI apps', 'wpswings-ai-connect' )
					) }
					onChange={ set( 'client_id' ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Acting as', 'wpswings-ai-connect' ) }
					value={ filters.user_id }
					options={ options(
						f.users,
						__( 'All users', 'wpswings-ai-connect' )
					) }
					onChange={ set( 'user_id' ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Action', 'wpswings-ai-connect' ) }
					value={ filters.tool }
					options={ options(
						f.tools,
						__( 'All actions', 'wpswings-ai-connect' )
					) }
					onChange={ set( 'tool' ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Result', 'wpswings-ai-connect' ) }
					value={ filters.status }
					options={ options(
						f.statuses,
						__( 'All results', 'wpswings-ai-connect' ),
						( item ) => statusLabel( item.id )
					) }
					onChange={ set( 'status' ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="date"
					label={ __( 'From', 'wpswings-ai-connect' ) }
					value={ filters.since }
					onChange={ set( 'since' ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="date"
					label={ __( 'To', 'wpswings-ai-connect' ) }
					value={ filters.until }
					onChange={ set( 'until' ) }
				/>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="search"
					label={ __( 'Search', 'wpswings-ai-connect' ) }
					value={ filters.search }
					onChange={ set( 'search' ) }
				/>
				<div className="wps-ai-activity__filter-actions">
					<Button variant="primary" type="submit">
						{ __( 'Filter', 'wpswings-ai-connect' ) }
					</Button>
					<Button variant="tertiary" onClick={ reset }>
						{ __( 'Clear', 'wpswings-ai-connect' ) }
					</Button>
				</div>
			</form>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ notice && (
				<div ref={ noticeRef } tabIndex={ -1 }>
					<Notice status={ notice.status } isDismissible={ false }>
						{ notice.text }
						{ notice.cont && (
							<>
								{ ' ' }
								<Button
									variant="secondary"
									isBusy={ undoBusy }
									disabled={ undoBusy }
									accessibleWhenDisabled
									onClick={ () => undo( notice.cont ) }
								>
									{ __( 'Continue undoing', 'wpswings-ai-connect' ) }
								</Button>
							</>
						) }
					</Notice>
				</div>
			) }
			{ undoing && (
				<Modal
					title={ __( 'Undo this change?', 'wpswings-ai-connect' ) }
					onRequestClose={ () => ! undoBusy && setUndoing( null ) }
					size="medium"
				>
					<p>
						{ sprintf(
							/* translators: 1: what the change was, 2: AI app name. */
							__(
								'%1$s (by %2$s) will be put back as it was. If the item was changed again since, nothing is changed and you are told why.',
								'wpswings-ai-connect'
							),
							undoing.summary,
							undoing.client.name
						) }
						{ undoing.undo_count > 1 &&
							' ' +
								sprintf(
									/* translators: %d: number of changes, such as the items of a bulk change. */
									__(
										'This puts back all %d changes it made.',
										'wpswings-ai-connect'
									),
									undoing.undo_count
								) }
					</p>
					<div className="wps-ai-activity__modal-buttons">
						<Button
							variant="tertiary"
							disabled={ undoBusy }
							onClick={ () => setUndoing( null ) }
						>
							{ __( 'Cancel', 'wpswings-ai-connect' ) }
						</Button>
						<Button
							variant="primary"
							isBusy={ undoBusy }
							disabled={ undoBusy }
							accessibleWhenDisabled
							onClick={ () => undo() }
						>
							{ __( 'Undo change', 'wpswings-ai-connect' ) }
						</Button>
					</div>
				</Modal>
			) }

			{ ! data && busy && (
				<p className="wps-ai-activity__loading">
					<Spinner />
					{ __( 'Loading…', 'wpswings-ai-connect' ) }
				</p>
			) }

			{ data && (
				// Not a named landmark: the table's scroll region is named by the same heading.
				<section aria-busy={ busy }>
					<h2
						id="wps-ai-activity-heading"
						className="wps-ai-activity__count"
						aria-live="polite"
					>
						{ sprintf(
							/* translators: %s: number of entries. */
							_n(
								'%s entry',
								'%s entries',
								data.total,
								'wpswings-ai-connect'
							),
							data.total.toLocaleString()
						) }
					</h2>
					{ 0 === data.items.length ? (
						<p className="wps-ai-activity__empty">
							{ __(
								'Nothing here yet. Actions appear as soon as an AI assistant uses this site.',
								'wpswings-ai-connect'
							) }
						</p>
					) : (
						<DataTable
							label="wps-ai-activity-heading"
							columns={ columns }
							rows={ data.items }
							rowKey={ ( row ) => row.id }
							cell={ cell }
						/>
					) }
					{ data.total_pages > 1 && (
						<nav
							className="wps-ai-activity__pages"
							aria-label={ __( 'Activity pages', 'wpswings-ai-connect' ) }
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
									data.total_pages
								) }
							</span>
							<Button
								variant="secondary"
								disabled={ page >= data.total_pages || busy }
								accessibleWhenDisabled
								onClick={ () => setPage( page + 1 ) }
							>
								{ __( 'Older', 'wpswings-ai-connect' ) }
							</Button>
						</nav>
					) }
				</section>
			) }

			<Telemetry restBase={ config.restBase } />
		</>
	);
}
