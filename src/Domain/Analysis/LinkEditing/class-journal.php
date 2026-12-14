<?php
/**
 * The journal of one post: what was changed in it, and exactly how to take it back.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Document;

/**
 * One small document in the post's own meta (an exact key of the register), with at most Capacity::ENTRIES_PER_POST entries, each for one operation:
 * the fingerprint of the body before, the fingerprint of the body after, the time, and the Patch (the exact byte ranges with the bytes before and the
 * bytes after). An entry exists from just before the body of the post is written until the change is taken back or released; that is the promise of
 * the rollback. It holds only the changed fragments, never the whole body, so it stays small, and WordPress keeps the whole bodies in its own revisions.
 *
 * Stored form: v version, e entries, each o operation id, b fingerprint before, a fingerprint after, t time, p patch, bl the ID of the site the change was made on (the
 * rollback of an entry that carries another site's ID is refused).
 */
final class Journal {

	public const VERSION = 1;

	/**
	 * Creates the journal; empty(), from_document() and the with methods are the way in.
	 *
	 * @param array<int, array{o: string, b: string, a: string, t: int, p: Patch, bl: int}> $entries The entries, oldest first.
	 */
	private function __construct( private readonly array $entries ) {
	}

	/**
	 * A journal with nothing in it.
	 */
	public static function empty(): self {
		return new self( array() );
	}

	/**
	 * The journal a stored document holds: an empty one when nothing is stored, null when the document is of a newer version or is damaged.
	 *
	 * @param string|null $raw The stored text.
	 */
	public static function from_document( ?string $raw ): ?self {
		$read = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $read['state'] ) {
			return self::empty();
		}

		if ( Document::CURRENT !== $read['state'] ) {
			return null;
		}

		$list = $read['data']['e'] ?? null;

		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > Capacity::ENTRIES_PER_POST ) {
			return null;
		}

		$entries = array();
		$seen    = array();

		foreach ( $list as $entry ) {
			if ( ! is_array( $entry ) || array_is_list( $entry ) ) {
				return null;
			}

			$operation = $entry['o'] ?? null;
			$before    = $entry['b'] ?? null;
			$after     = $entry['a'] ?? null;
			$time      = Document::int( $entry['t'] ?? null );
			$patch     = Patch::from_array( $entry['p'] ?? null );
			$blog      = Document::int( $entry['bl'] ?? 0 );

			if ( ! is_string( $operation ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $operation ) || isset( $seen[ $operation ] ) || ! Fingerprint::is_valid( $before ) || ! Fingerprint::is_valid( $after ) || null === $time || null === $patch || null === $blog ) {
				return null;
			}

			$seen[ $operation ] = true;
			$entries[]          = array(
				'o'  => $operation,
				'b'  => (string) $before,
				'a'  => (string) $after,
				't'  => $time,
				'p'  => $patch,
				'bl' => $blog,
			);
		}

		return new self( $entries );
	}

	/**
	 * The stored text, null when it would be bigger than Capacity::POST_JOURNAL_BYTES.
	 */
	public function to_document(): ?string {
		$text = Document::encode(
			array(
				'v' => self::VERSION,
				'e' => array_map(
					static fn ( array $entry ): array => array(
						'o'  => $entry['o'],
						'b'  => $entry['b'],
						'a'  => $entry['a'],
						't'  => $entry['t'],
						'p'  => $entry['p']->to_array(),
						'bl' => $entry['bl'],
					),
					$this->entries
				),
			)
		);

		return null === $text || strlen( $text ) > Capacity::POST_JOURNAL_BYTES ? null : $text;
	}

	/**
	 * Whether the journal has no entry.
	 */
	public function is_empty(): bool {
		return array() === $this->entries;
	}

	/**
	 * The entry of an operation, null when there is none.
	 *
	 * @param string $operation Operation id.
	 * @return array{o: string, b: string, a: string, t: int, p: Patch, bl: int}|null
	 */
	public function entry( string $operation ): ?array {
		foreach ( $this->entries as $entry ) {
			if ( $entry['o'] === $operation ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * A journal with an entry added (or the entry of the same operation replaced); null when the post would hold more entries than
	 * Capacity::ENTRIES_PER_POST or the document would be too big. An entry is never dropped to make room.
	 *
	 * @param string $operation Operation id.
	 * @param string $before    Fingerprint of the body before.
	 * @param string $after     Fingerprint of the body after.
	 * @param Patch  $patch     The changes.
	 * @param int    $now       Unix time.
	 * @param int    $blog      The ID of the site the change is made on.
	 */
	public function with_entry( string $operation, string $before, string $after, Patch $patch, int $now, int $blog = 0 ): ?self {
		$entries = array();
		$found   = false;
		$new     = array(
			'o'  => $operation,
			'b'  => $before,
			'a'  => $after,
			't'  => $now,
			'p'  => $patch,
			'bl' => $blog,
		);

		foreach ( $this->entries as $entry ) {
			if ( $entry['o'] === $operation ) {
				$entries[] = $new;
				$found     = true;
			} else {
				$entries[] = $entry;
			}
		}

		if ( ! $found ) {
			$entries[] = $new;
		}

		if ( count( $entries ) > Capacity::ENTRIES_PER_POST ) {
			return null;
		}

		$journal = new self( $entries );

		return null === $journal->to_document() ? null : $journal;
	}

	/**
	 * A journal without the entry of an operation.
	 *
	 * @param string $operation Operation id.
	 */
	public function without( string $operation ): self {
		return new self( array_values( array_filter( $this->entries, static fn ( array $entry ): bool => $entry['o'] !== $operation ) ) );
	}
}
