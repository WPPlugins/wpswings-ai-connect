/**
 * Copy text with one click: the clipboard API, or a fallback that selects the text.
 */
import { Button } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Select the text of an input, textarea or other element.
 *
 * @param {?Element} el Element.
 */
function selectText( el ) {
	if ( ! el ) {
		return;
	}
	if ( typeof el.select === 'function' ) {
		el.focus();
		el.select();
		return;
	}
	const doc = el.ownerDocument;
	const range = doc.createRange();
	range.selectNodeContents( el );
	const selection = doc.defaultView.getSelection();
	selection.removeAllRanges();
	selection.addRange( range );
}

/**
 * Copy with execCommand from a selection, for sites without the clipboard API (plain HTTP).
 *
 * @param {?Element} el Element holding the text.
 * @return {boolean} Whether the browser copied.
 */
function legacyCopy( el ) {
	selectText( el );
	try {
		return el ? el.ownerDocument.execCommand( 'copy' ) : false;
	} catch {
		return false;
	}
}

export default function CopyButton( {
	text,
	target,
	label = __( 'Copy', 'wpswings-ai-connect' ),
	variant = 'primary',
	disabled = false,
	className,
} ) {
	// 'idle', 'copied', or 'selected' (copy failed; the text is selected for Ctrl+C).
	const [ state, setState ] = useState( 'idle' );
	const timer = useRef();

	useEffect( () => () => clearTimeout( timer.current ), [] );

	const done = ( next ) => {
		setState( next );
		clearTimeout( timer.current );
		timer.current = setTimeout( () => setState( 'idle' ), 2500 );
	};

	const onClick = async () => {
		const el = target ? target.current : null;
		try {
			if ( window.isSecureContext && window.navigator.clipboard ) {
				await window.navigator.clipboard.writeText( text );
				done( 'copied' );
				return;
			}
		} catch {
			// Fall through to the selection fallback.
		}
		if ( legacyCopy( el ) ) {
			done( 'copied' );
		} else {
			selectText( el );
			done( 'selected' );
		}
	};

	let shown = label;
	if ( 'copied' === state ) {
		shown = __( 'Copied', 'wpswings-ai-connect' );
	} else if ( 'selected' === state ) {
		shown = __( 'Press Ctrl+C to copy', 'wpswings-ai-connect' );
	}

	return (
		<>
			<Button
				variant={ variant }
				className={ className }
				onClick={ onClick }
				disabled={ disabled }
				__next40pxDefaultSize
			>
				{ shown }
			</Button>
			<span className="screen-reader-text" aria-live="polite">
				{ 'idle' === state ? '' : shown }
			</span>
		</>
	);
}
