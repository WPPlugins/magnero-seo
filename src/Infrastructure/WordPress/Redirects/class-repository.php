<?php
/**
 * Bounded persistence and request matching of the redirect rules of one site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use InvalidArgumentException;
use MagneroSEO\Domain\Migration\Checkpoint;
use MagneroSEO\Domain\Redirects\ListQuery;
use MagneroSEO\Domain\Redirects\MatchResult;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Rule;
use MagneroSEO\Domain\Redirects\RuleCodec;
use MagneroSEO\Domain\Redirects\RuleMatcher;
use MagneroSEO\Domain\Redirects\Schedule;
use wpdb;

/**
 * Reads and writes the rule rows of the redirect table of one site, and answers which rule applies to a request, with bounded
 * work. It is an internal, trusted backend: it checks nothing about the user (a capability and a nonce belong to the controller
 * that calls it), it is not a REST route, it hooks nothing, and it makes no redirect and no hit on its own.
 *
 * Gate. Every public operation first reads the schema marker through the collaborator it was given and goes on only when the
 * marker is readable and CURRENT (schema version 2). An absent, older, newer or unreadable marker is the outcome "schema" with the
 * marker state word, before the product table is read or written, and nothing is repaired or created: the installer is the only
 * thing that repairs. The table name is the one Tables::names() gives for the wpdb it was given (the blog prefix of a network
 * site); no other code names a table.
 *
 * Outcomes. No exception leaves a public method: every method answers with an array whose "status" is a fixed word: ok; schema (the
 * marker is not current); invalid_input (an argument is not valid: an id that is not a canonical positive whole number within
 * PHP_INT_MAX, a time that is not an exact UTC "Y-m-d H:i:s", a limit outside 1 to 100); not_found (no row of that id);
 * duplicate (another row already holds the identity of the rule, so nothing was written); corrupt (a stored row is not valid:
 * a field, the schedule, the counters, the timestamps, the id or the stored hash); database (the database refused a statement
 * or answered something unexpected); candidate_budget (more candidate rules than a request may read); conflict (a conditional write
 * found the row changed since it was read: nothing was written). The words carry no SQL, no
 * database error text and no row. Nothing is logged or printed. Every statement is prepared, with the table name as an identifier
 * placeholder and every value as a placeholder; the fields come from RuleCodec, which never lets more than its byte caps through,
 * and nothing is truncated or cut to fit.
 *
 * A stored row is trusted only after it decodes: RuleCodec::decode() (every field, the canonical source, the identity against the
 * stored hash), Schedule (null or exact valid bounds, the start before the end), canonical unsigned counters and valid
 * timestamps. A row that does not decode is "corrupt": it is never defaulted, converted, repaired or left out so that another rule
 * wins instead. An index lookup or a hash that equals a key authorizes nothing by itself.
 *
 * Operations and their work (statements on the product table; the marker is read from the options table first):
 *  - create(): one INSERT; one SELECT to tell a duplicate from a failure, only after a refusal. The generated id is judged before
 *    any cast; one that is not a positive whole number within PHP_INT_MAX (an unsigned BIGINT above it, say) is "database" with no
 *    id, although the row is already inserted: nothing is rolled back and nothing is deleted by a guessed id.
 *  - update(): one UPDATE by id of the rule fields, the schedule and updated_at only (created_at, hits and last_hit_at are not
 *    in the statement, so they are kept); one SELECT only after a refusal (duplicate or failure) or when no row was changed.
 *  - get(), delete(): one statement by id.
 *  - update_if(), delete_if(): the same statements, conditioned on the whole definition that was read (see below); one SELECT only when no row was changed.
 *  - page(): one SELECT by keyset (id greater than the last id, ascending) of at most limit + 1 rows, limit 1 to 100; no COUNT and
 *    no query without a LIMIT.
 *  - query(): the same page with the filters, the order and the keyset cursor of a ListQuery (search, status, match type, state, usage,
 *    last hit, six orders): one SELECT of at most limit + 1 rows, limit 1 to 100, no COUNT, no query without a LIMIT, every value a
 *    placeholder. The table has indexes for the identity and for the enabled flag only, so a search or an order other than by id reads
 *    the rows that qualify and sorts them for each page: the work grows with the size of the table (it has no row limit), and that is the
 *    cost of the filter, never of the plain list.
 *  - match(): at most two SELECTs and no write. First the exact candidates: the at most eight identity keys of the request
 *    (four query modes by two case flags, see exact_keys()) are looked up by the unique index (source_hash and match_type), enabled
 *    and in force, id ascending, at most eight rows. When the matcher decides on them (a match, an invalid destination) no
 *    other rule is read. Otherwise one SQL statement unions the enabled = 1 and enabled > 1 nonexact candidates using enabled_match. Each
 *    branch and the combined result are id ascending, LIMIT MAX_NONEXACT_CANDIDATES + 1. Missing required index is a
 *    database refusal; lookup never repairs it. Branch sorting can still grow with nonexact rules, not exact rules.
 *    The outer result keeps the globally first ids: if that many came back the outcome is candidate_budget and no rule is
 *    chosen, never the first 500 of them. RuleMatcher keeps its own budget of 100 regex rules for the set it is given.
 *  - record_hit(): one UPDATE that adds one to the counter and sets the time, which saturates at the largest unsigned BIGINT
 *    and never evaluates an overflow; one SELECT only when no row was changed.
 *
 * Conditional writes. A caller that decided on a row it read (the automatic redirects: "this rule is still the one I made") must not write over what somebody
 * decided after the read, and between the read and the write there is a moment another request can use. update_if() and delete_if() therefore put the whole
 * definition of the rule into the statement itself: the identity, the match type, the source, the target, the status, the switch, the query, the query mode, the
 * case flag and both bounds of the schedule, each compared as the database holds it (the text columns on their bytes, because the collation of the table reads a
 * capital letter or a trailing space as the same text; the bounds null safe). The counters and the times of the traffic (hits, last_hit_at, updated_at, created_at)
 * are not part of the definition: a hit that lands in between does not make the rule somebody else's. A statement that changed no row is told apart by one read:
 * the row is gone (not_found), it holds what was asked for already (ok), or it holds something else (conflict, nothing was written).
 *
 * Time is never read from a clock: every operation that needs "now" is given it as an exact UTC "Y-m-d H:i:s" text, and the
 * schedule columns hold UTC. The caller decides when a hit is real: record_hit() is a separate call for a later adapter that
 * applied the response, and match() never writes.
 *
 * Not covered here: hooks, redirects, capability checks, caching, a bulk import, a count of the rules, the 404 table.
 *
 * @phpstan-type Stored array{id: int, rule: MatchRule, schedule: Schedule, hits: string, last_hit_at: string|null, created_at: string, updated_at: string}
 * @phpstan-type Outcome array{status: string, marker?: string}
 */
final class Repository {

	public const OK               = 'ok';
	public const SCHEMA           = 'schema';
	public const INVALID_INPUT    = 'invalid_input';
	public const NOT_FOUND        = 'not_found';
	public const DUPLICATE        = 'duplicate';
	public const CORRUPT          = 'corrupt';
	public const DATABASE         = 'database';
	public const CANDIDATE_BUDGET = 'candidate_budget';
	public const CONFLICT         = 'conflict';

	/**
	 * The most rules one page of page() holds.
	 */
	public const MAX_PAGE = 100;

	/**
	 * The most candidate rules of the other match types that match() reads for one request; one more is read to know that there
	 * are too many.
	 */
	public const MAX_NONEXACT_CANDIDATES = 500;

	/**
	 * The most identity keys of exact rules that match() looks up: four query modes by two case flags.
	 */
	public const MAX_EXACT_KEYS = 8;

	/**
	 * The largest value of an unsigned BIGINT column, the ceiling of a hit counter.
	 */
	public const MAX_HITS = '18446744073709551615';

	/**
	 * The largest id this class accepts: PHP_INT_MAX, as text.
	 */
	private const MAX_ID = '9223372036854775807';

	/**
	 * The columns of a row that is decoded, as the statements of query() select them.
	 */
	private const COLUMNS = 'id, match_type, source, source_hash, target, status_code, enabled, starts_at, ends_at, hits, last_hit_at, created_at, updated_at, source_query, query_mode, ignore_case';

	/**
	 * The length of a day in seconds, for the window of the last hit (the class needs no WordPress constant).
	 */
	private const SECONDS_PER_DAY = 86400;

	/**
	 * The database object whose prefix names the table (the global $wpdb for the current site).
	 *
	 * @var wpdb
	 */
	private readonly object $db;

	/**
	 * Builds a repository.
	 *
	 * @param wpdb               $db     Database object whose prefix names the table (Tables::names()).
	 * @param SchemaVersionStore $marker The schema marker collaborator; a fixture passes one with another option name.
	 */
	public function __construct( wpdb $db, private readonly SchemaVersionStore $marker ) {
		$this->db = $db;
	}

	/**
	 * A repository for the current site with the product's own marker.
	 */
	public static function for_current_site(): self {
		global $wpdb;

		return new self( $wpdb, new SchemaVersionStore() );
	}

	/**
	 * Stores a new rule.
	 *
	 * @param MatchRule $rule     The rule.
	 * @param Schedule  $schedule The time window.
	 * @param mixed     $now      The current time: an exact UTC "Y-m-d H:i:s" text; it becomes created_at and updated_at.
	 * @return array{status: string, marker?: string, id: int|null} The id of the new row on ok.
	 */
	public function create( MatchRule $rule, Schedule $schedule, mixed $now ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge( $table, array( 'id' => null ) );
		}

		return $this->do_create( $table, $rule, $schedule, $now );
	}

	/**
	 * Replaces the rule and the schedule of a row, keeping its created_at, hits and last_hit_at.
	 *
	 * @param mixed     $id       The id of the row: a positive whole number within PHP_INT_MAX, as an int or a canonical decimal text.
	 * @param MatchRule $rule     The rule.
	 * @param Schedule  $schedule The time window.
	 * @param mixed     $now      The current time: an exact UTC "Y-m-d H:i:s" text; it becomes updated_at.
	 * @return Outcome
	 */
	public function update( mixed $id, MatchRule $rule, Schedule $schedule, mixed $now ): array {
		$table = $this->gate();

		return is_array( $table ) ? $table : $this->do_update( $table, $id, $rule, $schedule, $now );
	}

	/**
	 * Reads one row.
	 *
	 * @param mixed $id The id of the row (see update()).
	 * @return array{status: string, marker?: string, stored: Stored|null}
	 */
	public function get( mixed $id ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge( $table, array( 'stored' => null ) );
		}

		return $this->do_get( $table, $id );
	}

	/**
	 * Deletes one row.
	 *
	 * @param mixed $id The id of the row (see update()).
	 * @return Outcome
	 */
	public function delete( mixed $id ): array {
		$table = $this->gate();

		return is_array( $table ) ? $table : $this->do_delete( $table, $id );
	}

	/**
	 * Replaces the rule and the schedule of a row only while the row still holds exactly the definition that was read (see "Conditional writes"). A row that was changed meanwhile is left
	 * exactly as it is.
	 *
	 * @param mixed     $id                The id of the row (see update()).
	 * @param MatchRule $expected          The rule the row held when it was read.
	 * @param Schedule  $expected_schedule The time window the row held when it was read.
	 * @param MatchRule $rule              The new rule.
	 * @param Schedule  $schedule          The new time window.
	 * @param mixed     $now               The current time: an exact UTC "Y-m-d H:i:s" text; it becomes updated_at.
	 * @return Outcome ok (written, or the row holds the new definition already), not_found (the row is gone), conflict (the row holds another definition), or one of the words of update().
	 */
	public function update_if( mixed $id, MatchRule $expected, Schedule $expected_schedule, MatchRule $rule, Schedule $schedule, mixed $now ): array {
		$table = $this->gate();

		return is_array( $table ) ? $table : $this->do_update_if( $table, $id, $expected, $expected_schedule, $rule, $schedule, $now );
	}

	/**
	 * Deletes a row only while it still holds exactly the definition that was read (see "Conditional writes"). A row that was changed meanwhile is left exactly as it is.
	 *
	 * @param mixed     $id                The id of the row (see update()).
	 * @param MatchRule $expected          The rule the row held when it was read.
	 * @param Schedule  $expected_schedule The time window the row held when it was read.
	 * @return Outcome ok (deleted), not_found (the row is gone), conflict (the row holds another definition), or one of the words of delete().
	 */
	public function delete_if( mixed $id, MatchRule $expected, Schedule $expected_schedule ): array {
		$table = $this->gate();

		return is_array( $table ) ? $table : $this->do_delete_if( $table, $id, $expected, $expected_schedule );
	}

	/**
	 * One page of rows by keyset: the rows with an id greater than the cursor, ascending, at most limit of them. The page has a
	 * next cursor (the id of its last row) only when there are more rows. A row that is not valid is in the page as its id with
	 * no stored value: it is not skipped, and nothing about it is converted. A row whose id itself is not valid makes the outcome corrupt.
	 *
	 * @param mixed $after_id The cursor: 0 for the first page, else the id of the last row of the page before (a whole number, an int or a canonical decimal text).
	 * @param mixed $limit    How many rows at most, an int from 1 to 100.
	 * @return array{status: string, marker?: string, items: array<int, array{id: int, stored: Stored|null}>, next_after: int|null}
	 */
	public function page( mixed $after_id = 0, mixed $limit = 20 ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge(
				$table,
				array(
					'items'      => array(),
					'next_after' => null,
				)
			);
		}

		return $this->do_page( $table, $after_id, $limit );
	}

	/**
	 * One page of rows that a ListQuery asks for, by keyset: the rows after the cursor of the query in the order of the query, at most limit of them.
	 * The page has a next cursor only when there are more rows. A row that is not valid is in the page as its id with no stored value, as in page().
	 *
	 * @param ListQuery $query The filters, the order and the cursor.
	 * @param mixed     $limit How many rows at most, an int from 1 to MAX_PAGE.
	 * @param mixed     $now   The current time: an exact UTC "Y-m-d H:i:s" text; it decides the states and the window of the last hit.
	 * @return array{status: string, marker?: string, items: array<int, array{id: int, stored: Stored|null}>, next_cursor: string|null}
	 */
	public function query( ListQuery $query, mixed $limit, mixed $now ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge(
				$table,
				array(
					'items'       => array(),
					'next_cursor' => null,
				)
			);
		}

		return $this->do_query( $table, $query, $limit, $now );
	}

	/**
	 * The id of the rule that holds the identity of a rule (its hash and match type), or null when none does: the question "would this rule be a duplicate"
	 * answered without writing. One SELECT by the unique index.
	 *
	 * @param MatchRule $rule The rule.
	 * @return array{status: string, marker?: string, id: int|null}
	 */
	public function identity_id( MatchRule $rule ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge( $table, array( 'id' => null ) );
		}

		$fields = RuleCodec::encode( $rule );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the hash and the type are placeholders.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT id FROM %i WHERE source_hash = %s AND match_type = %s LIMIT 1', $table, $fields['source_hash'], $fields['match_type'] ) );

		if ( null === $rows || count( $rows ) > 1 ) {
			return array(
				'status' => self::DATABASE,
				'id'     => null,
			);
		}

		$id = array() === $rows ? null : self::positive_id( $rows[0]['id'] ?? null );

		return array(
			'status' => array() !== $rows && null === $id ? self::CORRUPT : self::OK,
			'id'     => $id,
		);
	}

	/**
	 * What the table holds, counted once: the rules, and how many of them are in force, waiting for their start, past their end, switched off, and
	 * never hit. One aggregate SELECT over the whole table (a rule table has no row limit, so the work grows with its size): it is for the admin screen
	 * and the management tools, never for a front end request. Hits are cumulative counters, so nothing here is a rate.
	 *
	 * @param mixed $now The current time: an exact UTC "Y-m-d H:i:s" text; it decides the states.
	 * @return array{status: string, marker?: string, counts: array<string, int>|null} The counts by the words total, active, scheduled, expired, disabled and never_hit.
	 */
	public function summary( mixed $now ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge( $table, array( 'counts' => null ) );
		}

		if ( ! is_string( $now ) || ! Schedule::is_timestamp( $now ) ) {
			return array(
				'status' => self::INVALID_INPUT,
				'counts' => null,
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the moment a placeholder.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT COUNT(*) AS total, SUM( enabled > 0 AND ( starts_at IS NULL OR starts_at <= %s ) AND ( ends_at IS NULL OR ends_at > %s ) ) AS active, SUM( enabled > 0 AND starts_at IS NOT NULL AND starts_at > %s ) AS scheduled, SUM( enabled > 0 AND ( starts_at IS NULL OR starts_at <= %s ) AND ends_at IS NOT NULL AND ends_at <= %s ) AS expired, SUM( enabled = 0 ) AS disabled, SUM( hits = 0 ) AS never_hit FROM %i', $now, $now, $now, $now, $now, $table ) );

		if ( null === $rows || 1 !== count( $rows ) ) {
			return array(
				'status' => self::DATABASE,
				'counts' => null,
			);
		}

		$counts = array();

		// SUM() of an empty table is NULL: that is no rule, not a missing answer.
		foreach ( array( 'total', 'active', 'scheduled', 'expired', 'disabled', 'never_hit' ) as $name ) {
			$value = $rows[0][ $name ] ?? null;
			$text  = null === $value && 'total' !== $name ? '0' : self::unsigned( $value );

			if ( null === $text ) {
				return array(
					'status' => self::DATABASE,
					'counts' => null,
				);
			}

			$counts[ $name ] = (int) $text;
		}

		return array(
			'status' => self::OK,
			'counts' => $counts,
		);
	}

	/**
	 * Decides which rule applies to one request, and reads nothing but the candidate rules of it (see the class comment for the
	 * statements): no write, no hit, no clock.
	 *
	 * The answer: status; result, the MatchResult of RuleMatcher over the candidates (null unless the status is ok); rule_id, the id of the row of the
	 * rule that decided the result (a match, an invalid destination, the regex failure of one rule), null for a no match, an invalid request, the
	 * regex budget of the whole set and every status but ok; queries, how many SELECTs of the product table were run (0 to 2); rows, how many rows
	 * they gave. An invalid request is a status ok with an invalid_input result and no database work, as RuleMatcher answers it.
	 *
	 * @param mixed $path  The path of the request, without its query.
	 * @param mixed $query The raw query of the request, without the question mark.
	 * @param mixed $now   The current time: an exact UTC "Y-m-d H:i:s" text; only rules in force at that moment are candidates.
	 * @return array{status: string, marker?: string, result: MatchResult|null, rule_id: int|null, queries: int, rows: int}
	 */
	public function match( mixed $path, mixed $query, mixed $now ): array {
		$table = $this->gate();

		if ( is_array( $table ) ) {
			return array_merge(
				$table,
				array(
					'result'  => null,
					'rule_id' => null,
					'queries' => 0,
					'rows'    => 0,
				)
			);
		}

		return $this->do_match( $table, $path, $query, $now );
	}

	/**
	 * Counts one hit on a rule: one statement that adds one to the counter (it stays at the largest unsigned BIGINT) and sets the time
	 * of the last hit. Call it once for a request, after a response was really applied; nothing else here ever writes a hit.
	 *
	 * @param mixed $id  The id of the row (see update()).
	 * @param mixed $now The current time: an exact UTC "Y-m-d H:i:s" text; it becomes last_hit_at.
	 * @return Outcome
	 */
	public function record_hit( mixed $id, mixed $now ): array {
		$table = $this->gate();

		return is_array( $table ) ? $table : $this->do_record_hit( $table, $id, $now );
	}

	// ---------------------------------------------------------------- the gate

	/**
	 * The table name when the marker is current, else the outcome that says why not (the product table is not looked at).
	 *
	 * @return string|Outcome
	 */
	private function gate(): string|array {
		$state = $this->marker->state();

		if ( Checkpoint::STATE_CURRENT !== $state ) {
			return array(
				'status' => self::SCHEMA,
				'marker' => $state,
			);
		}

		try {
			return Tables::names( $this->db )[ Tables::REDIRECTS ];
		} catch ( InvalidArgumentException ) {
			return array( 'status' => self::DATABASE );
		}
	}

	// ---------------------------------------------------------------- the operations on a table

	/**
	 * Stores a new rule in the table.
	 *
	 * The id is the one the database generated, accepted only as a positive whole number within PHP_INT_MAX (an int or a canonical
	 * decimal text, see positive_id()). When the statement succeeded but the generated id is none of that (zero, or an unsigned
	 * BIGINT above PHP_INT_MAX that PHP cannot hold as an int), the answer is database with no id: the row has already been
	 * inserted, nothing is rolled back and nothing is deleted by a guessed id, and the caller must not take the answer for a
	 * stored-nothing result.
	 *
	 * @param string    $table    The table name.
	 * @param MatchRule $rule     The rule.
	 * @param Schedule  $schedule The time window.
	 * @param mixed     $now      The current time.
	 * @return array{status: string, id: int|null}
	 */
	private function do_create( string $table, MatchRule $rule, Schedule $schedule, mixed $now ): array {
		if ( ! is_string( $now ) || ! Schedule::is_timestamp( $now ) ) {
			return array(
				'status' => self::INVALID_INPUT,
				'id'     => null,
			);
		}

		$fields = RuleCodec::encode( $rule );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
		$sql = $this->db->prepare( "INSERT INTO %i ( match_type, source, source_hash, target, status_code, enabled, source_query, query_mode, ignore_case, starts_at, ends_at, created_at, updated_at ) VALUES ( %s, %s, %s, %s, %d, %d, %s, %s, %d, NULLIF( %s, '' ), NULLIF( %s, '' ), %s, %s )", $table, $fields['match_type'], $fields['source'], $fields['source_hash'], $fields['target'], $fields['status_code'], $fields['enabled'], $fields['source_query'], $fields['query_mode'], $fields['ignore_case'], $schedule->starts_at ?? '', $schedule->ends_at ?? '', $now, $now );

		if ( 1 === $this->write( (string) $sql ) ) {
			// The generated id is judged as the text or int the driver gave, before any cast: an unsigned BIGINT above PHP_INT_MAX
			// comes as a decimal string, and a cast would turn it into PHP_INT_MAX, the id of another row.
			$id = self::positive_id( $this->db->insert_id );

			return array(
				'status' => null !== $id ? self::OK : self::DATABASE,
				'id'     => $id,
			);
		}

		return array(
			'status' => $this->refusal_status( $table, $fields['source_hash'], $fields['match_type'], 0 ),
			'id'     => null,
		);
	}

	/**
	 * Replaces the rule fields of a row.
	 *
	 * @param string    $table    The table name.
	 * @param mixed     $id       The id.
	 * @param MatchRule $rule     The rule.
	 * @param Schedule  $schedule The time window.
	 * @param mixed     $now      The current time.
	 * @return Outcome
	 */
	private function do_update( string $table, mixed $id, MatchRule $rule, Schedule $schedule, mixed $now ): array {
		$row_id = self::positive_id( $id );

		if ( null === $row_id || ! is_string( $now ) || ! Schedule::is_timestamp( $now ) ) {
			return array( 'status' => self::INVALID_INPUT );
		}

		$fields = RuleCodec::encode( $rule );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
		$sql  = $this->db->prepare( "UPDATE %i SET match_type = %s, source = %s, source_hash = %s, target = %s, status_code = %d, enabled = %d, source_query = %s, query_mode = %s, ignore_case = %d, starts_at = NULLIF( %s, '' ), ends_at = NULLIF( %s, '' ), updated_at = %s WHERE id = %d", $table, $fields['match_type'], $fields['source'], $fields['source_hash'], $fields['target'], $fields['status_code'], $fields['enabled'], $fields['source_query'], $fields['query_mode'], $fields['ignore_case'], $schedule->starts_at ?? '', $schedule->ends_at ?? '', $now, $row_id );
		$done = $this->write( (string) $sql );

		if ( false === $done ) {
			return array( 'status' => $this->refusal_status( $table, $fields['source_hash'], $fields['match_type'], $row_id ) );
		}

		return array( 'status' => $done > 0 ? self::OK : $this->existence_status( $table, $row_id ) );
	}

	/**
	 * Reads one row.
	 *
	 * @param string $table The table name.
	 * @param mixed  $id    The id.
	 * @return array{status: string, stored: Stored|null}
	 */
	private function do_get( string $table, mixed $id ): array {
		$row_id = self::positive_id( $id );

		if ( null === $row_id ) {
			return array(
				'status' => self::INVALID_INPUT,
				'stored' => null,
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the id a placeholder.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT id, match_type, source, source_hash, target, status_code, enabled, starts_at, ends_at, hits, last_hit_at, created_at, updated_at, source_query, query_mode, ignore_case FROM %i WHERE id = %d LIMIT 1', $table, $row_id ) );

		if ( null === $rows ) {
			return array(
				'status' => self::DATABASE,
				'stored' => null,
			);
		}

		if ( array() === $rows ) {
			return array(
				'status' => self::NOT_FOUND,
				'stored' => null,
			);
		}

		$stored = 1 === count( $rows ) ? self::decode_row( $rows[0] ) : null;

		return array(
			'status' => null === $stored || $stored['id'] !== $row_id ? self::CORRUPT : self::OK,
			'stored' => null === $stored || $stored['id'] !== $row_id ? null : $stored,
		);
	}

	/**
	 * Deletes one row.
	 *
	 * @param string $table The table name.
	 * @param mixed  $id    The id.
	 * @return Outcome
	 */
	private function do_delete( string $table, mixed $id ): array {
		$row_id = self::positive_id( $id );

		if ( null === $row_id ) {
			return array( 'status' => self::INVALID_INPUT );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the id a placeholder.
		$done = $this->write( (string) $this->db->prepare( 'DELETE FROM %i WHERE id = %d', $table, $row_id ) );

		if ( false === $done ) {
			return array( 'status' => self::DATABASE );
		}

		return array( 'status' => 1 === $done ? self::OK : self::NOT_FOUND );
	}

	/**
	 * Replaces the rule fields of a row only while its whole definition is the one that was read.
	 *
	 * The text columns are compared on their bytes (CAST AS BINARY: the collation of the table would take "/Beta" for "/beta" and ignore a trailing space), the numbers as numbers and the
	 * bounds of the schedule null safe (an empty text is NULL, as in the assignments). The key of the row leads, so the statement reads one row by its primary key.
	 *
	 * @param string    $table             The table name.
	 * @param mixed     $id                The id.
	 * @param MatchRule $expected          The rule the row held when it was read.
	 * @param Schedule  $expected_schedule The time window the row held when it was read.
	 * @param MatchRule $rule              The new rule.
	 * @param Schedule  $schedule          The new time window.
	 * @param mixed     $now               The current time.
	 * @return Outcome
	 */
	private function do_update_if( string $table, mixed $id, MatchRule $expected, Schedule $expected_schedule, MatchRule $rule, Schedule $schedule, mixed $now ): array {
		$row_id = self::positive_id( $id );

		if ( null === $row_id || ! is_string( $now ) || ! Schedule::is_timestamp( $now ) ) {
			return array( 'status' => self::INVALID_INPUT );
		}

		$fields = RuleCodec::encode( $rule );
		$was    = RuleCodec::encode( $expected );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
		$sql  = $this->db->prepare( "UPDATE %i SET match_type = %s, source = %s, source_hash = %s, target = %s, status_code = %d, enabled = %d, source_query = %s, query_mode = %s, ignore_case = %d, starts_at = NULLIF( %s, '' ), ends_at = NULLIF( %s, '' ), updated_at = %s WHERE id = %d AND match_type = CAST( %s AS BINARY ) AND source = CAST( %s AS BINARY ) AND source_hash = CAST( %s AS BINARY ) AND target = CAST( %s AS BINARY ) AND status_code = %d AND enabled = %d AND source_query = CAST( %s AS BINARY ) AND query_mode = CAST( %s AS BINARY ) AND ignore_case = %d AND starts_at <=> NULLIF( %s, '' ) AND ends_at <=> NULLIF( %s, '' )", $table, $fields['match_type'], $fields['source'], $fields['source_hash'], $fields['target'], $fields['status_code'], $fields['enabled'], $fields['source_query'], $fields['query_mode'], $fields['ignore_case'], $schedule->starts_at ?? '', $schedule->ends_at ?? '', $now, $row_id, $was['match_type'], $was['source'], $was['source_hash'], $was['target'], $was['status_code'], $was['enabled'], $was['source_query'], $was['query_mode'], $was['ignore_case'], $expected_schedule->starts_at ?? '', $expected_schedule->ends_at ?? '' );
		$done = $this->write( (string) $sql );

		if ( false === $done ) {
			return array( 'status' => $this->refusal_status( $table, $fields['source_hash'], $fields['match_type'], $row_id ) );
		}

		return array( 'status' => $done > 0 ? self::OK : $this->unwritten_status( $table, $row_id, $rule, $schedule ) );
	}

	/**
	 * Deletes a row only while its whole definition is the one that was read (see do_update_if()).
	 *
	 * @param string    $table             The table name.
	 * @param mixed     $id                The id.
	 * @param MatchRule $expected          The rule the row held when it was read.
	 * @param Schedule  $expected_schedule The time window the row held when it was read.
	 * @return Outcome
	 */
	private function do_delete_if( string $table, mixed $id, MatchRule $expected, Schedule $expected_schedule ): array {
		$row_id = self::positive_id( $id );

		if ( null === $row_id ) {
			return array( 'status' => self::INVALID_INPUT );
		}

		$was = RuleCodec::encode( $expected );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
		$sql  = $this->db->prepare( "DELETE FROM %i WHERE id = %d AND match_type = CAST( %s AS BINARY ) AND source = CAST( %s AS BINARY ) AND source_hash = CAST( %s AS BINARY ) AND target = CAST( %s AS BINARY ) AND status_code = %d AND enabled = %d AND source_query = CAST( %s AS BINARY ) AND query_mode = CAST( %s AS BINARY ) AND ignore_case = %d AND starts_at <=> NULLIF( %s, '' ) AND ends_at <=> NULLIF( %s, '' )", $table, $row_id, $was['match_type'], $was['source'], $was['source_hash'], $was['target'], $was['status_code'], $was['enabled'], $was['source_query'], $was['query_mode'], $was['ignore_case'], $expected_schedule->starts_at ?? '', $expected_schedule->ends_at ?? '' );
		$done = $this->write( (string) $sql );

		if ( false === $done ) {
			return array( 'status' => self::DATABASE );
		}

		if ( 1 === $done ) {
			return array( 'status' => self::OK );
		}

		// Nothing was deleted: the row is gone (somebody deleted it, which is what was wanted), or it is there with another definition (somebody decided something else, which stays).
		$status = $this->existence_status( $table, $row_id );

		return array( 'status' => self::OK === $status ? self::CONFLICT : $status );
	}

	/**
	 * Reads one page by keyset.
	 *
	 * @param string $table    The table name.
	 * @param mixed  $after_id The cursor.
	 * @param mixed  $limit    The limit.
	 * @return array{status: string, items: array<int, array{id: int, stored: Stored|null}>, next_after: int|null}
	 */
	private function do_page( string $table, mixed $after_id, mixed $limit ): array {
		$after = '0' === $after_id || 0 === $after_id ? 0 : self::positive_id( $after_id );
		$empty = array(
			'status'     => self::INVALID_INPUT,
			'items'      => array(),
			'next_after' => null,
		);

		if ( null === $after || ! is_int( $limit ) || $limit < 1 || $limit > self::MAX_PAGE ) {
			return $empty;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the cursor and the limit are placeholders.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT id, match_type, source, source_hash, target, status_code, enabled, starts_at, ends_at, hits, last_hit_at, created_at, updated_at, source_query, query_mode, ignore_case FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $table, $after, $limit + 1 ) );

		if ( null === $rows || count( $rows ) > $limit + 1 ) {
			return array_replace( $empty, array( 'status' => self::DATABASE ) );
		}

		$items = array();
		$last  = $after;

		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			$id = self::positive_id( $row['id'] ?? null );

			// The rows come ascending after the cursor; anything else means the answer cannot be trusted.
			if ( null === $id || $id <= $last ) {
				return array_replace( $empty, array( 'status' => self::CORRUPT ) );
			}

			$stored  = self::decode_row( $row );
			$items[] = array(
				'id'     => $id,
				'stored' => null !== $stored && $stored['id'] === $id ? $stored : null,
			);
			$last    = $id;
		}

		return array(
			'status'     => self::OK,
			'items'      => $items,
			'next_after' => count( $rows ) > $limit ? $last : null,
		);
	}

	/**
	 * Reads one filtered, ordered page by keyset.
	 *
	 * Every piece of the statement that is not a placeholder is a fixed text chosen by a closed word (the order, the state, the usage); the table, the
	 * search texts, the status, the type, the times, the counter, the cursor and the limit are all placeholders. The sort value of the order is the
	 * column itself, and for the last hit the column with the smallest date in place of NULL, so that the order is total and the keyset comparison is
	 * exact (the counter is compared as an integer, never as text or a float).
	 *
	 * @param string    $table The table name.
	 * @param ListQuery $query The filters, the order and the cursor.
	 * @param mixed     $limit The limit.
	 * @param mixed     $now   The current time.
	 * @return array{status: string, items: array<int, array{id: int, stored: Stored|null}>, next_cursor: string|null}
	 */
	private function do_query( string $table, ListQuery $query, mixed $limit, mixed $now ): array {
		$empty = array(
			'status'      => self::INVALID_INPUT,
			'items'       => array(),
			'next_cursor' => null,
		);

		if ( ! is_int( $limit ) || $limit < 1 || $limit > self::MAX_PAGE || ! is_string( $now ) || ! Schedule::is_timestamp( $now ) ) {
			return $empty;
		}

		$where = array();
		$args  = array( $table );

		if ( '' !== $query->search ) {
			$like    = '%' . $this->db->esc_like( $query->search ) . '%';
			$where[] = '( source LIKE %s OR target LIKE %s )';
			$args[]  = $like;
			$args[]  = $like;
		}

		if ( null !== $query->status ) {
			$where[] = 'status_code = %d';
			$args[]  = $query->status;
		}

		if ( null !== $query->match_type ) {
			$where[] = 'match_type = %s';
			$args[]  = $query->match_type;
		}

		if ( ListQuery::STATE_DISABLED === $query->state ) {
			$where[] = 'enabled = 0';
		} elseif ( ListQuery::STATE_SCHEDULED === $query->state ) {
			$where[] = 'enabled > 0 AND starts_at IS NOT NULL AND starts_at > %s';
			$args[]  = $now;
		} elseif ( ListQuery::STATE_EXPIRED === $query->state ) {
			$where[] = 'enabled > 0 AND ( starts_at IS NULL OR starts_at <= %s ) AND ends_at IS NOT NULL AND ends_at <= %s';
			$args[]  = $now;
			$args[]  = $now;
		} elseif ( ListQuery::STATE_ACTIVE === $query->state ) {
			$where[] = 'enabled > 0 AND ( starts_at IS NULL OR starts_at <= %s ) AND ( ends_at IS NULL OR ends_at > %s )';
			$args[]  = $now;
			$args[]  = $now;
		}

		if ( ListQuery::USAGE_NEVER === $query->usage ) {
			$where[] = 'hits = 0';
		} elseif ( ListQuery::USAGE_HIT === $query->usage ) {
			$where[] = 'hits > 0';
		}

		if ( null !== $query->hit_within_days ) {
			$where[] = 'last_hit_at IS NOT NULL AND last_hit_at >= %s';
			$args[]  = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now . ' UTC' ) - $query->hit_within_days * self::SECONDS_PER_DAY );
		}

		$key  = self::sort_key( $query->order );
		$desc = ListQuery::ORDER_ID_ASC !== $query->order;

		if ( null !== $query->after_id && null !== $query->after_sort ) {
			if ( ListQuery::ORDER_ID_ASC === $query->order ) {
				$where[] = 'id > %d';
				$args[]  = $query->after_id;
			} elseif ( ListQuery::ORDER_ID_DESC === $query->order ) {
				$where[] = 'id < %d';
				$args[]  = $query->after_id;
			} elseif ( ListQuery::ORDER_HITS === $query->order ) {
				$where[] = '( hits < CAST( %s AS UNSIGNED ) OR ( hits = CAST( %s AS UNSIGNED ) AND id < %d ) )';
				$args[]  = $query->after_sort;
				$args[]  = $query->after_sort;
				$args[]  = $query->after_id;
			} else {
				$where[] = '( ' . $key . ' < %s OR ( ' . $key . ' = %s AND id < %d ) )';
				$args[]  = $query->after_sort;
				$args[]  = $query->after_sort;
				$args[]  = $query->after_id;
			}
		}

		$args[] = $limit + 1;
		$sql    = 'SELECT ' . self::COLUMNS . ' FROM %i' . ( array() === $where ? '' : ' WHERE ' . implode( ' AND ', $where ) ) . ' ORDER BY ' . $key . ( $desc ? ' DESC' : ' ASC' ) . ( 'id' === $key ? '' : ', id DESC' ) . ' LIMIT %d';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The statement is built from fixed texts chosen by closed words (the filters, the order); the table is an identifier placeholder and every value, the search texts, the times, the counter, the cursor and the limit, a placeholder given in the same order.
		$rows = $this->read( (string) $this->db->prepare( $sql, ...$args ) );

		if ( null === $rows || count( $rows ) > $limit + 1 ) {
			return array_replace( $empty, array( 'status' => self::DATABASE ) );
		}

		$items = array();
		$seen  = array();

		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			$id = self::positive_id( $row['id'] ?? null );

			// An id is unique in a page; a repeated or invalid one means the answer cannot be trusted.
			if ( null === $id || isset( $seen[ $id ] ) ) {
				return array_replace( $empty, array( 'status' => self::CORRUPT ) );
			}

			$seen[ $id ] = true;
			$stored      = self::decode_row( $row );
			$items[]     = array(
				'id'     => $id,
				'stored' => null !== $stored && $stored['id'] === $id ? $stored : null,
			);
		}

		$next = null;

		if ( count( $rows ) > $limit ) {
			$last = $rows[ $limit - 1 ];
			$sort = self::sort_value( $last, $query->order );
			$next = null === $sort ? null : ListQuery::cursor( $query->order, $sort, (int) self::positive_id( $last['id'] ?? null ) );

			// A page that has more rows but no cursor to the next one would end the list silently.
			if ( null === $next ) {
				return array_replace( $empty, array( 'status' => self::CORRUPT ) );
			}
		}

		return array(
			'status'      => self::OK,
			'items'       => $items,
			'next_cursor' => $next,
		);
	}

	/**
	 * The SQL expression an order sorts by: the column, and for the last hit the column with the smallest date in place of NULL. A fixed text of
	 * the closed list of orders, never built from input.
	 *
	 * @param string $order One of ListQuery::ORDERS.
	 */
	private static function sort_key( string $order ): string {
		return match ( $order ) {
			ListQuery::ORDER_HITS => 'hits',
			ListQuery::ORDER_LAST_HIT => "COALESCE( last_hit_at, '" . ListQuery::NEVER_HIT_TIME . "' )",
			ListQuery::ORDER_CREATED => 'created_at',
			ListQuery::ORDER_UPDATED => 'updated_at',
			default => 'id',
		};
	}

	/**
	 * The sort value of a row for an order, in the form ListQuery::cursor() takes, or null when the row has no valid one.
	 *
	 * @param array<string, mixed> $row   A raw row.
	 * @param string               $order One of ListQuery::ORDERS.
	 */
	private static function sort_value( array $row, string $order ): ?string {
		if ( ListQuery::ORDER_ID_ASC === $order || ListQuery::ORDER_ID_DESC === $order ) {
			return '0';
		}

		if ( ListQuery::ORDER_HITS === $order ) {
			return self::unsigned( $row['hits'] ?? null );
		}

		$column = match ( $order ) {
			ListQuery::ORDER_CREATED => 'created_at',
			ListQuery::ORDER_UPDATED => 'updated_at',
			default => 'last_hit_at',
		};

		$value = $row[ $column ] ?? null;

		if ( ListQuery::ORDER_LAST_HIT === $order && null === $value ) {
			return ListQuery::NEVER_HIT_TIME;
		}

		return is_string( $value ) && Schedule::is_timestamp( $value ) ? $value : null;
	}

	/**
	 * Decides one request from the candidate rules in the table.
	 *
	 * @param string $table The table name.
	 * @param mixed  $path  The request path.
	 * @param mixed  $query The request query.
	 * @param mixed  $now   The current time.
	 * @return array{status: string, result: MatchResult|null, rule_id: int|null, queries: int, rows: int}
	 */
	private function do_match( string $table, mixed $path, mixed $query, mixed $now ): array {
		$decision = array(
			'status'  => self::OK,
			'result'  => null,
			'rule_id' => null,
			'queries' => 0,
			'rows'    => 0,
		);

		if ( ! is_string( $now ) || ! Schedule::is_timestamp( $now ) ) {
			return array_replace( $decision, array( 'status' => self::INVALID_INPUT ) );
		}

		$canonical = Rule::normalize_source( $path );
		$checked   = MatchRule::valid_query( $query );

		if ( null === $canonical || null === $checked ) {
			// The matcher words the refusal of a request that is not valid; no row is read for it.
			return array_replace( $decision, array( 'result' => RuleMatcher::first_selection( array(), $path, $query )->result ) );
		}

		$keys = self::exact_keys( $canonical, $checked );

		if ( null === $keys ) {
			return array_replace( $decision, array( 'status' => self::INVALID_INPUT ) );
		}

		// 1. The exact candidates, by the unique index: at most one row for each identity key.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
		$rows = $this->read( (string) $this->db->prepare( "SELECT id, match_type, source, source_hash, target, status_code, enabled, starts_at, ends_at, hits, last_hit_at, created_at, updated_at, source_query, query_mode, ignore_case FROM %i WHERE match_type = 'exact' AND source_hash IN ( %s, %s, %s, %s, %s, %s, %s, %s ) AND enabled > 0 AND ( starts_at IS NULL OR starts_at <= %s ) AND ( ends_at IS NULL OR ends_at > %s ) ORDER BY id ASC LIMIT 8", $table, ...array_merge( $keys, array( $now, $now ) ) ) );

		if ( null === $rows || count( $rows ) > self::MAX_EXACT_KEYS ) {
			return array_replace(
				$decision,
				array(
					'status'  => self::DATABASE,
					'queries' => 1,
				)
			);
		}

		$decision['queries'] = 1;
		$decision['rows']    = count( $rows );
		$exact               = $this->decide( $rows, $canonical, $checked, $now );

		if ( ! is_array( $exact ) ) {
			return array_replace( $decision, array( 'status' => $exact ) );
		}

		if ( MatchResult::NO_MATCH !== $exact['result']->kind ) {
			return array_replace(
				$decision,
				array(
					'result'  => $exact['result'],
					'rule_id' => $exact['rule_id'],
				)
			);
		}

		// 2. Nothing exact decided. Partition positive unsigned enabled values so the existing index can skip exact rows.
		// Both disjoint branches retain corrupt positive flags and unknown match types for the decoder. The global first
		// 501 ids are within the first 501 of each branch. UNION ALL preserves them in one statement, before budget refusal.
		// ORDER BY may still sort many nonexact rows inside a branch; this bounds returned rows, not all database work.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
		$rows = $this->read( (string) $this->db->prepare( "SELECT id, match_type, source, source_hash, target, status_code, enabled, starts_at, ends_at, hits, last_hit_at, created_at, updated_at, source_query, query_mode, ignore_case FROM ((SELECT id, match_type, source, source_hash, target, status_code, enabled, starts_at, ends_at, hits, last_hit_at, created_at, updated_at, source_query, query_mode, ignore_case FROM %i FORCE INDEX (enabled_match) WHERE enabled = 1 AND match_type <> 'exact' AND ( starts_at IS NULL OR starts_at <= %s ) AND ( ends_at IS NULL OR ends_at > %s ) ORDER BY id ASC LIMIT %d) UNION ALL (SELECT id, match_type, source, source_hash, target, status_code, enabled, starts_at, ends_at, hits, last_hit_at, created_at, updated_at, source_query, query_mode, ignore_case FROM %i FORCE INDEX (enabled_match) WHERE enabled > 1 AND match_type <> 'exact' AND ( starts_at IS NULL OR starts_at <= %s ) AND ( ends_at IS NULL OR ends_at > %s ) ORDER BY id ASC LIMIT %d)) AS candidates ORDER BY id ASC LIMIT %d", $table, $now, $now, self::MAX_NONEXACT_CANDIDATES + 1, $table, $now, $now, self::MAX_NONEXACT_CANDIDATES + 1, self::MAX_NONEXACT_CANDIDATES + 1 ) );

		$decision['queries'] = 2;

		if ( null === $rows || count( $rows ) > self::MAX_NONEXACT_CANDIDATES + 1 ) {
			return array_replace( $decision, array( 'status' => self::DATABASE ) );
		}

		$decision['rows'] += count( $rows );

		if ( count( $rows ) > self::MAX_NONEXACT_CANDIDATES ) {
			return array_replace( $decision, array( 'status' => self::CANDIDATE_BUDGET ) );
		}

		$other = $this->decide( $rows, $canonical, $checked, $now );

		if ( ! is_array( $other ) ) {
			return array_replace( $decision, array( 'status' => $other ) );
		}

		return array_replace(
			$decision,
			array(
				'result'  => $other['result'],
				'rule_id' => $other['rule_id'],
			)
		);
	}

	/**
	 * Counts one hit.
	 *
	 * @param string $table The table name.
	 * @param mixed  $id    The id.
	 * @param mixed  $now   The current time.
	 * @return Outcome
	 */
	private function do_record_hit( string $table, mixed $id, mixed $now ): array {
		$row_id = self::positive_id( $id );

		if ( null === $row_id || ! is_string( $now ) || ! Schedule::is_timestamp( $now ) ) {
			return array( 'status' => self::INVALID_INPUT );
		}

		// The boolean is 0 at the ceiling, so "hits + 0" is all that is ever evaluated there: no overflow, no error, no read first.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the time and the id are placeholders.
		$done = $this->write( (string) $this->db->prepare( 'UPDATE %i SET hits = hits + ( hits < 18446744073709551615 ), last_hit_at = %s WHERE id = %d', $table, $now, $row_id ) );

		if ( false === $done ) {
			return array( 'status' => self::DATABASE );
		}

		return array( 'status' => $done > 0 ? self::OK : $this->existence_status( $table, $row_id ) );
	}

	// ---------------------------------------------------------------- deciding

	/**
	 * Decodes candidate rows (in the order the database gave them: id ascending), decides them with the matcher and maps the
	 * position it names back to the id of that row.
	 *
	 * @param array<int, array<string, mixed>> $rows      The candidate rows.
	 * @param string                           $canonical The canonical request path.
	 * @param string                           $query     The checked request query.
	 * @param string                           $now       The current time.
	 * @return array{result: MatchResult, rule_id: int|null}|string A corrupt or database status when a row is not valid.
	 */
	private function decide( array $rows, string $canonical, string $query, string $now ): array|string {
		$rules = array();
		$ids   = array();
		$last  = 0;

		foreach ( $rows as $row ) {
			$stored = self::decode_row( $row );

			// A row that does not decode is corrupt: it may have been the winner, so nobody else is chosen in its place. The
			// database filtered by "enabled" and by the schedule; a row that decodes as disabled or out of force contradicts that.
			if ( null === $stored || $stored['id'] <= $last || ! $stored['rule']->enabled || ! $stored['schedule']->is_active( $now ) ) {
				return self::CORRUPT;
			}

			$last    = $stored['id'];
			$rules[] = $stored['rule'];
			$ids[]   = $stored['id'];
		}

		$selection = RuleMatcher::first_selection( $rules, $canonical, $query );

		return array(
			'result'  => $selection->result,
			'rule_id' => null === $selection->position ? null : ( $ids[ $selection->position ] ?? null ),
		);
	}

	/**
	 * The identity keys, at most eight, of the exact rules that can apply to a request.
	 *
	 * An exact rule has a canonical source, a query mode and a case flag, and its identity (RuleCodec::identity()) is the hash that
	 * the row is stored under. A rule applies to the path when its source is the path (or, with the case flag, the same without ASCII
	 * case), so the identity of every rule that could apply is the identity of the same path under each mode and flag:
	 *  - ignore and ignore_and_pass take no query: the identity of the path with that mode;
	 *  - ignore_except_utm compares only the "utm_" pairs of the request: the identity of the path with the pairs of the request
	 *    whose decoded name starts with "utm_" (raw, as written; none gives an empty query);
	 *  - exact compares every pair: for a request without a query the identity of the default rule (an empty configured query matches
	 *    only a query that is truly empty); for a request with a pair the identity of the path with that query (the identity is by
	 *    pairs, so every spelling of them is the same key); for a query of only "&" there is no pair, and no exact-mode rule can match
	 *    it, so that mode has no key.
	 * That is up to four keys for the case-sensitive rules and four for the case-folding ones. The list is padded to eight by
	 * repeating its last key, which the IN list of the statement does not mind.
	 *
	 * @param string $path  The canonical request path.
	 * @param string $query The checked request query.
	 * @return array<int, string>|null Exactly eight keys, or null when a probe rule could not be built.
	 */
	private static function exact_keys( string $path, string $query ): ?array {
		$probes = array(
			array( '', MatchRule::QUERY_IGNORE ),
			array( '', MatchRule::QUERY_IGNORE_AND_PASS ),
			array( self::utm_query( $query ), MatchRule::QUERY_IGNORE_EXCEPT_UTM ),
		);

		if ( '' === $query || '' !== str_replace( '&', '', $query ) ) {
			$probes[] = array( $query, MatchRule::QUERY_EXACT );
		}

		$keys = array();

		try {
			foreach ( array( false, true ) as $fold ) {
				foreach ( $probes as $probe ) {
					$keys[] = RuleCodec::identity( MatchRule::create( $path, '/probe', Rule::MOVED_PERMANENTLY, MatchRule::EXACT, $probe[0], $probe[1], true, $fold ) );
				}
			}
		} catch ( InvalidArgumentException ) {
			return null;
		}

		$keys = array_values( array_unique( $keys ) );

		return array_pad( $keys, self::MAX_EXACT_KEYS, $keys[ count( $keys ) - 1 ] );
	}

	/**
	 * The raw pairs of a query whose decoded name starts with "utm_" (the four bytes compared without ASCII case), joined by "&".
	 *
	 * @param string $query The checked query.
	 */
	private static function utm_query( string $query ): string {
		$kept = array();

		foreach ( explode( '&', $query ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			$equals = strpos( $segment, '=' );

			if ( 0 === strncasecmp( urldecode( false === $equals ? $segment : substr( $segment, 0, $equals ) ), 'utm_', 4 ) ) {
				$kept[] = $segment;
			}
		}

		return implode( '&', $kept );
	}

	// ---------------------------------------------------------------- reading rows

	/**
	 * A stored row as a typed value, or null when any part of it is not valid.
	 *
	 * @param array<string, mixed> $row A row of the table with the sixteen columns.
	 * @return Stored|null
	 */
	private static function decode_row( array $row ): ?array {
		foreach ( array( 'id', 'starts_at', 'ends_at', 'hits', 'last_hit_at', 'created_at', 'updated_at' ) as $column ) {
			if ( ! array_key_exists( $column, $row ) ) {
				return null;
			}
		}

		$id   = self::positive_id( $row['id'] );
		$hits = self::unsigned( $row['hits'] );

		if ( null === $id || null === $hits ) {
			return null;
		}

		try {
			$rule     = RuleCodec::decode( $row );
			$schedule = Schedule::create( $row['starts_at'], $row['ends_at'] );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		$created = $row['created_at'];
		$updated = $row['updated_at'];
		$last    = $row['last_hit_at'];

		if ( ! is_string( $created ) || ! Schedule::is_timestamp( $created ) || ! is_string( $updated ) || ! Schedule::is_timestamp( $updated ) ) {
			return null;
		}

		if ( null !== $last && ( ! is_string( $last ) || ! Schedule::is_timestamp( $last ) ) ) {
			return null;
		}

		return array(
			'id'          => $id,
			'rule'        => $rule,
			'schedule'    => $schedule,
			'hits'        => $hits,
			'last_hit_at' => $last,
			'created_at'  => $created,
			'updated_at'  => $updated,
		);
	}

	/**
	 * A positive whole number within PHP_INT_MAX: an int, or a canonical decimal text (digits only, no sign, no space, no leading
	 * zero). Nothing else is converted.
	 *
	 * @param mixed $value Anything.
	 */
	private static function positive_id( mixed $value ): ?int {
		$text = self::unsigned( $value );

		if ( null === $text || '0' === $text || strlen( $text ) > 19 || ( 19 === strlen( $text ) && strcmp( $text, self::MAX_ID ) > 0 ) ) {
			return null;
		}

		return (int) $text;
	}

	/**
	 * An unsigned BIGINT as canonical decimal text: an int that is not negative, or digits only, no sign, no space, no leading zero,
	 * not above the largest unsigned BIGINT. PHP has no integer for the top half of that range, so the text is kept.
	 *
	 * @param mixed $value Anything.
	 */
	private static function unsigned( mixed $value ): ?string {
		if ( is_int( $value ) ) {
			return $value >= 0 ? (string) $value : null;
		}

		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 20 || strspn( $value, '0123456789' ) !== strlen( $value ) ) {
			return null;
		}

		if ( strlen( $value ) > 1 && '0' === $value[0] ) {
			return null;
		}

		return 20 === strlen( $value ) && strcmp( $value, self::MAX_HITS ) > 0 ? null : $value;
	}

	// ---------------------------------------------------------------- the database

	/**
	 * Runs a prepared SELECT and gives its rows, or null when the database refused it or did not answer with rows. The error text
	 * is never read out of the object and nothing is printed.
	 *
	 * @param string $sql A prepared statement.
	 * @return array<int, array<string, mixed>>|null
	 */
	private function read( string $sql ): ?array {
		$previous = $this->db->suppress_errors( true );

		// ARRAY_A is the output type WordPress defines as this text; it is spelled out so that the class needs no WordPress constant.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A direct, prepared read of the product's own table; a cached answer would defeat the point of the schedule and the counters.
		$rows   = $this->db->get_results( $sql, 'ARRAY_A' );
		$failed = '' !== $this->db->last_error || ! is_array( $rows );

		$this->db->suppress_errors( $previous );

		if ( $failed || ! is_array( $rows ) ) {
			return null;
		}

		return array_values( $rows );
	}

	/**
	 * Runs a prepared INSERT, UPDATE or DELETE and gives the number of rows it changed, or false when the database refused it.
	 *
	 * @param string $sql A prepared statement.
	 */
	private function write( string $sql ): int|false {
		$previous = $this->db->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A direct, prepared write of the product's own table (the schedule, the identity and the counters need exact statements).
		$result = $this->db->query( $sql );
		$failed = false === $result || '' !== $this->db->last_error;

		$this->db->suppress_errors( $previous );

		return $failed ? false : (int) $result;
	}

	/**
	 * Tells a refused write apart: "duplicate" when another row (not the one being updated) holds the identity, else "database".
	 * The refusal text of the database is never read; the unique index is the arbiter and the read below only names the cause.
	 *
	 * @param string $table  The table name.
	 * @param string $hash   The identity of the rule.
	 * @param string $type   The match type.
	 * @param int    $except An id that does not count (the row being updated), 0 for none.
	 */
	private function refusal_status( string $table, string $hash, string $type, int $except ): string {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and every value a placeholder.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT id FROM %i WHERE source_hash = %s AND match_type = %s AND id <> %d LIMIT 1', $table, $hash, $type, $except ) );

		return null !== $rows && array() !== $rows ? self::DUPLICATE : self::DATABASE;
	}

	/**
	 * What a write that changed no row means: the row is there (the new values were the old ones), or it is not.
	 *
	 * @param string $table The table name.
	 * @param int    $id    The id.
	 */
	private function existence_status( string $table, int $id ): string {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is prepared on the next line; the table is an identifier placeholder and the id a placeholder.
		$rows = $this->read( (string) $this->db->prepare( 'SELECT id FROM %i WHERE id = %d LIMIT 1', $table, $id ) );

		if ( null === $rows ) {
			return self::DATABASE;
		}

		return array() === $rows ? self::NOT_FOUND : self::OK;
	}

	/**
	 * What a conditional UPDATE that changed no row means: the row is gone, it holds the new definition already (the values asked for were the values it had), or it holds another definition that
	 * is left as it is. A row that cannot be read or does not decode is reported as it is (database, corrupt) and is never taken for a conflict that was proven.
	 *
	 * @param string    $table    The table name.
	 * @param int       $id       The id.
	 * @param MatchRule $rule     The rule that was to be written.
	 * @param Schedule  $schedule The time window that was to be written.
	 */
	private function unwritten_status( string $table, int $id, MatchRule $rule, Schedule $schedule ): string {
		$got = $this->do_get( $table, $id );

		if ( self::OK !== $got['status'] || null === $got['stored'] ) {
			return $got['status'];
		}

		$same = RuleCodec::encode( $got['stored']['rule'] ) === RuleCodec::encode( $rule ) && $got['stored']['schedule']->starts_at === $schedule->starts_at && $got['stored']['schedule']->ends_at === $schedule->ends_at;

		return $same ? self::OK : self::CONFLICT;
	}
}
