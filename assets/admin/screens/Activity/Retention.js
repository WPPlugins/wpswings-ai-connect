/**
 * "Keep activity for N days" control on the Activity screen.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export default function Retention( { restBase } ) {
	const [ days, setDays ] = useState( '' );
	const [ saved, setSaved ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ message, setMessage ] = useState( '' );
	const path = `/${ restBase }/settings`;

	useEffect( () => {
		apiFetch( { path } )
			.then( ( data ) => {
				setDays( String( data.retention_days ) );
				setSaved( String( data.retention_days ) );
			} )
			.catch( () => {} );
	}, [ path ] );

	const value = parseInt( days, 10 );
	const valid = value >= 1 && value <= 365;

	const save = ( event ) => {
		event.preventDefault();
		if ( ! valid ) {
			return;
		}
		setBusy( true );
		setMessage( '' );
		apiFetch( { path, method: 'POST', data: { retention_days: value } } )
			.then( ( data ) => {
				setDays( String( data.retention_days ) );
				setSaved( String( data.retention_days ) );
				setMessage( __( 'Saved.', 'wpswings-ai-connect' ) );
			} )
			.catch( ( e ) =>
				setMessage(
					( e && e.message ) || __( 'Could not save.', 'wpswings-ai-connect' )
				)
			)
			.finally( () => setBusy( false ) );
	};

	if ( '' === saved ) {
		return null;
	}

	return (
		<form className="wps-ai-retention" onSubmit={ save }>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="number"
				min={ 1 }
				max={ 365 }
				label={ __( 'Keep activity for (days)', 'wpswings-ai-connect' ) }
				help={ __(
					'Older entries are deleted once a day. 1 to 365.',
					'wpswings-ai-connect'
				) }
				value={ days }
				onChange={ ( v ) => {
					setMessage( '' );
					setDays( v );
				} }
			/>
			<Button
				variant="secondary"
				type="submit"
				isBusy={ busy }
				disabled={ busy || ! valid || days === saved }
				accessibleWhenDisabled
			>
				{ __( 'Save', 'wpswings-ai-connect' ) }
			</Button>
			<span className="wps-ai-retention__message" role="status">
				{ message }
			</span>
		</form>
	);
}
