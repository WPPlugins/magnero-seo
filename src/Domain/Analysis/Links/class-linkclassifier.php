<?php
/**
 * Classifies a link as internal, external or neither, from its address alone.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

/**
 * LNK-01 / LNK-07: what one href is, relative to the site it is on. No network is touched and no WordPress function is
 * called: the answer depends on the href, the address of the page it is written on and the address of the site.
 *
 * The rules:
 *  - a relative reference is resolved against the page address (RFC 3986), so "../x", "?y", "//host/z" and "/w" all
 *    become absolute before they are compared;
 *  - a link is internal when its host is exactly the host of the site (case does not matter, a trailing dot does not
 *    count) and it uses the same special port, if any. "www." is NOT removed: "www.example.com" and "example.com" are
 *    different hosts here, flagged as www_variant so the content owner can see it;
 *  - http versus https does not change internal into external (the same server answers), but a scheme that differs from
 *    the site's is flagged scheme_differs, because that is a mixed-content and redirect hygiene problem;
 *  - the default ports are no ports: "https://example.com:443/" and "https://example.com/" are the same address;
 *  - the fragment is kept apart and never part of the target address; the query is kept as written;
 *  - mailto:, tel: and the other schemes are their own kinds; javascript:, data: and vbscript: are unsafe.
 */
final class LinkClassifier {

	/**
	 * File extensions that make a dotted first path segment a file name rather than a forgotten scheme.
	 */
	private const FILE_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'rar', 'gz', 'html', 'htm', 'php', 'asp', 'aspx', 'txt', 'css', 'js', 'mp3', 'mp4', 'webm', 'csv', 'xml', 'json', 'rss' );

	/**
	 * Query parameters that only track a visit.
	 */
	private const TRACKING = '/(?:^|&)(?:utm_[a-z]+|fbclid|gclid|msclkid|mc_cid|mc_eid|yclid)=/i';

	/**
	 * Classifies a link.
	 *
	 * @param string $href     The href attribute, as written.
	 * @param string $page_url Absolute address of the page the link is written on, '' when unknown (the site address is used).
	 * @param string $home_url Absolute address of the site (home_url()).
	 */
	public static function classify( string $href, string $page_url, string $home_url ): LinkClass {
		$flags = array();
		$href  = trim( $href );

		if ( '' === $href ) {
			return new LinkClass( LinkClass::BLANK );
		}

		if ( 1 === preg_match( '/\s/u', $href ) ) {
			$flags[] = 'whitespace';
		}

		if ( '#' === $href[0] ) {
			return new LinkClass( LinkClass::FRAGMENT, fragment: (string) substr( $href, 1 ), flags: $flags );
		}

		$reference = UrlParts::parse( $href );
		$home      = UrlParts::parse( $home_url );

		if ( null === $reference ) {
			return new LinkClass( LinkClass::INVALID, flags: $flags );
		}

		if ( '' !== $reference->scheme && ! in_array( $reference->scheme, array( 'http', 'https' ), true ) ) {
			return self::other( $reference, $flags );
		}

		if ( null === $home || ! in_array( $home->scheme, array( 'http', 'https' ), true ) || '' === $home->host ) {
			return new LinkClass( LinkClass::INVALID, flags: array_merge( $flags, array( 'no_site_url' ) ) );
		}

		$base = UrlParts::parse( $page_url );

		if ( null === $base || '' === $base->host || ! in_array( $base->scheme, array( 'http', 'https' ), true ) ) {
			$base = new UrlParts( $home->scheme, $home->host, $home->port, '/', null, null, true );
		}

		if ( '' === $reference->scheme ) {
			$flags[] = $reference->authority ? 'protocol_relative' : 'relative';

			if ( ! $reference->authority && self::looks_like_host( $reference->path ) ) {
				$flags[] = 'looks_like_host';
			}
		}

		$target = $reference->resolve( $base );

		if ( '' === $target->host ) {
			return new LinkClass( LinkClass::INVALID, flags: $flags );
		}

		if ( $target->credentials ) {
			$flags[] = 'credentials';
		}

		return self::page_link( $target, $home, $flags );
	}

	/**
	 * Classifies an http(s) address that is already absolute.
	 *
	 * @param UrlParts           $target Resolved address.
	 * @param UrlParts           $home   The site address.
	 * @param array<int, string> $flags  Flags found so far.
	 */
	private static function page_link( UrlParts $target, UrlParts $home, array $flags ): LinkClass {
		$query = $target->query ?? '';

		if ( '' !== $query && 1 === preg_match( self::TRACKING, $query ) ) {
			$flags[] = 'tracking_query';
		}

		if ( 1 === preg_match( '/\.([A-Za-z0-9]{1,5})$/', $target->path, $extension ) && in_array( strtolower( $extension[1] ), self::FILE_EXTENSIONS, true ) && ! in_array( strtolower( $extension[1] ), array( 'html', 'htm', 'php', 'asp', 'aspx' ), true ) ) {
			$flags[] = 'file';
		}

		$same = $target->host === $home->host && $target->special_port() === $home->special_port();

		if ( $same ) {
			if ( $target->scheme !== $home->scheme ) {
				$flags[] = 'scheme_differs';
			}

			$path = self::normalize_path( '' === $target->path ? '/' : $target->path );

			return new LinkClass(
				LinkClass::INTERNAL,
				url: self::absolute( $target, $path ),
				path: $path,
				query: $query,
				fragment: $target->fragment ?? '',
				flags: self::sorted( $flags )
			);
		}

		if ( $target->host !== $home->host && ( 'www.' . $home->host === $target->host || 'www.' . $target->host === $home->host ) ) {
			$flags[] = 'www_variant';
		}

		return new LinkClass(
			LinkClass::EXTERNAL,
			url: self::absolute( $target, self::normalize_path( '' === $target->path ? '/' : $target->path ) ),
			host: $target->host,
			query: $query,
			fragment: $target->fragment ?? '',
			flags: self::sorted( $flags )
		);
	}

	/**
	 * Classifies an address with a scheme other than http and https.
	 *
	 * @param UrlParts           $reference The parsed address.
	 * @param array<int, string> $flags     Flags found so far.
	 */
	private static function other( UrlParts $reference, array $flags ): LinkClass {
		$kind = match ( $reference->scheme ) {
			'mailto'                         => LinkClass::MAILTO,
			'tel'                            => LinkClass::TEL,
			'javascript', 'data', 'vbscript' => LinkClass::UNSAFE,
			default                          => LinkClass::OTHER,
		};

		return new LinkClass( $kind, flags: self::sorted( $flags ) );
	}

	/**
	 * Whether the first segment of a relative path is a host name written without a scheme ("www.example.com/x",
	 * "example.org"), which is a common mistake: the browser reads it as a path below the current page.
	 *
	 * @param string $path The path of a relative reference.
	 */
	private static function looks_like_host( string $path ): bool {
		$first = explode( '/', $path, 2 )[0];

		if ( '' === $first || 1 !== preg_match( '/^(?:[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?\.)+[\p{L}]{2,24}$/u', $first ) ) {
			return false;
		}

		if ( str_starts_with( strtolower( $first ), 'www.' ) ) {
			return true;
		}

		$labels    = explode( '.', strtolower( $first ) );
		$extension = end( $labels );

		return ! in_array( $extension, self::FILE_EXTENSIONS, true );
	}

	/**
	 * Canonical form of a path: percent encodings of unreserved characters are decoded, the others get upper-case hex digits,
	 * dot segments and repeated slashes are removed. A trailing slash is kept (it is part of a WordPress address).
	 *
	 * @param string $path Path as written.
	 */
	public static function normalize_path( string $path ): string {
		$path = (string) preg_replace_callback(
			'/%([0-9A-Fa-f]{2})/',
			static function ( array $found ): string {
				$char = chr( (int) hexdec( $found[1] ) );

				return 1 === preg_match( '/^[A-Za-z0-9\-._~]$/', $char ) ? $char : '%' . strtoupper( $found[1] );
			},
			$path
		);

		return UrlParts::remove_dots( $path );
	}

	/**
	 * The absolute address of a resolved target, without its fragment.
	 *
	 * @param UrlParts $target Resolved address.
	 * @param string   $path   Normalised path.
	 */
	private static function absolute( UrlParts $target, string $path ): string {
		$port = $target->special_port();

		return $target->scheme . '://' . $target->host . ( null === $port ? '' : ':' . $port ) . $path . ( null === $target->query || '' === $target->query ? '' : '?' . $target->query );
	}

	/**
	 * The flags without repeats, in a fixed order.
	 *
	 * @param array<int, string> $flags Flags.
	 * @return list<string>
	 */
	private static function sorted( array $flags ): array {
		$flags = array_values( array_unique( $flags ) );

		sort( $flags );

		return $flags;
	}
}
