<?php
/**
 * Pieces for approval summaries.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers that tools use in approval_summary() to name what the administrator is asked to approve
 * (docs/ARCHITECTURE.md, section 16). The Approvals screen shows the summary as plain text and never
 * the input, so the summary names the item and the change: ids, names and values, never email
 * addresses.
 *
 * @since 0.1.0
 */
final class ApprovalSummary {

	/**
	 * Longest quoted text, in characters.
	 */
	const QUOTE_MAX = 60;

	/**
	 * Most ids listed before "…".
	 */
	const IDS_MAX = 5;

	/**
	 * Text in quotes, as plain text on one line without email addresses or keys, cut to $max characters.
	 *
	 * @since 0.1.0
	 * @param string $text Text, possibly written by the AI or a site user.
	 * @param int    $max  Most characters.
	 */
	public static function quote( string $text, int $max = self::QUOTE_MAX ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', Redactor::strip_secrets( wp_strip_all_tags( $text ) ) ) );
		if ( mb_strlen( $text ) > $max ) {
			$text = rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…';
		}
		return '"' . $text . '"';
	}

	/**
	 * A content item as "Title" (Post 12), or "Post 12" when it has no title.
	 *
	 * @since 0.1.0
	 * @param int $id Post id.
	 */
	public static function post( int $id ): string {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			/* translators: %d: content id. */
			return sprintf( __( 'item %d', 'wpswings-ai-connect' ), $id );
		}
		$type  = get_post_type_object( $post->post_type );
		$label = null !== $type ? (string) $type->labels->singular_name : $post->post_type;
		if ( '' === trim( $post->post_title ) ) {
			/* translators: 1: content type, e.g. Post, 2: content id. */
			return sprintf( __( '%1$s %2$d', 'wpswings-ai-connect' ), $label, $id );
		}
		/* translators: 1: quoted title, 2: content type, e.g. Post, 3: content id. */
		return sprintf( __( '%1$s (%2$s %3$d)', 'wpswings-ai-connect' ), self::quote( $post->post_title ), $label, $id );
	}

	/**
	 * Ids as "12, 14, 15", or "12, 14, 15, 16, 17 and 3 more".
	 *
	 * @since 0.1.0
	 * @param array<int|string, mixed> $ids Ids.
	 */
	public static function ids( array $ids ): string {
		$ids  = array_values( array_map( 'intval', $ids ) );
		$list = implode( ', ', array_slice( $ids, 0, self::IDS_MAX ) );
		$more = count( $ids ) - self::IDS_MAX;
		if ( $more > 0 ) {
			/* translators: 1: list of ids, 2: how many more. */
			return sprintf( __( '%1$s and %2$d more', 'wpswings-ai-connect' ), $list, $more );
		}
		return $list;
	}

	/**
	 * A change as "old → new"; an empty value reads "none".
	 *
	 * @since 0.1.0
	 * @param string $before Value before.
	 * @param string $after  Value after.
	 */
	public static function change( string $before, string $after ): string {
		$none = __( 'none', 'wpswings-ai-connect' );
		return ( '' === $before ? $none : $before ) . ' → ' . ( '' === $after ? $none : $after );
	}

	/**
	 * A URL without its query string and fragment, which can hold tokens.
	 *
	 * @since 0.1.0
	 * @param string $url URL.
	 */
	public static function url( string $url ): string {
		$url = (string) preg_replace( '/[?#].*$/s', '', trim( $url ) );
		return self::quote( $url, 120 );
	}

	/**
	 * Parts joined with "; ".
	 *
	 * @since 0.1.0
	 * @param array<int, string> $parts Parts.
	 */
	public static function join( array $parts ): string {
		return implode( '; ', array_filter( $parts, static fn( string $part ): bool => '' !== $part ) );
	}
}
