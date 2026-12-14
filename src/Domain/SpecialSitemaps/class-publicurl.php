<?php
/**
 * The rule for an address that may be named in a public sitemap or feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Url;

/**
 * Judges the text of an address, and only the text: nothing is fetched, resolved or looked up. An address is public in form when it is accepted by
 * Url::sanitize() exactly as it is (absolute http or https, no credentials, no control or format characters, no whitespace, shorter than 2,048
 * characters, a host made of letters, digits, hyphens and dots) and, on top of that:
 *
 *  - the port, when there is one, is 1 to 65535 in digits;
 *  - the host is not a bare word: it has at least one dot (so "localhost" and intranet names are out) and does not end in one of the reserved
 *    names of private networks (.localhost, .local, .internal, .localdomain, .lan, .home.arpa, .invalid);
 *  - a numeric host is accepted only as a dotted IPv4 address in the plain decimal spelling that is a global one (no private, loopback, link local,
 *    reserved or shared address, and no integer, octal or hexadecimal spelling of an address); a host whose last label is only digits is numeric.
 *
 * Whether a host really resolves to a public machine, and whether the file behind the address may be crawled, is not and cannot be known from the
 * text: this is a refusal of the forms that are certainly not public, not a promise about the others.
 */
final class PublicUrl {

	public const SCHEME   = 'scheme';
	public const INVALID  = 'invalid';
	public const PORT     = 'port';
	public const HOST     = 'host';
	public const NUMERIC  = 'numeric_host';
	public const RESERVED = 'reserved_host';

	/**
	 * The reserved suffixes of private network names.
	 */
	private const RESERVED_SUFFIXES = array( '.localhost', '.local', '.internal', '.localdomain', '.lan', '.home.arpa', '.invalid' );

	/**
	 * Whether the address is public in form.
	 *
	 * @param mixed $url The candidate, any type.
	 */
	public static function is_public( mixed $url ): bool {
		return null === self::problem( $url );
	}

	/**
	 * The fixed word of what is wrong with an address, null when it is public in form.
	 *
	 * @param mixed $url The candidate, any type.
	 */
	public static function problem( mixed $url ): ?string {
		if ( ! is_string( $url ) || Url::sanitize( $url ) !== $url ) {
			return self::INVALID;
		}

		$matches = array();

		if ( 1 !== preg_match( '~\A(https?)://([^/?#]+)~i', $url, $matches ) ) {
			return self::SCHEME;
		}

		$authority = $matches[2];
		$host      = $authority;
		$colon     = strrpos( $authority, ':' );

		if ( false !== $colon ) {
			$port = substr( $authority, $colon + 1 );
			$host = substr( $authority, 0, $colon );

			if ( 1 !== preg_match( '/\A[0-9]{1,5}\z/', $port ) || (int) $port < 1 || (int) $port > 65535 ) {
				return self::PORT;
			}
		}

		$host = strtolower( $host );

		if ( '' === $host || ! str_contains( $host, '.' ) || str_starts_with( $host, '.' ) || str_ends_with( $host, '.' ) ) {
			return self::HOST;
		}

		foreach ( self::RESERVED_SUFFIXES as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return self::RESERVED;
			}
		}

		$labels = explode( '.', $host );
		$last   = $labels[ count( $labels ) - 1 ];

		if ( 1 === preg_match( '/\A(?:0x[0-9a-f]+|[0-9]+)\z/i', $last ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE ) ? null : self::NUMERIC;
		}

		return null;
	}

	/**
	 * Whether two addresses name the same page for the rule "a video file must not be the page itself": the scheme and the host in lower case, the
	 * default port written or not, no fragment and one trailing slash of the path ignored. The query is part of the address.
	 *
	 * @param string $first  An absolute address.
	 * @param string $second Another absolute address.
	 */
	public static function same_page( string $first, string $second ): bool {
		return self::normal( $first ) === self::normal( $second );
	}

	/**
	 * The comparable form of an address.
	 *
	 * @param string $url An absolute address.
	 */
	private static function normal( string $url ): string {
		$matches = array();

		if ( 1 !== preg_match( '~\A(https?)://([^/?#]*)([^?#]*)(\?[^#]*)?(#.*)?\z~i', $url, $matches ) ) {
			return $url;
		}

		$scheme    = strtolower( $matches[1] );
		$authority = strtolower( $matches[2] );
		$default   = 'https' === $scheme ? ':443' : ':80';

		if ( str_ends_with( $authority, $default ) ) {
			$authority = substr( $authority, 0, -strlen( $default ) );
		}

		$path = $matches[3];

		if ( '' === $path ) {
			$path = '/';
		} elseif ( strlen( $path ) > 1 && str_ends_with( $path, '/' ) ) {
			$path = substr( $path, 0, -1 );
		}

		return $scheme . '://' . $authority . $path . ( $matches[4] ?? '' );
	}
}
