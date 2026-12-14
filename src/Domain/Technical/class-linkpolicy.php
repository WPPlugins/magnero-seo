<?php
/**
 * The rules of the links group of the technical settings: what a list entry may be and what one link of a text is given.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

/**
 * Pure: nothing is read, written or requested here, no address is looked up and no regular expression is ever built from a value a person wrote.
 *
 * The lists (read by TechnicalSettings, refused whole when one entry is wrong):
 *
 *  - sponsored_prefixes: paths of THIS site from the root of its host, such as "/go/" or "/recommends". An entry starts with one "/" (never "//"), is at most Limits::LINK_PREFIX_BYTES bytes of the
 *    characters of a path (letters, digits and - . _ ~ ! $ & ' ( ) * + , ; = : @ / and a "%" followed by two hexadecimal digits), has no "." or ".." segment, no query and no fragment, and is not "/"
 *    alone (that would make every link of the site sponsored); "%2e" in any case is refused too, as a path with it is never matched. The spelling is kept as it was written: paths are compared byte for byte, case included, and nothing is decoded.
 *  - excluded_hosts: hosts whose links are never changed at all (no nofollow, new tab or sponsored), the host itself and every host under it ("example.com" covers "example.com" and "shop.example.com", never "badexample.com" nor
 *    "example.com.evil.net"). An entry is a DNS name in its ASCII form, at most Limits::LINK_HOST_BYTES bytes, of at least two labels of 1 to 63 letters, digits and hyphens (not at the start or end of a
 *    label), whose last label is not a number (an IP address is not accepted). A label with "--" in its third and fourth place must be an IDNA A-label ("xn--..."): a name with other letters is written in
 *    that form (no conversion is made here). No scheme, port, path, "*" or other wildcard. It is put in lower case; an entry given twice is refused.
 *
 * One link (decide()): only the href of an <a> tag is judged, and anything that can not be judged exactly is left as it is: an href that is missing, empty, a fragment ("#..."), a query or a path
 * that is relative to the page ("?a", "page", "./page", "../page": the address of the page a text is shown on is not known to a filter of the text), one with a scheme other than http or https
 * (javascript, data, mailto, tel ...), one with a space, a control character or a backslash inside it (browsers read those in ways a filter can not follow), user information, a host that is not
 * plain ASCII letters, digits, dots and hyphens or a bracketed IPv6 address, or an address that does not parse.
 *
 *  - Excluded host first: a link on an excluded host, or a path from the root / address on the site's own host when that host is excluded, is left exactly as it is (the author's target and rel too).
 *  - Internal: an address on the host of the site (the same host, and the same port when one is written), or a path from the root ("/go/x"). It is given "sponsored" when its path is one of the
 *    prefixes: the path is the prefix itself, or starts with it when it ends with "/", or starts with the prefix and a "/" ("/go" covers "/go" and "/go/x", never "/gone"). A path with a "." or ".."
 *    segment or a "%2e" anywhere is not matched (it could resolve elsewhere). Nothing else is done to an internal link.
 *  - External: an http or https address (or one that starts with "//") on another host that is not one of the excluded hosts. It is given "nofollow" when external_nofollow is on, and target="_blank"
 *    with "noopener" when external_new_tab is on AND the tag has no target attribute at all: a target the author wrote (empty, _self, _blank, a name) is never changed, and then no "noopener" is added.
 *
 * The rel the author wrote is kept as it is, and only the words it does not hold yet (compared without regard to case) are added after it. Nothing is ever removed.
 */
final class LinkPolicy {

	/**
	 * The characters of a path prefix besides letters and digits.
	 */
	private const PATH_MARKS = "-._~!$&'()*+,;=:@/%";

	/**
	 * The letters and digits.
	 */
	private const ALNUM = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

	/**
	 * The characters of a host besides lower case letters and digits.
	 */
	private const HOST_MARKS = '.-';

	/**
	 * The lower case letters and digits.
	 */
	private const LOWER_ALNUM = 'abcdefghijklmnopqrstuvwxyz0123456789';

	/**
	 * The white space of HTML (the separators of the words of rel).
	 */
	private const SPACE = " \t\n\r\f";

	/**
	 * Why a sponsored path prefix is refused, null when it is acceptable.
	 *
	 * @param string $prefix The prefix as it was written.
	 * @return string|null A fixed word (empty, too_long, not_root, too_broad, invalid_character, invalid_escape, dot_segment).
	 */
	public static function prefix_issue( string $prefix ): ?string {
		if ( '' === $prefix ) {
			return 'empty';
		}

		if ( strlen( $prefix ) > Limits::LINK_PREFIX_BYTES ) {
			return 'too_long';
		}

		if ( '/' !== $prefix[0] || str_starts_with( $prefix, '//' ) ) {
			return 'not_root';
		}

		if ( '/' === $prefix ) {
			return 'too_broad';
		}

		if ( strspn( $prefix, self::ALNUM . self::PATH_MARKS ) !== strlen( $prefix ) ) {
			return 'invalid_character';
		}

		$offset = strpos( $prefix, '%' );

		while ( false !== $offset ) {
			if ( 2 !== strspn( substr( $prefix, $offset + 1, 2 ), '0123456789abcdefABCDEF' ) ) {
				return 'invalid_escape';
			}

			$offset = strpos( $prefix, '%', $offset + 1 );
		}

		// path_is_sponsored() never matches a path with "%2e", so a prefix with one would be accepted and never work.
		return self::has_dot_segment( $prefix ) || false !== stripos( $prefix, '%2e' ) ? 'dot_segment' : null;
	}

	/**
	 * Why an excluded host is refused, null when it is acceptable. The host is given in lower case (see host()).
	 *
	 * @param string $host The host.
	 * @return string|null A fixed word (empty, too_long, invalid_character, single_label, invalid_label, numeric_host, invalid_idna).
	 */
	public static function host_issue( string $host ): ?string {
		if ( '' === $host ) {
			return 'empty';
		}

		if ( strlen( $host ) > Limits::LINK_HOST_BYTES ) {
			return 'too_long';
		}

		if ( strspn( $host, self::LOWER_ALNUM . self::HOST_MARKS ) !== strlen( $host ) ) {
			return 'invalid_character';
		}

		$labels = explode( '.', $host );

		if ( count( $labels ) < 2 ) {
			return 'single_label';
		}

		foreach ( $labels as $label ) {
			$length = strlen( $label );

			if ( $length < 1 || $length > 63 || '-' === $label[0] || '-' === $label[ $length - 1 ] ) {
				return 'invalid_label';
			}

			if ( $length >= 4 && '--' === substr( $label, 2, 2 ) && ! str_starts_with( $label, 'xn--' ) ) {
				return 'invalid_idna';
			}
		}

		$last = (string) end( $labels );

		return strspn( $last, '0123456789' ) === strlen( $last ) ? 'numeric_host' : null;
	}

	/**
	 * A host as it is kept: in lower case (ASCII only; a byte that is not ASCII stays and is then refused by host_issue()).
	 *
	 * @param string $host The host as it was written.
	 */
	public static function host( string $host ): string {
		return strtolower( $host );
	}

	/**
	 * Whether a host is an excluded host or under one: the same name, or a name that ends with a dot and the excluded name.
	 *
	 * @param string             $host     The host of a link, in lower case, without a trailing dot.
	 * @param array<int, string> $excluded The excluded hosts (valid, in lower case).
	 *
	 * @phpstan-param list<string> $excluded
	 */
	public static function host_is_excluded( string $host, array $excluded ): bool {
		foreach ( $excluded as $name ) {
			if ( $host === $name || str_ends_with( $host, '.' . $name ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a path of the site is under one of the prefixes (see the class comment).
	 *
	 * @param string             $path     The path of the link, from the root, as it was written.
	 * @param array<int, string> $prefixes The prefixes (valid).
	 *
	 * @phpstan-param list<string> $prefixes
	 */
	public static function path_is_sponsored( string $path, array $prefixes ): bool {
		if ( self::has_dot_segment( $path ) || false !== stripos( $path, '%2e' ) ) {
			return false;
		}

		foreach ( $prefixes as $prefix ) {
			if ( $path === $prefix || ( str_ends_with( $prefix, '/' ) && str_starts_with( $path, $prefix ) ) || str_starts_with( $path, $prefix . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What one link is given: the target to set (null to leave it) and the complete rel to set, or null when nothing changes.
	 *
	 * @param mixed              $href      The href attribute of the tag (a text, true for an attribute without a value, null when there is none).
	 * @param mixed              $target    The target attribute of the tag, the same way.
	 * @param mixed              $rel       The rel attribute of the tag, the same way.
	 * @param string             $home_host The host of the site, in lower case, without a trailing dot.
	 * @param int                $home_port The port of the site (the default of its scheme when it writes none).
	 * @param bool               $new_tab   Whether external links open in a new tab.
	 * @param bool               $nofollow  Whether external links are given nofollow.
	 * @param array<int, string> $prefixes  The sponsored path prefixes.
	 * @param array<int, string> $excluded  The excluded hosts.
	 * @return array{target: string|null, rel: string}|null
	 *
	 * @phpstan-param list<string> $prefixes
	 * @phpstan-param list<string> $excluded
	 */
	public static function decide( mixed $href, mixed $target, mixed $rel, string $home_host, int $home_port, bool $new_tab, bool $nofollow, array $prefixes, array $excluded ): ?array {
		$link = self::locate( $href );

		if ( null === $link ) {
			return null;
		}

		// An excluded host (a path from the root and an address on the site's own host count as the home host) is given nothing at all, sponsored included.
		if ( self::host_is_excluded( $link['host'] ?? $home_host, $excluded ) ) {
			return null;
		}

		$internal = null === $link['host'] || ( $link['host'] === $home_host && ( null === $link['port'] || $link['port'] === $home_port ) );
		$words    = array();
		$set      = null;

		if ( $internal ) {
			if ( array() !== $prefixes && self::path_is_sponsored( $link['path'], $prefixes ) ) {
				$words[] = 'sponsored';
			}
		} else {
			if ( $nofollow ) {
				$words[] = 'nofollow';
			}

			if ( $new_tab && null === $target ) {
				$set     = '_blank';
				$words[] = 'noopener';
			}
		}

		$missing = self::missing( $rel, $words );

		if ( null === $set && array() === $missing ) {
			return null;
		}

		$written = is_string( $rel ) ? $rel : '';

		return array(
			'target' => $set,
			'rel'    => '' === trim( $written, self::SPACE ) ? implode( ' ', $missing ) : ( array() === $missing ? $written : $written . ' ' . implode( ' ', $missing ) ),
		);
	}

	/**
	 * The words that a rel does not hold yet, compared without regard to case, in the order they are asked for.
	 *
	 * @param mixed              $rel   The rel attribute (a text, true for an attribute without a value, null when there is none).
	 * @param array<int, string> $words The words that are wanted, in lower case.
	 * @return list<string>
	 *
	 * @phpstan-param list<string> $words
	 */
	public static function missing( mixed $rel, array $words ): array {
		$have = array();

		if ( is_string( $rel ) ) {
			$token = strtok( strtolower( $rel ), self::SPACE );

			while ( false !== $token ) {
				$have[ $token ] = true;
				$token          = strtok( self::SPACE );
			}
		}

		$missing = array();

		foreach ( $words as $word ) {
			if ( ! isset( $have[ $word ] ) ) {
				$missing[]     = $word;
				$have[ $word ] = true;
			}
		}

		return $missing;
	}

	/**
	 * The parts of an href that can be judged exactly: the host (null for a path from the root, which is the site's), the port that is written (null for none) and the path; null when it can
	 * not be judged (see the class comment).
	 *
	 * @param mixed $href The href attribute.
	 * @return array{host: string|null, port: int|null, path: string}|null
	 */
	private static function locate( mixed $href ): ?array {
		if ( ! is_string( $href ) ) {
			return null;
		}

		// Browsers drop the white space around an address; inside it, and for a control character or a backslash anywhere, the address is not judged.
		$href = trim( $href, self::SPACE );

		if ( '' === $href || strlen( $href ) > Limits::CONTENT_BYTES || strcspn( $href, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x20\x7f\\" ) !== strlen( $href ) ) {
			return null;
		}

		if ( '/' === $href[0] && ! str_starts_with( $href, '//' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain stays WordPress-free; a path from the root, which PHP 8 parses like wp_parse_url().
			$parts = parse_url( $href );

			return is_array( $parts ) && ! isset( $parts['host'] ) && isset( $parts['path'] ) && is_string( $parts['path'] ) ? array(
				'host' => null,
				'port' => null,
				'path' => $parts['path'],
			) : null;
		}

		if ( ! str_starts_with( $href, '//' ) ) {
			$colon = strpos( $href, ':' );

			// No scheme before the first "/", "?" or "#": a fragment, a query or a path relative to the page.
			if ( false === $colon || strcspn( $href, '/?#' ) < $colon ) {
				return null;
			}

			$scheme = strtolower( substr( $href, 0, $colon ) );

			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				return null;
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain stays WordPress-free; an http(s) or "//" address, which PHP 8 parses like wp_parse_url().
		$parts = parse_url( $href );

		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! isset( $parts['host'] ) || ! is_string( $parts['host'] ) ) {
			return null;
		}

		$host = strtolower( $parts['host'] );

		if ( str_ends_with( $host, '.' ) ) {
			$host = substr( $host, 0, -1 );
		}

		$ipv6 = str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) && strspn( substr( $host, 1, -1 ), '0123456789abcdef:.' ) === strlen( $host ) - 2;

		if ( '' === $host || ( ! $ipv6 && strspn( $host, self::LOWER_ALNUM . self::HOST_MARKS ) !== strlen( $host ) ) ) {
			return null;
		}

		return array(
			'host' => $host,
			'port' => isset( $parts['port'] ) ? (int) $parts['port'] : null,
			'path' => isset( $parts['path'] ) && is_string( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/',
		);
	}

	/**
	 * Whether a path holds a "." or ".." segment.
	 *
	 * @param string $path The path.
	 */
	private static function has_dot_segment( string $path ): bool {
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return true;
			}
		}

		return false;
	}
}
