<?php
/**
 * The history of the results of the link checker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * One immutable, versioned document of its own: what was found for every link of every source that was checked. One row per source post and target address
 * (the row identifier is the post ID, a dot and the 16-character key of the address), so a recheck replaces the row in place. A row holds only fixed words,
 * numbers and addresses that were already in the content of the site: never a body, a header or a message of the other server.
 *
 *  - p, k: the source post and the key of the target address (Target::key()); u: the address that was asked, at most Limits::URL_BYTES bytes, without its
 *    fragment; fr: the fragment of the link as written (display only, never sent), at most Limits::FRAGMENT_CHARS characters.
 *  - sh: the hash of the source (permalink and content) when the link was found. A result for another hash is outdated; the redirect action refuses it.
 *  - i: 1 when the target is on this site, 0 otherwise (only an internal address is offered to the redirect action).
 *  - cl, rs: the category and the reason (Reason); st: the HTTP status that decided it, 0 when there was none; at: when it was checked (Unix time).
 *  - ch: the redirect chain: every request of it in order (at most Limits::HOPS redirects and the answer that ended it), each the status, the address (at
 *    most Limits::HOP_URL_CHARS characters, with a secret query left out) and the key of the address; fu: the final address of a chain (at most
 *    Limits::FINAL_URL_CHARS characters), an empty text when there is no chain.
 *  - ig: 1 when a person chose to ignore the row; rd: the ID of the redirect rule that was created from it, 0 for none.
 *
 * At most Limits::RESULT_ROWS rows; a row older than Limits::RESULT_DAYS days is dropped when the table is written (counted as expired). When a new row does
 * not fit, the oldest row that is not ignored and was fine is dropped first, then the oldest row that is not ignored (counted as evicted); when only ignored
 * rows are left the new row is refused (the outcome "full"). The queue admits a candidate only while a row is free for it, so this is a safety net, not the
 * usual path. Pure: no clock (the time is an argument).
 */
final class ResultState implements Document {

	use Versioned;

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The outcomes of with_row().
	 */
	public const ADDED    = 'added';
	public const REPLACED = 'replaced';
	public const FULL     = 'full';

	/**
	 * The largest counter value.
	 */
	private const MAX_COUNT = 2000000000;

	/**
	 * The keys of a row, in their stored order.
	 */
	private const ROW_KEYS = array( 'p', 'k', 'u', 'fr', 'sh', 'i', 'cl', 'rs', 'st', 'at', 'ch', 'fu', 'ig', 'rd' );

	/**
	 * Creates the state from checked values.
	 *
	 * @param int                                 $revision The revision, counting every change.
	 * @param array<string, array<string, mixed>> $rows     The rows by identifier.
	 * @param int                                 $checked  Results written over the lifetime.
	 * @param int                                 $evicted  Rows dropped to make room, over the lifetime.
	 * @param int                                 $expired  Rows dropped for age, over the lifetime.
	 */
	private function __construct(
		public readonly int $revision,
		public readonly array $rows,
		public readonly int $checked,
		public readonly int $evicted,
		public readonly int $expired,
	) {
	}

	/**
	 * An empty history.
	 */
	public static function defaults(): self {
		return new self( 0, array(), 0, 0, 0 );
	}

	/**
	 * The identifier of a row.
	 *
	 * @param int    $post_id The source post.
	 * @param string $key     The key of the target address.
	 */
	public static function rid( int $post_id, string $key ): string {
		return $post_id . '.' . $key;
	}

	/**
	 * The post and the key of a row identifier, null when it is not exactly one.
	 *
	 * @param mixed $rid The identifier.
	 * @return array{0: int, 1: string}|null
	 */
	public static function parse_rid( mixed $rid ): ?array {
		if ( ! is_string( $rid ) || 1 !== preg_match( '/\A([1-9][0-9]{0,14})\.([0-9a-f]{16})\z/D', $rid, $found ) ) {
			return null;
		}

		return array( (int) $found[1], $found[2] );
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'rows', 'checked', 'evicted', 'expired' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		foreach ( array( 'revision', 'checked', 'evicted', 'expired' ) as $counter ) {
			if ( ! is_int( $stored[ $counter ] ) || $stored[ $counter ] < 0 || $stored[ $counter ] > self::MAX_COUNT ) {
				return null;
			}
		}

		if ( ! is_array( $stored['rows'] ) || count( $stored['rows'] ) > Limits::RESULT_ROWS ) {
			return null;
		}

		$rows = array();

		foreach ( $stored['rows'] as $rid => $row ) {
			$checked = self::row_of( (string) $rid, $row );

			if ( null === $checked ) {
				return null;
			}

			$rows[ (string) $rid ] = $checked;
		}

		return new self( $stored['revision'], $rows, $stored['checked'], $stored['evicted'], $stored['expired'] );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, rows: array<string, array<string, mixed>>, checked: int, evicted: int, expired: int}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'rows'     => $this->rows,
			'checked'  => $this->checked,
			'evicted'  => $this->evicted,
			'expired'  => $this->expired,
		);
	}

	/**
	 * Builds a row from its parts, cutting what is too long for the stored form.
	 *
	 * @param int                                       $post_id   The source post.
	 * @param string                                    $key       The key of the target address.
	 * @param string                                    $url       The address that was asked.
	 * @param string                                    $fragment  The fragment as written.
	 * @param string                                    $hash      The hash of the source.
	 * @param bool                                      $internal  Whether the target is on this site.
	 * @param string                                    $category  The category.
	 * @param string                                    $reason    The reason.
	 * @param int                                       $status    The HTTP status that decided it, 0 for none.
	 * @param int                                       $at        When it was checked.
	 * @param list<array{0: int, 1: string, 2: string}> $chain     The requests of a redirect chain: status, address and key of each.
	 * @param string                                    $final_url The final address of a chain.
	 * @return array<string, mixed>
	 */
	public static function make_row( int $post_id, string $key, string $url, string $fragment, string $hash, bool $internal, string $category, string $reason, int $status, int $at, array $chain = array(), string $final_url = '' ): array {
		$hops = array();

		foreach ( array_slice( $chain, 0, Limits::HOPS + 1 ) as $hop ) {
			$hops[] = array( max( 0, min( 599, $hop[0] ) ), self::cut( $hop[1], Limits::HOP_URL_CHARS ), $hop[2] );
		}

		return array(
			'p'  => $post_id,
			'k'  => $key,
			'u'  => $url,
			'fr' => self::cut( $fragment, Limits::FRAGMENT_CHARS ),
			'sh' => $hash,
			'i'  => $internal ? 1 : 0,
			'cl' => $category,
			'rs' => $reason,
			'st' => max( 0, min( 599, $status ) ),
			'at' => max( 0, $at ),
			'ch' => $hops,
			'fu' => self::cut( $final_url, Limits::FINAL_URL_CHARS ),
			'ig' => 0,
			'rd' => 0,
		);
	}

	/**
	 * How many rows there are.
	 */
	public function count(): int {
		return count( $this->rows );
	}

	/**
	 * How many more rows fit.
	 */
	public function free(): int {
		return max( 0, Limits::RESULT_ROWS - count( $this->rows ) );
	}

	/**
	 * One row, null when there is none.
	 *
	 * @param string $rid The identifier.
	 * @return array<string, mixed>|null
	 */
	public function row( string $rid ): ?array {
		return $this->rows[ $rid ] ?? null;
	}

	/**
	 * The identifiers of the rows as a set, for the queue's admission check.
	 *
	 * @return array<string, true>
	 */
	public function rid_set(): array {
		return array_fill_keys( array_keys( $this->rows ), true );
	}

	/**
	 * The identifiers, newest check first (equal times by identifier).
	 *
	 * @return list<string>
	 */
	public function newest_first(): array {
		$rids = array_keys( $this->rows );

		usort(
			$rids,
			function ( string $a, string $b ): int {
				$order = $this->rows[ $b ]['at'] <=> $this->rows[ $a ]['at'];

				return 0 !== $order ? $order : strcmp( $a, $b );
			}
		);

		return $rids;
	}

	/**
	 * The most recent row for an address (by key) that was checked at most Limits::REUSE_SECONDS ago and whose answer is final enough to share (fine,
	 * redirecting, broken or restricted; never "unavailable", "throttled" or "not checked", which depend on the moment). Null when there is none.
	 *
	 * @param string $key The key of the address.
	 * @param int    $now The Unix time.
	 * @return array<string, mixed>|null
	 */
	public function reusable( string $key, int $now ): ?array {
		$best = null;

		foreach ( $this->rows as $row ) {
			if ( $row['k'] !== $key || $row['at'] < $now - Limits::REUSE_SECONDS || ! in_array( $row['cl'], array( Reason::OK, Reason::REDIRECT, Reason::BROKEN, Reason::RESTRICTED ), true ) ) {
				continue;
			}

			if ( null === $best || $row['at'] > $best['at'] ) {
				$best = $row;
			}
		}

		return $best;
	}

	/**
	 * The rows counted by category (the ignored ones apart), for the status.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		$counts = array_fill_keys( Reason::CATEGORIES, 0 );
		$ignore = 0;

		foreach ( $this->rows as $row ) {
			if ( 1 === $row['ig'] ) {
				++$ignore;

				continue;
			}

			++$counts[ $row['cl'] ];
		}

		$counts['ignored'] = $ignore;

		return $counts;
	}

	/**
	 * Writes a row: a new one, or the replacement of the row of the same identifier (the ignore mark and the redirect rule of the old row are kept). Rows
	 * older than the retention go first. A new row that does not fit makes room as the class comment says; when it cannot, nothing is written and the
	 * outcome is FULL.
	 *
	 * @param array<string, mixed> $row The row (see make_row()).
	 * @param int                  $now The Unix time.
	 * @return array{state: self, outcome: string}
	 */
	public function with_row( array $row, int $now ): array {
		$base = $this->expired_before( $now );
		$rid  = self::rid( (int) $row['p'], (string) $row['k'] );
		$rows = $base->rows;
		$old  = $rows[ $rid ] ?? null;
		$lost = 0;

		if ( null !== $old ) {
			$row['ig'] = $old['ig'];
			$row['rd'] = $old['rd'];

			unset( $rows[ $rid ] );

			// The newest row is the last one stored; a replaced row moves to the end like a new one.
			$rows[ $rid ] = $row;

			return array(
				'state'   => new self( min( self::MAX_COUNT, $this->revision + 1 ), $rows, min( self::MAX_COUNT, $this->checked + 1 ), $this->evicted, $base->expired ),
				'outcome' => self::REPLACED,
			);
		}

		$size = count( $rows );

		while ( $size >= Limits::RESULT_ROWS ) {
			$victim = self::victim( $rows );

			if ( null === $victim ) {
				return array(
					'state'   => $this,
					'outcome' => self::FULL,
				);
			}

			unset( $rows[ $victim ] );
			--$size;
			++$lost;
		}

		$rows[ $rid ] = $row;

		return array(
			'state'   => new self( min( self::MAX_COUNT, $this->revision + 1 ), $rows, min( self::MAX_COUNT, $this->checked + 1 ), min( self::MAX_COUNT, $this->evicted + $lost ), $base->expired ),
			'outcome' => self::ADDED,
		);
	}

	/**
	 * Marks rows as ignored or not ignored.
	 *
	 * @param array<int, string> $rids    The identifiers.
	 * @param bool               $ignored Whether the rows are ignored.
	 * @phpstan-param list<string> $rids
	 * @return array{state: self, changed: int, missing: int} How many rows changed, how many named no row.
	 */
	public function with_ignored( array $rids, bool $ignored ): array {
		$rows    = $this->rows;
		$changed = 0;
		$missing = 0;

		foreach ( $rids as $rid ) {
			if ( ! isset( $rows[ $rid ] ) ) {
				++$missing;

				continue;
			}

			if ( ( 1 === $rows[ $rid ]['ig'] ) !== $ignored ) {
				$rows[ $rid ]['ig'] = $ignored ? 1 : 0;
				++$changed;
			}
		}

		return array(
			'state'   => 0 === $changed ? $this : $this->changed( $rows ),
			'changed' => $changed,
			'missing' => $missing,
		);
	}

	/**
	 * Notes the redirect rule that was created from a row.
	 *
	 * @param string $rid     The identifier.
	 * @param int    $rule_id The ID of the rule.
	 */
	public function with_rule( string $rid, int $rule_id ): ?self {
		if ( ! isset( $this->rows[ $rid ] ) || $rule_id < 1 ) {
			return null;
		}

		$rows               = $this->rows;
		$rows[ $rid ]['rd'] = $rule_id;

		return $this->changed( $rows );
	}

	/**
	 * Every row removed (the lifetime counters stay).
	 */
	public function cleared(): self {
		return new self( min( self::MAX_COUNT, $this->revision + 1 ), array(), $this->checked, $this->evicted, $this->expired );
	}

	/**
	 * The history without the rows that are older than Limits::RESULT_DAYS days; the dropped rows are counted.
	 *
	 * @param int $now The Unix time.
	 */
	public function expired_before( int $now ): self {
		$limit = $now - Limits::RESULT_DAYS * 86400;
		$rows  = array();
		$gone  = 0;

		foreach ( $this->rows as $rid => $row ) {
			if ( $row['at'] < $limit ) {
				++$gone;

				continue;
			}

			$rows[ $rid ] = $row;
		}

		return 0 === $gone ? $this : new self( min( self::MAX_COUNT, $this->revision + 1 ), $rows, $this->checked, $this->evicted, min( self::MAX_COUNT, $this->expired + $gone ) );
	}

	/**
	 * A copy with the rows replaced and the revision raised.
	 *
	 * @param array<string, array<string, mixed>> $rows The rows.
	 */
	private function changed( array $rows ): self {
		return new self( min( self::MAX_COUNT, $this->revision + 1 ), $rows, $this->checked, $this->evicted, $this->expired );
	}

	/**
	 * The row to drop to make room: the oldest one that is not ignored and was fine (ok or redirecting), else the oldest one that is not ignored; null when
	 * every row is ignored.
	 *
	 * @param array<string, array<string, mixed>> $rows The rows.
	 */
	private static function victim( array $rows ): ?string {
		$victim = null;
		$rank   = array( 2, 0 );

		foreach ( $rows as $rid => $row ) {
			if ( 1 === $row['ig'] ) {
				continue;
			}

			$candidate = array( in_array( $row['cl'], array( Reason::OK, Reason::REDIRECT ), true ) ? 0 : 1, $row['at'] );

			if ( null === $victim || $candidate < $rank ) {
				$victim = (string) $rid;
				$rank   = $candidate;
			}
		}

		return $victim;
	}

	/**
	 * A text cut to a number of characters.
	 *
	 * @param string $text  The text.
	 * @param int    $chars The most characters.
	 */
	private static function cut( string $text, int $chars ): string {
		return mb_check_encoding( $text, 'UTF-8' ) ? mb_substr( $text, 0, $chars, 'UTF-8' ) : '';
	}

	/**
	 * Reads one stored row strictly.
	 *
	 * @param string $rid The identifier the row is stored under.
	 * @param mixed  $row The stored value.
	 * @return array<string, mixed>|null
	 */
	private static function row_of( string $rid, mixed $row ): ?array {
		if ( ! is_array( $row ) || self::ROW_KEYS !== array_keys( $row ) ) {
			return null;
		}

		if ( ! is_int( $row['p'] ) || $row['p'] < 1 || ! is_string( $row['k'] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $row['k'] ) || self::rid( $row['p'], $row['k'] ) !== $rid ) {
			return null;
		}

		if ( ! is_string( $row['u'] ) || strlen( $row['u'] ) < 8 || strlen( $row['u'] ) > Limits::URL_BYTES || 1 !== preg_match( '#\Ahttps?://#', $row['u'] ) ) {
			return null;
		}

		if ( ! is_string( $row['fr'] ) || mb_strlen( $row['fr'], 'UTF-8' ) > Limits::FRAGMENT_CHARS || ! is_string( $row['sh'] ) || 1 !== preg_match( '/\A[0-9a-f]{20}\z/', $row['sh'] ) ) {
			return null;
		}

		if ( ! in_array( $row['i'], array( 0, 1 ), true ) || ! in_array( $row['ig'], array( 0, 1 ), true ) || ! Reason::is_category( $row['cl'] ) || ! Reason::is_word( $row['rs'] ) ) {
			return null;
		}

		if ( ! is_int( $row['st'] ) || $row['st'] < 0 || $row['st'] > 599 || ! is_int( $row['at'] ) || $row['at'] < 0 || ! is_int( $row['rd'] ) || $row['rd'] < 0 ) {
			return null;
		}

		if ( ! is_string( $row['fu'] ) || mb_strlen( $row['fu'], 'UTF-8' ) > Limits::FINAL_URL_CHARS || ! is_array( $row['ch'] ) || ! array_is_list( $row['ch'] ) || count( $row['ch'] ) > Limits::HOPS + 1 ) {
			return null;
		}

		$hops = array();

		foreach ( $row['ch'] as $hop ) {
			if ( ! is_array( $hop ) || 3 !== count( $hop ) || ! array_is_list( $hop ) || ! is_int( $hop[0] ) || $hop[0] < 0 || $hop[0] > 599 || ! is_string( $hop[1] ) || mb_strlen( $hop[1], 'UTF-8' ) > Limits::HOP_URL_CHARS || ! is_string( $hop[2] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $hop[2] ) ) {
				return null;
			}

			$hops[] = array( $hop[0], $hop[1], $hop[2] );
		}

		return array(
			'p'  => $row['p'],
			'k'  => $row['k'],
			'u'  => $row['u'],
			'fr' => $row['fr'],
			'sh' => $row['sh'],
			'i'  => $row['i'],
			'cl' => $row['cl'],
			'rs' => $row['rs'],
			'st' => $row['st'],
			'at' => $row['at'],
			'ch' => $hops,
			'fu' => $row['fu'],
			'ig' => $row['ig'],
			'rd' => $row['rd'],
		);
	}
}
