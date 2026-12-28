<?php
/**
 * Redaction for the activity log and tool output (docs/ARCHITECTURE.md, sections 6 and 10.9).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps secrets, tokens and emails out of stored text.
 *
 * @since 0.1.0
 */
final class Redactor {

	/**
	 * Longest activity summary.
	 */
	const SUMMARY_MAX = 255;

	/**
	 * Replacement for a masked value.
	 */
	const MASK = '********';

	/**
	 * Keys whose values are masked (section 10.9).
	 */
	const SECRET_KEY = '/(pass|secret|token|key|salt|auth|nonce|api)/i';

	/**
	 * Credentials, with their replacement: never shown to anyone.
	 */
	const CREDENTIALS = array(
		// Our access and refresh tokens (section 7.2).
		'/wpsai_(?:at|rt)_[0-9a-f]{64}/i'            => '[token]',
		// Application Passwords as WordPress shows them: six groups of four.
		'/\b[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){5}\b/' => '[password]',
	);

	/**
	 * Patterns stripped from stored text, with their replacement: credentials and email addresses.
	 */
	const SECRETS = self::CREDENTIALS + array(
		'/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/' => '[email]',
	);

	/**
	 * Activity summary: the ability's own summary when given, else its label; plain text,
	 * one line, at most 255 characters.
	 *
	 * @since 0.1.0
	 * @param string      $label   Ability label.
	 * @param string|null $summary The ability's summary output, if any.
	 */
	public static function summary( string $label, ?string $summary ): string {
		$text = null !== $summary && '' !== trim( $summary ) ? $summary : $label;
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		return self::cut( $text );
	}

	/**
	 * The value, or a mask when the key looks like it holds a secret.
	 *
	 * @since 0.1.0
	 * @param string $key   Option or field name.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	public static function mask( string $key, $value ) {
		return 1 === preg_match( self::SECRET_KEY, $key ) ? self::MASK : $value;
	}

	/**
	 * Text with bearer tokens, Application Passwords and email addresses replaced.
	 *
	 * @since 0.1.0
	 * @param string $text Text.
	 */
	public static function strip_secrets( string $text ): string {
		return (string) preg_replace( array_keys( self::SECRETS ), array_values( self::SECRETS ), $text );
	}

	/**
	 * Text with bearer tokens and Application Passwords replaced; email addresses stay. Only for the
	 * Approvals screen, where the approver has to check them (section 16).
	 *
	 * @since NEXT
	 * @param string $text Text.
	 */
	public static function strip_credentials( string $text ): string {
		return (string) preg_replace( array_keys( self::CREDENTIALS ), array_values( self::CREDENTIALS ), $text );
	}

	/**
	 * Cut to SUMMARY_MAX characters.
	 *
	 * @since 0.1.0
	 * @param string $text Text.
	 */
	public static function cut( string $text ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::SUMMARY_MAX ) : substr( $text, 0, self::SUMMARY_MAX );
	}
}
