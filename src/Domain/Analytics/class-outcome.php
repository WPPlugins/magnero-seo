<?php
/**
 * The answer of a report call.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

/**
 * What a report call gives back, as plain data: the table (from the API now, or from the stored copy), when it was fetched, whether it came from the
 * stored copy and whether that copy is older than the service keeps it fresh, and the code of the failure when the API could not be asked or did
 * not answer (a Result code). A failure with an older table is "stale data and the reason it was not refreshed"; a failure without one is only the
 * reason. Nothing here is a number the API did not give.
 *
 * Besides the table it says, as optional facts that older callers need not know, what the call did to get it: whether the token or the fetch step was
 * handed to its service (attempted) and what became of the table in the stored reports (cache_write). "attempted" is the logical operation and not
 * the proof of a request: it is true from the moment the token service was asked, so a refusal of that service, a refresh that failed, a request that
 * failed and a target that changed while the call was out all count, and the token service may well have refused before any request left. It is false
 * for a stored copy that was answered without that step and for a refusal before it. No count of requests and no flag of a token refresh is kept: nothing
 * here knows them.
 */
final class Outcome {

	/**
	 * The report has rows.
	 */
	public const DATA = 'data';

	/**
	 * The report has no rows for this selection.
	 */
	public const EMPTY = 'empty';

	/**
	 * There is no table, only a reason.
	 */
	public const ERROR = 'error';

	/**
	 * The request was accepted and has no table yet: neither rows nor an empty report nor a failure. See pending().
	 */
	public const PENDING = 'pending';

	/**
	 * The call wrote nothing to the stored reports (the answer is a stored copy, or there is no table).
	 */
	public const CACHE_NONE = 'none';

	/**
	 * The stored reports took the table: the write reported success. Whether something overwrote it afterwards is not known.
	 */
	public const CACHE_STORED = 'stored';

	/**
	 * The table is valid and is answered, but the stored reports did not take it (too heavy, a cache of a newer version, a lost race).
	 */
	public const CACHE_NOT_STORED = 'not_stored';

	/**
	 * Creates the answer.
	 *
	 * @param Table|null           $table       The table, null when there is none.
	 * @param int                  $fetched_at  The time the API answered, 0 when there is no table.
	 * @param bool                 $cached      Whether the table is the stored copy.
	 * @param bool                 $stale       Whether the table is older than the service keeps a report fresh.
	 * @param string               $error       A failure code of Result, an empty text when there was none.
	 * @param array<string, mixed> $query       The selection the table answers (the to_array() of the query), empty when there is none.
	 * @param string               $key         The key the table is stored under, empty when it is not stored.
	 * @param bool                 $attempted   Whether the token or the fetch step was handed to its service in this call (the logical operation, not the proof of a request that reached the API).
	 * @param string               $cache_write One of the CACHE constants: what the call did to the stored reports.
	 * @param int                  $observed_at The time, by the clock of the service, at which the age of a stored copy was judged; 0 when no stored copy was judged.
	 * @param bool                 $pending     Whether the request was accepted and has no table yet (only with a null table; use pending()).
	 */
	public function __construct(
		public readonly ?Table $table,
		public readonly int $fetched_at,
		public readonly bool $cached,
		public readonly bool $stale,
		public readonly string $error,
		public readonly array $query = array(),
		public readonly string $key = '',
		public readonly bool $attempted = false,
		public readonly string $cache_write = self::CACHE_NONE,
		public readonly int $observed_at = 0,
		public readonly bool $pending = false,
	) {
	}

	/**
	 * A failure without a table.
	 *
	 * @param string $error       A failure code of Result.
	 * @param bool   $attempted   Whether the token or the fetch step had been handed to its service when the call failed.
	 * @param string $cache_write What the call had done to the stored reports when it failed (one of the CACHE constants).
	 */
	public static function failed( string $error, bool $attempted = false, string $cache_write = self::CACHE_NONE ): self {
		return new self( null, 0, false, false, $error, array(), '', $attempted, $cache_write );
	}

	/**
	 * A request that was accepted and has no table yet. It is not a Table with no rows (that is EMPTY) and not a failure: there is no table, no fetched time (0), no stored key, no stale or cached
	 * flag, no error code and no write to the stored reports (cache_write is CACHE_NONE), and nothing here is a number the API gave. It carries only the query that was asked and whether the
	 * logical operation was handed to its service (attempted), so a consumer can say what was asked and, for an audit, that something was started. It never means that a report was completed.
	 *
	 * @param array<string, mixed> $query     The selection that was asked (the to_array() of the query).
	 * @param bool                 $attempted Whether the operation was handed to its service in this call.
	 */
	public static function pending( array $query, bool $attempted = true ): self {
		return new self( null, 0, false, false, '', $query, '', $attempted, self::CACHE_NONE, 0, true );
	}

	/**
	 * DATA, EMPTY, PENDING or ERROR. PENDING needs the flag and no table; a table always decides DATA or EMPTY, and a null table without the flag is always ERROR, as before.
	 */
	public function state(): string {
		if ( null === $this->table ) {
			return $this->pending ? self::PENDING : self::ERROR;
		}

		return $this->table->is_empty() ? self::EMPTY : self::DATA;
	}
}
