<?php
/**
 * The next part of a stored redirect CSV file: the one strict reader of what a finished part of the file stored, and its scan-only part.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;

/**
 * THE CONTINUATION OF A REDIRECT FILE. A redirect CSV file of more records than one operation holds is imported in parts (RedirectCsvPlanner): each part is a preview of its own, confirmed on its own,
 * and its private request says where the next one starts. The next part is made by the SERVER from the stored operation of the part before it, never from a cursor, a file name, a list of rules or
 * an identifier that a client sends: continuation() is the one strict reader of what that operation stored. It answers with the same keys, types and reason words as ImportContinuation::continuation(),
 * and judges in this order, with the fixed word of the first thing that fails: that the operation is a redirect operation of a file (not_continuable), that it was confirmed and finished
 * (not_completed), that it has a cursor (no_next), that its request is EXACTLY what RedirectCsvPlanner writes, key by key and in that order, with no provider (request_invalid), that the cursor is
 * exactly offset => next_row, beyond the start of the part and short of the end of the file (cursor_invalid), that the journal is the journal of THIS part of THIS file (items_disagree, or
 * scan_invalid for a scan-only part), and that the counts are exactly what the planner writes (summary_invalid). Nothing is reconstructed, coerced or made up: a request of another shape, an earlier
 * build's or a forged one is refused, and a malformed candidate is never read as "nothing unresolved".
 *
 * WHAT THIS CLASS DOES NOT CLAIM. It is pure: it reads the operation it is given and nothing else, and it writes nothing. Whether the upload is still stored and is the file the request names, the
 * digest and revision of the operation, its owner and the permission of the person are decided by the service before the next part is planned; a request that passes here is only a request that
 * RedirectCsvPlanner could have written. The lineage of the items is provenance (each item names the upload, the offset and the position of the record it came from), not a second reader of rules:
 * the rules themselves were judged by the redirect planner and are written by the existing rule target.
 *
 * THE COUNTS. "looked_at" is the number of file records the part selected ("rules"), "unchanged" the records whose rule is already stored with the same definition, and "refused" the records the
 * planner skipped (not valid, a duplicate with another definition, a loop, a chain that is too long). The records the file itself lost when it was uploaded ("file_errors") are file-level
 * information that the upload reports; they are NOT added to any part and never once per part to "refused".
 *
 * THE SCAN-ONLY PART. A part whose records were all left out and that has records after it has no item, and the engine stores no operation without one. Such a part is marked by exactly one
 * appended key "scan" (v 1, from the identifier of the operation it continued from or empty, shares 1: a single share, never an aggregate) and is judged by scan_request(). scan_plan() makes it
 * from the advancing empty plan of RedirectCsvPlanner. Engine::create_import_scan() will take it only through an explicit delegation of ImportContinuation; this class does not widen the engine.
 *
 * @phpstan-type Form array{upload: string, offset: int, next_row: int, file_rows: int, rules: int, lines: list<int>, stats: mixed, scan: bool}
 */
final class RedirectCsvContinuation {

	/**
	 * The words of the request of a part, in the order RedirectCsvPlanner writes them, and, last, the marker of a scan-only part.
	 */
	private const KEYS = array( 'op', 'scope', 'upload', 'file', 'offset', 'next_row', 'file_rows', 'file_errors', 'lines', 'stats' );

	/**
	 * The counters of the summary of the request, in the order of the planner of the rules.
	 */
	private const STATS_KEYS = array( 'rules', 'planned', 'unchanged', 'unchecked', 'skipped', 'losses' );

	/**
	 * The most any entry of a map of losses can say: every rule of a part with the most losses one rule keeps.
	 */
	private const LOSS_COUNT_MAX = Capacity::REDIRECTS_PER_OPERATION * Capacity::LOSSES_PER_ITEM;

	/**
	 * The most characters of the plain file name the upload keeps.
	 */
	private const NAME_MAX = 80;

	/**
	 * Whether an operation is a redirect operation made from a file: the kind of the redirects with the operation word of a file (it does not say it can continue).
	 *
	 * @param Operation $op The stored operation.
	 */
	public static function handles( Operation $op ): bool {
		return Operation::KIND_REDIRECTS === $op->kind && 'redirectcsv' === ( $op->request['op'] ?? null );
	}

	/**
	 * What a stored operation says about the next part of its file: the parameters it stored (the upload, nothing else) and the row to continue from, or the fixed word of why it cannot continue.
	 * The keys, the types and the words of "reason" are those of ImportContinuation::continuation(). "refused" is the number of records the part skipped, which the person has to acknowledge before
	 * the job goes on; it is zero only when the validated summary says zero. "scan" is true for a scan-only part.
	 *
	 * @param Operation $op The stored operation (the raw one, as the engine read it).
	 * @return array{ok: bool, reason: string, kind: string, provider: string, params: array<string, mixed>, after: int, scan: bool, refused: int}
	 */
	public static function continuation( Operation $op ): array {
		$none = array(
			'ok'       => false,
			'reason'   => 'not_continuable',
			'kind'     => $op->kind,
			'provider' => $op->provider,
			'params'   => array(),
			'after'    => 0,
			'scan'     => false,
			'refused'  => 0,
		);

		if ( ! self::handles( $op ) ) {
			return $none;
		}

		if ( Operation::COMPLETED !== $op->status ) {
			return array_replace( $none, array( 'reason' => 'not_completed' ) );
		}

		if ( null === $op->next ) {
			return array_replace( $none, array( 'reason' => 'no_next' ) );
		}

		$form = self::form( $op->provider, $op->request );

		if ( null === $form ) {
			return array_replace( $none, array( 'reason' => 'request_invalid' ) );
		}

		$cursor = self::cursor( $op->next, $form );

		if ( null === $cursor ) {
			return array_replace( $none, array( 'reason' => 'cursor_invalid' ) );
		}

		$params = array( 'upload' => $form['upload'] );

		if ( $form['scan'] ) {
			$scan = self::scan_of( $op );

			if ( null === $scan ) {
				return array_replace( $none, array( 'reason' => 'scan_invalid' ) );
			}

			return array_replace(
				$none,
				array(
					'ok'      => true,
					'reason'  => '',
					'params'  => $params,
					'after'   => $cursor,
					'scan'    => true,
					'refused' => $scan['refused'],
				)
			);
		}

		if ( ! self::items_agree( $op, $form ) ) {
			return array_replace( $none, array( 'reason' => 'items_disagree' ) );
		}

		$summary = self::summary( $form, count( $op->items ) );

		if ( null === $summary ) {
			return array_replace( $none, array( 'reason' => 'summary_invalid' ) );
		}

		return array_replace(
			$none,
			array(
				'ok'      => true,
				'reason'  => '',
				'params'  => $params,
				'after'   => $cursor,
				'refused' => $summary['refused'],
			)
		);
	}

	/**
	 * The numbers of a stored part: how many file records it selected, how many of them were already stored with the same definition, and how many it skipped. Null for an operation this class does not
	 * read and for one that is not exactly a part the planner writes (its request, its cursor or end, its journal or its counts are not valid): a caller never reads null as "nothing was refused".
	 * Numbers only: no rule, no line, no file name.
	 *
	 * @param Operation $op The stored operation.
	 * @return array{looked_at: int, unchanged: int, refused: int}|null
	 */
	public static function summary_of( Operation $op ): ?array {
		if ( ! self::handles( $op ) ) {
			return null;
		}

		$form = self::form( $op->provider, $op->request );

		if ( null === $form || ! self::ends_agree( $op->next, $form ) ) {
			return null;
		}

		if ( $form['scan'] ) {
			$scan = self::scan_of( $op );

			return null === $scan ? null : array(
				'looked_at' => $scan['looked_at'],
				'unchanged' => $scan['unchanged'],
				'refused'   => $scan['refused'],
			);
		}

		return self::items_agree( $op, $form ) ? self::summary( $form, count( $op->items ) ) : null;
	}

	/**
	 * What a stored operation says about being a scan-only part: its counts, or null when it is not one (it has an item, it has no marker, or the part is not exactly what scan_request() accepts).
	 *
	 * @param Operation $op The stored operation.
	 * @return array{looked_at: int, unchanged: int, refused: int, from: string, shares: int}|null
	 */
	public static function scan_of( Operation $op ): ?array {
		if ( ! self::handles( $op ) || array() !== $op->items || ! array_key_exists( 'scan', $op->request ) ) {
			return null;
		}

		return self::scan_request( $op->kind, $op->provider, $op->request, $op->next );
	}

	/**
	 * Whether a request and a cursor are exactly a scan-only part of a redirect file, and what it says. It qualifies only when EVERYTHING holds: the kind is the redirects and the provider is empty, the
	 * request is exactly the request of the planner with, appended last, the marker with exactly the keys v (1), from (empty or the 32 lower hex digits of an operation) and shares (1), the cursor is
	 * exactly offset => next_row beyond the start and short of the end of the file, and the counts are valid for a part with no item (nothing planned). A forged or self-contradicting request is never a
	 * scan part and can never make a part pass unknown work.
	 *
	 * @param string                    $kind     An Operation kind.
	 * @param string                    $provider The provider of the operation (empty).
	 * @param array<string, mixed>      $request  The request of a plan or of a stored operation.
	 * @param array<string, mixed>|null $next     Its cursor.
	 * @return array{looked_at: int, unchanged: int, refused: int, from: string, shares: int}|null
	 */
	public static function scan_request( string $kind, string $provider, array $request, ?array $next ): ?array {
		if ( Operation::KIND_REDIRECTS !== $kind || null === $next ) {
			return null;
		}

		$form = self::form( $provider, $request );

		if ( null === $form || ! $form['scan'] || null === self::cursor( $next, $form ) ) {
			return null;
		}

		$scan = $request['scan'];

		if ( ! is_array( $scan ) || array( 'v', 'from', 'shares' ) !== array_keys( $scan ) || 1 !== $scan['v'] || 1 !== $scan['shares'] || ! is_string( $scan['from'] ) || 1 !== preg_match( '/^(?:[0-9a-f]{32})?$/D', $scan['from'] ) ) {
			return null;
		}

		$summary = self::summary( $form, 0 );

		if ( null === $summary ) {
			return null;
		}

		return array(
			'looked_at' => $summary['looked_at'],
			'unchanged' => $summary['unchanged'],
			'refused'   => $summary['refused'],
			'from'      => $scan['from'],
			'shares'    => 1,
		);
	}

	/**
	 * The plan of a scan-only part, made from the plan of one part of RedirectCsvPlanner that has no item and has records after it: the same request with, appended last, the marker, the same cursor
	 * and no item. Null when the plan is not exactly that (a refusal, an item, the end of the file, a marker already there) or when the result is not a scan that scan_request() accepts.
	 *
	 * @param Plan   $plan The plan of one part.
	 * @param string $from The identifier of the operation the scan continues from, empty for none.
	 */
	public static function scan_plan( Plan $plan, string $from ): ?Plan {
		if ( ! $plan->is_ok() || array() !== $plan->items || null === $plan->next || array_key_exists( 'scan', $plan->request ) || 1 !== preg_match( '/^(?:[0-9a-f]{32})?$/D', $from ) ) {
			return null;
		}

		$request         = $plan->request;
		$request['scan'] = array(
			'v'      => 1,
			'from'   => $from,
			'shares' => 1,
		);

		return null === self::scan_request( Operation::KIND_REDIRECTS, '', $request, $plan->next ) ? null : Plan::ok( array(), $request, $plan->next );
	}

	/**
	 * The strict reading of the request of a part: exactly the keys of the planner in its order (and, last, the marker of a scan-only part), the provider empty, and each value checked against its own
	 * form and bound. The counters of the summary are judged by summary(), not here (so a part with bad counts says summary_invalid, not request_invalid); only their presence is.
	 *
	 * @param string               $provider The provider of the operation.
	 * @param array<string, mixed> $request  The request.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return Form|null
	 */
	private static function form( string $provider, array $request ): ?array {
		$found = array_keys( $request );

		if ( '' !== $provider || ( self::KEYS !== $found && array_merge( self::KEYS, array( 'scan' ) ) !== $found ) ) {
			return null;
		}

		$upload = $request['upload'];
		$file   = $request['file'];
		$offset = $request['offset'];
		$row    = $request['next_row'];
		$rows   = $request['file_rows'];
		$errors = $request['file_errors'];
		$lines  = $request['lines'];

		if ( 'redirectcsv' !== $request['op'] || 'redirects' !== $request['scope'] || ! is_string( $upload ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $upload ) ) {
			return null;
		}

		if ( ! is_string( $file ) || strlen( $file ) > self::NAME_MAX || 1 !== preg_match( '/^[A-Za-z0-9._\- ]*$/D', $file ) ) {
			return null;
		}

		// $rows is at least 1 without its own test: the offset is not negative, the next row is after it, and the rows are not fewer than the next row.
		if ( ! is_int( $offset ) || ! is_int( $row ) || ! is_int( $rows ) || ! is_int( $errors ) || $offset < 0 || $row <= $offset || $row > $rows || $rows > Capacity::CSV_ROWS || $errors < 0 || $errors > Capacity::CSV_ROWS || $rows + $errors > Capacity::CSV_ROWS ) {
			return null;
		}

		$selected = $row - $offset;

		if ( $selected > Capacity::REDIRECTS_PER_OPERATION || ! is_array( $lines ) || ! array_is_list( $lines ) || count( $lines ) !== $selected ) {
			return null;
		}

		$previous = 1;

		foreach ( $lines as $line ) {
			if ( ! is_int( $line ) || $line <= $previous || $line > Capacity::CSV_BYTES + 1 ) {
				return null;
			}

			$previous = $line;
		}

		return array(
			'upload'    => $upload,
			'offset'    => $offset,
			'next_row'  => $row,
			'file_rows' => $rows,
			'rules'     => $selected,
			'lines'     => $lines,
			'stats'     => $request['stats'],
			'scan'      => array_key_exists( 'scan', $request ),
		);
	}

	/**
	 * The cursor of a part that has more to read: exactly the key offset, a whole number that is the row the request says the part ended at (so beyond the start of the part) and short of the end of
	 * the file. Null otherwise.
	 *
	 * @param array<string, mixed> $next The stored cursor.
	 * @param array<string, mixed> $form The request as form() read it.
	 *
	 * @phpstan-param Form $form
	 */
	private static function cursor( array $next, array $form ): ?int {
		if ( array( 'offset' ) !== array_keys( $next ) || ! is_int( $next['offset'] ) || $next['offset'] !== $form['next_row'] || $next['offset'] <= $form['offset'] || $next['offset'] >= $form['file_rows'] ) {
			return null;
		}

		return $next['offset'];
	}

	/**
	 * Whether the cursor of a part and the end of its file agree: no cursor exactly when the part reached the last record, and exactly offset => next_row otherwise.
	 *
	 * @param array<string, mixed>|null $next The stored cursor.
	 * @param array<string, mixed>      $form The request as form() read it.
	 *
	 * @phpstan-param Form $form
	 */
	private static function ends_agree( ?array $next, array $form ): bool {
		if ( null === $next ) {
			return $form['next_row'] === $form['file_rows'];
		}

		return null !== self::cursor( $next, $form );
	}

	/**
	 * Whether the journal of an ordinary part is the journal of THIS part of THIS file. It holds at least one item and at most the records the part selected, the indexes are 1, 2, 3 and so on, and
	 * every item is the planned write of one rule (target rule, object rule, no object, no key) whose source has no provider, is read on the site of the operation, names no source object, and has the
	 * single source key redirectcsv:UPLOAD:OFFSET:POSITION with the upload and the offset of the request and a position that is a whole number from 1 to the records selected, each one beyond the one
	 * before. The item has exactly one field "rule" that was not set before (null) and gets a non-empty text within the bound of one item, and which carries the same source key with the source
	 * state of a text. The state of the item is not judged (the operation is finished and its items are in whatever state the run left them).
	 *
	 * @param Operation            $op   The stored operation.
	 * @param array<string, mixed> $form The request as form() read it.
	 *
	 * @phpstan-param Form $form
	 */
	private static function items_agree( Operation $op, array $form ): bool {
		$count = count( $op->items );

		if ( $count < 1 || $count > Capacity::REDIRECTS_PER_OPERATION || $count > $form['rules'] || ! array_is_list( $op->items ) ) {
			return false;
		}

		$position = 0;

		foreach ( $op->items as $number => $item ) {
			if ( $item->index !== $number + 1 || Item::TARGET_RULE !== $item->target || Item::OBJECT_RULE !== $item->object_type || 0 !== $item->object_id || '' !== $item->key ) {
				return false;
			}

			$source = $item->source;

			if ( '' !== $source['p'] || $op->blog !== $source['sb'] || $op->site !== $source['sh'] || 0 !== $source['so'] || 1 !== count( $source['sk'] ) ) {
				return false;
			}

			$named = $source['sk'][0];

			if ( 1 !== preg_match( '/^redirectcsv:([0-9a-f]{32}):(0|[1-9][0-9]{0,6}):([1-9][0-9]{0,3})$/D', $named, $found ) || $form['upload'] !== $found[1] || (string) $form['offset'] !== $found[2] ) {
				return false;
			}

			$at = (int) $found[3];

			if ( $at <= $position || $at > $form['rules'] ) {
				return false;
			}

			$position = $at;

			if ( 1 !== count( $item->fields ) || ! array_is_list( $item->fields ) ) {
				return false;
			}

			$change = $item->fields[0];

			if ( 'rule' !== $change->field || null !== $change->before || ! is_string( $change->after ) || '' === $change->after || strlen( $change->after ) > Capacity::ITEM_BYTES || $named !== $change->source_key || 's' !== $change->source_state ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The numbers of a valid summary of the request, for a part with the given number of items (0 for a scan-only part): exactly the keys rules, planned, unchanged, unchecked, skipped and losses; the
	 * counters whole numbers from zero to the records of a part; "rules" is the records the part selected; every selected record is planned, left as it was (unchanged) or skipped; "planned" is the number
	 * of items; "unchecked" (planned rules whose chain could not be followed) is at most "planned"; and the losses a bounded map of known words to positive counts. "looked_at" is "rules", "unchanged" is
	 * "unchanged" and "refused" is "skipped"; the errors of the file are not added.
	 *
	 * @param array<string, mixed> $form  The request as form() read it.
	 * @param int                  $items The number of items of the part.
	 * @return array{looked_at: int, unchanged: int, refused: int}|null
	 *
	 * @phpstan-param Form $form
	 */
	private static function summary( array $form, int $items ): ?array {
		$stats = $form['stats'];

		if ( ! is_array( $stats ) || array_keys( $stats ) !== self::STATS_KEYS ) {
			return null;
		}

		foreach ( array_diff( self::STATS_KEYS, array( 'losses' ) ) as $key ) {
			$value = $stats[ $key ];

			if ( ! is_int( $value ) || $value < 0 || $value > Capacity::REDIRECTS_PER_OPERATION ) {
				return null;
			}
		}

		if ( $stats['rules'] !== $form['rules'] || $stats['planned'] !== $items || $stats['rules'] !== $stats['planned'] + $stats['unchanged'] + $stats['skipped'] || $stats['unchecked'] > $stats['planned'] || ! self::losses_valid( $stats['losses'] ) ) {
			return null;
		}

		return array(
			'looked_at' => $stats['rules'],
			'unchanged' => $stats['unchanged'],
			'refused'   => $stats['skipped'],
		);
	}

	/**
	 * Whether a value is a map of the losses of a part: at most LOSS_SUMMARY entries, each key a known word of Code and each count a whole number from 1 to LOSS_COUNT_MAX.
	 *
	 * @param mixed $map Any value.
	 */
	private static function losses_valid( mixed $map ): bool {
		if ( ! is_array( $map ) || count( $map ) > Capacity::LOSS_SUMMARY ) {
			return false;
		}

		foreach ( $map as $word => $count ) {
			if ( ! is_string( $word ) || ! Code::is_known( $word ) || ! is_int( $count ) || $count < 1 || $count > self::LOSS_COUNT_MAX ) {
				return false;
			}
		}

		return true;
	}
}
