<?php
/**
 * Which IP addresses the link checker may connect to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * The one place that decides whether an address is public. An address is public only when it is a global unicast address: everything that is private,
 * loopback, link-local, shared (carrier-grade NAT), multicast, reserved, unspecified, meant for documentation or only a wrapper of an IPv4 address (the
 * IPv4-mapped, IPv4-compatible, 6to4, NAT64 and Teredo forms, which can carry a private address inside a public-looking one) is refused. The IPv4 table
 * follows the IANA special-purpose address registry; for IPv6 only 2000::/3 (global unicast) is allowed, minus the documentation, protocol-assignment
 * and 6to4 blocks, so a new reserved block is refused until it is added on purpose.
 *
 * Pure: no network, no DNS, no WordPress call. PHP's FILTER_FLAG_NO_PRIV_RANGE and FILTER_FLAG_NO_RES_RANGE are not used: their lists differ between PHP
 * versions and leave gaps (shared address space, 198.18.0.0/15, the IPv6 wrappers).
 */
final class IpRules {

	/**
	 * The blocked IPv4 ranges: the address, the prefix length and the word that names the kind.
	 */
	private const V4_BLOCKED = array(
		array( '0.0.0.0', 8, 'reserved' ),
		array( '10.0.0.0', 8, 'private' ),
		array( '100.64.0.0', 10, 'private' ),
		array( '127.0.0.0', 8, 'loopback' ),
		array( '169.254.0.0', 16, 'link_local' ),
		array( '172.16.0.0', 12, 'private' ),
		array( '192.0.0.0', 24, 'reserved' ),
		array( '192.0.2.0', 24, 'documentation' ),
		array( '192.88.99.0', 24, 'reserved' ),
		array( '192.168.0.0', 16, 'private' ),
		array( '198.18.0.0', 15, 'reserved' ),
		array( '198.51.100.0', 24, 'documentation' ),
		array( '203.0.113.0', 24, 'documentation' ),
		array( '224.0.0.0', 4, 'multicast' ),
		array( '240.0.0.0', 4, 'reserved' ),
	);

	/**
	 * The blocked IPv6 ranges inside or next to global unicast, same shape. Everything outside 2000::/3 is decided before this table is asked.
	 */
	private const V6_BLOCKED = array(
		array( '2001::', 23, 'reserved' ),
		array( '2001:db8::', 32, 'documentation' ),
		array( '2002::', 16, 'embedded' ),
		array( '3fff::', 20, 'documentation' ),
	);

	/**
	 * The words that name a kind of refused address, besides the empty text of a public one.
	 */
	public const KINDS = array( 'invalid', 'unspecified', 'loopback', 'private', 'link_local', 'multicast', 'documentation', 'reserved', 'embedded' );

	/**
	 * Why an address may not be connected to, an empty text when it is public.
	 *
	 * @param string $ip An IPv4 or IPv6 address in its plain text form (no brackets, no zone identifier).
	 * @return string An empty text, or one of KINDS.
	 */
	public static function classify( string $ip ): string {
		$packed = self::pack( $ip );

		if ( null === $packed ) {
			return 'invalid';
		}

		return 4 === strlen( $packed ) ? self::classify_v4( $packed ) : self::classify_v6( $packed );
	}

	/**
	 * Whether an address is public (a global unicast address that is not on any blocked list).
	 *
	 * @param string $ip The address.
	 */
	public static function is_public( string $ip ): bool {
		return '' === self::classify( $ip );
	}

	/**
	 * Whether a text is an IP address in its strict plain form (IPv4 in four decimal parts without leading zeros, or IPv6).
	 *
	 * @param string $ip The text.
	 */
	public static function is_literal( string $ip ): bool {
		return null !== self::pack( $ip );
	}

	/**
	 * Whether a text is an IPv4 address in its strict plain form.
	 *
	 * @param string $ip The text.
	 */
	public static function is_v4( string $ip ): bool {
		$packed = self::pack( $ip );

		return null !== $packed && 4 === strlen( $packed );
	}

	/**
	 * The canonical text form of an address (compressed IPv6, lower case), null when it is not an address. Two spellings of one address give one text.
	 *
	 * @param string $ip The address.
	 */
	public static function normalize( string $ip ): ?string {
		$packed = self::pack( $ip );

		if ( null === $packed ) {
			return null;
		}

		$text = inet_ntop( $packed );

		return false === $text ? null : strtolower( $text );
	}

	/**
	 * The address as its 4 or 16 bytes, null when the text is not an IP address in the strict plain form.
	 *
	 * @param string $ip The text.
	 */
	private static function pack( string $ip ): ?string {
		if ( '' === $ip || strlen( $ip ) > 45 || 1 === preg_match( '/[^0-9a-fA-F:.]/', $ip ) || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return null;
		}

		$packed = inet_pton( $ip );

		return false === $packed ? null : $packed;
	}

	/**
	 * The kind of an IPv4 address, an empty text for a public one.
	 *
	 * @param string $packed The four bytes.
	 */
	private static function classify_v4( string $packed ): string {
		foreach ( self::V4_BLOCKED as $range ) {
			if ( self::in_range( $packed, (string) inet_pton( $range[0] ), $range[1] ) ) {
				return $range[2];
			}
		}

		return '';
	}

	/**
	 * The kind of an IPv6 address, an empty text for a public one.
	 *
	 * @param string $packed The sixteen bytes.
	 */
	private static function classify_v6( string $packed ): string {
		$zero_96 = str_repeat( "\0", 12 );

		if ( str_repeat( "\0", 16 ) === $packed ) {
			return 'unspecified';
		}

		if ( str_repeat( "\0", 15 ) . "\1" === $packed ) {
			return 'loopback';
		}

		// The IPv4-mapped (::ffff:a.b.c.d), IPv4-compatible (::a.b.c.d) and NAT64 (64:ff9b::a.b.c.d) forms are wrappers of an IPv4 address: refused as they are,
		// whatever they hold, and named by the kind of the address inside when that one is private.
		if ( str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) || str_starts_with( $packed, $zero_96 ) || str_starts_with( $packed, "\0\x64\xff\x9b" . str_repeat( "\0", 8 ) ) ) {
			$inside = self::classify_v4( substr( $packed, 12, 4 ) );

			return '' === $inside ? 'embedded' : $inside;
		}

		$first = ord( $packed[0] );

		if ( 0x20 !== ( $first & 0xE0 ) ) {
			return self::classify_outside_global( $packed );
		}

		foreach ( self::V6_BLOCKED as $range ) {
			if ( self::in_range( $packed, (string) inet_pton( $range[0] ), $range[1] ) ) {
				return $range[2];
			}
		}

		return '';
	}

	/**
	 * The kind of an IPv6 address outside 2000::/3: unique local and site-local are private, fe80::/10 is link-local, ff00::/8 is multicast, the rest is
	 * reserved.
	 *
	 * @param string $packed The sixteen bytes.
	 */
	private static function classify_outside_global( string $packed ): string {
		$first  = ord( $packed[0] );
		$second = ord( $packed[1] );

		if ( 0xFC === ( $first & 0xFE ) ) {
			return 'private';
		}

		if ( 0xFE === $first && 0x80 === ( $second & 0xC0 ) ) {
			return 'link_local';
		}

		if ( 0xFE === $first && 0xC0 === ( $second & 0xC0 ) ) {
			return 'private';
		}

		return 0xFF === $first ? 'multicast' : 'reserved';
	}

	/**
	 * Whether an address lies in a range.
	 *
	 * @param string $packed  The address as bytes.
	 * @param string $network The network address as bytes (the same length).
	 * @param int    $bits    The prefix length.
	 */
	private static function in_range( string $packed, string $network, int $bits ): bool {
		$bytes = intdiv( $bits, 8 );

		if ( $bytes > 0 && substr( $packed, 0, $bytes ) !== substr( $network, 0, $bytes ) ) {
			return false;
		}

		$rest = $bits % 8;

		if ( 0 === $rest ) {
			return true;
		}

		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;

		return ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask );
	}
}
