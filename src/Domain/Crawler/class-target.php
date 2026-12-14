<?php
/**
 * One address that the link checker may ask a server about, parsed strictly.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * An http or https address in one strict shape, or the reason it is refused. Nothing here touches the network or asks DNS: it only says whether the text
 * is an address the checker is willing to send a request to at all, and in which exact form.
 *
 * What is refused, with a fixed word of Reason each: another scheme (unsupported_scheme); a user name or password (invalid_url); a space, a control
 * character, a backslash or any other byte that is not valid in the part where it stands (invalid_url); a port that is not the default of the scheme, 80
 * for http and 443 for https (unsupported_port); a host that is not written in plain ASCII (unsupported_idn: an internationalised name is refused until it is
 * written in its xn-- form, because the checker does not rewrite a host it cannot normalise reliably); a host that is not a plain name made of letters,
 * digits and hyphens, or a number that a resolver could read in more than one way (0x7f.1, 2130706433, 127.1, 0177.0.0.1: invalid_url); an address longer
 * than Limits::URL_BYTES (invalid_url).
 *
 * What is kept exactly as written: the path and the query, byte for byte, apart from the bytes that must be percent-encoded to be sent at all (a valid
 * UTF-8 character is written as its %XX bytes with upper-case hex; an existing percent escape is never touched). Dot segments of the path are resolved the
 * way a browser does (RFC 3986, section 5.2.4); repeated slashes are kept. A query is never reordered, stripped, decoded or "cleaned": a signed query stays
 * valid. The fragment is not part of the address that is sent: it is kept apart, for display only.
 */
final class Target {

	/**
	 * The query words that may carry a user secret or a one-time value: an address that has one is never queued, stored or sent. Whole names, compared
	 * without case.
	 */
	private const SECRET_NAMES = array( 'sig', 'sid', 'key', 'pwd', 'pass', 'auth', 'otp', 'jwt', 'sign', 'hash', 'ticket', 'preview', 'preview_id', 'preview_nonce', 'customize_changeset_uuid', 'secret', 'token' );

	/**
	 * Pieces of a query name that mark a secret wherever they stand in the name.
	 */
	private const SECRET_PARTS = array( 'token', 'secret', 'passw', 'apikey', 'api_key', 'api-key', 'credential', 'nonce', 'session', 'signature', 'authorization', 'bearer', 'x-amz-', 'x-goog-', 'access_key', 'private_key' );

	/**
	 * The last labels of a name that exist only inside one network or are reserved for tests: such an address is never asked about.
	 */
	private const LOCAL_SUFFIXES = array( 'local', 'localhost', 'localdomain', 'internal', 'intranet', 'lan', 'home', 'corp', 'private', 'test', 'invalid', 'example', 'arpa' );

	/**
	 * Creates the address; parse() and resolve() are the way in.
	 *
	 * @param string      $scheme   http or https.
	 * @param string      $host     The host: a lower-case ASCII name, an IPv4 address or an IPv6 address without brackets.
	 * @param string      $path     The path, from its first slash.
	 * @param string|null $query    The query without the question mark, null when there is none (an empty text is a question mark with nothing after it).
	 * @param string      $fragment The fragment without the hash, at most Limits::FRAGMENT_CHARS characters; it is never sent.
	 */
	private function __construct(
		public readonly string $scheme,
		public readonly string $host,
		public readonly string $path,
		public readonly ?string $query,
		public readonly string $fragment,
	) {
	}

	/**
	 * The scheme a reference starts with, lower case, null when it has none (a relative reference).
	 *
	 * @param string $reference The reference as written in a link.
	 */
	public static function scheme_of( string $reference ): ?string {
		return 1 === preg_match( '/\A([A-Za-z][A-Za-z0-9+.\-]*):/', $reference, $found ) ? strtolower( $found[1] ) : null;
	}

	/**
	 * Parses an absolute http or https address.
	 *
	 * @param string $url The address.
	 * @return self|string The address, or the fixed word of Reason that says why it is refused.
	 */
	public static function parse( string $url ): self|string {
		if ( '' === $url || strlen( $url ) > Limits::URL_BYTES || 1 === preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return Reason::REASON_INVALID_URL;
		}

		$fragment = '';
		$hash     = strpos( $url, '#' );

		if ( false !== $hash ) {
			$fragment = substr( $url, $hash + 1 );
			$url      = substr( $url, 0, $hash );
		}

		if ( 1 !== preg_match( '#\A([A-Za-z][A-Za-z0-9+.\-]*)://([^/?]*)(.*)\z#s', $url, $parts ) ) {
			return null === self::scheme_of( $url ) ? Reason::REASON_INVALID_URL : Reason::REASON_UNSUPPORTED_SCHEME;
		}

		$scheme = strtolower( $parts[1] );

		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return Reason::REASON_UNSUPPORTED_SCHEME;
		}

		$host = self::host_of( $scheme, $parts[2] );

		if ( ! is_array( $host ) ) {
			return $host;
		}

		$rest  = $parts[3];
		$query = null;
		$mark  = strpos( $rest, '?' );

		if ( false !== $mark ) {
			$query = substr( $rest, $mark + 1 );
			$rest  = substr( $rest, 0, $mark );
		}

		$path = '' === $rest ? '/' : $rest;

		if ( '/' !== $path[0] ) {
			return Reason::REASON_INVALID_URL;
		}

		$path = self::encode( self::remove_dot_segments( $path ), false );

		if ( null === $path ) {
			return Reason::REASON_INVALID_URL;
		}

		if ( null !== $query ) {
			$query = self::encode( $query, true );

			if ( null === $query ) {
				return Reason::REASON_INVALID_URL;
			}
		}

		$fragment = self::fragment_text( $fragment );
		$target   = new self( $scheme, $host['host'], $path, $query, $fragment );

		return strlen( $target->url() ) > Limits::URL_BYTES ? Reason::REASON_INVALID_URL : $target;
	}

	/**
	 * Resolves a reference as written in a link against the address of the page it stands on (RFC 3986, section 5.2): an absolute address stands on its
	 * own, "//host/x" takes the scheme of the page, "/x" the origin, "?x" the path, anything else the directory of the page. A reference that is empty or
	 * only a fragment points at no other address and is refused as invalid_url: the caller leaves those out before it asks.
	 *
	 * @param string $reference The reference as written, already trimmed.
	 * @param self   $base      The address of the page the reference stands on.
	 * @return self|string The address, or the fixed word of Reason that says why it is refused.
	 */
	public static function resolve( string $reference, self $base ): self|string {
		if ( '' === $reference || '#' === $reference[0] ) {
			return Reason::REASON_INVALID_URL;
		}

		if ( null !== self::scheme_of( $reference ) ) {
			return self::parse( $reference );
		}

		if ( str_starts_with( $reference, '//' ) ) {
			return self::parse( $base->scheme . ':' . $reference );
		}

		$origin = $base->origin();

		if ( '/' === $reference[0] ) {
			return self::parse( $origin . $reference );
		}

		if ( '?' === $reference[0] ) {
			return self::parse( $origin . $base->path . $reference );
		}

		$directory = substr( $base->path, 0, (int) strrpos( $base->path, '/' ) + 1 );

		return self::parse( $origin . $directory . $reference );
	}

	/**
	 * The address that is sent: scheme, host and, for an IPv6 address, its brackets, the path and the query; never the fragment. The default port is left
	 * out (it is the only one the checker uses).
	 */
	public function url(): string {
		return $this->origin() . $this->path . ( null === $this->query ? '' : '?' . $this->query );
	}

	/**
	 * The origin: scheme and host (an IPv6 address in brackets). The robots file and the rate of a host belong to it.
	 */
	public function origin(): string {
		return $this->scheme . '://' . ( str_contains( $this->host, ':' ) ? '[' . $this->host . ']' : $this->host );
	}

	/**
	 * The port of the connection: 80 for http, 443 for https.
	 */
	public function port(): int {
		return 'https' === $this->scheme ? 443 : 80;
	}

	/**
	 * The path and the query as one text, the part that robots rules are matched against and the request target of the request line.
	 */
	public function request_target(): string {
		return $this->path . ( null === $this->query ? '' : '?' . $this->query );
	}

	/**
	 * The address with its fragment, for display only: it is never sent.
	 */
	public function display(): string {
		return $this->url() . ( '' === $this->fragment ? '' : '#' . $this->fragment );
	}

	/**
	 * The address as a result shows it: the address itself, or, when its query has a word that may carry a secret, the address with "?[redacted]" in
	 * place of the query. Only a hop of a chain that was refused can have such a query (a candidate with one is never queued).
	 */
	public function redacted(): string {
		return $this->has_sensitive_query() ? $this->origin() . $this->path . '?[redacted]' : $this->url();
	}

	/**
	 * The stable short name of the address that is sent (16 hexadecimal characters of a SHA-256): the same address always has the same key and the
	 * fragment never counts.
	 */
	public function key(): string {
		return substr( hash( 'sha256', $this->url() ), 0, 16 );
	}

	/**
	 * Whether the host is an IP address and not a name.
	 */
	public function is_ip_literal(): bool {
		return IpRules::is_literal( $this->host );
	}

	/**
	 * Whether the host is a name that exists only inside one network or is reserved (a name without a dot, .local, .internal, .test and the like): such
	 * an address is never asked about. An IP address is not judged here: IpRules decides about it.
	 */
	public function is_local_only(): bool {
		if ( $this->is_ip_literal() ) {
			return false;
		}

		$labels = explode( '.', $this->host );

		return count( $labels ) < 2 || in_array( end( $labels ), self::LOCAL_SUFFIXES, true );
	}

	/**
	 * Whether the query has a word that may carry a secret or a one-time value (a token, a key, a signature, a nonce, a session, a preview).
	 */
	public function has_sensitive_query(): bool {
		if ( null === $this->query || '' === $this->query ) {
			return false;
		}

		foreach ( explode( '&', $this->query ) as $pair ) {
			$name = strtolower( rawurldecode( explode( '=', $pair, 2 )[0] ) );

			if ( '' === $name ) {
				continue;
			}

			if ( in_array( $name, self::SECRET_NAMES, true ) ) {
				return true;
			}

			foreach ( self::SECRET_PARTS as $part ) {
				if ( str_contains( $name, $part ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The host and the port of an authority, or the reason it is refused.
	 *
	 * @param string $scheme    http or https.
	 * @param string $authority The text between "//" and the first slash or question mark.
	 * @return array{host: string}|string
	 */
	private static function host_of( string $scheme, string $authority ): array|string {
		if ( '' === $authority || str_contains( $authority, '@' ) ) {
			return Reason::REASON_INVALID_URL;
		}

		if ( 1 === preg_match( '/[\x80-\xff]/', $authority ) ) {
			return Reason::REASON_UNSUPPORTED_IDN;
		}

		$port = '';

		if ( '[' === $authority[0] ) {
			if ( 1 !== preg_match( '/\A\[([0-9A-Fa-f:.]{2,45})\](?::([0-9]*))?\z/', $authority, $found ) ) {
				return Reason::REASON_INVALID_URL;
			}

			$host = strtolower( $found[1] );
			$port = $found[2] ?? '';

			if ( str_contains( $host, '.' ) && ! str_contains( $host, ':' ) ) {
				return Reason::REASON_INVALID_URL;
			}

			if ( ! IpRules::is_literal( $host ) || IpRules::is_v4( $host ) ) {
				return Reason::REASON_INVALID_URL;
			}

			$host = IpRules::normalize( $host ) ?? $host;
		} else {
			if ( 1 !== preg_match( '/\A([^:]+)(?::([0-9]*))?\z/', $authority, $found ) ) {
				return Reason::REASON_INVALID_URL;
			}

			$host = strtolower( $found[1] );
			$port = $found[2] ?? '';
			$host = self::plain_host( $host );

			if ( null === $host ) {
				return Reason::REASON_INVALID_URL;
			}
		}

		if ( '' !== $port && ( ! str_contains( $authority, ':' ) || 1 !== preg_match( '/\A(?:0|[1-9][0-9]{0,4})\z/', $port ) ) ) {
			return Reason::REASON_INVALID_URL;
		}

		if ( str_ends_with( $authority, ':' ) ) {
			return Reason::REASON_INVALID_URL;
		}

		if ( '' !== $port && ( 'https' === $scheme ? 443 : 80 ) !== (int) $port ) {
			return Reason::REASON_UNSUPPORTED_PORT;
		}

		return array( 'host' => $host );
	}

	/**
	 * A plain host: an IPv4 address in its strict form, or a name of letters, digits and hyphens whose last label is not a number (a number as the last
	 * label is how an address is written in a form a resolver reads differently), without its trailing dot. Null when it is neither.
	 *
	 * @param string $host The lower-case host.
	 */
	private static function plain_host( string $host ): ?string {
		if ( str_ends_with( $host, '.' ) ) {
			$host = substr( $host, 0, -1 );
		}

		if ( '' === $host || strlen( $host ) > Limits::HOST_BYTES ) {
			return null;
		}

		if ( IpRules::is_v4( $host ) ) {
			return $host;
		}

		if ( 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)*\z/', $host ) ) {
			return null;
		}

		$labels = explode( '.', $host );
		$last   = end( $labels );

		// A last label of digits only, or one that is a hexadecimal or octal number ("0x7f", "017"), is a number written as a host.
		if ( 1 === preg_match( '/\A(?:[0-9]+|0x[0-9a-f]*)\z/', $last ) ) {
			return null;
		}

		return $host;
	}

	/**
	 * The path or the query with the bytes that must be percent-encoded written as %XX. Null when it holds a byte that is not valid where it stands: a
	 * space, a control character, a backslash, a quote, an angle bracket or a "#" anywhere; a bracket, a caret, a bar, a backtick or a brace in a path (a
	 * query keeps them as written, as browsers send them); a "%" that does not start a two-digit escape; bytes that are not valid UTF-8.
	 *
	 * @param string $text  The path or the query.
	 * @param bool   $query Whether the text is a query.
	 */
	private static function encode( string $text, bool $query ): ?string {
		if ( 1 === preg_match( '/[\x00-\x20\x7f"<>#\\\\]/', $text ) ) {
			return null;
		}

		if ( ! $query && 1 === preg_match( '/[\[\]^|`{}]/', $text ) ) {
			return null;
		}

		if ( 1 === preg_match( '/%(?![0-9A-Fa-f]{2})/', $text ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/[\x80-\xff]/', $text ) ) {
			return $text;
		}

		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return null;
		}

		return (string) preg_replace_callback(
			'/[\x80-\xff]/',
			static fn ( array $found ): string => '%' . strtoupper( bin2hex( $found[0] ) ),
			$text
		);
	}

	/**
	 * The fragment as it is kept for display: at most Limits::FRAGMENT_CHARS characters, with no control character. An unusable fragment is left out;
	 * it is never sent, so nothing depends on it.
	 *
	 * @param string $fragment The fragment as written.
	 */
	private static function fragment_text( string $fragment ): string {
		if ( '' === $fragment || ! mb_check_encoding( $fragment, 'UTF-8' ) || 1 === preg_match( '/[\x00-\x20\x7f]/', $fragment ) ) {
			return '';
		}

		return mb_substr( $fragment, 0, Limits::FRAGMENT_CHARS, 'UTF-8' );
	}

	/**
	 * Removes "." and ".." segments the way RFC 3986, section 5.2.4, does; empty segments (repeated slashes) are kept.
	 *
	 * @param string $path A path that starts with a slash.
	 */
	private static function remove_dot_segments( string $path ): string {
		$input  = $path;
		$output = '';

		while ( '' !== $input ) {
			if ( str_starts_with( $input, '../' ) ) {
				$input = substr( $input, 3 );
			} elseif ( str_starts_with( $input, './' ) ) {
				$input = substr( $input, 2 );
			} elseif ( str_starts_with( $input, '/./' ) ) {
				$input = substr( $input, 2 );
			} elseif ( '/.' === $input ) {
				$input = '/';
			} elseif ( str_starts_with( $input, '/../' ) ) {
				$input  = substr( $input, 3 );
				$output = self::drop_last_segment( $output );
			} elseif ( '/..' === $input ) {
				$input  = '/';
				$output = self::drop_last_segment( $output );
			} elseif ( '.' === $input || '..' === $input ) {
				$input = '';
			} else {
				$start = '/' === $input[0] ? 1 : 0;
				$next  = strpos( $input, '/', $start );

				if ( false === $next ) {
					$output .= $input;
					$input   = '';
				} else {
					$output .= substr( $input, 0, $next );
					$input   = substr( $input, $next );
				}
			}
		}

		return $output;
	}

	/**
	 * The output buffer of remove_dot_segments() without its last segment and that segment's slash.
	 *
	 * @param string $output The output so far.
	 */
	private static function drop_last_segment( string $output ): string {
		$at = strrpos( $output, '/' );

		return false === $at ? '' : substr( $output, 0, $at );
	}
}
