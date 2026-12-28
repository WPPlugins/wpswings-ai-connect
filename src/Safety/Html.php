<?php
/**
 * Filter for HTML the AI writes.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

use WPSwings\AIConnect\Abilities\CallScope;

defined( 'ABSPATH' ) || exit;

/**
 * HTML that an AI writes is filtered with wp_kses_post() for every user, whatever their
 * capabilities, so a hostile comment cannot get it to save a script (docs/ARCHITECTURE.md,
 * section 10.5). Script and style elements are removed with their contents first, so every
 * supported WordPress gives the same result.
 *
 * @since 0.1.0
 */
final class Html {

	/**
	 * The HTML with only the tags and attributes allowed in post content.
	 *
	 * @since 0.1.0
	 * @param string $html HTML from the AI.
	 */
	public static function filter( string $html ): string {
		/**
		 * Filters whether HTML from the AI is saved unfiltered for users who have unfiltered_html.
		 *
		 * @since 0.1.0
		 * @param bool                                   $allow   Default false: always filter.
		 * @param \WPSwings\AIConnect\Auth\Context|null $context The caller.
		 */
		if ( true === apply_filters( 'wps_ai_allow_unfiltered_html', false, CallScope::get() ) && current_user_can( 'unfiltered_html' ) ) {
			return $html;
		}
		return wp_kses_post( self::without_raw_text( $html ) );
	}

	/**
	 * The HTML without script and style elements, contents included.
	 *
	 * WordPress 7.0's kses removes these tags but keeps the text inside them; 7.2's drops the
	 * text too. Removing them first gives the same result on both. An element that is never
	 * closed is removed to the end of the text, as a browser would treat it. Runs until nothing
	 * changes, so a tag split around another one cannot be put back together.
	 *
	 * @since 0.1.0
	 * @param string $html HTML from the AI.
	 */
	public static function without_raw_text( string $html ): string {
		$text = $html;
		for ( $i = 0; $i < 10; $i++ ) {
			$closed = preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $text );
			if ( null === $closed ) {
				// The pattern failed (for example on a backtrack limit): keep no markup at all.
				return wp_strip_all_tags( $html );
			}
			if ( $closed === $text ) {
				// Nothing closed is left; an unclosed element runs to the end of the text.
				$clean = preg_replace( '#<(script|style)\b.*$#is', '', $closed );
				return null === $clean ? wp_strip_all_tags( $html ) : $clean;
			}
			$text = $closed;
		}
		return wp_strip_all_tags( $html );
	}
}
