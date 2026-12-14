<?php
/**
 * The site address IndexNow works for, read from the configured home address.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * The one HTTPS origin and path a notification may name: the host and the path of the configured home address (the "home" setting, which WP_HOME
 * overrides), never a host taken from a request. IndexNow checks that the key file belongs to the host of the URLs, and a key file in a folder only
 * covers URLs below that folder, so the key location is "<home path><key>.txt" and every URL must be on the same host and below the home path.
 *
 * Pure: no WordPress call. The product accepts only a lower-case ASCII host name with at least one dot (an IDN site writes its punycode form), the
 * https scheme and no port other than 443 (which is dropped), no user name or password, no query and no fragment in the home address.
 */
final class Origin {

	/**
	 * Why a home address cannot be used.
	 */
	public const INVALID   = 'invalid';
	public const NOT_HTTPS = 'not_https';
	public const USERINFO  = 'userinfo';
	public const PORT      = 'port';
	public const HOST      = 'host';

	/**
	 * Creates the origin; inspect() and from_home() are the way in.
	 *
	 * @param string $host The lower-case host name.
	 * @param string $path The home path with both slashes: "/" or "/blog/".
	 */
	private function __construct( public readonly string $host, public readonly string $path ) {
	}

	/**
	 * Reads a home address.
	 *
	 * @param string $home The configured home address.
	 * @return array{origin: self|null, problem: string} The origin, or null and one of the problem words (INVALID, NOT_HTTPS, USERINFO, PORT, HOST).
	 */
	public static function inspect( string $home ): array {
		$home = trim( $home );

		if ( '' === $home || strlen( $home ) > Limits::MAX_URL_LENGTH || 1 === preg_match( '/[\x00-\x20\x7f-\xff\\\\]/', $home ) ) {
			return self::refuse( self::INVALID );
		}

		if ( 1 !== preg_match( '~\A([A-Za-z][A-Za-z0-9+.-]*)://([^/?\#]*)([^?\#]*)(\?[^\#]*)?(\#.*)?\z~D', $home, $parts ) ) {
			return self::refuse( self::INVALID );
		}

		if ( 'http' === strtolower( $parts[1] ) ) {
			return self::refuse( self::NOT_HTTPS );
		}

		if ( 'https' !== strtolower( $parts[1] ) || '' !== ( $parts[4] ?? '' ) || '' !== ( $parts[5] ?? '' ) ) {
			return self::refuse( self::INVALID );
		}

		$authority = $parts[2];

		if ( str_contains( $authority, '@' ) ) {
			return self::refuse( self::USERINFO );
		}

		$host  = strtolower( $authority );
		$colon = strrpos( $host, ':' );

		if ( false !== $colon ) {
			if ( '443' !== substr( $host, $colon + 1 ) ) {
				return self::refuse( self::PORT );
			}

			$host = substr( $host, 0, $colon );
		}

		if ( 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/', $host ) || strlen( $host ) > 253 || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::refuse( self::HOST );
		}

		$path = $parts[3];

		if ( '' === $path ) {
			$path = '/';
		}

		if ( 1 !== preg_match( '~\A/[A-Za-z0-9._\~%!$&\'()*+,;=:@/-]*\z~D', $path ) || self::has_dot_segment( $path ) || str_contains( $path, '//' ) ) {
			return self::refuse( self::INVALID );
		}

		return array(
			'origin'  => new self( $host, rtrim( $path, '/' ) . '/' ),
			'problem' => '',
		);
	}

	/**
	 * The origin of a home address, null when it cannot be used.
	 *
	 * @param string $home The configured home address.
	 */
	public static function from_home( string $home ): ?self {
		return self::inspect( $home )['origin'];
	}

	/**
	 * The address the site is served from, without a trailing part: "https://example.com/" or "https://example.com/blog/".
	 */
	public function base(): string {
		return 'https://' . $this->host . $this->path;
	}

	/**
	 * The path of the key file.
	 *
	 * @param string $key The key.
	 */
	public function key_path( #[\SensitiveParameter] string $key ): string {
		return $this->path . Key::file_name( $key );
	}

	/**
	 * The full address of the key file, the "keyLocation" of a notification.
	 *
	 * @param string $key The key.
	 */
	public function key_location( #[\SensitiveParameter] string $key ): string {
		return 'https://' . $this->host . $this->key_path( $key );
	}

	/**
	 * Why a URL may not be sent for this site, an empty text when it may. Nothing is repaired or normalised.
	 *
	 * @param string $url The URL.
	 * @return string One of '', too_long, characters, scheme, userinfo, port, fragment, host, path, outside_scope, unsafe_path.
	 */
	public function admits( string $url ): string {
		if ( strlen( $url ) > Limits::MAX_URL_LENGTH ) {
			return 'too_long';
		}

		if ( 1 === preg_match( '/[\x00-\x20\x7f-\xff\\\\]/', $url ) ) {
			return 'characters';
		}

		if ( ! str_starts_with( $url, 'https://' ) ) {
			return 'scheme';
		}

		if ( str_contains( $url, '#' ) ) {
			return 'fragment';
		}

		if ( 1 !== preg_match( '~\Ahttps://([^/?]*)([^?]*)(\?.*)?\z~D', $url, $parts ) ) {
			return 'host';
		}

		if ( str_contains( $parts[1], '@' ) ) {
			return 'userinfo';
		}

		if ( str_contains( $parts[1], ':' ) ) {
			return 'port';
		}

		if ( $parts[1] !== $this->host ) {
			return 'host';
		}

		$path = '' === $parts[2] ? '/' : $parts[2];

		if ( self::has_dot_segment( $path ) ) {
			return 'unsafe_path';
		}

		if ( rtrim( $this->path, '/' ) !== $path && ! str_starts_with( $path, $this->path ) ) {
			return 'outside_scope';
		}

		return '';
	}

	/**
	 * Whether a path has a segment that is a dot or two dots, written plainly or percent-encoded.
	 *
	 * @param string $path The path.
	 */
	private static function has_dot_segment( string $path ): bool {
		foreach ( explode( '/', $path ) as $segment ) {
			if ( in_array( strtolower( $segment ), array( '.', '..', '%2e', '%2e.', '.%2e', '%2e%2e' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The answer of a home address that cannot be used.
	 *
	 * @param string $problem One of the problem words.
	 * @return array{origin: null, problem: string}
	 */
	private static function refuse( string $problem ): array {
		return array(
			'origin'  => null,
			'problem' => $problem,
		);
	}
}
