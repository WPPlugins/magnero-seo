<?php
/**
 * One group of the llms.txt guide.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

use MagneroSEO\Domain\AI\Shape;

/**
 * A section of the guide, chosen by an administrator: a name, and either an EXPLICIT list of posts (kind "ids": the guide names exactly these, in the order of the list, that is the order an administrator chose, and the
 * ones that are not public are left out at the time of each request) or ONE post type (kind "type": the first pages of that type by identifier, at most the limit, fixed order). Nothing about a group is computed from the
 * content of the site: no automatic ranking, no "popular", no "latest": the guide is short, deliberate and stable.
 *
 * The values are plain and bounded: the name is plain text of at most Limits::GROUP_TITLE characters (no angle bracket, no control character), the identifiers are whole numbers from 1 with no repeat and at most
 * Limits::GROUP_IDS of them, the type is a post type name of at most 32 characters, the limit is from 1 to Limits::GROUP_ITEMS. A value that is not one of these is not a group: make() answers null and nothing is repaired.
 */
final class Group {

	/**
	 * The two kinds.
	 */
	public const IDS  = 'ids';
	public const TYPE = 'type';

	/**
	 * Creates the value; make() and from_stored() are the way in.
	 *
	 * @param string $title The name of the group.
	 * @param string $kind  IDS or TYPE.
	 * @param array  $ids   The posts of an explicit group, empty for a type group.
	 * @param string $type  The post type of a type group, empty for an explicit group.
	 * @param int    $limit The most entries (the number of posts for an explicit group).
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function __construct(
		public readonly string $title,
		public readonly string $kind,
		public readonly array $ids,
		public readonly string $type,
		public readonly int $limit,
	) {
	}

	/**
	 * Makes a group from what was typed or posted; null when it is not one.
	 *
	 * @param mixed $raw An array with "title", "kind" and, by kind, "ids" or "type" and "limit".
	 */
	public static function make( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$title = Shape::clean( $raw['title'] ?? null, Limits::GROUP_TITLE );
		$kind  = $raw['kind'] ?? null;

		if ( '' === $title || ! Shape::word( $kind, array( self::IDS, self::TYPE ) ) ) {
			return null;
		}

		if ( self::IDS === $kind ) {
			$ids = $raw['ids'] ?? null;

			if ( ! Shape::list_of( $ids, Limits::GROUP_IDS ) || array() === $ids ) {
				return null;
			}

			$seen = array();

			foreach ( $ids as $id ) {
				if ( ! Shape::whole( $id, 1, 2147483647 ) || isset( $seen[ $id ] ) ) {
					return null;
				}

				$seen[ $id ] = true;
			}

			return new self( $title, $kind, $ids, '', count( $ids ) );
		}

		$type  = $raw['type'] ?? null;
		$limit = $raw['limit'] ?? null;

		if ( ! is_string( $type ) || 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/D', $type ) || ! Shape::whole( $limit, 1, Limits::GROUP_ITEMS ) ) {
			return null;
		}

		return new self( $title, $kind, array(), $type, $limit );
	}

	/**
	 * Reads a stored group; null when it is not exactly what to_array() writes.
	 *
	 * @param mixed $stored The decoded group.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! Shape::exact( $stored, array( 'title', 'kind', 'ids', 'type', 'limit' ) ) ) {
			return null;
		}

		$made = self::make( $stored );

		return null !== $made && $made->to_array() === $stored ? $made : null;
	}

	/**
	 * The group as it is stored.
	 *
	 * @return array{title: string, kind: string, ids: list<int>, type: string, limit: int}
	 */
	public function to_array(): array {
		return array(
			'title' => $this->title,
			'kind'  => $this->kind,
			'ids'   => $this->ids,
			'type'  => $this->type,
			'limit' => $this->limit,
		);
	}
}
