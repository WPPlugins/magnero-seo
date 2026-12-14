<?php
/**
 * How one link relates to the site it is on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

/**
 * The classification of one href (see LinkClassifier): its kind, where it points and what is notable about it.
 *
 * For an internal link `path` is the normalised path ("/blog/yazi/", percent encodings in canonical form, dot segments
 * removed) and `query` the query string as written; for an external link `host` is the lower-case host and `path` is
 * empty. `url` is the absolute address without the fragment, or '' when the link has none (a fragment, mailto, empty).
 */
final class LinkClass {

	/**
	 * A page or file of this site (same host, same special port; http versus https does not matter).
	 */
	public const INTERNAL = 'internal';

	/**
	 * Another host, or the same host on another port.
	 */
	public const EXTERNAL = 'external';

	/**
	 * A link to a place on the same page (#section).
	 */
	public const FRAGMENT = 'fragment';

	public const MAILTO = 'mailto';
	public const TEL    = 'tel';

	/**
	 * A script or data address (javascript:, data:, vbscript:): never a page.
	 */
	public const UNSAFE = 'unsafe';

	/**
	 * Any other scheme (ftp:, sms:, whatsapp: ...).
	 */
	public const OTHER = 'other';

	/**
	 * An empty href.
	 */
	public const BLANK = 'empty';

	/**
	 * An href that cannot be understood, or cannot be resolved without a base.
	 */
	public const INVALID = 'invalid';

	/**
	 * Creates the classification.
	 *
	 * @param string             $kind     One of the kind constants.
	 * @param string             $url      Absolute address without the fragment, '' when there is none.
	 * @param string             $host     Lower-case host of an external link, '' otherwise.
	 * @param string             $path     Normalised path of an internal link, '' otherwise.
	 * @param string             $query    Query string as written, '' when there is none.
	 * @param string             $fragment Fragment as written, '' when there is none.
	 * @param array<int, string> $flags    What is notable: scheme_differs, www_variant, credentials, looks_like_host, relative, whitespace, tracking_query, file.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $url = '',
		public readonly string $host = '',
		public readonly string $path = '',
		public readonly string $query = '',
		public readonly string $fragment = '',
		public readonly array $flags = array(),
	) {
	}

	/**
	 * Whether the link has a flag.
	 *
	 * @param string $flag Flag name.
	 */
	public function has_flag( string $flag ): bool {
		return in_array( $flag, $this->flags, true );
	}

	/**
	 * Whether the link points at another page or file (an internal or external address).
	 */
	public function is_page_link(): bool {
		return self::INTERNAL === $this->kind || self::EXTERNAL === $this->kind;
	}

	/**
	 * The post id the query names ("?p=12", "?page_id=12", "?attachment_id=12"), 0 when it names none.
	 */
	public function post_id_hint(): int {
		if ( '' === $this->query ) {
			return 0;
		}

		foreach ( explode( '&', $this->query ) as $pair ) {
			if ( 1 === preg_match( '/^(?:p|page_id|attachment_id)=([0-9]{1,10})$/', $pair, $match ) ) {
				return (int) $match[1];
			}
		}

		return 0;
	}

	/**
	 * The path in the form post names are stored in: every segment percent-decoded (when that gives valid UTF-8) and lower-cased,
	 * without the leading and trailing slash. "/Yazılar/Çocuk%20Bakımı/" gives "yazılar/çocuk bakımı".
	 */
	public function lookup_path(): string {
		$segments = array();

		foreach ( explode( '/', trim( $this->path, '/' ) ) as $segment ) {
			$decoded    = rawurldecode( $segment );
			$segments[] = mb_check_encoding( $decoded, 'UTF-8' ) ? mb_strtolower( $decoded, 'UTF-8' ) : strtolower( $segment );
		}

		return implode( '/', $segments );
	}
}
