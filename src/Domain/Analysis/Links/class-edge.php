<?php
/**
 * One distinct link of a post, as stored.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

use MagneroSEO\Domain\Analysis\Document;

/**
 * A distinct outgoing link of a post: where it goes (a post of this site, or another site), the anchor text (cut to 60
 * characters), its attributes, what is known locally about its target, how often the post repeats it, and what is wrong with
 * the anchor text. Stored as {"k","t","u","a","r","s","n","q"}.
 */
final class Edge {

	public const INTERNAL = 'i';
	public const EXTERNAL = 'e';

	public const ANCHOR_MAX = 60;
	public const URL_MAX    = 120;

	/**
	 * Attribute and class flags that are kept: rel values, a new tab, and the notable properties of the address.
	 */
	public const FLAGS = array( 'nofollow', 'sponsored', 'ugc', 'blank', 'file', 'scheme_differs', 'www_variant', 'looks_like_host', 'credentials', 'tracking_query' );

	/**
	 * Creates the edge.
	 *
	 * @param string   $kind    INTERNAL or EXTERNAL.
	 * @param int      $target  Post id of an internal target, 0 when none is known.
	 * @param string   $url     Path (internal) or host and path (external), at most URL_MAX characters.
	 * @param string   $anchor  Anchor text, at most ANCHOR_MAX characters.
	 * @param string[] $flags   Kept flags, from FLAGS.
	 * @param string   $state   TargetInfo state of an internal target, empty for an external link.
	 * @param int      $count   How often the post has this link.
	 * @param string   $problem AnchorQuality problem code, empty when the anchor is fine.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly int $target,
		public readonly string $url,
		public readonly string $anchor,
		public readonly array $flags,
		public readonly string $state,
		public readonly int $count,
		public readonly string $problem,
	) {
	}

	/**
	 * Cuts a text to a number of characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Most characters.
	 */
	public static function cut( string $text, int $max ): string {
		return mb_strlen( $text, 'UTF-8' ) > $max ? mb_substr( $text, 0, $max, 'UTF-8' ) : $text;
	}

	/**
	 * The stored form.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'k' => $this->kind,
			't' => $this->target,
			'u' => $this->url,
			'a' => $this->anchor,
			'r' => $this->flags,
			's' => $this->state,
			'n' => $this->count,
			'q' => $this->problem,
		);
	}

	/**
	 * An edge read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$kind    = $raw['k'] ?? null;
		$target  = Document::int( $raw['t'] ?? null, 0, 2000000000 );
		$url     = Document::text( $raw['u'] ?? null, self::URL_MAX );
		$anchor  = Document::text( $raw['a'] ?? null, self::ANCHOR_MAX );
		$flags   = $raw['r'] ?? null;
		$state   = $raw['s'] ?? null;
		$count   = Document::int( $raw['n'] ?? null, 1, 100000 );
		$problem = $raw['q'] ?? null;

		if ( ! in_array( $kind, array( self::INTERNAL, self::EXTERNAL ), true ) || null === $target || null === $url || null === $anchor || null === $count ) {
			return null;
		}

		if ( ! is_array( $flags ) || ! array_is_list( $flags ) || count( $flags ) > count( self::FLAGS ) || array() !== array_diff( $flags, self::FLAGS ) ) {
			return null;
		}

		if ( ! is_string( $state ) || ( '' !== $state && ! in_array( $state, TargetInfo::STATES, true ) ) || ! in_array( $problem, array( '', 'empty', 'generic', 'url', 'long' ), true ) ) {
			return null;
		}

		return new self( (string) $kind, $target, $url, $anchor, $flags, $state, $count, (string) $problem );
	}
}
