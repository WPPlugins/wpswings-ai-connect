<?php
/**
 * Marks text written by site users or visitors.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps user-written strings in <untrusted-data> tags (docs/ARCHITECTURE.md, section 10.8).
 *
 * @since 0.1.0
 */
final class Untrusted {

	/**
	 * Gap allowed after "<" or "/" in UTF-8 text: whitespace and zero-width characters.
	 */
	const GAP_UTF8 = '[\s\x{200B}-\x{200D}\x{2060}\x{FEFF}]*';

	/**
	 * An optional "/", also as a named, decimal or hex entity.
	 */
	const SLASH = '(?:/|&sol;?|&#0*47;?|&#x0*2f;?)?';

	/**
	 * "<" as a named, decimal or hex entity, without its "&".
	 */
	const LT_ENTITY = '(?:lt|#0*60|#x0*3c);?';

	/**
	 * Look-alike tags in UTF-8 text => replacement. The entity forms go first, so the "<"
	 * replacement is not escaped twice.
	 */
	const PATTERNS_UTF8 = array(
		'~&(' . self::LT_ENTITY . self::GAP_UTF8 . self::SLASH . self::GAP_UTF8 . 'untrusted-data)~iu' => '&amp;$1',
		'~<(' . self::GAP_UTF8 . self::SLASH . self::GAP_UTF8 . 'untrusted-data)~iu' => '&lt;$1',
	);

	/**
	 * The same for text that is not valid UTF-8: whitespace gaps only.
	 */
	const PATTERNS_BYTES = array(
		'~&(' . self::LT_ENTITY . '\s*' . self::SLASH . '\s*untrusted-data)~i' => '&amp;$1',
		'~<(\s*' . self::SLASH . '\s*untrusted-data)~i' => '&lt;$1',
	);

	/**
	 * Wrap text, neutralising any <untrusted-data or </untrusted-data already inside it.
	 *
	 * @since 0.1.0
	 * @param string $text   User-written text.
	 * @param string $source Where it came from: `<object type>:<id>/<field>`, e.g. post:12/title.
	 * @return string The wrapped text; '' for empty text.
	 */
	public static function wrap( string $text, string $source ): string {
		if ( '' === $text ) {
			return '';
		}
		// Anything a model could read as the tag: also with spaces or zero-width characters after
		// "<" or "/", and the entity forms of "<" and "/" (&lt; &#60; &#x3C; &sol;) (section 10.8).
		// Text that is not valid UTF-8 cannot use the /u patterns (they would return null), so it
		// gets the whitespace-only ones.
		$patterns = 1 === preg_match( '//u', $text ) ? self::PATTERNS_UTF8 : self::PATTERNS_BYTES;
		$text     = (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $text );
		return '<untrusted-data source="' . esc_attr( $source ) . '">' . $text . '</untrusted-data>';
	}
}
