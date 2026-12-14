<?php
/**
 * The durable record of the disconnected connections whose cleanup is not finished, over its one stored row.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\CleanupJournal;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;

/**
 * The only writer of the cleanup record (CleanupJournal), by the same engine as the other rows of the family (Store: one row, read strictly, written by compare-and-swap on the exact stored bytes,
 * at most four attempts, a newer, damaged or unreadable row never replaced). It makes no request, reads no clock (the time is given), schedules nothing and calls no other store: every change is a PURE
 * function of the document it is given, so that a repeated attempt means the same.
 *
 * The row is one option whose name is HANDED IN by the code that composes the plugin and registers it (named()): this class holds no name of any row, and a site where nothing was handed in has no
 * store at all (the disconnect then says "missing" for the record and nothing is written). Nothing is read or written when the value is built; the row is written only by an explicit disconnect, discard,
 * replacement of an authorization or retry, and read by the screen that shows what is still owed.
 *
 * What each call answers is a fixed word of Result::CLEANUP_WORDS, never a value: "ok" is the row as asked for (written, or already so, and a row that is known to be absent is an empty record), "full"
 * (a new entry does not fit: nothing is evicted), "newer", "invalid" or "unavailable" (the row is not a record of this build or could not be read: it is preserved as it is, never taken for empty, never
 * written), "conflict" (the write kept losing its race) and "failed" (the write did not end as given).
 *
 * @phpstan-import-type Entry from CleanupJournal
 */
final class CleanupStore {

	/**
	 * Creates the value; use named() or over().
	 *
	 * @param Store $journal The engine over the row of the record.
	 *
	 * @phpstan-param Store<CleanupJournal> $journal
	 */
	private function __construct( private readonly Store $journal ) {
	}

	/**
	 * The store over the row with this name; null when the name is not a plain lower case name of 6 to 64 characters that begins with the plugin's prefix (a name that the composition did not register is
	 * never made into a row). The row is not autoloaded and is bounded by Limits::CLEANUP_BYTES. Nothing is read or written. A frame that is given (the one the composition captured) is copied into the
	 * row, never kept or shared, so the row works only in that site; none given: the row binds to the site of its first use.
	 *
	 * @param string              $name  The registered name of the row.
	 * @param OptionRowFrame|null $frame The site frame the row is bound to; a copy is made.
	 */
	public static function named( string $name, ?OptionRowFrame $frame = null ): ?self {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{5,63}$/D', $name ) || ! str_starts_with( $name, 'magneroseo_' ) ) {
			return null;
		}

		return self::over( new OptionDocuments( $name, false, Limits::CLEANUP_BYTES, $frame ) );
	}

	/**
	 * The store over a storage that is given (the real row, or one that a test hands in).
	 *
	 * @param Documents $docs The storage of the row.
	 */
	public static function over( Documents $docs ): self {
		return new self(
			new Store(
				$docs,
				static fn (): CleanupJournal => CleanupJournal::defaults(),
				static fn ( array $document ): ?CleanupJournal => CleanupJournal::from_stored( $document ),
				static fn ( array $document ): string => CleanupJournal::state_of( $document )
			)
		);
	}

	/**
	 * Records the captured identities as "prepared", BEFORE the change that takes them away. All or nothing: "full" when they do not fit. An identity that is already recorded keeps its entry. Nothing to
	 * record is "ok" with no write.
	 *
	 * @param list<array<string, mixed>> $entries The entries (CleanupJournal::entry()).
	 * @param int                        $now     The time, for the entries that have aged out.
	 *
	 * @phpstan-param list<Entry> $entries
	 */
	public function prepare( array $entries, int $now ): string {
		if ( array() === $entries ) {
			return 'ok';
		}

		return self::word(
			$this->journal->guarded(
				static function ( CleanupJournal $found ) use ( $entries, $now ): CleanupJournal|string|null {
					$next = $found->with_prepared( $entries, $now );

					return $next === $found ? null : $next;
				}
			)
		);
	}

	/**
	 * Marks the prepared entries of these identities "disconnected": the change that took the authorization away was made.
	 *
	 * @param array<int, string> $ids The grant identities.
	 *
	 * @phpstan-param list<string> $ids
	 */
	public function disconnected( array $ids ): string {
		if ( array() === $ids ) {
			return 'ok';
		}

		return self::word(
			$this->journal->guarded(
				static function ( CleanupJournal $found ) use ( $ids ): ?CleanupJournal {
					$next = $found->disconnected( $ids );

					return $next === $found ? null : $next;
				}
			)
		);
	}

	/**
	 * Drops the PREPARED entries of these identities: the change that was to take the authorization away was not made, so it is still the connection's. A disconnected entry is never dropped by it.
	 *
	 * @param array<int, string> $ids The grant identities.
	 *
	 * @phpstan-param list<string> $ids
	 */
	public function abandon( array $ids ): string {
		if ( array() === $ids ) {
			return 'ok';
		}

		return self::word(
			$this->journal->guarded(
				static function ( CleanupJournal $found ) use ( $ids ): ?CleanupJournal {
					$next = $found->without_prepared( $ids );

					return $next === $found ? null : $next;
				}
			)
		);
	}

	/**
	 * Writes what a cleanup came to, part by part, into the entry of one identity; the entry goes when every part is "ok" and the entries that have aged out go with it.
	 *
	 * @param string                $id    The grant identity.
	 * @param array<string, string> $words The words by part.
	 * @param int                   $now   The time, for the entries that have aged out.
	 */
	public function record( string $id, array $words, int $now ): string {
		return self::word(
			$this->journal->guarded(
				static function ( CleanupJournal $found ) use ( $id, $words, $now ): ?CleanupJournal {
					$next = $found->with_parts( $id, $words )->pruned( $now );

					return $next === $found ? null : $next;
				}
			)
		);
	}

	/**
	 * What the record says now, read from the row itself: "ok" with the record (empty for a row that is known to be absent), or "newer", "invalid" or "unavailable" with an empty record (a row that could
	 * not be used is never taken for an empty one by a caller that reads the state). Nothing is written.
	 *
	 * @return array{state: string, journal: CleanupJournal}
	 */
	public function pending(): array {
		$read = $this->journal->read( true );

		return array(
			'state'   => match ( $read['state'] ) {
				Store::ABSENT, Store::CURRENT => 'ok',
				Store::NEWER => 'newer',
				Store::INVALID => 'invalid',
				default => 'unavailable',
			},
			'journal' => $read['doc'] instanceof CleanupJournal ? $read['doc'] : CleanupJournal::defaults(),
		);
	}

	/**
	 * The word of one guarded update.
	 *
	 * @param array{status: string, state: string, doc: object|null, reason: string} $done What Store::guarded() answered.
	 */
	private static function word( array $done ): string {
		return match ( $done['status'] ) {
			Store::APPLIED, Store::UNCHANGED => 'ok',
			Store::BLOCKED => match ( $done['state'] ) {
				Store::NEWER => 'newer',
				Store::INVALID => 'invalid',
				default => 'unavailable',
			},
			Store::REFUSED => CleanupJournal::FULL === $done['reason'] ? 'full' : 'failed',
			Store::CONFLICT => 'conflict',
			default => 'failed',
		};
	}
}
