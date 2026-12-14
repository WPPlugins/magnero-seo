<?php
/**
 * The bounded history of what was sent.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * One immutable, versioned document of its own: a short list of what each send came to. A row is numbers and fixed words only: the Unix time, the
 * kind (what came of it), the HTTP status (0 when none arrived), how many URLs, which try it was, a fixed word that says why, and whether a run of
 * the schedule or a person started it. No key, no address, no page ID, no body or header of an answer, no person and no visitor is ever in it. The
 * list keeps at most Limits::HISTORY_ROWS rows and nothing older than Limits::HISTORY_DAYS days: an append drops what is past either bound, the
 * oldest first, and a person can clear it. A received notification is only that: the service took it; nothing says it was crawled or indexed.
 */
final class History {

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const NEWER   = 'newer';
	public const INVALID = 'invalid';

	/**
	 * What a send came to: the service took the URLs (200), took them and checks the key later (202), a failure that will be tried again, a
	 * failure that ended the batch, sending was stopped, or no page of the batch was left to send.
	 */
	public const RECEIVED  = 'received';
	public const VERIFYING = 'verifying';
	public const RETRY     = 'retry';
	public const FAILED    = 'failed';
	public const BLOCKED   = 'blocked';
	public const SKIPPED   = 'skipped';

	public const KINDS = array( self::RECEIVED, self::VERIFYING, self::RETRY, self::FAILED, self::BLOCKED, self::SKIPPED );

	/**
	 * Who started the run.
	 */
	public const CRON   = 'cron';
	public const MANUAL = 'manual';

	/**
	 * The largest counter value.
	 */
	private const MAX_COUNT = 2147483647;

	/**
	 * Creates the history from checked values.
	 *
	 * @param int                                                                          $revision The revision.
	 * @param list<array{t: int, k: string, s: int, n: int, a: int, c: string, o: string}> $rows The rows, oldest first.
	 */
	private function __construct( public readonly int $revision, public readonly array $rows ) {
	}

	/**
	 * An empty history.
	 */
	public static function defaults(): self {
		return new self( 0, array() );
	}

	/**
	 * What a stored value is for this version.
	 *
	 * @param mixed $stored The stored value, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $stored ): string {
		if ( null === $stored ) {
			return self::ABSENT;
		}

		if ( ! is_array( $stored ) || ! isset( $stored['version'] ) || ! is_int( $stored['version'] ) || $stored['version'] < 1 ) {
			return self::INVALID;
		}

		if ( $stored['version'] > self::VERSION ) {
			return self::NEWER;
		}

		return null === self::from_stored( $stored ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'rows' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		$revision = $stored['revision'];
		$rows     = $stored['rows'];

		if ( ! is_int( $revision ) || $revision < 0 || $revision > self::MAX_COUNT || ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > Limits::HISTORY_ROWS ) {
			return null;
		}

		$clean = array();

		foreach ( $rows as $row ) {
			$read = self::row_of( $row );

			if ( null === $read ) {
				return null;
			}

			$clean[] = $read;
		}

		return new self( $revision, $clean );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, rows: list<array{t: int, k: string, s: int, n: int, a: int, c: string, o: string}>}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'rows'     => $this->rows,
		);
	}

	/**
	 * With one more row, and without what is past either bound. A row that is not exactly of the fixed shape is not added.
	 *
	 * @param int    $time   The Unix time of the send.
	 * @param string $kind   One of KINDS.
	 * @param int    $status The HTTP status, 0 when none arrived.
	 * @param int    $urls   How many URLs the send named.
	 * @param int    $attempt Which try it was, from 1.
	 * @param string $code    The fixed word that says why.
	 * @param string $origin  CRON or MANUAL.
	 * @param int    $now     The Unix time now (what is older than the retention goes).
	 */
	public function with_row( int $time, string $kind, int $status, int $urls, int $attempt, string $code, string $origin, int $now ): self {
		$row = self::row_of(
			array(
				't' => $time,
				'k' => $kind,
				's' => $status,
				'n' => $urls,
				'a' => $attempt,
				'c' => $code,
				'o' => $origin,
			)
		);

		$rows = $this->rows;

		if ( null !== $row ) {
			$rows[] = $row;
		}

		return new self( min( self::MAX_COUNT, $this->revision + 1 ), self::bounded( $rows, $now ) );
	}

	/**
	 * Without the rows that are past either bound, when there are any (the same list otherwise, same revision).
	 *
	 * @param int $now The Unix time now.
	 */
	public function pruned( int $now ): self {
		$rows = self::bounded( $this->rows, $now );

		return $rows === $this->rows ? $this : new self( min( self::MAX_COUNT, $this->revision + 1 ), $rows );
	}

	/**
	 * Without any row.
	 */
	public function cleared(): self {
		return new self( min( self::MAX_COUNT, $this->revision + 1 ), array() );
	}

	/**
	 * One page of rows, newest first.
	 *
	 * @param int $page The page, from 1.
	 * @param int $size Rows a page.
	 * @return list<array{t: int, k: string, s: int, n: int, a: int, c: string, o: string}>
	 */
	public function page( int $page, int $size ): array {
		return array_slice( array_reverse( $this->rows ), max( 0, $page - 1 ) * max( 1, $size ), max( 1, $size ) );
	}

	/**
	 * The newest row, null when there is none.
	 *
	 * @return array{t: int, k: string, s: int, n: int, a: int, c: string, o: string}|null
	 */
	public function latest(): ?array {
		return array() === $this->rows ? null : $this->rows[ count( $this->rows ) - 1 ];
	}

	/**
	 * The rows within both bounds: nothing older than the retention, and at most the newest HISTORY_ROWS.
	 *
	 * @param list<array{t: int, k: string, s: int, n: int, a: int, c: string, o: string}> $rows The rows, oldest first.
	 * @param int                                                                          $now  The Unix time now.
	 * @return list<array{t: int, k: string, s: int, n: int, a: int, c: string, o: string}>
	 */
	private static function bounded( array $rows, int $now ): array {
		$oldest = $now - Limits::HISTORY_DAYS * 86400;
		$kept   = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['t'] >= $oldest ) );

		return count( $kept ) > Limits::HISTORY_ROWS ? array_slice( $kept, -Limits::HISTORY_ROWS ) : $kept;
	}

	/**
	 * Reads one row: exactly the seven fields of the fixed shape, or null.
	 *
	 * @param mixed $row The row.
	 * @return array{t: int, k: string, s: int, n: int, a: int, c: string, o: string}|null
	 */
	private static function row_of( mixed $row ): ?array {
		if ( ! is_array( $row ) || array( 't', 'k', 's', 'n', 'a', 'c', 'o' ) !== array_keys( $row ) ) {
			return null;
		}

		if ( ! is_int( $row['t'] ) || $row['t'] < 0 || ! is_string( $row['k'] ) || ! in_array( $row['k'], self::KINDS, true ) ) {
			return null;
		}

		if ( ! is_int( $row['s'] ) || $row['s'] < 0 || $row['s'] > 999 || ! is_int( $row['n'] ) || $row['n'] < 0 || $row['n'] > Limits::MAX_PENDING || ! is_int( $row['a'] ) || $row['a'] < 0 || $row['a'] > 1000 ) {
			return null;
		}

		if ( ! is_string( $row['c'] ) || 1 !== preg_match( '/\A[a-z0-9_]{0,40}\z/', $row['c'] ) || ! is_string( $row['o'] ) || ! in_array( $row['o'], array( self::CRON, self::MANUAL ), true ) ) {
			return null;
		}

		return array(
			't' => $row['t'],
			'k' => $row['k'],
			's' => $row['s'],
			'n' => $row['n'],
			'a' => $row['a'],
			'c' => $row['c'],
			'o' => $row['o'],
		);
	}
}
