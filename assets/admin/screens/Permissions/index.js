/**
 * Permissions screen: switch tool groups on or off and choose which actions wait for approval.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Notice,
	Spinner,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import './permissions.scss';

/**
 * Body for POST admin/permissions from the screen's state.
 *
 * @param {Array} groups Groups as returned by the endpoint, possibly edited.
 * @return {Object} tool_groups and approval_tools.
 */
export function payload( groups ) {
	const toolGroups = {};
	const approvalTools = [];
	groups.forEach( ( group ) => {
		if ( ! group.locked ) {
			toolGroups[ group.id ] = group.enabled;
		}
		group.tools.forEach( ( tool ) => {
			if ( 'on' === tool.approval ) {
				approvalTools.push( tool.name );
			}
		} );
	} );
	return { tool_groups: toolGroups, approval_tools: approvalTools };
}

function ToolRow( { tool, groupEnabled, onToggle } ) {
	let kind = __( 'Changes the site', 'wpswings-ai-connect' );
	if ( tool.readonly ) {
		kind = __( 'Read only', 'wpswings-ai-connect' );
	} else if ( tool.destructive ) {
		kind = __( 'Can remove content', 'wpswings-ai-connect' );
	}
	const always = 'always' === tool.approval;
	return (
		<li className="wps-ai-perm__tool">
			<span className="wps-ai-perm__tool-name">{ tool.label }</span>
			<span className="wps-ai-perm__kind">{ kind }</span>
			{ tool.readonly ? (
				<span className="wps-ai-perm__note">
					{ __( 'No approval needed', 'wpswings-ai-connect' ) }
				</span>
			) : (
				<CheckboxControl
					__nextHasNoMarginBottom
					label={
						always
							? __( 'Always waits for approval', 'wpswings-ai-connect' )
							: __( 'Ask me first', 'wpswings-ai-connect' )
					}
					aria-label={ sprintf(
						/* translators: %s: tool name. */
						__( 'Ask me before: %s', 'wpswings-ai-connect' ),
						tool.label
					) }
					help={
						// Some calls wait whatever this switch says, e.g. publishing or a live coupon (section 16).
						tool.by_input && ! always && 'on' !== tool.approval
							? __(
									'Some calls to this tool wait for approval anyway, depending on what they change.',
									'wpswings-ai-connect'
								)
							: undefined
					}
					checked={ always || 'on' === tool.approval }
					disabled={ always || ! groupEnabled }
					onChange={ ( checked ) => onToggle( tool.name, checked ) }
				/>
			) }
		</li>
	);
}

/**
 * What the customer-data permission (the wps.customers scope) covers and who can grant it.
 */
export function CustomerData() {
	return (
		<section
			className="wps-ai-perm__customers"
			aria-labelledby="wps-ai-perm-customers"
		>
			<h2 id="wps-ai-perm-customers" className="wps-ai-perm__group-title">
				{ __( 'Customer data', 'wpswings-ai-connect' ) }
			</h2>
			<p>
				{ __(
					'Names, email addresses, phone numbers and addresses of your customers, their notes at checkout and order notes are shared only with AI apps that were given the customer data permission. Without it, the order tools show orders without these details and cannot search orders.',
					'wpswings-ai-connect'
				) }
			</p>
			<p>
				{ __(
					'Only users who can manage orders, such as shop managers and administrators, can give it, on its own line of the approval screen. Revoke an app on the Connections screen to take it back.',
					'wpswings-ai-connect'
				) }
			</p>
		</section>
	);
}

export default function PermissionsScreen( { config, headingRef } ) {
	const [ groups, setGroups ] = useState( null );
	const [ saved, setSaved ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ success, setSuccess ] = useState( '' );
	const notice = useRef( null );
	const path = `/${ config.restBase }/permissions`;

	useEffect( () => {
		apiFetch( { path } )
			.then( ( data ) => {
				setGroups( data.groups );
				setSaved( JSON.stringify( payload( data.groups ) ) );
			} )
			.catch( ( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The permissions could not be loaded.', 'wpswings-ai-connect' )
				)
			);
	}, [ path ] );

	useEffect( () => {
		if ( success && notice.current ) {
			notice.current.focus();
		}
	}, [ success ] );

	const dirty = groups && JSON.stringify( payload( groups ) ) !== saved;

	const setGroup = ( id, enabled ) => {
		setSuccess( '' );
		setGroups( ( list ) =>
			list.map( ( g ) => ( g.id === id ? { ...g, enabled } : g ) )
		);
	};

	const setApproval = ( name, checked ) => {
		setSuccess( '' );
		setGroups( ( list ) =>
			list.map( ( g ) => ( {
				...g,
				tools: g.tools.map( ( t ) =>
					t.name === name && 'always' !== t.approval
						? { ...t, approval: checked ? 'on' : 'off' }
						: t
				),
			} ) )
		);
	};

	const save = () => {
		setBusy( true );
		setError( '' );
		apiFetch( { path, method: 'POST', data: payload( groups ) } )
			.then( ( data ) => {
				setGroups( data.groups );
				setSaved( JSON.stringify( payload( data.groups ) ) );
				setSuccess(
					__(
						'Saved. AI assistants see the change on their next request.',
						'wpswings-ai-connect'
					)
				);
			} )
			.catch( ( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The permissions could not be saved.', 'wpswings-ai-connect' )
				)
			)
			.finally( () => setBusy( false ) );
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
						{ __( 'Permissions', 'wpswings-ai-connect' ) }
					</h1>
					<p className="wps-ai-admin__lead">
						{ __(
							'Choose what AI assistants may do on this site. They can never do more than the signed-in user is allowed to.',
							'wpswings-ai-connect'
						) }
					</p>
				</div>
			</div>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ success && (
				<div ref={ notice } tabIndex={ -1 }>
					<Notice status="success" isDismissible={ false }>
						{ success }
					</Notice>
				</div>
			) }

			{ ! groups && ! error && (
				<p className="wps-ai-perm__loading">
					<Spinner />
					{ __( 'Loading…', 'wpswings-ai-connect' ) }
				</p>
			) }

			{ groups && (
				<>
					<ul className="wps-ai-perm__groups">
						{ groups.map( ( group ) => (
							<li key={ group.id } className="wps-ai-perm__group">
								<div className="wps-ai-perm__group-head">
									<h2 className="wps-ai-perm__group-title">
										{ group.label }
										{ group.integration && (
											<span className="wps-ai-perm__integration">
												{ sprintf(
													/* translators: %s: plugin name, e.g. Points and Rewards. */
													__( 'From %s', 'wpswings-ai-connect' ),
													group.integration
												) }
											</span>
										) }
									</h2>
									<ToggleControl
										__nextHasNoMarginBottom
										label={ sprintf(
											/* translators: %s: tool group name. */
											__( 'Allow %s tools', 'wpswings-ai-connect' ),
											group.label
										) }
										checked={ group.enabled }
										disabled={ group.locked }
										help={
											group.locked
												? __( 'Always on', 'wpswings-ai-connect' )
												: undefined
										}
										onChange={ ( on ) =>
											setGroup( group.id, on )
										}
									/>
								</div>
								<ul
									className="wps-ai-perm__tools"
									aria-label={ sprintf(
										/* translators: %s: tool group name. */
										__( '%s tools', 'wpswings-ai-connect' ),
										group.label
									) }
								>
									{ group.tools.map( ( tool ) => (
										<ToolRow
											key={ tool.name }
											tool={ tool }
											groupEnabled={ group.enabled }
											onToggle={ setApproval }
										/>
									) ) }
								</ul>
							</li>
						) ) }
					</ul>
					{ config && config.woocommerce && <CustomerData /> }
					<div className="wps-ai-perm__actions">
						<Button
							variant="primary"
							onClick={ save }
							isBusy={ busy }
							disabled={ busy || ! dirty }
							accessibleWhenDisabled
						>
							{ busy
								? __( 'Saving…', 'wpswings-ai-connect' )
								: __( 'Save changes', 'wpswings-ai-connect' ) }
						</Button>
					</div>
				</>
			) }
		</>
	);
}
