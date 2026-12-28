/**
 * Chat screen: talk to the site with the AI provider set up under Settings › Connectors.
 * The conversation lives only in this page; nothing is stored.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Notice,
	Spinner,
	TextareaControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import Markdown from './Markdown';
import './chat.scss';

const MAX_TEXT = 4000;

/**
 * Words for an action's result.
 *
 * @param {string} status Status.
 * @return {string} Text.
 */
function statusLabel( status ) {
	switch ( status ) {
		case 'ok':
			return __( 'Done', 'wpswings-ai-connect' );
		case 'pending':
			return __( 'Waiting for approval', 'wpswings-ai-connect' );
		case 'denied':
			return __( 'Not allowed', 'wpswings-ai-connect' );
		default:
			return __( 'Failed', 'wpswings-ai-connect' );
	}
}
const MAX_MESSAGES = 40;

/**
 * Messages to send: text turns only, newest last, at most 40.
 *
 * @param {Array}  turns Earlier turns.
 * @param {string} text  New user text.
 * @return {Array} Messages.
 */
export function outgoing( turns, text ) {
	const all = [
		...turns.map( ( t ) => ( {
			role: t.role,
			// Long replies stay whole on screen; their start is enough context.
			text: t.text.slice( 0, MAX_TEXT ),
		} ) ),
		{ role: 'user', text },
	];
	const recent = all.slice( -MAX_MESSAGES );
	// Some providers refuse a conversation that starts with the assistant.
	while ( recent.length > 1 && 'assistant' === recent[ 0 ].role ) {
		recent.shift();
	}
	return recent;
}

function Actions( { actions } ) {
	if ( ! actions || ! actions.length ) {
		return null;
	}
	return (
		<ul
			className="wps-ai-chat__actions"
			aria-label={ __( 'Actions taken', 'wpswings-ai-connect' ) }
		>
			{ actions.map( ( a, i ) => (
				<li key={ i }>
					<span
						className={ `wps-ai-chat__status is-${ a.status.replace(
							'_',
							'-'
						) }` }
					>
						{ statusLabel( a.status ) }
					</span>{ ' ' }
					<strong>{ a.label }</strong>
					{ a.summary ? ` · ${ a.summary }` : '' }
				</li>
			) ) }
		</ul>
	);
}

export default function ChatScreen( { config, headingRef } ) {
	const [ state, setState ] = useState( null );
	const [ turns, setTurns ] = useState( [] );
	const [ text, setText ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const end = useRef( null );
	const path = `/${ config.restBase }/chat`;

	useEffect( () => {
		apiFetch( { path } )
			.then( setState )
			.catch( ( e ) =>
				setError(
					( e && e.message ) ||
						__( 'The chat could not load.', 'wpswings-ai-connect' )
				)
			);
	}, [ path ] );

	useEffect( () => {
		if ( end.current && end.current.scrollIntoView ) {
			end.current.scrollIntoView( { block: 'nearest' } );
		}
	}, [ turns, busy ] );

	const send = ( event ) => {
		event.preventDefault();
		const message = text.trim();
		if ( ! message || busy ) {
			return;
		}
		const before = turns;
		setTurns( [ ...before, { role: 'user', text: message } ] );
		setText( '' );
		setBusy( true );
		setError( '' );
		apiFetch( {
			path,
			method: 'POST',
			data: { messages: outgoing( before, message ) },
		} )
			.then( ( data ) =>
				setTurns( ( list ) => [
					...list,
					{
						role: 'assistant',
						text: data.reply,
						actions: data.actions,
					},
				] )
			)
			.catch( ( e ) => {
				setError(
					( e && e.message ) ||
						__( 'The assistant could not answer.', 'wpswings-ai-connect' )
				);
				setTurns( before );
				setText( message );
			} )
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
						{ __( 'Chat', 'wpswings-ai-connect' ) }
					</h1>
					<p className="wps-ai-admin__lead">
						{ __(
							'Ask the AI to work on your site. It has your permissions, and every action is logged.',
							'wpswings-ai-connect'
						) }
					</p>
				</div>
				{ turns.length > 0 && (
					<Button
						variant="tertiary"
						onClick={ () => setTurns( [] ) }
						disabled={ busy }
					>
						{ __( 'New conversation', 'wpswings-ai-connect' ) }
					</Button>
				) }
			</div>

			{ ! state && ! error && (
				<p className="wps-ai-chat__loading">
					<Spinner />
					{ __( 'Loading…', 'wpswings-ai-connect' ) }
				</p>
			) }

			{ state && ! state.available && (
				<div className="wps-ai-chat__setup">
					<h2>{ __( 'Set up an AI provider first', 'wpswings-ai-connect' ) }</h2>
					<p>
						{ __(
							'Chat uses the AI provider you add under Settings › Connectors. This plugin never sees your provider key.',
							'wpswings-ai-connect'
						) }
					</p>
					<p className="wps-ai-chat__setup-links">
						<Button variant="primary" href={ state.connectors_url }>
							{ __( 'Open Connectors', 'wpswings-ai-connect' ) }
						</Button>
						<Button variant="secondary" href={ state.connect_url }>
							{ __(
								'Or connect Claude or ChatGPT instead',
								'wpswings-ai-connect'
							) }
						</Button>
					</p>
				</div>
			) }

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			{ state && state.available && (
				<section
					className="wps-ai-chat"
					aria-label={ __( 'Conversation', 'wpswings-ai-connect' ) }
				>
					<ol className="wps-ai-chat__log" aria-live="polite">
						{ turns.map( ( turn, i ) => (
							<li
								key={ i }
								className={ `wps-ai-chat__turn is-${ turn.role }` }
							>
								<span className="screen-reader-text">
									{ 'user' === turn.role
										? __( 'You said:', 'wpswings-ai-connect' )
										: __( 'Assistant said:', 'wpswings-ai-connect' ) }
								</span>
								<div className="wps-ai-chat__bubble">
									{ 'assistant' === turn.role ? (
										<Markdown text={ turn.text } />
									) : (
										turn.text
									) }
								</div>
								<Actions actions={ turn.actions } />
							</li>
						) ) }
						{ busy && (
							<li className="wps-ai-chat__turn is-assistant">
								<Spinner />
								{ __( 'Working…', 'wpswings-ai-connect' ) }
							</li>
						) }
					</ol>
					<div ref={ end } />
					<form className="wps-ai-chat__form" onSubmit={ send }>
						<TextareaControl
							__nextHasNoMarginBottom
							label={ __( 'Message', 'wpswings-ai-connect' ) }
							value={ text }
							rows={ 3 }
							maxLength={ MAX_TEXT }
							onChange={ setText }
							onKeyDown={ ( e ) => {
								if (
									'Enter' === e.key &&
									( e.metaKey || e.ctrlKey )
								) {
									send( e );
								}
							} }
							help={ sprintf(
								/* translators: %s: keyboard shortcut. */
								__( 'Send with %s.', 'wpswings-ai-connect' ),
								'Ctrl+Enter'
							) }
						/>
						<Button
							variant="primary"
							type="submit"
							isBusy={ busy }
							disabled={ busy || ! text.trim() }
							accessibleWhenDisabled
						>
							{ __( 'Send', 'wpswings-ai-connect' ) }
						</Button>
					</form>
				</section>
			) }
		</>
	);
}
