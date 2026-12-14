<?php
/**
 * The preview of one part of a stored redirect CSV file: bounded, in file order, judged by the planner of the redirect module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;

/**
 * Turns the accepted rules of an upload (the validated document RedirectUploadStore::inspect() gives, never definitions a client sent) into ONE part of an operation, and says where the next part
 * starts. It adds no rule check of its own: the rules of the part go to RedirectPlanner::plan_definitions() as one list, so the rule domain, the identity lookup, the duplicates and the chains are
 * judged over the WHOLE part at once, exactly as for every other transport.
 *
 * WHAT THIS CLASS DOES NOT CLAIM. Who the caller is, whether the upload is theirs, whether it is still current, the permission to import redirects and the replacement of an upload are decided by the
 * service before and after this class; the upload given here is taken as already judged for those. No write happens here: the plan is a preview, and the engine stores it.
 *
 * THE POSITION. The offset counts ACCEPTED RECORDS of the file (the "rows" of the upload, in file order), not physical lines and not inserted rules. A part takes the records from the offset on, at most
 * Capacity::REDIRECTS_PER_OPERATION of them, and the cursor of the next part is the offset after the last record this part selected: a record that the planner leaves out (already stored, a duplicate, a
 * loop, a chain that is too long) still uses its place, so the cursor always moves forward by what was selected. A later part is judged against the rules stored THEN; a duplicate preview is not claimed
 * to be idempotent.
 *
 * CAPACITY. Only Code::CAPACITY (the journal would not hold the part) shortens the part, and only from the end: the same first records, halved (100, 50, 25, 12, 6, 3, 1; at most MAX_CALLS calls), and each
 * call judges the whole shortened part again, so what is judged together is always one coherent prefix, never records planned one by one. The cursor moves only for the part that was planned: a part
 * that never fit is not advanced past. One record that does not fit alone is refused with Code::CAPACITY. Every other refusal of the planner is passed on as it is, without a partial result.
 *
 * THE ANSWER. A plan with items is the part. A part whose records were all left out but that has records after it is an "ok" plan with no item and a cursor that moves on (the way the service can step
 * through such a stretch); a last part with no item is Code::NOTHING_TO_DO, with the full request and counts so the answer can say what was found, never an operation. The private request has exactly
 * these keys in this order: op, scope, upload, file, offset, next_row, file_rows, file_errors, lines, stats. That request (the deliberate summary of the part, with only the lines of the selected
 * records and the planner's counters) is carried by an "ok" plan and by the terminal NOTHING_TO_DO answer, and by no other answer. A REFUSAL OF THE PLANNER (or of the metadata) carries an empty request:
 * neither the document, the definitions, the lines of the described rows nor any request or error of the planner is copied into it.
 *
 * Plain limits. The planner is the only judge of rules and the only reader of the rule table; this class has no database access, no clock and no state.
 *
 * @phpstan-type Upload array{id: string, name: string, total: int, error_count: int, rows: list<array{line: int, definition: array<string, mixed>}>}
 */
final class RedirectCsvPlanner {

	/**
	 * The most planner calls of one part: the full part and the six halvings (100, 50, 25, 12, 6, 3, 1) with one to spare.
	 */
	private const MAX_CALLS = 8;

	/**
	 * The counters the planner answers for a list of definitions, in its order.
	 */
	private const STATS_KEYS = array( 'rules', 'planned', 'unchanged', 'unchecked', 'skipped', 'losses' );

	/**
	 * Creates the planner.
	 *
	 * @param RedirectPlanner $redirects The planner of the rules of the redirect module (only plan_definitions() is used).
	 */
	public function __construct(
		private readonly RedirectPlanner $redirects,
	) {
	}

	/**
	 * Plans the part of an upload that starts at an offset.
	 *
	 * @param array<string, mixed> $upload The validated upload document (RedirectUploadStore::inspect()['doc']).
	 * @param int                  $offset The number of accepted records before this part (0 for the first part).
	 *
	 * @phpstan-param Upload|array<string, mixed> $upload
	 */
	public function plan( array $upload, int $offset ): Plan {
		$rows = self::rows_of( $upload );

		if ( null === $rows || $offset < 0 || $offset > count( $rows ) ) {
			return Plan::refused( Code::INVALID_REQUEST );
		}

		$id     = (string) $upload['id'];
		$name   = (string) $upload['name'];
		$errors = (int) $upload['error_count'];
		$total  = count( $rows );
		$left   = $total - $offset;
		$size   = min( Capacity::REDIRECTS_PER_OPERATION, $left );
		$label  = 'redirectcsv:' . $id . ':' . $offset;

		for ( $call = 0; $call < self::MAX_CALLS; ++$call ) {
			$part = array_slice( $rows, $offset, $size );
			$plan = $this->redirects->plan_definitions( array_column( $part, 'definition' ), 1, $label );

			if ( ! $plan->is_ok() ) {
				// Only a part that is too large for the journal is shortened, and only from the end; one record that does not fit alone is a refusal.
				if ( Code::CAPACITY === $plan->code && $size > 1 ) {
					$size = intdiv( $size, 2 );

					continue;
				}

				return Plan::refused( '' === $plan->code ? Code::INVALID_REQUEST : $plan->code );
			}

			$stats = self::stats_of( $plan, count( $part ) );

			if ( null === $stats ) {
				return Plan::refused( Code::INVALID_REQUEST );
			}

			$next_row = $offset + $size;
			$request  = array(
				'op'          => 'redirectcsv',
				'scope'       => 'redirects',
				'upload'      => $id,
				'file'        => $name,
				'offset'      => $offset,
				'next_row'    => $next_row,
				'file_rows'   => $total,
				'file_errors' => $errors,
				'lines'       => array_column( $part, 'line' ),
				'stats'       => $stats,
			);

			$next = $next_row < $total ? array( 'offset' => $next_row ) : null;

			if ( array() === $plan->items && null === $next ) {
				return Plan::refused( Code::NOTHING_TO_DO, $request );
			}

			return Plan::ok( $plan->items, $request, $next );
		}

		// Unreachable for a part of at most 100 records (seven halvings reach one), kept so that no input can make the loop end without an answer.
		return Plan::refused( Code::CAPACITY );
	}

	/**
	 * The accepted records of an upload when its metadata is exactly what the store keeps; null otherwise (nothing of a document that is not is planned).
	 *
	 * @param array<string, mixed> $upload The upload.
	 * @return list<array{line: int, definition: array<string, mixed>}>|null
	 */
	private static function rows_of( array $upload ): ?array {
		$id     = $upload['id'] ?? null;
		$name   = $upload['name'] ?? null;
		$total  = $upload['total'] ?? null;
		$errors = $upload['error_count'] ?? null;
		$rows   = $upload['rows'] ?? null;

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $id ) ) {
			return null;
		}

		if ( ! is_string( $name ) || strlen( $name ) > 80 || 1 !== preg_match( '/^[A-Za-z0-9._\- ]*$/D', $name ) ) {
			return null;
		}

		if ( ! is_array( $rows ) || ( array() !== $rows && ! array_is_list( $rows ) ) || count( $rows ) > Capacity::CSV_ROWS ) {
			return null;
		}

		if ( ! is_int( $errors ) || $errors < 0 || $errors > Capacity::CSV_ROWS || ! is_int( $total ) || $total < 1 || $total > Capacity::CSV_ROWS || count( $rows ) + $errors !== $total ) {
			return null;
		}

		$clean    = array();
		$previous = 1;

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || array_keys( $row ) !== array( 'line', 'definition' ) || ! is_int( $row['line'] ) || $row['line'] <= $previous || $row['line'] > Capacity::CSV_BYTES + 1 || ! is_array( $row['definition'] ) ) {
				return null;
			}

			$previous = $row['line'];
			$clean[]  = array(
				'line'       => $row['line'],
				'definition' => $row['definition'],
			);
		}

		return $clean;
	}

	/**
	 * The counters of a plan of definitions, unchanged, when the plan has exactly the shape plan_definitions() makes; null otherwise.
	 *
	 * @param Plan $plan     The plan.
	 * @param int  $selected The number of definitions that were given.
	 * @return array<string, mixed>|null
	 */
	private static function stats_of( Plan $plan, int $selected ): ?array {
		$stats = $plan->request['redirects'] ?? null;

		if ( null !== $plan->next || ! is_array( $stats ) || array_keys( $stats ) !== self::STATS_KEYS ) {
			return null;
		}

		if ( $stats['rules'] !== $selected || $stats['planned'] !== count( $plan->items ) || ! is_array( $stats['losses'] ) ) {
			return null;
		}

		return $stats;
	}
}
