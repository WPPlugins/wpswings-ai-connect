/**
 * The small part of Markdown that AI replies use, shown as React elements.
 *
 * Paragraphs, line breaks, "# " headings, "- " / "* " and "1. " lists, ``` code blocks, **bold**,
 * `code` and [links](url). Nothing is parsed as HTML: every piece of text goes through React,
 * which escapes it, and a link is made only for an http or https address. Anything else stays
 * plain text.
 *
 * @since NEXT
 */

// A link target may hold one level of parentheses, as in Wikipedia addresses.
const INLINE =
	/(\*\*([^*\n]+)\*\*|`([^`\n]+)`|\[([^\]\n]+)\]\(((?:[^()\s]|\([^()\s]*\))+)\))/g;

/**
 * Whether a link target is a web address.
 *
 * @param {string} url Link target.
 * @return {boolean} True for http and https.
 */
export function isWebUrl( url ) {
	return /^https?:\/\/[^\s]+$/i.test( url );
}

/**
 * Bold, code and links inside one line.
 *
 * @param {string} line Text.
 * @param {string} key  Key prefix.
 * @return {Array} Strings and elements.
 */
function inline( line, key ) {
	const out = [];
	let last = 0;
	let n = 0;
	for ( const match of line.matchAll( INLINE ) ) {
		if ( match.index > last ) {
			out.push( line.slice( last, match.index ) );
		}
		const k = `${ key }-${ n++ }`;
		if ( undefined !== match[ 2 ] ) {
			out.push( <strong key={ k }>{ match[ 2 ] }</strong> );
		} else if ( undefined !== match[ 3 ] ) {
			out.push( <code key={ k }>{ match[ 3 ] }</code> );
		} else if ( isWebUrl( match[ 5 ] ) ) {
			out.push(
				// A new tab: leaving this page would lose the conversation, which is kept nowhere else.
				<a
					key={ k }
					href={ match[ 5 ] }
					target="_blank"
					rel="noopener noreferrer"
				>
					{ match[ 4 ] }
				</a>
			);
		} else {
			// Not a web address: show what the AI wrote, as text.
			out.push( match[ 0 ] );
		}
		last = match.index + match[ 0 ].length;
	}
	if ( last < line.length ) {
		out.push( line.slice( last ) );
	}
	return out;
}

/**
 * A line's kind: a heading, a bullet item, a numbered item, a blank line or text.
 *
 * @param {string} line One line.
 * @return {{kind: string, text: string, number?: number}} The kind, the text without its marker, and an item's number.
 */
function classify( line ) {
	let m = line.match( /^\s{0,3}#{1,6}\s+(.*?)(?:\s+#+)?\s*$/ );
	if ( m ) {
		return { kind: 'h', text: m[ 1 ] };
	}
	m = line.match( /^\s*[-*]\s+(.*)$/ );
	if ( m ) {
		return { kind: 'ul', text: m[ 1 ] };
	}
	m = line.match( /^\s*(\d+)[.)]\s+(.*)$/ );
	if ( m ) {
		return { kind: 'ol', text: m[ 2 ], number: parseInt( m[ 1 ], 10 ) };
	}
	return { kind: '' === line.trim() ? 'blank' : 'p', text: line };
}

/**
 * The reply as blocks: code blocks keep their lines as written, other lines are grouped by kind.
 *
 * @param {string} text The reply.
 * @return {Array<Object>} Blocks.
 */
function blocksOf( text ) {
	const blocks = [];
	let code = null;
	for ( const line of String( text || '' ).split( /\r?\n/ ) ) {
		if ( /^\s*```/.test( line ) ) {
			if ( code ) {
				code = null;
			} else {
				code = { kind: 'pre', lines: [] };
				blocks.push( code );
			}
			continue;
		}
		if ( code ) {
			code.lines.push( line );
			continue;
		}
		const { kind, text: body, number } = classify( line );
		const prev = blocks[ blocks.length - 1 ];
		if ( 'blank' === kind || 'h' === kind ) {
			blocks.push( { kind, lines: [ body ] } );
		} else if ( prev && prev.kind === kind ) {
			prev.lines.push( body );
		} else {
			blocks.push( { kind, lines: [ body ], start: number } );
		}
	}
	return blocks;
}

/**
 * An AI reply as paragraphs, headings, lists and code blocks.
 *
 * @param {Object} props      Props.
 * @param {string} props.text The reply.
 * @return {Element} Elements.
 */
export default function Markdown( { text } ) {
	return blocksOf( text )
		.filter( ( block ) => 'blank' !== block.kind )
		.map( ( block, i ) => {
			if ( 'pre' === block.kind ) {
				return (
					<pre key={ i }>
						<code>{ block.lines.join( '\n' ) }</code>
					</pre>
				);
			}
			if ( 'h' === block.kind ) {
				// A heading inside a chat bubble reads best as a bold line, not a page heading.
				return (
					<p key={ i } className="wps-ai-chat__heading">
						<strong>
							{ inline( block.lines[ 0 ], `${ i }` ) }
						</strong>
					</p>
				);
			}
			if ( 'p' === block.kind ) {
				return (
					<p key={ i }>
						{ block.lines.map( ( line, j ) => [
							j > 0 && <br key={ `br-${ j }` } />,
							...inline( line, `${ i }-${ j }` ),
						] ) }
					</p>
				);
			}
			const List = block.kind;
			const start =
				'ol' === block.kind && block.start > 1
					? block.start
					: undefined;
			return (
				<List key={ i } start={ start }>
					{ block.lines.map( ( line, j ) => (
						<li key={ j }>{ inline( line, `${ i }-${ j }` ) }</li>
					) ) }
				</List>
			);
		} );
}
