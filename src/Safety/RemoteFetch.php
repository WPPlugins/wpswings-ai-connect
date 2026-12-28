<?php
/**
 * Guarded download of a remote file (docs/ARCHITECTURE.md, section 11).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads a URL to a temporary file, refusing private and reserved addresses on every hop.
 *
 * On top of wp_safe_remote_get(): every address the host resolves to is checked (IPv4 and
 * IPv6), including the site's own host; redirects are followed here so each hop is checked
 * the same way; and the connection is pinned to the checked addresses through cURL, so a second
 * DNS answer cannot point it elsewhere. Each hop's URL is normalised once and that same string
 * is checked, pinned and requested. A request that is not pinned is not sent.
 *
 * @since 0.1.0
 */
class RemoteFetch {

	/**
	 * Redirects followed (section 11).
	 */
	const MAX_REDIRECTS = 3;

	/**
	 * Request timeout in seconds (section 11).
	 */
	const TIMEOUT = 15;

	/**
	 * Ports allowed, as in wp_http_validate_url().
	 */
	const PORTS = array( 80, 443, 8080 );

	/**
	 * Address ranges that are not public: IANA special-purpose IPv4 and IPv6 space.
	 */
	const BLOCKED = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
		'::/96',
		'::ffff:0:0/96',
		'64:ff9b::/96',
		'64:ff9b:1::/48',
		'100::/64',
		'2001::/23',
		'2001:db8::/32',
		'2002::/16',
		'fc00::/7',
		'fe80::/10',
		'fec0::/10',
		'ff00::/8',
	);

	/**
	 * Host name to IP addresses.
	 *
	 * @var callable(string): string[]
	 */
	private $resolver;

	/**
	 * Build a fetcher.
	 *
	 * @since 0.1.0
	 * @param callable(string): string[]|null $resolver Host name to addresses; DNS when null (tests pass their own).
	 */
	public function __construct( ?callable $resolver = null ) {
		$this->resolver = $resolver ?? array( self::class, 'dns' );
	}

	/**
	 * Download a URL to a temporary file. The caller deletes the file.
	 *
	 * @since 0.1.0
	 * @param string $url       http or https URL.
	 * @param int    $max_bytes Largest file accepted.
	 * @return array{file: string, url: string}|\WP_Error The file and the final URL, or wps_ai_remote_failed.
	 */
	public function download( string $url, int $max_bytes ) {
		if ( ! function_exists( 'curl_init' ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return self::failed( __( 'this server has no cURL, so the connection cannot be pinned to a checked address.', 'wpswings-ai-connect' ) );
		}
		$current = self::normalize( $url );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = wp_tempnam( (string) wp_parse_url( $current, PHP_URL_PATH ) );

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$target = $this->check( $current );
			if ( is_wp_error( $target ) ) {
				return self::discard( $file, $target );
			}
			$response = $this->get( $current, $target, $file, $max_bytes );
			if ( is_wp_error( $response ) && 'wps_ai_remote_failed' !== $response->get_error_code() ) {
				/* translators: %s: error message from WordPress. */
				$response = self::failed( sprintf( __( 'the download failed: %s', 'wpswings-ai-connect' ), $response->get_error_message() ) );
			}
			if ( is_wp_error( $response ) ) {
				return self::discard( $file, $response );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				$location = is_array( $location ) ? (string) end( $location ) : (string) $location;
				if ( '' === $location ) {
					return self::discard( $file, self::failed( __( 'the server sent a redirect without a location.', 'wpswings-ai-connect' ) ) );
				}
				$current = self::normalize( \WP_Http::make_absolute_url( $location, $current ) );
				if ( is_wp_error( $current ) ) {
					return self::discard( $file, $current );
				}
				continue;
			}
			if ( 200 !== $code ) {
				/* translators: %d: HTTP status code. */
				return self::discard( $file, self::failed( sprintf( __( 'the server answered with HTTP status %d.', 'wpswings-ai-connect' ), $code ) ) );
			}

			clearstatcache( true, $file );
			$size = file_exists( $file ) ? (int) filesize( $file ) : 0;
			if ( $size > $max_bytes ) {
				/* translators: %s: size limit, e.g. 10 MB. */
				return self::discard( $file, self::failed( sprintf( __( 'the file is larger than %s.', 'wpswings-ai-connect' ), size_format( $max_bytes ) ) ) );
			}
			if ( 0 === $size ) {
				return self::discard( $file, self::failed( __( 'the file is empty.', 'wpswings-ai-connect' ) ) );
			}
			return array(
				'file' => $file,
				'url'  => $current,
			);
		}
		return self::discard( $file, self::failed( __( 'too many redirects.', 'wpswings-ai-connect' ) ) );
	}

	/**
	 * Normalise a URL: http or https, no user name or password, a lower-case scheme and host
	 * without trailing dots, and no fragment. The result is the string that is checked, pinned
	 * and requested, so they cannot disagree about the host.
	 *
	 * @since 0.1.0
	 * @param string $url URL.
	 * @return string|\WP_Error The normalised URL, or wps_ai_remote_failed.
	 */
	public static function normalize( string $url ) {
		$parts  = wp_parse_url( $url );
		$scheme = is_array( $parts ) && isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || empty( $parts['host'] ) ) {
			return self::failed( __( 'only http and https URLs can be fetched.', 'wpswings-ai-connect' ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return self::failed( __( 'URLs with a user name or password are not fetched.', 'wpswings-ai-connect' ) );
		}
		$host = strtolower( rtrim( $parts['host'], '.' ) );
		$ipv6 = '[' === substr( $host, 0, 1 ) && ']' === substr( $host, -1 ) && false !== filter_var( substr( $host, 1, -1 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		if ( ! $ipv6 && 1 !== preg_match( '/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $host ) ) {
			return self::failed( __( 'the host name is not valid; use the ASCII (punycode) form of the host.', 'wpswings-ai-connect' ) );
		}
		return $scheme . '://' . $host
			. ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' )
			. ( isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/' )
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Check a URL: normalised as above, an allowed port, and a host whose every address is public.
	 *
	 * @since 0.1.0
	 * @param string $url URL.
	 * @return array{host: string, port: int, ips: string[]}|\WP_Error Every checked address, the connection may use any of them.
	 */
	public function check( string $url ) {
		$url = self::normalize( $url );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$parts = wp_parse_url( $url );
		$parts = is_array( $parts ) ? $parts : array();
		$port  = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === ( $parts['scheme'] ?? '' ) ? 443 : 80 );
		if ( ! in_array( $port, self::PORTS, true ) ) {
			return self::failed( __( 'only ports 80, 443 and 8080 are allowed.', 'wpswings-ai-connect' ) );
		}

		$host = trim( $parts['host'] ?? '', '[]' );
		$ips  = false !== filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : call_user_func( $this->resolver, $host );
		if ( empty( $ips ) ) {
			return self::failed( __( 'the host name could not be resolved.', 'wpswings-ai-connect' ) );
		}
		$checked = array();
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( (string) $ip ) ) {
				return self::failed( __( 'the address is private, local or reserved, so it is not fetched.', 'wpswings-ai-connect' ) );
			}
			$checked[] = (string) inet_ntop( (string) inet_pton( (string) $ip ) );
		}
		return array(
			'host' => $host,
			'port' => $port,
			'ips'  => array_values( array_unique( $checked ) ),
		);
	}

	/**
	 * Whether an IP address is public: valid and in none of the blocked ranges.
	 *
	 * @since 0.1.0
	 * @param string $ip IPv4 or IPv6 address.
	 */
	public static function is_public_ip( string $ip ): bool {
		// IPv6-only networks with NAT64/DNS64 also return 64:ff9b::<IPv4> for every IPv4 host; judge
		// the IPv4 address inside, so public hosts pass and NAT64 to a private address stays blocked.
		$embedded = self::nat64_ipv4( $ip );
		if ( null !== $embedded ) {
			return self::is_public_ip( $embedded );
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		foreach ( self::BLOCKED as $range ) {
			if ( self::in_range( $ip, $range ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One GET without following redirects, streamed to the file and pinned to the checked addresses.
	 *
	 * Two hooks guard the request. Before it is sent, the URL WordPress will request must have
	 * the checked host and port, no proxy may be in the way, and the cURL transport is forced.
	 * Just before cURL connects, the handle's URL is checked again and the host is pinned to every
	 * checked address. If either check fails the request is not sent; if a request went out
	 * without the pin, its answer is thrown away.
	 *
	 * @since 0.1.0
	 * @param string                                        $url       Normalised URL.
	 * @param array{host: string, port: int, ips: string[]} $target    Checked addresses.
	 * @param string                                        $file      Temporary file.
	 * @param int                                           $max_bytes Largest file accepted.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function get( string $url, array $target, string $file, int $max_bytes ) {
		$literal = false !== filter_var( $target['host'], FILTER_VALIDATE_IP );
		$sent    = false;
		$pinned  = false;
		$want    = $target['host'] . ':' . $target['port'];

		$before = static function ( &$request_url, &$headers, &$data, &$type, &$options ) use ( $want, &$sent ) {
			$sent = true;
			if ( self::host_port( (string) $request_url ) !== $want || ! empty( $options['proxy'] ) ) {
				throw self::unpinned();
			}
			$options['transport'] = \WpOrg\Requests\Transport\Curl::class;
		};
		$pin    = static function ( &$handle ) use ( $target, $want, $literal, &$pinned ) {
			if ( self::host_port( (string) curl_getinfo( $handle, CURLINFO_EFFECTIVE_URL ) ) !== $want ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- reads the URL cURL is about to connect to; WordPress has no API for this.
				throw self::unpinned();
			}
			if ( $literal ) {
				$pinned = true; // An IP address is not looked up, so it is already the checked address.
				return;
			}
			$pinned = curl_setopt( $handle, CURLOPT_RESOLVE, array( self::resolve_entry( $target ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- pins the connection to the checked address; WordPress has no API for this.
			if ( ! $pinned ) {
				throw self::unpinned();
			}
		};
		add_action( 'requests-requests.before_request', $before, PHP_INT_MAX, 5 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook name.
		add_action( 'http_api_curl', $pin, PHP_INT_MAX, 1 );
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'stream'              => true,
				'filename'            => $file,
				'limit_response_size' => $max_bytes + 1,
			)
		);
		remove_action( 'requests-requests.before_request', $before, PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook name.
		remove_action( 'http_api_curl', $pin, PHP_INT_MAX );

		if ( $sent && ! $pinned && ! is_wp_error( $response ) ) {
			return self::failed( __( 'the connection could not be pinned to the checked address.', 'wpswings-ai-connect' ) );
		}
		return $response;
	}

	/**
	 * The CURLOPT_RESOLVE entry that pins the host to every checked address, "host:port:ip1,[ip6]",
	 * so cURL picks one it can reach (an IPv6-only server reaches the IPv6 or NAT64 address).
	 * cURL before 7.59 takes one address per entry, so it gets the first.
	 *
	 * @since 0.1.0
	 * @param array{host: string, port: int, ips: string[]} $target Checked addresses.
	 */
	public static function resolve_entry( array $target ): string {
		$ips = array();
		foreach ( $target['ips'] as $ip ) {
			$ips[] = false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip;
		}
		$version = curl_version(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_version -- the pin is a cURL option, so its format follows the cURL version.
		if ( ! is_array( $version ) || version_compare( (string) $version['version'], '7.59.0', '<' ) ) {
			$ips = array_slice( $ips, 0, 1 );
		}
		return $target['host'] . ':' . $target['port'] . ':' . implode( ',', $ips );
	}

	/**
	 * Host and port of a URL as "host:port", exactly as written (no case or dot changes), with
	 * the scheme's default port when none is given. IPv6 brackets are removed.
	 *
	 * @since 0.1.0
	 * @param string $url URL.
	 */
	private static function host_port( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === ( $parts['scheme'] ?? '' ) ? 443 : 80 );
		return trim( $parts['host'], '[]' ) . ':' . $port;
	}

	/**
	 * The IPv4 address inside a NAT64 address with the well-known prefix 64:ff9b::/96 (RFC 6052),
	 * or null for any other address. The local-use prefix 64:ff9b:1::/48 stays blocked.
	 *
	 * @since 0.1.0
	 * @param string $ip Address.
	 */
	private static function nat64_ipv4( string $ip ): ?string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return null;
		}
		$packed = inet_pton( $ip );
		$prefix = inet_pton( '64:ff9b::' );
		if ( false === $packed || false === $prefix || substr( $packed, 0, 12 ) !== substr( $prefix, 0, 12 ) ) {
			return null;
		}
		$ipv4 = inet_ntop( substr( $packed, 12 ) );
		return false === $ipv4 ? null : $ipv4;
	}

	/**
	 * Whether an address is inside a CIDR range of the same family.
	 *
	 * @since 0.1.0
	 * @param string $ip    Address.
	 * @param string $range CIDR range.
	 */
	private static function in_range( string $ip, string $range ): bool {
		list( $network, $bits ) = explode( '/', $range );
		$address                = inet_pton( $ip );
		$net                    = inet_pton( $network );
		if ( false === $address || false === $net || strlen( $address ) !== strlen( $net ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $address, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $address[ $bytes ] ) & $mask ) === ( ord( $net[ $bytes ] ) & $mask );
	}

	/**
	 * Every IPv4 and IPv6 address of a host name.
	 *
	 * @since 0.1.0
	 * @param string $host Host name.
	 * @return string[]
	 */
	public static function dns( string $host ): array {
		$ips = gethostbynamel( $host );
		$ips = is_array( $ips ) ? $ips : array();
		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup warns; no records is the answer.
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = (string) $record['ipv6'];
				}
			}
		}
		return $ips;
	}

	/**
	 * The exception that stops a request before it is sent. WordPress turns it into a WP_Error.
	 *
	 * @since 0.1.0
	 */
	private static function unpinned(): \WpOrg\Requests\Exception {
		return new \WpOrg\Requests\Exception( esc_html__( 'the request was stopped because it would not go straight to the checked address.', 'wpswings-ai-connect' ), 'wps_ai_unpinned' );
	}

	/**
	 * A wps_ai_remote_failed error (section 10.7).
	 *
	 * @since 0.1.0
	 * @param string $reason What went wrong.
	 */
	private static function failed( string $reason ): \WP_Error {
		return new \WP_Error(
			'wps_ai_remote_failed',
			/* translators: %s: reason. */
			sprintf( __( 'Remote fetch refused or failed: %s', 'wpswings-ai-connect' ), $reason ),
			array(
				'status' => 400,
				'fix'    => __( 'use a public http or https URL of a JPEG, PNG, GIF, WebP, AVIF or PDF file, or upload the file in wp-admin.', 'wpswings-ai-connect' ),
			)
		);
	}

	/**
	 * Delete the temporary file and return the error.
	 *
	 * @since 0.1.0
	 * @param string    $file  Temporary file.
	 * @param \WP_Error $error Error.
	 */
	private static function discard( string $file, \WP_Error $error ): \WP_Error {
		if ( '' !== $file && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		return $error;
	}
}
