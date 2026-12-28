/**
 * Numbered steps.
 *
 * @param {Object}   props       Props.
 * @param {string[]} props.steps Step texts, in order.
 */
export default function Steps( { steps } ) {
	return (
		<ol className="wps-ai-steps">
			{ steps.map( ( step, i ) => (
				<li key={ step } className="wps-ai-steps__item">
					<span className="wps-ai-steps__number" aria-hidden="true">
						{ i + 1 }
					</span>
					<span className="wps-ai-steps__text">{ step }</span>
				</li>
			) ) }
		</ol>
	);
}
