<?php
/**
 * The stored watchlist: the keywords an administrator or an editor chose to follow, with their scopes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * The versioned document of the watched keywords: at most Limits::MAX_WATCHED_KEYWORDS items, each with its own id (the ids only grow and are never reused, so a removed item's history can never
 * be taken for a new item's), and no two items of the same scope (the digest of the scope decides: the same query on another page, device, country, search type or window is another item).
 * The revision grows by one with every change, so a form that was opened on an older revision is refused; every writer also names the exact stored text it is based on (Store). A
 * stored value that is not exactly what to_array() writes is not a Watchlist: from_stored() answers null and the caller keeps what is stored and refuses to replace it.
 *
 * It holds the authored choices only (what to watch). What was observed is history (History), derived data that can be rebuilt from Search Console within its own limits and is kept
 * apart; removing an item removes its history and cancels what is queued for it.
 */
final class Watchlist implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * Creates the value.
	 *
	 * @param int                   $revision The revision.
	 * @param int                   $next     The id of the next item.
	 * @param array<int, WatchItem> $items    The items.
	 *
	 * @phpstan-param list<WatchItem> $items
	 */
	private function __construct(
		private readonly int $revision,
		private readonly int $next,
		private readonly array $items,
	) {
	}

	/**
	 * The watchlist of a site that follows nothing.
	 */
	public static function defaults(): self {
		return new self( 0, 1, array() );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'next_id', 'items' ) ) || self::VERSION !== $document['version'] || ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! Shape::whole( $document['next_id'], 1, 2147483647 ) ) {
			return null;
		}

		$list = $document['items'];

		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > Limits::MAX_WATCHED_KEYWORDS ) {
			return null;
		}

		$items  = array();
		$ids    = array();
		$scopes = array();

		foreach ( $list as $stored ) {
			$item = is_array( $stored ) ? WatchItem::from_array( $stored ) : null;

			if ( null === $item || $item->id >= $document['next_id'] || isset( $ids[ $item->id ] ) || isset( $scopes[ $item->scope ] ) ) {
				return null;
			}

			$ids[ $item->id ]       = true;
			$scopes[ $item->scope ] = true;
			$items[]                = $item;
		}

		return new self( $document['revision'], $document['next_id'], $items );
	}

	/**
	 * Which state a stored value is in by its version: "current", "newer" or "invalid".
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function state_of( array $document ): string {
		return Shape::version_state( $document, self::VERSION );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'next_id'  => $this->next,
			'items'    => array_map( static fn ( WatchItem $item ): array => $item->to_array(), $this->items ),
		);
	}

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The id the next item gets.
	 */
	public function next_id(): int {
		return $this->next;
	}

	/**
	 * The items, in the order they were added.
	 *
	 * @return list<WatchItem>
	 */
	public function items(): array {
		return $this->items;
	}

	/**
	 * One item, null when there is none of this id.
	 *
	 * @param int $id The id.
	 */
	public function item( int $id ): ?WatchItem {
		foreach ( $this->items as $item ) {
			if ( $item->id === $id ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * With an item added. The item has to carry the id that next_id() says.
	 *
	 * @param WatchItem $item The item.
	 * @return self|string The new watchlist, or a fixed word: "limit" (the technical maximum, Limits::MAX_WATCHED_KEYWORDS, the same for every site), "duplicate" or "id".
	 */
	public function with_added( WatchItem $item ): self|string {
		if ( count( $this->items ) >= Limits::MAX_WATCHED_KEYWORDS ) {
			return 'limit';
		}

		if ( $item->id !== $this->next ) {
			return 'id';
		}

		foreach ( $this->items as $one ) {
			if ( $one->scope === $item->scope ) {
				return 'duplicate';
			}
		}

		return new self( $this->revision + 1, $this->next + 1, array_merge( $this->items, array( $item ) ) );
	}

	/**
	 * With the switch and the label of an item changed (a scope is never edited: remove the item and add another).
	 *
	 * @param int         $id      The id.
	 * @param bool|null   $enabled The switch, null keeps it.
	 * @param string|null $label   The label, null keeps it.
	 * @return self|string The new watchlist, or "not_found".
	 */
	public function with_updated( int $id, ?bool $enabled, ?string $label ): self|string {
		$found = false;
		$items = array();

		foreach ( $this->items as $item ) {
			if ( $item->id === $id ) {
				$found   = true;
				$items[] = $item->with( $enabled, $label );

				continue;
			}

			$items[] = $item;
		}

		return $found ? new self( $this->revision + 1, $this->next, $items ) : 'not_found';
	}

	/**
	 * With an item removed.
	 *
	 * @param int $id The id.
	 * @return self|string The new watchlist, or "not_found".
	 */
	public function with_removed( int $id ): self|string {
		$items = array_values( array_filter( $this->items, static fn ( WatchItem $item ): bool => $item->id !== $id ) );

		return count( $items ) === count( $this->items ) ? 'not_found' : new self( $this->revision + 1, $this->next, $items );
	}
}
