<?php
/**
 * The next part of a job of a source import, a redirect import or a CSV file: the one strict reader of what a finished part stored, and the scan-only part.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;

/**
 * THE CONTINUATION. A large job of a source import (the posts or the terms of Yoast SEO, Rank Math, SEOPress or All in One SEO), of a redirect import or of an uploaded CSV file is
 * made in parts: each part is a preview of its own, confirmed on its own, and the planner of the family says where the next one starts (the cursor of the operation). The next part is
 * made by the SERVER from the stored operation of the part before it, never from a cursor, a provider, a mode, a list of documents or a file identifier that a client sends:
 * continuation() is the ONE strict reader of what that operation stored. It judges, in this order and with a fixed word of REASONS for the first thing that fails: that the operation is
 * of a kind this class reads and that its request is of that kind (not_continuable), that it was confirmed and finished (not_completed), that it has a cursor (no_next), that its
 * request is EXACTLY what the planner of its family writes, key by key and in that order, and that the provider named on the operation is the one the request is for
 * (request_invalid), that the cursor is exactly the key the family uses, a whole number beyond the start of the part (cursor_invalid: a part never continues from where it began, so a
 * cursor can neither replay nor go back), that the journal agrees with the request (items_disagree: every item is an item of THIS job: its document, its object, its taxonomy and its
 * provider), and that the summary of the request that counts what was looked at, left as it was and refused is exactly what the planner writes (summary_invalid). Nothing is
 * reconstructed: a request of another shape, an earlier build's or a forged one is refused and never repaired or made up.
 *
 * WHAT STAYS UNRESOLVED. A part is made by looking at more source objects than it holds. The ones it holds are its items. The others were left as they were (nothing to change: not
 * unresolved) or refused: the source object could not be imported and is NOT an item, and the next part starts beyond it, so nothing would look at it again. What "refused" means is
 * the family's own, read from its own summary and never from one equation for all: for a source import the objects that were refused (a damaged source value, a document that cannot
 * be written), the objects the person may not edit and the objects whose rollback data was too large; for the redirects the source rows and rules that were skipped (not valid, a
 * duplicate of a stored rule with another definition, a loop, a chain that is too long, a row that could not be read); for a CSV file the rows that were refused (object missing, not
 * allowed, unreadable, not valid). unresolved() adds that number ONCE to the items that were not written, and the facade asks for an acknowledgment whenever the sum is above zero.
 * The losses that the preview already lists for the items it holds are not counted here (they are shown with the items); the rows that the file itself lost when it was uploaded are
 * reported by the upload, not by a part.
 *
 * THE UNITS OF THE COUNTS ARE NOT THE SAME FOR THE THREE FAMILIES, and no total is made up that mixes them. "looked_at" is, for a source import, the objects the scan walked (including the
 * ones the source holds nothing for, which need nothing: so it is NOT the sum of "unchanged" and "refused"); for the redirects, the source records that were converted into rules (the
 * reader drops some raw entries before that, and the planner adds those to "skipped" only: so "refused" can be larger than "looked_at", and the two are never presented as parts of one
 * whole); for a CSV file, the rows of the file looked at, which are exactly the rows planned, left as they were and refused. Two limits of the redirect planner are kept as they are and
 * reported, not repaired: the entries a page of the reader skipped are counted by the part that read that page, and the next part reads the page again from its cursor, and a row of
 * rules that did not fit the part is counted by it and again by the part that takes it. "refused" can therefore be higher than the entries that are really left behind, never lower; it only
 * asks for the acknowledgment, it never hides one.
 *
 * THE SCAN-ONLY PART. A stretch of the source in which nothing needs a write, with more to look at, has no item, and the engine stores no operation without an item. So that the job can
 * still go on from the server, the facade makes of the stretch (and of the stretches before it in which nothing needed a decision, at most SCAN_SHARES in all) a plan with NO item whose
 * request carries a strict marker (scan: v, from, shares), the counts of everything that was looked at (the same summary as any part of the family, added up) and a cursor that
 * advances, and Engine::create_import_scan() journals it as a clearly labelled, digest-covered preview of its own that a person confirms (nothing is written) or cancels. Only
 * scan_request() decides whether a request and a cursor are such a part. A stretch in which anything was refused ENDS the scan and is recorded in it: the next call needs the
 * acknowledgment for it and never passes it over silently. A source that cannot be read is never a scan: the planner refuses it (read_failed, absent, unreadable, too large) and
 * nothing is stored.
 *
 * A REDIRECT CSV FILE ("redirectcsv", the kind redirects) is the one part of this family that is not judged here: continuation(), summary_of(), scan_of() and scan_request() hand an operation or
 * a request of that op to RedirectCsvContinuation first, which answers in the same shape and words, and unresolved() reads its validated summary like any other. Nothing else of this class
 * (fits, form, cursor, scan_plan, is_empty_share, cursor_of, merge) knows it: its scan plan is made by RedirectCsvContinuation::scan_plan() and stored through Engine::create_import_scan().
 */
final class ImportContinuation {

	/**
	 * The words that say why an operation cannot continue: the nine that continuation() answers, in the order it asks them, and the three more that the facade adds (unresolved rows that
	 * were not acknowledged, an operation that changed while the part was made, and a stretch that has nothing to write and more to look at but cannot be recorded as a scan). Fixed
	 * words, never a value.
	 */
	public const REASONS = array( 'not_continuable', 'not_completed', 'no_next', 'request_invalid', 'cursor_invalid', 'items_disagree', 'scan_invalid', 'summary_invalid', 'unresolved_rows', 'changed_meanwhile', 'scan_unavailable' );

	/**
	 * How many shares (each one a preview of the planner of the family, bounded by it) one scan-only part may cover. The same bound as a bulk "set".
	 */
	public const SCAN_SHARES = BulkPlanner::SCAN_SHARES;

	/**
	 * The kinds of operation this class reads.
	 */
	private const KINDS = array( Operation::KIND_IMPORT, Operation::KIND_REDIRECTS, Operation::KIND_CSV );

	/**
	 * The most any counter of a summary can say, the most entries of a map of words, and the most refusals a CSV summary names.
	 */
	private const COUNT_MAX    = 1000000;
	private const MAP_MAX      = 200;
	private const ERRORS_SHOWN = 50;

	/**
	 * The most source rows one share of the redirect planner reads (its own bound, 400 rows, and the page that crosses it).
	 */
	private const REDIRECT_ROWS = 500;

	/**
	 * Whether an operation is of a kind that this class reads (it does not say it can continue).
	 *
	 * @param Operation $op The stored operation.
	 */
	public static function handles( Operation $op ): bool {
		return in_array( $op->kind, self::KINDS, true );
	}

	/**
	 * What a stored operation says about the next part of its job: the planner parameters it stored and the cursor to continue after, or the fixed word of why it cannot continue (see
	 * the class comment: this is the one strict reader of the continuation). The parameters are returned only to the server code that asks for a part; they are never published. "scan"
	 * is true for a SCAN-ONLY part and "refused" is the number of source objects that were looked at and refused for the part (the family's own meaning), which the person has to
	 * acknowledge before the job goes on; it is zero only when the validated summary says zero.
	 *
	 * @param Operation $op The stored operation (the raw one, as the engine read it for a person who may manage it).
	 * @return array{ok: bool, reason: string, kind: string, provider: string, params: array<string, mixed>, after: int, scan: bool, refused: int} "ok" is true only for a part that can be continued; "reason" is one of REASONS otherwise, and empty when "ok". "params" are the closed parameters of the planner of the family (import: scope, targets, mode, accept_semantic, taxonomy; redirects: none; csv: upload, mode); "after" is the place the next part starts: an object or rule ID, or a row of the file.
	 */
	public static function continuation( Operation $op ): array {
		// A part of a stored redirect CSV file has its own strict reader (same answer, same words); nothing below judges it.
		if ( RedirectCsvContinuation::handles( $op ) ) {
			return RedirectCsvContinuation::continuation( $op );
		}

		$none = array(
			'ok'       => false,
			'reason'   => '',
			'kind'     => $op->kind,
			'provider' => $op->provider,
			'params'   => array(),
			'after'    => 0,
			'scan'     => false,
			'refused'  => 0,
		);

		$request = $op->request;

		if ( ! self::fits( $op->kind, $request ) ) {
			return array_replace( $none, array( 'reason' => 'not_continuable' ) );
		}

		if ( Operation::COMPLETED !== $op->status ) {
			return array_replace( $none, array( 'reason' => 'not_completed' ) );
		}

		if ( null === $op->next ) {
			return array_replace( $none, array( 'reason' => 'no_next' ) );
		}

		$form = self::form( $op->kind, $op->provider, $request );

		if ( null === $form ) {
			return array_replace( $none, array( 'reason' => 'request_invalid' ) );
		}

		$cursor = self::cursor( $op->kind, $op->next, $request, $form['start'] );

		if ( null === $cursor ) {
			return array_replace( $none, array( 'reason' => 'cursor_invalid' ) );
		}

		// A SCAN-ONLY part (no item, and exactly the marker that scan_request() accepts): the marker and the counts are judged there, and a part that carries a marker never has an item.
		if ( array_key_exists( 'scan', $request ) ) {
			$scan = self::scan_of( $op );

			if ( null === $scan ) {
				return array_replace( $none, array( 'reason' => 'scan_invalid' ) );
			}

			return array_replace(
				$none,
				array(
					'ok'      => true,
					'params'  => $form['params'],
					'after'   => $cursor,
					'scan'    => true,
					'refused' => $scan['refused'],
				)
			);
		}

		// The journal has to say the same as the request: every item is an item of THIS job (its document, its object, its taxonomy, its provider).
		if ( array() === $op->items || ! self::items_agree( $op, $form['params'] ) ) {
			return array_replace( $none, array( 'reason' => 'items_disagree' ) );
		}

		// The counts of what was looked at, left as it was and refused have to be exactly what the planner writes: a summary that is missing or does not add up is a part that does not
		// continue, never a part with nothing refused.
		$summary = self::summary( $op->kind, $request, count( $op->items ), 1, false, $op->next );

		if ( null === $summary ) {
			return array_replace( $none, array( 'reason' => 'summary_invalid' ) );
		}

		return array_replace(
			$none,
			array(
				'ok'      => true,
				'params'  => $form['params'],
				'after'   => $cursor,
				'refused' => $summary['refused'],
			)
		);
	}

	/**
	 * What a stored operation says, in numbers, about the source entries that were looked at for it: how many were looked at, how many were left as they were, and how many were refused
	 * (the family's own meaning AND unit, see THE UNITS in the class comment: objects, redirect records or rows of a file, which are not added to each other and do not always add up to
	 * "looked_at"). For a SCAN-ONLY part the counts are those of the summary that scan_request() accepts; for an ordinary part (it has items) they
	 * are those of the summary of its request, and only when it is exactly what the planner writes. Null for an operation this class does not read and for one whose summary is not valid:
	 * a caller never reads null as "nothing was refused" (continuation() says summary_invalid or scan_invalid and the part does not continue). Numbers only: no value, no object, no cursor.
	 *
	 * @param Operation $op The stored operation.
	 * @return array{looked_at: int, unchanged: int, refused: int}|null
	 */
	public static function summary_of( Operation $op ): ?array {
		if ( RedirectCsvContinuation::handles( $op ) ) {
			return RedirectCsvContinuation::summary_of( $op );
		}

		if ( ! self::fits( $op->kind, $op->request ) || null === self::form( $op->kind, $op->provider, $op->request ) ) {
			return null;
		}

		if ( array_key_exists( 'scan', $op->request ) ) {
			$scan = self::scan_of( $op );

			return null === $scan ? null : array(
				'looked_at' => $scan['looked_at'],
				'unchanged' => $scan['unchanged'],
				'refused'   => $scan['refused'],
			);
		}

		return array() === $op->items ? null : self::summary( $op->kind, $op->request, count( $op->items ), 1, false, $op->next );
	}

	/**
	 * What a stored operation says about being a SCAN-ONLY part: its counts, or null when it is not one (it has an item, it has no marker, or the marker is not exactly what scan_request()
	 * accepts). Numbers and the identifier of the part it continued from only.
	 *
	 * @param Operation $op The stored operation.
	 * @return array{looked_at: int, unchanged: int, refused: int, from: string, shares: int}|null
	 */
	public static function scan_of( Operation $op ): ?array {
		if ( RedirectCsvContinuation::handles( $op ) ) {
			return RedirectCsvContinuation::scan_of( $op );
		}

		if ( ! self::handles( $op ) || array() !== $op->items || ! array_key_exists( 'scan', $op->request ) ) {
			return null;
		}

		return self::scan_request( $op->kind, $op->provider, $op->request, $op->next );
	}

	/**
	 * Whether a request and a cursor are exactly a SCAN-ONLY part of a job of the family, and what it says. It qualifies only when EVERYTHING holds: the request is the request of the
	 * family exactly as its planner writes it (form()), the cursor lies beyond the start, the marker "scan" has exactly the keys v (1), from (the identifier of the part it continued from,
	 * or empty for the first part) and shares (1 to SCAN_SHARES), and the summary of the request is a valid summary of the family for a part with no item, added up over that many shares
	 * (summary()). A request that is forged or contradicts itself is never a scan part and can never make a part pass unknown work.
	 *
	 * @param string                    $kind     An Operation kind.
	 * @param string                    $provider The provider of the operation, empty for a CSV file.
	 * @param array<string, mixed>      $request  The request of a plan or of a stored operation.
	 * @param array<string, mixed>|null $next     Its cursor.
	 * @return array{looked_at: int, unchanged: int, refused: int, from: string, shares: int}|null The counts the scan says, null when it is not a valid scan-only part.
	 */
	public static function scan_request( string $kind, string $provider, array $request, ?array $next ): ?array {
		// The scan of a redirect CSV file is judged only by its own reader; the redirects of a source (op "redirects") stay below.
		if ( Operation::KIND_REDIRECTS === $kind && 'redirectcsv' === ( $request['op'] ?? null ) ) {
			return RedirectCsvContinuation::scan_request( $kind, $provider, $request, $next );
		}

		if ( null === $next || ! self::fits( $kind, $request ) ) {
			return null;
		}

		$form = self::form( $kind, $provider, $request );

		if ( null === $form || null === self::cursor( $kind, $next, $request, $form['start'] ) ) {
			return null;
		}

		$scan = $request['scan'] ?? null;

		if ( ! is_array( $scan ) || array( 'v', 'from', 'shares' ) !== array_keys( $scan ) || 1 !== $scan['v'] || ! is_string( $scan['from'] ) || 1 !== preg_match( '/^(?:[0-9a-f]{32})?$/D', $scan['from'] ) || ! is_int( $scan['shares'] ) || $scan['shares'] < 1 || $scan['shares'] > self::SCAN_SHARES ) {
			return null;
		}

		$summary = self::summary( $kind, $request, 0, $scan['shares'], true, $next );

		if ( null === $summary ) {
			return null;
		}

		return array(
			'looked_at' => $summary['looked_at'],
			'unchanged' => $summary['unchanged'],
			'refused'   => $summary['refused'],
			'from'      => $scan['from'],
			'shares'    => $scan['shares'],
		);
	}

	/**
	 * Whether a plan is an empty share that has more to look at, whatever its place: a stretch of the source in which nothing needs a write (see cursor_of(), which also asks that the place
	 * moves forward). A plan that is such a share and whose place does not move forward cannot be made a scan and is reported by the facade; it is never a successful empty answer.
	 *
	 * @param string $kind An Operation kind.
	 * @param Plan   $plan The plan of one share.
	 */
	public static function is_empty_share( string $kind, Plan $plan ): bool {
		if ( Operation::KIND_CSV === $kind ) {
			return ! $plan->is_ok() && Code::SCAN_LIMIT === $plan->code && is_array( $plan->request['next'] ?? null );
		}

		return $plan->is_ok() && array() === $plan->items && null !== $plan->next;
	}

	/**
	 * The place an empty share ended at, when the share looked at a stretch of the source, found nothing to write and has more to look at: the plan of the planner of the family that says
	 * so (a source import and the redirects: an ok plan with no item and a cursor; a CSV file: the refusal scan_limit with the cursor in its request), when the cursor lies beyond the place the
	 * share started from. Null for any other plan (it has an item, it is the end of the source, it is a refusal, or the place does not advance).
	 *
	 * @param string $kind  An Operation kind.
	 * @param Plan   $plan  The plan of one share.
	 * @param int    $place The place the share started from.
	 */
	public static function cursor_of( string $kind, Plan $plan, int $place ): ?int {
		if ( Operation::KIND_CSV === $kind ) {
			$next = $plan->request['next'] ?? null;
			$key  = 'offset';

			if ( $plan->is_ok() || Code::SCAN_LIMIT !== $plan->code ) {
				return null;
			}
		} else {
			$next = $plan->next;
			$key  = 'after';

			if ( ! $plan->is_ok() || array() !== $plan->items ) {
				return null;
			}
		}

		if ( ! is_array( $next ) || array( $key ) !== array_keys( $next ) || ! is_int( $next[ $key ] ) || $next[ $key ] <= $place ) {
			return null;
		}

		return $next[ $key ];
	}

	/**
	 * The plan of a SCAN-ONLY part, made from the plans of the shares that were looked at (each one empty with more to look at, see cursor_of(); the last one ends the scan): the request of
	 * the last share with the start moved back to where the whole scan started, the counts of every share added up, the marker, and the cursor the last share reached. Null when what it is
	 * made of does not qualify (a share that is not an empty share with more to look at, a summary that is missing or does not add up, a place that does not advance): nothing is journalled
	 * for it, and the answer says so (scan_unavailable).
	 *
	 * @param string           $kind     An Operation kind.
	 * @param string           $provider The provider of the job, empty for a CSV file.
	 * @param array<int, Plan> $shares   The plans of the shares, in the order they were made (at least one, at most SCAN_SHARES).
	 * @param int              $start    The place the whole scan started from.
	 * @param string           $from     The identifier of the operation the scan continues from, empty for none.
	 *
	 * @phpstan-param list<Plan> $shares
	 */
	public static function scan_plan( string $kind, string $provider, array $shares, int $start, string $from ): ?Plan {
		$count = count( $shares );

		if ( $count < 1 || $count > self::SCAN_SHARES || ! in_array( $kind, self::KINDS, true ) ) {
			return null;
		}

		$last   = $shares[ $count - 1 ];
		$cursor = self::cursor_of( $kind, $last, $start );
		$merged = self::stats_of( $shares[0] );

		if ( null === $cursor || null === $merged ) {
			return null;
		}

		for ( $position = 1; $position < $count; ++$position ) {
			$more   = self::stats_of( $shares[ $position ] );
			$merged = null === $more ? null : self::merge( $kind, $merged, $more );

			if ( null === $merged ) {
				return null;
			}
		}

		$request = $last->request;
		$next    = array( ( Operation::KIND_CSV === $kind ? 'offset' : 'after' ) => $cursor );

		if ( Operation::KIND_CSV === $kind ) {
			unset( $request['next'] );

			$errors = array();

			foreach ( $shares as $share ) {
				$named = $share->request['errors'] ?? null;

				if ( ! is_array( $named ) ) {
					return null;
				}

				$errors = array_merge( $errors, array_values( $named ) );
			}

			$request['offset']   = $start;
			$request['errors']   = array_slice( $errors, 0, self::ERRORS_SHOWN );
			$request['next_row'] = $cursor;
		} else {
			$request['after'] = $start;
		}

		$request['stats'] = $merged;
		$request['scan']  = array(
			'v'      => 1,
			'from'   => $from,
			'shares' => $count,
		);

		return null === self::scan_request( $kind, $provider, $request, $next ) ? null : Plan::ok( array(), $request, $next );
	}

	/**
	 * How many objects of an operation are NOT written: the items in every state but "applied" (a conflict, a block, a failure, an uncertain write, a skipped object, and anything that is
	 * still pending or claimed) PLUS the source objects that were looked at and refused for the part, in an ordinary part and in a SCAN-ONLY one alike (they are never items, so they are added
	 * once and counted nowhere else: summary_of()). Objects that were left as they were are not counted. It is asked only of a part that continuation() accepted: a part whose summary is not
	 * valid is refused there and never reaches this count, so the zero that summary_of() gives for it cannot let a part continue.
	 *
	 * @param Operation $op The stored operation.
	 */
	public static function unresolved( Operation $op ): int {
		$count = self::summary_of( $op )['refused'] ?? 0;

		foreach ( $op->items as $item ) {
			if ( Item::APPLIED !== $item->state ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * The fixed sentence of a word of REASONS (plain English, for a tool; the screen says the same in its own words).
	 *
	 * @param string $reason The word.
	 */
	public static function reason_message( string $reason ): string {
		return match ( $reason ) {
			'not_continuable' => 'This operation is not an import of a source, a redirect import or a CSV file preview, so it has no next part of this kind.',
			'not_completed' => 'Only a part that was confirmed and finished can be followed by the next part.',
			'no_next' => 'This was the last part: there is nothing left to look at.',
			'request_invalid' => 'The stored request of this operation is not in the form this release reads, or its source does not agree with it, so the next part cannot be made from it.',
			'cursor_invalid' => 'The place where the next part would start is not valid, so the next part cannot be made from this operation.',
			'items_disagree' => 'The journal of this operation does not agree with its request, so the next part cannot be made from it.',
			'scan_invalid' => 'The scan this operation recorded is not exactly what the planner makes (its counts, its marker or its place do not agree), so the next part cannot be made from it.',
			'summary_invalid' => 'The counts this operation recorded of the objects it looked at are missing or do not add up, so the next part cannot be made from it.',
			'unresolved_rows' => 'Some objects of this part were not written, or were looked at and refused when it was planned and could not be imported. Acknowledge that they stay unresolved to continue.',
			'changed_meanwhile' => 'The operation changed while the next part was being made. Read it again.',
			'scan_unavailable' => 'The next stretch has nothing to write and more to look at, but it cannot be recorded as a scan-only part (the place it reached does not move forward, or the counts it recorded do not add up), so the job cannot go on by itself.',
			default => '',
		};
	}

	/**
	 * Whether a request is the request of the kind: the operation word and the scope the planners of that kind write.
	 *
	 * @param string               $kind    An Operation kind.
	 * @param array<string, mixed> $request The request.
	 */
	private static function fits( string $kind, array $request ): bool {
		$op    = $request['op'] ?? null;
		$scope = $request['scope'] ?? null;

		return match ( $kind ) {
			Operation::KIND_IMPORT => 'import' === $op && in_array( $scope, array( Provider::SCOPE_POSTS, Provider::SCOPE_TERMS ), true ),
			Operation::KIND_REDIRECTS => 'redirects' === $op && Provider::SCOPE_REDIRECTS === $scope,
			Operation::KIND_CSV => 'csv' === $op && 'csv' === $scope,
			default => false,
		};
	}

	/**
	 * The strict reading of the request of the kind: exactly the keys the planner of the family writes, in its order (and, last, the marker of a scan-only part), each one checked against its own
	 * form, and the provider that the operation names (a known source for a source import and the redirects, none for a CSV file). Returns the closed parameters the planner needs and the
	 * place the part started from, or null when anything is not exactly that.
	 *
	 * @param string               $kind     An Operation kind.
	 * @param string               $provider The provider of the operation.
	 * @param array<string, mixed> $request  The request.
	 * @return array{params: array<string, mixed>, start: int}|null
	 */
	private static function form( string $kind, string $provider, array $request ): ?array {
		if ( ! self::fits( $kind, $request ) ) {
			return null;
		}

		$keys = match ( $kind ) {
			Operation::KIND_IMPORT => array( 'op', 'scope', 'targets', 'mode', 'accept', 'taxonomy', 'after', 'stats' ),
			Operation::KIND_REDIRECTS => array( 'op', 'scope', 'after', 'notes', 'stats' ),
			default => array( 'op', 'scope', 'upload', 'offset', 'mode', 'stats', 'errors', 'file', 'next_row' ),
		};

		$found     = array_keys( $request );
		$with_scan = array_merge( $keys, array( 'scan' ) );

		if ( $found !== $keys && $found !== $with_scan ) {
			return null;
		}

		if ( Operation::KIND_CSV === $kind ) {
			$upload = $request['upload'];
			$offset = $request['offset'];
			$file   = $request['file'];

			if ( '' !== $provider || ! is_string( $upload ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $upload ) || ! is_int( $offset ) || $offset < 0 || ! in_array( $request['mode'], Provider::MODES, true ) || ! is_string( $file ) || strlen( $file ) > 255 || ! is_int( $request['next_row'] ) ) {
				return null;
			}

			return array(
				'params' => array(
					'upload' => $upload,
					'mode'   => $request['mode'],
				),
				'start'  => $offset,
			);
		}

		$after = $request['after'];

		if ( ! in_array( $provider, Provider::ALL, true ) || ! is_int( $after ) || $after < 0 ) {
			return null;
		}

		if ( Operation::KIND_REDIRECTS === $kind ) {
			if ( array( Code::REDIRECT_ORDER ) !== $request['notes'] ) {
				return null;
			}

			return array(
				'params' => array(),
				'start'  => $after,
			);
		}

		$terms    = Provider::SCOPE_TERMS === $request['scope'];
		$targets  = $request['targets'];
		$taxonomy = $request['taxonomy'];

		// The documents are texts, each of them once, in the order of Provider::TARGETS, and a term has only the SEO document.
		if ( ! is_array( $targets ) || array() === $targets || ! array_is_list( $targets ) || count( $targets ) !== count( array_filter( $targets, 'is_string' ) ) || array_values( array_intersect( Provider::TARGETS, $targets ) ) !== $targets || ( $terms && array( Provider::TARGET_SEO ) !== $targets ) ) {
			return null;
		}

		if ( ! in_array( $request['mode'], Provider::MODES, true ) || ! is_bool( $request['accept'] ) || ! is_string( $taxonomy ) || ( $terms ? 1 !== preg_match( '/^[a-z0-9_\-]{1,32}$/D', $taxonomy ) : '' !== $taxonomy ) ) {
			return null;
		}

		return array(
			'params' => array(
				'scope'           => $request['scope'],
				'targets'         => $targets,
				'mode'            => $request['mode'],
				'accept_semantic' => $request['accept'],
				'taxonomy'        => $taxonomy,
			),
			'start'  => $after,
		);
	}

	/**
	 * The cursor of a part: exactly the key the family uses ("after" for a source import and the redirects, "offset" for a CSV file), a whole number beyond the start of the part, and, for a
	 * CSV file, the row the request says the part ended at.
	 *
	 * @param string               $kind    An Operation kind.
	 * @param array<string, mixed> $next    The stored cursor.
	 * @param array<string, mixed> $request The request.
	 * @param int                  $start   The place the part started from.
	 */
	private static function cursor( string $kind, array $next, array $request, int $start ): ?int {
		$key = Operation::KIND_CSV === $kind ? 'offset' : 'after';

		if ( array( $key ) !== array_keys( $next ) || ! is_int( $next[ $key ] ) || $next[ $key ] <= $start ) {
			return null;
		}

		$planned = $request['next_row'] ?? null;

		if ( Operation::KIND_CSV === $kind && $next['offset'] !== $planned ) {
			return null;
		}

		return $next[ $key ];
	}

	/**
	 * Whether every item of an ordinary part is an item of THIS job: for a source import the document it asked for, the object type and the taxonomy of its scope, a real object and the
	 * provider of the operation; for the redirects a rule of the provider of the operation; for a CSV file the SEO document of a post or a term (a taxonomy for a term only) and no provider.
	 *
	 * @param Operation            $op     The stored operation.
	 * @param array<string, mixed> $params The closed parameters of the request (form()).
	 */
	private static function items_agree( Operation $op, array $params ): bool {
		foreach ( $op->items as $item ) {
			$provider = $item->source['p'] ?? null;

			$agrees = match ( $op->kind ) {
				Operation::KIND_IMPORT => self::import_item_agrees( $item, $params, $provider, $op->provider ),
				Operation::KIND_REDIRECTS => Item::TARGET_RULE === $item->target && Item::OBJECT_RULE === $item->object_type && 0 === $item->object_id && '' === $item->key && $provider === $op->provider,
				default => Item::TARGET_SEO === $item->target && in_array( $item->object_type, array( Item::OBJECT_POST, Item::OBJECT_TERM ), true ) && $item->object_id > 0 && ( Item::OBJECT_TERM === $item->object_type ? 1 === preg_match( '/^[a-z0-9_\-]{1,32}$/D', $item->key ) : '' === $item->key ) && '' === $provider,
			};

			if ( ! $agrees ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether one item of a source import is an item of this job: a document it asked for, the object type and the taxonomy of its scope, a real object and the provider of the operation.
	 *
	 * @param Item                 $item     The item.
	 * @param array<string, mixed> $params   The closed parameters of the request (form()).
	 * @param mixed                $provider The provider the item names.
	 * @param string               $expected The provider of the operation.
	 */
	private static function import_item_agrees( Item $item, array $params, mixed $provider, string $expected ): bool {
		$terms       = Provider::SCOPE_TERMS === $params['scope'];
		$object_type = $terms ? Item::OBJECT_TERM : Item::OBJECT_POST;
		$key         = $terms ? $params['taxonomy'] : '';

		return in_array( $item->target, (array) $params['targets'], true ) && $item->object_type === $object_type && $item->key === $key && $item->object_id > 0 && $provider === $expected;
	}

	/**
	 * The numbers of a valid summary of the family (see the three readers below), for a part with the given number of items. "looked_at" is what was looked at (objects of the source, rules
	 * of the source, or rows of the file), "unchanged" what needed no change, and "refused" what could not be imported (the family's own meaning).
	 *
	 * @param string                    $kind    An Operation kind.
	 * @param array<string, mixed>      $request The request.
	 * @param int                       $items   The number of items of the part (0 for a scan-only part).
	 * @param int                       $shares  How many shares the summary adds up (1 for an ordinary part).
	 * @param bool                      $scan    Whether the part is a scan-only part.
	 * @param array<string, mixed>|null $next    The cursor of the part.
	 * @return array{looked_at: int, unchanged: int, refused: int}|null
	 */
	private static function summary( string $kind, array $request, int $items, int $shares, bool $scan, ?array $next ): ?array {
		return match ( $kind ) {
			Operation::KIND_IMPORT => self::import_summary( $request, $items, $shares, $scan ),
			Operation::KIND_REDIRECTS => self::redirect_summary( $request, $items, $shares ),
			Operation::KIND_CSV => self::csv_summary( $request, $items, $shares, $next ),
			default => null,
		};
	}

	/**
	 * The summary of a part of a source import (ImportPlanner): exactly the keys scanned, with_data, objects, unchanged, forbidden, refused, too_large and losses (and, last, scan_limit, which
	 * is true when the share stopped at its bound and which a scan-only part always carries); whole numbers; every object that was looked at and held source data (with_data) is one of the
	 * objects that were planned (objects), left as they were (unchanged), not allowed to the person (forbidden), refused (refused) or too large (too_large), or, for each share, the one object
	 * that did not fit the part and starts the next one; objects that hold items (an object has one item per document, at most three); and a map of the losses by word. Refused here is the sum
	 * of forbidden, refused and too_large: source objects that were looked at and could not be imported.
	 *
	 * @param array<string, mixed> $request The request.
	 * @param int                  $items   The number of items of the part (0 for a scan-only part).
	 * @param int                  $shares  How many shares the summary adds up.
	 * @param bool                 $scan    Whether the part is a scan-only part.
	 * @return array{looked_at: int, unchanged: int, refused: int}|null
	 */
	private static function import_summary( array $request, int $items, int $shares, bool $scan ): ?array {
		$stats = $request['stats'] ?? null;
		$base  = array( 'scanned', 'with_data', 'objects', 'unchanged', 'forbidden', 'refused', 'too_large', 'losses' );

		if ( ! is_array( $stats ) || ( array_keys( $stats ) !== $base && array_keys( $stats ) !== array_merge( $base, array( 'scan_limit' ) ) ) ) {
			return null;
		}

		if ( ( array_key_exists( 'scan_limit', $stats ) && true !== $stats['scan_limit'] ) || ( $scan && true !== ( $stats['scan_limit'] ?? null ) ) ) {
			return null;
		}

		foreach ( array_diff( $base, array( 'losses' ) ) as $key ) {
			if ( ! self::counter( $stats[ $key ] ) ) {
				return null;
			}
		}

		$accounted = $stats['objects'] + $stats['unchanged'] + $stats['forbidden'] + $stats['refused'] + $stats['too_large'];

		if ( $stats['scanned'] > $shares * ( Capacity::SCAN_OBJECTS + Capacity::READ_PAGE ) || $stats['with_data'] > $stats['scanned'] || $stats['with_data'] < $accounted || $stats['with_data'] > $accounted + $shares ) {
			return null;
		}

		if ( $scan ? ( $stats['scanned'] < 1 || 0 !== $stats['objects'] || 0 !== $items ) : ( $stats['objects'] < 1 || $stats['objects'] > $items || $items > 3 * $stats['objects'] ) ) {
			return null;
		}

		if ( null === self::word_map( $stats['losses'] ) ) {
			return null;
		}

		return array(
			'looked_at' => $stats['scanned'],
			'unchanged' => $stats['unchanged'],
			'refused'   => $stats['forbidden'] + $stats['refused'] + $stats['too_large'],
		);
	}

	/**
	 * The summary of a part of a redirect import (RedirectPlanner): exactly the keys rows, rules, planned, unchanged, unchecked, skipped and losses; whole numbers; "planned" is the number of items
	 * (none for a scan-only part); the rows that were looked at are at most what each share reads (and the source records of the rows are at least as many as the rows); a map of the losses by
	 * word. The planner converts a source row into none, one or several rules, so the numbers have no common equation: each counter is only bounded. Refused here is "skipped": the source
	 * rows and rules that were not imported (not valid, a duplicate of a stored rule with another definition or of an earlier rule of the plan, a loop, a chain that is too long, a row that
	 * the reader could not use). Rules that are already stored with the same definition ("unchanged") and the rules whose chain could not be followed ("unchecked", they are in the plan with a
	 * note) are not unresolved. "looked_at" is "rules": the records that were converted. The raw entries that the reader dropped before the conversion are added by the planner to "skipped"
	 * only, so "skipped" may be larger than "rules" (even when "rules" is zero) and the two must never be shown as a partition of one number; and a page that is read again by the next part
	 * is counted again (see THE UNITS in the class comment).
	 *
	 * @param array<string, mixed> $request The request.
	 * @param int                  $items   The number of items of the part (0 for a scan-only part).
	 * @param int                  $shares  How many shares the summary adds up.
	 * @return array{looked_at: int, unchanged: int, refused: int}|null
	 */
	private static function redirect_summary( array $request, int $items, int $shares ): ?array {
		$stats = $request['stats'] ?? null;
		$keys  = array( 'rows', 'rules', 'planned', 'unchanged', 'unchecked', 'skipped', 'losses' );

		if ( ! is_array( $stats ) || array_keys( $stats ) !== $keys ) {
			return null;
		}

		foreach ( array_diff( $keys, array( 'losses' ) ) as $key ) {
			if ( ! self::counter( $stats[ $key ] ) ) {
				return null;
			}
		}

		if ( $stats['planned'] !== $items || $stats['rows'] > $shares * self::REDIRECT_ROWS || $stats['rules'] < $stats['rows'] || null === self::word_map( $stats['losses'] ) ) {
			return null;
		}

		return array(
			'looked_at' => $stats['rules'],
			'unchanged' => $stats['unchanged'],
			'refused'   => $stats['skipped'],
		);
	}

	/**
	 * The summary of a part of a CSV file (CsvService::plan): exactly the keys file_rows, looked_at, planned, unchanged, refused, by_code and file_errors; whole numbers; every row that was looked
	 * at is planned, left as it was or refused (looked_at is exactly their sum), at most what a share looks at; "planned" is the number of items (none for a scan-only part); the row the part
	 * ended at (next_row) is the row it started at plus the rows it looked at, not beyond the end of the file and, while there is a cursor, before it; the refusals counted by word add up to
	 * "refused"; at most ERRORS_SHOWN named, and no more than refused. Refused here is "refused": the rows of the file that could not be applied.
	 *
	 * @param array<string, mixed>      $request The request.
	 * @param int                       $items   The number of items of the part (0 for a scan-only part).
	 * @param int                       $shares  How many shares the summary adds up.
	 * @param array<string, mixed>|null $next    The cursor of the part.
	 * @return array{looked_at: int, unchanged: int, refused: int}|null
	 */
	private static function csv_summary( array $request, int $items, int $shares, ?array $next ): ?array {
		$stats = $request['stats'] ?? null;
		$keys  = array( 'file_rows', 'looked_at', 'planned', 'unchanged', 'refused', 'by_code', 'file_errors' );

		if ( ! is_array( $stats ) || array_keys( $stats ) !== $keys ) {
			return null;
		}

		foreach ( array_diff( $keys, array( 'by_code' ) ) as $key ) {
			if ( ! self::counter( $stats[ $key ] ) ) {
				return null;
			}
		}

		if ( $stats['planned'] !== $items || $stats['looked_at'] !== $stats['planned'] + $stats['unchanged'] + $stats['refused'] || $stats['looked_at'] > $shares * CsvService::EXAMINE_MAX || $stats['file_rows'] < 1 ) {
			return null;
		}

		if ( 0 === $items ? $stats['looked_at'] < 1 : $stats['planned'] < 1 ) {
			return null;
		}

		$offset = $request['offset'];
		$row    = $request['next_row'];

		if ( ! is_int( $offset ) || ! is_int( $row ) || $row !== $offset + $stats['looked_at'] || $row > $stats['file_rows'] || ( null !== $next && $row >= $stats['file_rows'] ) ) {
			return null;
		}

		$counted = self::word_map( $stats['by_code'] );
		$errors  = $request['errors'];

		if ( null === $counted || $counted !== $stats['refused'] || ! is_array( $errors ) || ! array_is_list( $errors ) || count( $errors ) > self::ERRORS_SHOWN || count( $errors ) > $stats['refused'] ) {
			return null;
		}

		foreach ( $errors as $error ) {
			if ( ! is_array( $error ) || array( 'l', 'c', 'f' ) !== array_keys( $error ) || ! is_int( $error['l'] ) || $error['l'] < 0 || ! is_string( $error['c'] ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/D', $error['c'] ) || ! is_string( $error['f'] ) || strlen( $error['f'] ) > 64 ) {
				return null;
			}
		}

		return array(
			'looked_at' => $stats['looked_at'],
			'unchanged' => $stats['unchanged'],
			'refused'   => $stats['refused'],
		);
	}

	/**
	 * The summary of the request of a share, as an array, or null when it has none.
	 *
	 * @param Plan $plan The plan of a share.
	 * @return array<string, mixed>|null
	 */
	private static function stats_of( Plan $plan ): ?array {
		$stats = $plan->request['stats'] ?? null;

		return is_array( $stats ) ? $stats : null;
	}

	/**
	 * The summary of two shares added up, in the order of keys the planner of the family writes; null when they cannot be added (a counter that is not a whole number, a map that is not one,
	 * a file that is not the same). A scan-only part of a source import is marked scan_limit: it ended before the end of the source.
	 *
	 * @param string               $kind An Operation kind.
	 * @param array<string, mixed> $a    The summary of the first share (or of the shares so far).
	 * @param array<string, mixed> $b    The summary of the next share.
	 * @return array<string, mixed>|null
	 */
	private static function merge( string $kind, array $a, array $b ): ?array {
		$sum = static function ( array $keys ) use ( $a, $b ): ?array {
			$out = array();

			foreach ( $keys as $key ) {
				if ( ! self::counter( $a[ $key ] ?? null ) || ! self::counter( $b[ $key ] ?? null ) ) {
					return null;
				}

				$out[ $key ] = $a[ $key ] + $b[ $key ];
			}

			return $out;
		};

		if ( Operation::KIND_CSV === $kind ) {
			$numbers = $sum( array( 'looked_at', 'planned', 'unchanged', 'refused' ) );
			$by_code = self::add_maps( $a['by_code'] ?? null, $b['by_code'] ?? null );

			if ( null === $numbers || null === $by_code || ! self::counter( $a['file_rows'] ?? null ) || ( $a['file_rows'] ?? null ) !== ( $b['file_rows'] ?? null ) || ( $a['file_errors'] ?? null ) !== ( $b['file_errors'] ?? null ) ) {
				return null;
			}

			return array(
				'file_rows'   => $a['file_rows'],
				'looked_at'   => $numbers['looked_at'],
				'planned'     => $numbers['planned'],
				'unchanged'   => $numbers['unchanged'],
				'refused'     => $numbers['refused'],
				'by_code'     => $by_code,
				'file_errors' => $a['file_errors'],
			);
		}

		$losses = self::add_maps( $a['losses'] ?? null, $b['losses'] ?? null );

		if ( Operation::KIND_REDIRECTS === $kind ) {
			$numbers = $sum( array( 'rows', 'rules', 'planned', 'unchanged', 'unchecked', 'skipped' ) );

			if ( null === $numbers || null === $losses ) {
				return null;
			}

			return array(
				'rows'      => $numbers['rows'],
				'rules'     => $numbers['rules'],
				'planned'   => $numbers['planned'],
				'unchanged' => $numbers['unchanged'],
				'unchecked' => $numbers['unchecked'],
				'skipped'   => $numbers['skipped'],
				'losses'    => $losses,
			);
		}

		$numbers = $sum( array( 'scanned', 'with_data', 'objects', 'unchanged', 'forbidden', 'refused', 'too_large' ) );

		if ( null === $numbers || null === $losses ) {
			return null;
		}

		return array(
			'scanned'    => $numbers['scanned'],
			'with_data'  => $numbers['with_data'],
			'objects'    => $numbers['objects'],
			'unchanged'  => $numbers['unchanged'],
			'forbidden'  => $numbers['forbidden'],
			'refused'    => $numbers['refused'],
			'too_large'  => $numbers['too_large'],
			'losses'     => $losses,
			'scan_limit' => true,
		);
	}

	/**
	 * Whether a value is a counter: a whole number from zero to COUNT_MAX.
	 *
	 * @param mixed $value Any value.
	 */
	private static function counter( mixed $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= self::COUNT_MAX;
	}

	/**
	 * The sum of a map of words to counts (at most MAP_MAX entries, each word a to z, 0 to 9 and the underscore, 1 to 40 characters, each count a whole number of at least one), or null when
	 * it is not such a map.
	 *
	 * @param mixed $map Any value.
	 */
	private static function word_map( mixed $map ): ?int {
		if ( ! is_array( $map ) || count( $map ) > self::MAP_MAX ) {
			return null;
		}

		$sum = 0;

		foreach ( $map as $word => $count ) {
			if ( ! is_string( $word ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/D', $word ) || ! is_int( $count ) || $count < 1 || $count > self::COUNT_MAX ) {
				return null;
			}

			$sum += $count;
		}

		return $sum;
	}

	/**
	 * Two maps of words to counts added up (the count of a word that is in both is the sum), or null when either is not such a map or the result has more entries than MAP_MAX.
	 *
	 * @param mixed $a The first map.
	 * @param mixed $b The second map.
	 * @return array<string, int>|null
	 */
	private static function add_maps( mixed $a, mixed $b ): ?array {
		if ( null === self::word_map( $a ) || null === self::word_map( $b ) || ! is_array( $a ) || ! is_array( $b ) ) {
			return null;
		}

		$out = $a;

		foreach ( $b as $word => $count ) {
			$out[ $word ] = ( $out[ $word ] ?? 0 ) + $count;
		}

		return count( $out ) > self::MAP_MAX ? null : $out;
	}
}
