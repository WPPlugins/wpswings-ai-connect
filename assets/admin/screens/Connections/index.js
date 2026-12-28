/**
 * Connections screen: OAuth clients and Application Passwords that can act on the site, with Revoke.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

import DataTable from '../../components/DataTable';
import { tabUrl } from '../../router';
import {
	actsAs,
	EmptyState,
	lastUsed,
	NameCell,
	RevokeButton,
	ScopePills,
	shortDate,
} from './parts';
import './connections.scss';

/**
 * Follow a same-page tab link without reloading; modified clicks keep their default.
 *
 * @param {Event}                event      Click event.
 * @param {(id: string) => void} onNavigate Tab switcher.
 * @param {string}               id         Tab id.
 */
function followTab( event, onNavigate, id ) {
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
	onNavigate( id );
}

export default function ConnectionsScreen( {
	config,
	headingRef,
	onNavigate,
} ) {
	const [ lists, setLists ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ success, setSuccess ] = useState( '' );
	const [ pending, setPending ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const noticeRef = useRef( null );
	const base = `/${ config.restBase }/connections`;
	const connectUrl = tabUrl( config.pageUrl, 'connect' );

	useEffect( () => {
		let live = true;
		apiFetch( { path: base } )
			.then( ( data ) => live && setLists( data ) )
			.catch(
				( e ) =>
					live &&
					setError(
						( e && e.message ) ||
							__(
								'The connections could not be loaded.',
								'wpswings-ai-connect'
							)
					)
			);
		return () => {
			live = false;
		};
	}, [ base ] );

	useEffect( () => {
		if ( ( success || error ) && noticeRef.current ) {
			noticeRef.current.focus();
		}
	}, [ success, error ] );

	const confirm = () => {
		setBusy( true );
		setError( '' );
		// Parameters go in the query string: some proxies drop DELETE bodies.
		apiFetch( {
			path: addQueryArgs( `${ base }/${ pending.type }`, pending.data ),
			method: 'DELETE',
		} )
			.then( ( data ) => {
				setLists( data );
				setSuccess(
					sprintf(
						/* translators: 1: client or password name, 2: user name. */
						__( '%1$s for %2$s was revoked.', 'wpswings-ai-connect' ),
						pending.name,
						pending.user
					)
				);
			} )
			.catch( ( e ) => {
				setSuccess( '' );
				setError(
					( e && e.message ) || __( 'Revoking failed.', 'wpswings-ai-connect' )
				);
			} )
			.finally( () => {
				setBusy( false );
				setPending( null );
			} );
	};

	const askClient = ( row ) =>
		setPending( {
			type: 'client',
			name: row.name,
			user: row.user.display_name,
			data: { user_id: row.user.id, client_id: row.client_id },
		} );

	const askAppPassword = ( row ) =>
		setPending( {
			type: 'app-password',
			name: row.name,
			user: row.user.display_name,
			data: { user_id: row.user.id, uuid: row.uuid },
		} );

	const revokeLabel = ( name, user ) =>
		sprintf(
			/* translators: 1: client or password name, 2: user name. */
			__( 'Revoke %1$s for %2$s', 'wpswings-ai-connect' ),
			name,
			user
		);

	const clientCell = ( row, key ) => {
		switch ( key ) {
			case 'client':
				return (
					<NameCell
						name={ row.name }
						detail={ [
							row.domain,
							row.connected_at &&
								sprintf(
									/* translators: %s: date, such as "3 Dec". */
									__( 'connected %s', 'wpswings-ai-connect' ),
									shortDate( row.connected_at )
								),
						]
							.filter( Boolean )
							.join( ' · ' ) }
					/>
				);
			case 'user':
				return actsAs( row.user );
			case 'access':
				return <ScopePills scopes={ row.scopes } />;
			case 'used':
				return lastUsed( row.last_used_at );
			default:
				return (
					<RevokeButton
						label={ revokeLabel( row.name, row.user.display_name ) }
						onClick={ () => askClient( row ) }
						disabled={ busy }
					/>
				);
		}
	};

	const appCell = ( row, key ) => {
		switch ( key ) {
			case 'name':
				return (
					<NameCell
						name={ row.name }
						tile=">_"
						dark
						detail={
							row.created
								? sprintf(
										/* translators: %s: date, such as "10 Dec". */
										__( 'Created %s', 'wpswings-ai-connect' ),
										shortDate( row.created )
									)
								: ''
						}
					/>
				);
			case 'user':
				return actsAs( row.user );
			case 'access':
				return __( 'All this user can do', 'wpswings-ai-connect' );
			case 'used':
				return lastUsed( row.last_used );
			default:
				return (
					<RevokeButton
						label={ revokeLabel( row.name, row.user.display_name ) }
						onClick={ () => askAppPassword( row ) }
						disabled={ busy }
					/>
				);
		}
	};

	const actions = {
		key: 'actions',
		label: __( 'Actions', 'wpswings-ai-connect' ),
		hidden: true,
		align: 'right',
	};
	const access = __( 'Access', 'wpswings-ai-connect' );
	const used = __( 'Last used', 'wpswings-ai-connect' );

	return (
		<>
			<div className="wps-ai-page-header">
				<div className="wps-ai-page-header__text">
					<h1
						className="wps-ai-admin__title"
						tabIndex={ -1 }
						ref={ headingRef }
					>
						{ __( 'Connections', 'wpswings-ai-connect' ) }
					</h1>
					<p className="wps-ai-admin__lead">
						{ __(
							'Everything that can act on this site through WPSwings AI Connect. Revoking cuts access at once.',
							'wpswings-ai-connect'
						) }
					</p>
				</div>
				<Button
					variant="primary"
					href={ connectUrl }
					className="wps-ai-page-header__action"
					onClick={ ( event ) =>
						followTab( event, onNavigate, 'connect' )
					}
				>
					{ __( '+ Connect an assistant', 'wpswings-ai-connect' ) }
				</Button>
			</div>

			{ ( success || error ) && (
				<div
					ref={ noticeRef }
					tabIndex={ -1 }
					className="wps-ai-notice"
				>
					<Notice
						status={ error ? 'error' : 'success' }
						onRemove={ () => {
							setSuccess( '' );
							setError( '' );
						} }
					>
						{ error || success }
					</Notice>
				</div>
			) }

			{ ! lists && ! error && <Spinner /> }

			{ lists && (
				<>
					{ /* Not a named landmark: the table's scroll region is named by the same heading. */ }
					<section className="wps-ai-section">
						<h2
							id="wps-ai-clients-heading"
							className="wps-ai-section__title"
						>
							{ __( 'AI clients', 'wpswings-ai-connect' ) }{ ' ' }
							<span className="wps-ai-section__sub">
								{ __( '· signed in with OAuth', 'wpswings-ai-connect' ) }
							</span>
						</h2>
						{ lists.clients.length ? (
							<DataTable
								label="wps-ai-clients-heading"
								columns={ [
									{
										key: 'client',
										label: __( 'Client', 'wpswings-ai-connect' ),
									},
									{
										key: 'user',
										label: __( 'Acts as', 'wpswings-ai-connect' ),
									},
									{ key: 'access', label: access },
									{ key: 'used', label: used },
									actions,
								] }
								rows={ lists.clients }
								rowKey={ ( row ) =>
									`${ row.user.id }|${ row.client_id }`
								}
								cell={ clientCell }
							/>
						) : (
							<EmptyState
								title={ __(
									'No AI clients connected yet',
									'wpswings-ai-connect'
								) }
							>
								<a
									href={ connectUrl }
									onClick={ ( event ) =>
										followTab(
											event,
											onNavigate,
											'connect'
										)
									}
								>
									{ __( 'Connect an assistant', 'wpswings-ai-connect' ) }
								</a>
							</EmptyState>
						) }
					</section>

					{ /* Not a named landmark: the table's scroll region is named by the same heading. */ }
					<section className="wps-ai-section">
						<h2
							id="wps-ai-apps-heading"
							className="wps-ai-section__title"
						>
							{ __( 'Application Passwords', 'wpswings-ai-connect' ) }{ ' ' }
							<span className="wps-ai-section__sub">
								{ __( '· developer tools', 'wpswings-ai-connect' ) }
							</span>
						</h2>
						{ lists.app_passwords.length ? (
							<DataTable
								label="wps-ai-apps-heading"
								columns={ [
									{
										key: 'name',
										label: __( 'Name', 'wpswings-ai-connect' ),
									},
									{
										key: 'user',
										label: __( 'User', 'wpswings-ai-connect' ),
									},
									{ key: 'access', label: access },
									{ key: 'used', label: used },
									actions,
								] }
								rows={ lists.app_passwords }
								rowKey={ ( row ) => row.uuid }
								cell={ appCell }
							/>
						) : (
							<EmptyState
								title={ __(
									'No Application Passwords used with WPSwings AI Connect yet',
									'wpswings-ai-connect'
								) }
							/>
						) }
						<p className="wps-ai-section__note">
							{ __(
								'Only Application Passwords used with WPSwings AI Connect are listed. Manage all of them under Users › Profile.',
								'wpswings-ai-connect'
							) }
						</p>
					</section>
				</>
			) }

			{ pending && (
				<Modal
					title={ __( 'Revoke access?', 'wpswings-ai-connect' ) }
					onRequestClose={ () => ! busy && setPending( null ) }
					size="small"
					className="wps-ai-modal"
				>
					<p>
						{ sprintf(
							/* translators: 1: client or password name, 2: user name. */
							__(
								'Revoke %1$s for %2$s? It stops working at once. Reconnecting needs a new approval.',
								'wpswings-ai-connect'
							),
							pending.name,
							pending.user
						) }
					</p>
					<div className="wps-ai-modal__actions">
						<Button
							variant="tertiary"
							onClick={ () => setPending( null ) }
							disabled={ busy }
						>
							{ __( 'Cancel', 'wpswings-ai-connect' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							onClick={ confirm }
							isBusy={ busy }
							disabled={ busy }
						>
							{ __( 'Revoke', 'wpswings-ai-connect' ) }
						</Button>
					</div>
				</Modal>
			) }
		</>
	);
}
