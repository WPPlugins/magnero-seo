<?php
/**
 * An address split into its parts, and resolved against a base, by RFC 3986.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

/**
 * An address (absolute or relative) split into scheme, host, port, path, query and fragment, as RFC 3986 appendix B
 * does, without any WordPress call and without PHP's parse_url() (which treats some relative references as hosts and
 * fails on others). Nothing is fetched or validated beyond the shape: whether a host exists is not this class's business.
 *
 * Host names are lower-cased and lose one trailing dot; the scheme is lower-cased; the path, query and fragment stay as
 * written. A port above 65535 or a host that is not a name, an IPv4 address or a bracketed IPv6 address makes the whole
 * address unparsable (null).
 */
final class UrlParts {

	/**
	 * Creates the parts; parse() is the way in.
	 *
	 * @param string      $scheme      Lower-case scheme, empty when there is none.
	 * @param string      $host        Lower-case host, empty when there is none.
	 * @param int|null    $port        The explicit port, null when there is none.
	 * @param string      $path        The path as written, possibly empty.
	 * @param string|null $query       The query without the question mark, null when the address has none.
	 * @param string|null $fragment    The fragment without the hash, null when the address has none.
	 * @param bool        $authority   Whether the address had a "//" authority part.
	 * @param bool        $credentials Whether the authority carried user information.
	 */
	public function __construct(
		public readonly string $scheme,
		public readonly string $host,
		public readonly ?int $port,
		public readonly string $path,
		public readonly ?string $query,
		public readonly ?string $fragment,
		public readonly bool $authority,
		public readonly bool $credentials = false,
	) {
	}

	/**
	 * The parts of an address, or null when it cannot be split.
	 *
	 * @param string $url Address, absolute or relative.
	 */
	public static function parse( string $url ): ?self {
		if ( 1 !== preg_match( '~^(?:([A-Za-z][A-Za-z0-9+.\-]*):)?(?://([^/?#]*))?([^?#]*)(?:\?([^#]*))?(?:\#(.*))?$~s', $url, $match, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}

		$scheme      = strtolower( (string) $match[1] );
		$authority   = null !== $match[2];
		$host        = '';
		$port        = null;
		$credentials = false;

		if ( $authority ) {
			$text = (string) $match[2];
			$at   = strrpos( $text, '@' );

			if ( false !== $at ) {
				$credentials = true;
				$text        = substr( $text, $at + 1 );
			}

			if ( 1 !== preg_match( '/^(\[[0-9A-Fa-f:.]+\]|[^:\[\]]*)(?::([0-9]*))?$/', $text, $parts, PREG_UNMATCHED_AS_NULL ) ) {
				return null;
			}

			$host = mb_strtolower( rtrim( (string) $parts[1], '.' ), 'UTF-8' );

			if ( '' !== (string) ( $parts[2] ?? '' ) ) {
				$port = (int) $parts[2];

				if ( $port < 1 || $port > 65535 ) {
					return null;
				}
			}

			if ( '' !== $host && 1 !== preg_match( '/^(?:\[[0-9a-f:.]+\]|[\p{L}\p{N}](?:[\p{L}\p{N}\-_.]*[\p{L}\p{N}])?)$/u', $host ) ) {
				return null;
			}
		}

		return new self( $scheme, $host, $port, (string) $match[3], $match[4], $match[5], $authority, $credentials );
	}

	/**
	 * The port that applies: the explicit one, else the default of the scheme (80 for http, 443 for https), else null.
	 */
	public function effective_port(): ?int {
		if ( null !== $this->port ) {
			return $this->port;
		}

		return match ( $this->scheme ) {
			'http'  => 80,
			'https' => 443,
			default => null,
		};
	}

	/**
	 * The port that is written only when it is not the default of the scheme, so "https://a.com" and "https://a.com:443"
	 * give the same answer. Null when the address uses the default port.
	 */
	public function special_port(): ?int {
		if ( null === $this->port ) {
			return null;
		}

		$default = 'https' === $this->scheme ? 443 : ( 'http' === $this->scheme ? 80 : null );

		return $this->port === $default ? null : $this->port;
	}

	/**
	 * The address this reference points to when it is read on the page $base (RFC 3986, section 5.2). A reference that has
	 * a scheme stands on its own.
	 *
	 * @param self $base The absolute address of the page the reference is written on.
	 */
	public function resolve( self $base ): self {
		if ( '' !== $this->scheme ) {
			return new self( $this->scheme, $this->host, $this->port, self::remove_dots( $this->path ), $this->query, $this->fragment, $this->authority, $this->credentials );
		}

		if ( $this->authority ) {
			return new self( $base->scheme, $this->host, $this->port, self::remove_dots( $this->path ), $this->query, $this->fragment, true, $this->credentials );
		}

		if ( '' === $this->path ) {
			return new self( $base->scheme, $base->host, $base->port, $base->path, $this->query ?? $base->query, $this->fragment, $base->authority, $base->credentials );
		}

		if ( str_starts_with( $this->path, '/' ) ) {
			$path = self::remove_dots( $this->path );
		} else {
			$directory = '' === $base->path && $base->authority ? '/' : substr( $base->path, 0, (int) strrpos( '/' . $base->path, '/' ) );
			$path      = self::remove_dots( $directory . ( str_ends_with( $directory, '/' ) || '' === $directory ? '' : '/' ) . $this->path );
		}

		return new self( $base->scheme, $base->host, $base->port, $path, $this->query, $this->fragment, $base->authority, $base->credentials );
	}

	/**
	 * Removes "." and ".." segments (RFC 3986, section 5.2.4) and collapses repeated slashes.
	 *
	 * @param string $path A path.
	 */
	public static function remove_dots( string $path ): string {
		if ( '' === $path ) {
			return '';
		}

		$absolute = str_starts_with( $path, '/' );
		$output   = array();
		$segments = explode( '/', $path );
		$last     = count( $segments ) - 1;

		foreach ( $segments as $segment ) {
			if ( '.' === $segment || '' === $segment ) {
				continue;
			}

			if ( '..' === $segment ) {
				array_pop( $output );

				continue;
			}

			$output[] = $segment;
		}

		$directory = '..' === $segments[ $last ] || '.' === $segments[ $last ] || '' === $segments[ $last ];
		$joined    = implode( '/', $output );

		if ( '' !== $joined && $directory ) {
			$joined .= '/';
		}

		return ( $absolute ? '/' : '' ) . $joined;
	}
}
