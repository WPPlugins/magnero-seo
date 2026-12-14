<?php
/**
 * One exact redirect rule: validated input, canonical source, source hash and the exact-match decision.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use InvalidArgumentException;

/**
 * One exact redirect rule (RDR-01) as a pure value. It validates the five things a rule is made of, canonicalizes the source,
 * hashes it for the table, and answers whether a request path is this rule's source. It uses no WordPress function, no
 * database, no HTTP function and no global state; nothing here redirects, counts, schedules or stores anything.
 *
 * Source: an origin-form path of the site root, exactly as it arrives in a request path. It starts with exactly one slash and
 * has no query and no fragment (those are a later feature). Only ASCII URI path bytes are accepted (letters, digits and
 * "-._~!$&'()*+,;=:@/%"), so a space, a control byte, a backslash and any non-ASCII byte are refused: non-ASCII text has to
 * arrive percent-encoded. Every percent escape must be a "%" and two hex digits. The canonical form writes the hex digits in
 * upper case and decodes an escape only when it stands for an ASCII unreserved byte (letters, digits, "-._~"); reserved bytes
 * stay encoded and the decoding happens once, so "%252e" stays "%252e". Path case, a trailing slash and empty segments are
 * preserved. A segment that is exactly "." or ".." (after that decoding) is refused. Source and target are at most 2048 bytes,
 * the width of their table columns, and an over-long input is refused before anything is decoded or hashed.
 *
 * Target: needed for 301, 302, 307 and 308, and then either a root-relative reference with a single leading slash or an
 * absolute http(s) URL without credentials, with either an ASCII host name (letters, digits, hyphens and dots; an
 * internationalized name has to be written as punycode) or an IPv6 literal in brackets, and an optional port. The literal is
 * checked against the IPv6address grammar of RFC 3986: eight 16-bit groups of one to four hex digits, one "::" standing for one
 * or more groups of zeros, and a dotted IPv4 address (no leading zeros) as the last two groups. A zone identifier, IPvFuture
 * ("[v1.x]"), an IPv4 address in brackets and any other content of the brackets are refused: only the IPv6 syntax can be
 * validated here without a resolver or a platform dependent function. A query and a fragment may
 * follow and are kept byte for byte, because they are part of the destination. A protocol-relative reference, another or a
 * malformed scheme, a control byte, a space, a backslash, a quote, an angle bracket, a backtick, a non-ASCII byte and a bad
 * percent escape are refused. A 410 rule has an empty target. This only checks the shape of a target: it does not decide
 * whether a host may be redirected to. The WordPress adapter that executes a rule has to use wp_safe_redirect() and to reason
 * about the allowed external hosts itself.
 *
 * Status is an integer and exactly one of 301, 302, 307, 308 and 410; enabled is a real bool. Invalid input throws an
 * InvalidArgumentException with a fixed message; the rejected value is never in the message.
 *
 * Every check that has to refuse a byte or an escape reads bytes (strspn() and canonical_escapes()), not a regular expression:
 * a PCRE error, which preg_match() reports as false and not as a match, can never let a control byte, a bad percent escape or an
 * unsafe target through, and no host PCRE setting changes an answer. The few expressions left (the absolute URL shape and the
 * IPv4 and IPv6 parts) only ever accept on a real match, so a PCRE error refuses the target.
 *
 * Matching compares the canonical form of the request path with the canonical source, byte for byte, and only for an enabled
 * rule. A request path that is not valid never matches. The caller hands in the path without its query string.
 */
final class Rule {

	/**
	 * The match type this class stands for (the "match_type" column of the rule table).
	 */
	public const MATCH_TYPE = 'exact';

	public const MOVED_PERMANENTLY  = 301;
	public const FOUND              = 302;
	public const TEMPORARY_REDIRECT = 307;
	public const PERMANENT_REDIRECT = 308;
	public const GONE               = 410;

	/**
	 * The statuses a rule may have.
	 */
	public const STATUSES = array( self::MOVED_PERMANENTLY, self::FOUND, self::TEMPORARY_REDIRECT, self::PERMANENT_REDIRECT, self::GONE );

	/**
	 * The most bytes a source or a target has: the width of the URL columns of the rule table.
	 */
	public const MAX_LENGTH = 2048;

	/**
	 * Every byte a source may be made of: the unreserved and the sub-delimiter bytes, ":", "@", the slash and the percent sign.
	 */
	private const PATH_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&\'()*+,;=:@/%';

	/**
	 * The ASCII bytes a percent escape is written out as: letters, digits and "-._~".
	 */
	private const UNRESERVED = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';

	/**
	 * The hex digits of a percent escape.
	 */
	private const HEX_DIGITS = '0123456789ABCDEFabcdef';

	/**
	 * Every byte a target may be made of: printable ASCII (0x21 to 0x7E) except the double quote, the angle brackets, the
	 * backslash and the backtick, which break a header, a quoted attribute or the address itself.
	 */
	private const TARGET_BYTES = '!#$%&\'()*+,-./0123456789:;=?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[]^_abcdefghijklmnopqrstuvwxyz{|}~';

	/**
	 * An absolute http(s) target: scheme, a host of dot separated labels (1 to 63 letters, digits and inner hyphens) or, in
	 * brackets, the characters an IPv6 address is written with (which is_ipv6() then judges), an optional port and an optional
	 * path, query and fragment. There is no room for credentials.
	 */
	private const ABSOLUTE_TARGET = '#\A(?:https?)://(?:(?<host>[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*)|\[(?<ip6>[0-9a-f:.]{2,45})\])(?::(?<port>[0-9]{1,5}))?(?:[/?\#].*)?\z#i';

	/**
	 * Builds a rule from validated parts; use create().
	 *
	 * @param string $source      Canonical source.
	 * @param string $source_hash Lowercase SHA-256 hex of the canonical source.
	 * @param string $target      Target as given, empty for a 410 rule.
	 * @param int    $status      One of STATUSES.
	 * @param bool   $enabled     Whether the rule is in force.
	 */
	private function __construct(
		public readonly string $source,
		public readonly string $source_hash,
		public readonly string $target,
		public readonly int $status,
		public readonly bool $enabled
	) {
	}

	/**
	 * Validates the input and builds the rule.
	 *
	 * @param mixed $source  Source path (any type; only a valid string is accepted).
	 * @param mixed $target  Target (any type; only a string is accepted, empty for 410 and a valid one for the others).
	 * @param mixed $status  Status code (only an int of STATUSES is accepted).
	 * @param mixed $enabled Whether the rule is in force (only a bool is accepted).
	 * @throws InvalidArgumentException When any part is invalid; the message is fixed and never carries the rejected value.
	 */
	public static function create( mixed $source, mixed $target, mixed $status, mixed $enabled = true ): self {
		if ( ! is_int( $status ) || ! in_array( $status, self::STATUSES, true ) ) {
			throw new InvalidArgumentException( 'A redirect status is 301, 302, 307, 308 or 410, given as an integer.' );
		}

		if ( ! is_bool( $enabled ) ) {
			throw new InvalidArgumentException( 'The enabled flag of a redirect is true or false.' );
		}

		$normalized = self::normalize_source( $source );

		if ( null === $normalized ) {
			throw new InvalidArgumentException( 'A redirect source is a path of the site root: one leading slash, ASCII path bytes only, no query, no fragment, no dot segment, at most 2048 bytes.' );
		}

		if ( ! is_string( $target ) ) {
			throw new InvalidArgumentException( 'A redirect target is a string.' );
		}

		if ( ( self::GONE === $status && '' !== $target ) || ( self::GONE !== $status && '' === $target ) ) {
			throw new InvalidArgumentException( 'A 410 redirect has an empty target and every other status needs one.' );
		}

		if ( '' !== $target && ! self::target_is_valid( $target ) ) {
			throw new InvalidArgumentException( 'A redirect target is a root-relative path with one leading slash or an absolute http(s) URL without credentials, at most 2048 bytes.' );
		}

		return new self( $normalized, self::hash_for( $normalized ), $target, $status, $enabled );
	}

	/**
	 * The canonical form of a path, or null when it is not a valid source path.
	 *
	 * @param mixed $path A source or a request path, any type.
	 */
	public static function normalize_source( mixed $path ): ?string {
		if ( ! is_string( $path ) ) {
			return null;
		}

		$length = strlen( $path );

		// Over-long input is refused before any byte of it is read, decoded or hashed.
		if ( $length < 1 || $length > self::MAX_LENGTH || '/' !== $path[0] || ( $length > 1 && '/' === $path[1] ) ) {
			return null;
		}

		// Only ASCII URI path bytes: this refuses the query and the fragment marks, spaces, control bytes, backslashes and non-ASCII bytes.
		if ( strspn( $path, self::PATH_BYTES ) !== $length ) {
			return null;
		}

		// Every percent sign starts an escape of two hex digits.
		$canonical = self::canonical_escapes( $path );

		if ( null === $canonical ) {
			return null;
		}

		foreach ( explode( '/', substr( $canonical, 1 ) ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return null;
			}
		}

		return $canonical;
	}

	/**
	 * The text with its percent escapes in canonical form, or null when a percent sign does not start an escape of two hex
	 * digits: the hex digits go to upper case and an escape of an ASCII unreserved byte (letters, digits, "-._~") is decoded,
	 * once; every other escape stays. It reads bytes and uses no regular expression, so no host PCRE setting or PCRE error can
	 * make a malformed escape pass.
	 *
	 * @param string $text A source path, a source fragment, a query or a target.
	 */
	public static function canonical_escapes( string $text ): ?string {
		$length    = strlen( $text );
		$offset    = 0;
		$canonical = '';

		while ( $offset < $length ) {
			$mark = strpos( $text, '%', $offset );

			if ( false === $mark ) {
				return $canonical . substr( $text, $offset );
			}

			$digits = substr( $text, $mark + 1, 2 );

			if ( 2 !== strlen( $digits ) || 2 !== strspn( $digits, self::HEX_DIGITS ) ) {
				return null;
			}

			$byte       = chr( (int) hexdec( $digits ) );
			$canonical .= substr( $text, $offset, $mark - $offset ) . ( 1 === strspn( $byte, self::UNRESERVED ) ? $byte : '%' . strtoupper( $digits ) );
			$offset     = $mark + 3;
		}

		return $canonical;
	}

	/**
	 * The hash of a canonical source as the rule table stores it: lowercase SHA-256 hex, 64 characters.
	 *
	 * @param string $canonical_source A source returned by normalize_source().
	 */
	public static function hash_for( string $canonical_source ): string {
		return hash( 'sha256', $canonical_source );
	}

	/**
	 * Whether this rule is in force for a request path: it is enabled and the canonical request path is the canonical source.
	 * A request path that is not valid does not match. The query string is not part of the path handed in.
	 *
	 * @param mixed $request_path The path of the request, any type.
	 */
	public function matches( mixed $request_path ): bool {
		if ( ! $this->enabled ) {
			return false;
		}

		$canonical = self::normalize_source( $request_path );

		return null !== $canonical && $canonical === $this->source;
	}

	/**
	 * Whether a non-empty target has the shape of a destination (see the class comment); it does not authorize a host.
	 *
	 * @param string $target Target as given.
	 */
	private static function target_is_valid( string $target ): bool {
		$length = strlen( $target );

		if ( $length > self::MAX_LENGTH ) {
			return false;
		}

		// Printable ASCII only, and none of the bytes that break a header, a quoted attribute or the address itself. Both checks read
		// bytes: a PCRE error is never mistaken for "nothing found".
		if ( strspn( $target, self::TARGET_BYTES ) !== $length || null === self::canonical_escapes( $target ) ) {
			return false;
		}

		if ( '/' === $target[0] ) {
			return 1 === $length || '/' !== $target[1];
		}

		// Only a real match (1) passes: a PCRE error (false) refuses the target, it is never taken as a match.
		if ( preg_match( self::ABSOLUTE_TARGET, $target, $parts ) !== 1 ) {
			return false;
		}

		$host = $parts['host'] ?? '';
		$ipv6 = $parts['ip6'] ?? '';
		$port = $parts['port'] ?? '';

		if ( '' !== $ipv6 ) {
			if ( ! self::is_ipv6( $ipv6 ) ) {
				return false;
			}
		} elseif ( strlen( $host ) > 253 ) {
			return false;
		}

		return '' === $port || ( (int) $port >= 1 && (int) $port <= 65535 );
	}

	/**
	 * Whether the text is an IPv6address of RFC 3986 (the text between the brackets): at most one "::", which stands for one or
	 * more groups of zeros, groups of one to four hex digits, and a dotted IPv4 address as the very last part, which counts as
	 * two groups. Without "::" there are exactly eight groups, with it at most seven. A zone identifier is not part of it.
	 *
	 * @param string $address The text between the brackets.
	 */
	private static function is_ipv6( string $address ): bool {
		$sides = explode( '::', $address );

		if ( count( $sides ) > 2 ) {
			return false;
		}

		$last   = count( $sides ) - 1;
		$groups = 0;

		// Every group has to be a real match of a positive pattern: a PCRE error (false) is not 1 and refuses the address.
		foreach ( $sides as $side_index => $side ) {
			// An empty side is a "::" at the start or at the end of the address.
			if ( '' === $side ) {
				continue;
			}

			$parts = explode( ':', $side );
			$final = count( $parts ) - 1;

			foreach ( $parts as $part_index => $part ) {
				if ( $side_index === $last && $part_index === $final && str_contains( $part, '.' ) ) {
					if ( ! self::is_ipv4( $part ) ) {
						return false;
					}

					$groups += 2;
				} elseif ( preg_match( '/\A[0-9A-Fa-f]{1,4}\z/', $part ) === 1 ) {
					++$groups;
				} else {
					return false;
				}
			}
		}

		return 1 === $last ? $groups <= 7 : 8 === $groups;
	}

	/**
	 * Whether the text is a dotted IPv4 address: four decimal numbers of 0 to 255 without leading zeros.
	 *
	 * @param string $address The dotted text.
	 */
	private static function is_ipv4( string $address ): bool {
		// Only a real match (1) is an address: a PCRE error (false) refuses it.
		return 1 === preg_match( '/\A(?:(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])\.){3}(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])\z/', $address );
	}
}
