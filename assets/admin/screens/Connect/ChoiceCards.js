/**
 * Assistant picker: a radio group of cards. Arrow keys, Home and End move and select.
 */
import { useRef } from '@wordpress/element';

const KEYS = {
	ArrowRight: 1,
	ArrowDown: 1,
	ArrowLeft: -1,
	ArrowUp: -1,
};

/**
 * @param {Object}               props          Props.
 * @param {string}               props.label    Accessible name of the group.
 * @param {Object[]}             props.choices  Choices: id, name, how.
 * @param {string}               props.value    Selected id.
 * @param {(id: string) => void} props.onChange Called with the new id.
 */
export default function ChoiceCards( { label, choices, value, onChange } ) {
	const refs = useRef( [] );
	const index = Math.max(
		0,
		choices.findIndex( ( c ) => c.id === value )
	);

	const move = ( to ) => {
		const next = ( to + choices.length ) % choices.length;
		onChange( choices[ next ].id );
		if ( refs.current[ next ] ) {
			refs.current[ next ].focus();
		}
	};

	const onKeyDown = ( event ) => {
		if ( KEYS[ event.key ] ) {
			event.preventDefault();
			move( index + KEYS[ event.key ] );
		} else if ( 'Home' === event.key ) {
			event.preventDefault();
			move( 0 );
		} else if ( 'End' === event.key ) {
			event.preventDefault();
			move( choices.length - 1 );
		}
	};

	return (
		<div role="radiogroup" aria-label={ label } className="wps-ai-choices">
			{ choices.map( ( choice, i ) => {
				const checked = i === index;
				return (
					<button
						key={ choice.id }
						ref={ ( el ) => ( refs.current[ i ] = el ) }
						type="button"
						role="radio"
						aria-checked={ checked }
						tabIndex={ checked ? 0 : -1 }
						className="wps-ai-choice"
						onClick={ () => onChange( choice.id ) }
						onKeyDown={ onKeyDown }
					>
						<span className="wps-ai-choice__name">
							{ choice.name }
						</span>
						<span className="wps-ai-choice__how">
							{ choice.how }
						</span>
					</button>
				);
			} ) }
		</div>
	);
}
