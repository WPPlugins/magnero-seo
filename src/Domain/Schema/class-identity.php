<?php
/**
 * Stable identifiers for schema nodes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

use InvalidArgumentException;
use MagneroSEO\Domain\Url;

/**
 * Builds the "@id" of one schema node from a URL that the caller already resolved: the validated http(s) URL without its
 * own fragment, then "#magneroseo-" and a stable key such as "site", "page", "article" or "breadcrumb". The same URL and key
 * always give the same identifier, and the same URL with another key gives another one, so the nodes of one page can
 * point at each other by plain "@id" references.
 *
 * What it is: a pure function of two strings. It reads no setting, no request, no clock and no global, keeps nothing
 * between calls and adds no hook. This identifier format is the product's own rule; JSON-LD does not require a fragment.
 *
 * What it is not: it never decides which URL a page has. The canonical URL, the site URL and the visibility of the page
 * come from the shared resolution in the caller; this class only turns a URL it was given into an identifier. It says
 * nothing about whether a search engine shows or uses the node.
 *
 * URL rules: the URL is first checked by Url::sanitize(), the validator every other part of the product shares, so an
 * invalid URL (not absolute http(s), credentials, control characters, invalid UTF-8, longer than 2,047 characters) gives
 * null. The accepted, trimmed URL then loses only its first "#" and everything after it. The scheme, host, port, path,
 * query, trailing slash, letter case and Unicode characters stay exactly as they were; nothing is normalised or decoded.
 * The finished identifier must pass Url::sanitize() as well, so the 2,047 character limit includes the fragment and an
 * identifier that would be longer gives null.
 *
 * Key rules: lower case ASCII, 1 to 64 characters, a letter first, then letters, digits or hyphens. The key is not
 * trimmed or converted: anything else is the caller's mistake and raises an InvalidArgumentException whose text is fixed
 * and holds neither the key nor the URL. The key is checked before the URL, so a bad key fails whatever the URL is.
 */
final class Identity {

	/**
	 * What follows the "#" of every identifier, before the key. It uses a hyphen on purpose: stored data names of the
	 * product use underscores and are not built here.
	 */
	public const FRAGMENT_PREFIX = 'magneroseo-';

	/**
	 * A key: a letter, then up to 63 letters, digits or hyphens, all lower case ASCII, nothing around it.
	 */
	private const KEY_PATTERN = '/\A[a-z][a-z0-9-]{0,63}\z/';

	/**
	 * The fixed text of the refusal of a malformed key; it holds nothing of the key.
	 */
	private const INVALID_KEY = 'The schema identity key must be 1 to 64 characters of a-z, 0-9 and hyphen, starting with a letter.';

	/**
	 * The identifier of the node with the given key on the page with the given URL, or null when there is none.
	 *
	 * @param string $url The resolved absolute http(s) URL of the page or site, as the shared resolution gave it.
	 * @param string $key The stable key of the node: lower case a-z, 0-9 and hyphen, 1 to 64 characters, a letter first.
	 * @return string|null The URL without its first fragment plus "#magneroseo-" and the key, or null when Url::sanitize() refuses the URL or the finished identifier.
	 * @throws InvalidArgumentException When the key is malformed (before the URL is looked at).
	 */
	public static function from_url( string $url, string $key ): ?string {
		if ( preg_match( self::KEY_PATTERN, $key ) !== 1 ) {
			$error = new InvalidArgumentException( self::INVALID_KEY );

			throw $error;
		}

		$accepted = Url::sanitize( $url );

		if ( null === $accepted ) {
			return null;
		}

		$hash = strpos( $accepted, '#' );
		$base = false === $hash ? $accepted : substr( $accepted, 0, $hash );
		$id   = $base . '#' . self::FRAGMENT_PREFIX . $key;

		return null === Url::sanitize( $id ) ? null : $id;
	}
}
