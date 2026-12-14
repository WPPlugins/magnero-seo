<?php
/**
 * The proof that a statement really ran and that its answer is its own: what turns "no rows came back" into a fact, or into "unknown".
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

/**
 * WHY. wpdb answers a read with the rows of the LAST statement it ran. Three things can make that a lie, and none of them leaves an error behind:
 *
 *  - a filter on "query" that returns an empty text makes wpdb::query() return BEFORE it resets the previous result, so get_results() hands back the rows of the
 *    statement BEFORE this one, with no error;
 *  - the same filter (or any layer between the code and the database) can make a statement that did not run look like one that ran and found nothing;
 *  - an error text that is empty only says that the statement that set it did not fail: it is not evidence about this one.
 *
 * Reading "no rows" as "there is no row" in such a case drops a write that did happen from a journal, ends a scan early as if it were complete, or lets a copy
 * of a source stand in for a table that was never read. So an authoritative read of this module never trusts an empty answer.
 *
 * HOW. Every such statement is built so that it ALWAYS returns at least one row when it has run, and so that every row it returns carries a token that only this
 * call knows: the statement selects the token as the column "proof", and it is a LEFT JOIN of a one-row constant table with the table that is asked about, so
 * that "nothing matches" is ONE row that has the token and NULL in every column of the table, and "something matches" is the matching rows, each with the token.
 * An aggregate (a COUNT) is one row by itself and carries the token as a constant. Before the statement the connection is reset (wpdb::flush(): the last result,
 * the last error and the counters), so nothing of an earlier statement can be read as this one's.
 *
 * WHAT IT PROVES. The answer is accepted only when there is no error, the rows are an array, there is at least one row, and EVERY row has the token of this call.
 * An empty answer (a statement that did not run, or whose answer was swallowed), a stale answer (rows of another statement, which cannot carry the token) and a
 * mixed one are "not proven", and the caller says "unknown", never "absent". A proven answer whose single row has NULL in the key column is a proven absence.
 * The shape of every row is then checked by the caller strictly (a numeric ID that is the one asked for, a key that is the exact key, a state word of the
 * statement's own); a row that is not of that shape makes the whole answer unknown.
 */
final class Proof {

	/**
	 * A token for one statement: 16 random hex digits (64 bits), never reused.
	 */
	public static function token(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	/**
	 * Resets the last result, the last error and the counters of the connection right before an authoritative statement.
	 */
	public static function begin(): void {
		global $wpdb;

		$wpdb->flush();
	}

	/**
	 * The rows of an answer that carried the proof, or null when the answer is not proven (see the class comment).
	 *
	 * @param mixed  $rows  What get_results() returned (ARRAY_A).
	 * @param string $token The token the statement selected as "proof".
	 * @return list<array<string, mixed>>|null
	 */
	public static function rows( mixed $rows, string $token ): ?array {
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) || array() === $rows ) {
			return null;
		}

		$out = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ( $row['proof'] ?? null ) !== $token ) {
				return null;
			}

			$out[] = $row;
		}

		return $out;
	}

	/**
	 * Whether a value that came back from the database is a whole number: digits only as text (no sign, no leading zero, at most 19 digits), or an integer that the
	 * driver already made a number of.
	 *
	 * @param mixed $value The value.
	 */
	public static function is_id( mixed $value ): bool {
		if ( is_int( $value ) ) {
			return $value >= 0;
		}

		return is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,18})$/D', $value );
	}

	/**
	 * Whether a row is the row that a LEFT JOIN makes when nothing matches: its key column is NULL.
	 *
	 * @param array<string, mixed> $row The row.
	 * @param string               $key The key column.
	 */
	public static function is_miss( array $row, string $key ): bool {
		return array_key_exists( $key, $row ) && null === $row[ $key ];
	}
}
