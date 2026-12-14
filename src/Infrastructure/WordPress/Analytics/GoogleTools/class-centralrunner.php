<?php
/**
 * Runs one queued central URL Inspection or keyword-watch unit through the actor-bound broker session.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\CentralToolIdentity;
use MagneroSEO\Domain\Analytics\GoogleTools\CentralToolOperation;
use MagneroSEO\Domain\Analytics\GoogleTools\CentralToolResult;
use MagneroSEO\Domain\Analytics\GoogleTools\History;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerInspectionRequest;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerObservationRequest;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerOutcome;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerReply;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerToolSession;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerWatchRequest;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * The central counterpart of Runner for ONE unit, always queued (a central job has a Permit). It never uses the direct token, report, inspection or cache. The course, each step judged on a fresh look of the
 * guard (CentralBoundary: rights of the NAMED actor of the permit, switches, backend, full identity, object, public address; plus Queue::authorizes() of the CURRENT permit) that is also the live guard of the
 * BrokerToolSession, which checks the backend, rights, local identity and saved scope around every signed request:
 *
 *  - no operation record ("start"): the budget is counted, then Queue::start_central() must be APPLIED (the first start, its fixed 900 seconds deadline and the canonical request are durable) BEFORE the one signed start request leaves; the permit that start_central() returned replaces the old one from then on. The first
 *    checked answer binds its receipt (operation UUID, provenance, whole echo with the frozen window) by Queue::bind_central(), which returns the next permit;
 *  - a record without a receipt ("unknown"): a start may have left and its answer is lost: the unit ends as the explicit terminal "start_unknown" and nothing is sent, never started again by itself; a start that
 *    was refused before sending ends as "start_refused" (a person may make a new job);
 *  - a receipt ("poll"): only the fixed read-only observation of that very operation (BrokerObservationRequest::from_receipt()), never a start, until the deadline; there is no sleep and no loop: a pending answer
 *    is put back with Queue::wait_central() (at least 10 seconds on, no provider try spent, never after the deadline), which settles the unit, so the result says "settled" and the worker does not settle it again;
 *    a transient observation failure waits the same way; an expired operation (410), an answer of another identity, an authorization refusal and every unknown end the unit; the API's own failed result is the
 *    provider's terminal result (a new job is the person's explicit decision);
 *  - a ready or stale answer is converted exactly (CentralToolResult: the provider's fetched_at and fresh_until, the metrics and the frozen window as checked, never a poll time) and published under the
 *    publication epoch of its row (Results::publish_central_inspection(), History::publish_central_snapshot()) after the deadline and the guard were judged again, then the guard is judged once more. The queue row and the
 *    row of the result are two rows: no atomic claim, and a request that has left cannot be recalled (the session discards an answer whose scope moved, but cannot unsend). A thrown error is the caller's.
 *
 * The result is the Runner's closed array plus "permit" (the CURRENT permit, which the worker must use to settle) and "settled" (true when the queue already took the unit back as pending).
 */
final class CentralRunner {

	/**
	 * Creates the runner.
	 *
	 * @param CentralBoundary $boundary The looks (the guard), read fresh.
	 * @param CentralTools    $central  The backend and the sessions.
	 * @param Queue           $queue    The queue.
	 * @param Store           $results  The store of the results.
	 * @param Store           $history  The store of the history.
	 * @param Context         $context  The request facts.
	 *
	 * @phpstan-param Store<Results> $results
	 * @phpstan-param Store<History> $history
	 */
	public function __construct(
		private readonly CentralBoundary $boundary,
		private readonly CentralTools $central,
		private readonly Queue $queue,
		private readonly Store $results,
		private readonly Store $history,
		private readonly Context $context,
	) {
	}

	/**
	 * Runs the unit of a permit.
	 *
	 * @param Permit $permit The permit of the run (a central job: inspection or watchlist).
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string, permit: Permit, settled: bool}
	 */
	public function run( Permit $permit ): array {
		$kind = QueueState::INSPECTION === $permit->kind ? CentralToolOperation::INSPECTION : ( QueueState::WATCHLIST === $permit->kind ? CentralToolOperation::WATCH : '' );

		if ( '' === $kind || ! CentralToolIdentity::is_marked( $permit->ident ) ) {
			return self::out( Runner::SKIPPED, 'not_central', $permit );
		}

		$first = $this->look( $permit, null );

		// The first look includes the permit proved against the queue read fresh (a queue that cannot be read holds the unit back for a minute; any other word ends it).
		if ( '' !== $first['word'] ) {
			return $this->held_back( $first['word'], $permit );
		}

		$state = array( 'permit' => $permit );
		$guard = function () use ( &$state, $first ): bool {
			return '' === $this->look( $state['permit'], $first )['word'];
		};

		$session = $this->central->session( $permit->actor, $guard );

		if ( null === $session || ! $session->open() ) {
			return self::out( Runner::SKIPPED, 'central_not_ready', $permit );
		}

		$snap     = $session->snapshot();
		$identity = null === $snap ? null : CentralToolIdentity::of( $snap['binding']->to_array(), $snap['epoch'], $snap['revision'], $snap['pin_revision'] );

		if ( null === $snap || $identity !== $permit->ident ) {
			return self::out( Runner::SKIPPED, 'identity_changed', $permit );
		}

		$ctx = array(
			'kind'    => $kind,
			'session' => $session,
			'first'   => $first,
			'snap'    => $snap,
		);

		return match ( $permit->central_action( $this->context->now() ) ) {
			CentralToolOperation::ACTION_START => $this->start( $state, $ctx ),
			CentralToolOperation::ACTION_POLL => $this->poll( $state, $ctx ),
			CentralToolOperation::ACTION_EXPIRED => self::out( Runner::FAILED, 'deadline', $permit, true ),
			default => self::out( Runner::FAILED, 'start_unknown', $permit, true ),
		};
	}

	/**
	 * The first start: budget, the durable start record, then the one signed start request.
	 *
	 * @param array{permit: Permit}                                                                                    $state The current permit (by reference of the guard).
	 * @param array{kind: string, session: BrokerToolSession, first: array<string, mixed>, snap: array<string, mixed>} $ctx   The unit's context.
	 * @return array<string, mixed>
	 */
	private function start( array &$state, array $ctx ): array {
		$permit  = $state['permit'];
		$request = $this->request( $ctx );

		if ( null === $request ) {
			return self::out( Runner::SKIPPED, CentralToolOperation::INSPECTION === $ctx['kind'] ? 'invalid_url' : 'invalid_request', $permit );
		}

		$endpoint = CentralToolOperation::INSPECTION === $ctx['kind'] ? Limits::ENDPOINT_INSPECTION : Limits::ENDPOINT_SEARCH;
		$minute   = CentralToolOperation::INSPECTION === $ctx['kind'] ? Limits::INSPECTION_MINUTE : Limits::SEARCH_MINUTE;
		$day      = CentralToolOperation::INSPECTION === $ctx['kind'] ? Limits::INSPECTION_DAY : Limits::SEARCH_DAY;
		$now      = $this->context->now();
		$refusal  = $this->queue->reserve( $endpoint, substr( CentralToolIdentity::digest( $permit->ident ), 0, 16 ), $now, $minute, $day );

		if ( null !== $refusal ) {
			return self::out( Runner::WAIT, $refusal['word'], $permit, false, 0, $refusal['retry_at'] );
		}

		$bar = $this->bar( $state, $ctx );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, $permit );
		}

		// The first start is durable BEFORE anything is signed: only an applied change lets the request leave, and the permit it returns is the one every later step uses.
		$begun = $this->queue->start_central( $permit, $ctx['kind'], $request['input'], $this->context->now() );

		if ( '' !== $begun['word'] || null === $begun['permit'] ) {
			return Queue::UNREADABLE === $begun['word'] || Queue::UNPROVEN === $begun['word']
				? self::out( Runner::WAIT, $begun['word'], $permit, false, 0, $this->context->now() + 60 )
				: self::out( Runner::SKIPPED, $begun['word'], $permit );
		}

		$state['permit'] = $begun['permit'];
		$bar             = $this->bar( $state, $ctx );

		if ( '' !== $bar ) {
			// The start is recorded but nothing was sent: the unit ends (a record without a receipt is never started again), and the word says nothing left.
			return self::out( Runner::FAILED, 'not_started', $state['permit'], false );
		}

		$reply = CentralToolOperation::INSPECTION === $ctx['kind'] ? $ctx['session']->inspection( $request['object'] ) : $ctx['session']->watch( $request['object'] );

		if ( BrokerReply::UPGRADE === $reply->result || ( BrokerReply::RATE_LIMITED === $reply->result && 'keyword_limit' === $reply->code ) ) {
			// The plan does not include this (or the keyword limit of the plan is reached): a definite refusal, nothing of the connection is touched, and asking again changes nothing until the plan does.
			return self::out( Runner::FAILED, BrokerReply::UPGRADE === $reply->result ? 'upgrade_required' : 'keyword_limit', $state['permit'], true );
		}

		if ( ! $reply->is_ok() || null === $reply->outcome() ) {
			// Nothing was sent when the transport refused; for any other result a request may have left and its answer is lost: either way the unit ends here and nothing is started again by itself.
			return self::out( Runner::FAILED, BrokerReply::REFUSED === $reply->result ? 'start_refused' : 'start_unknown', $state['permit'], BrokerReply::REFUSED !== $reply->result, $reply->retry );
		}

		$outcome = $reply->outcome();
		$bound   = $this->queue->bind_central( $state['permit'], (string) $outcome->operation_id, $outcome->provenance->to_array(), $outcome->echo, $this->context->now() );

		if ( '' !== $bound['word'] || null === $bound['permit'] ) {
			// The answer cannot be bound to the record: the operation is not known durably, so it is the explicit unknown (never a second start).
			return self::out( Runner::FAILED, 'receipt_unproven', $state['permit'], true );
		}

		$state['permit'] = $bound['permit'];

		return $this->answered( $state, $ctx, $outcome );
	}

	/**
	 * A look at the receipt: one fixed read-only observation of the very operation, never a start.
	 *
	 * @param array{permit: Permit}                                                                                    $state The current permit.
	 * @param array{kind: string, session: BrokerToolSession, first: array<string, mixed>, snap: array<string, mixed>} $ctx   The unit's context.
	 * @return array<string, mixed>
	 */
	private function poll( array &$state, array $ctx ): array {
		$permit  = $state['permit'];
		$request = null === $permit->broker ? null : BrokerObservationRequest::from_receipt( $ctx['snap']['binding'], $permit->broker );

		if ( null === $request ) {
			return self::out( Runner::FAILED, 'receipt_invalid', $permit, true );
		}

		$bar = $this->bar( $state, $ctx );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, $permit );
		}

		// The stored request must still be the work of the unit as it resolves NOW (the same address, or the same watch item scope input): an operation started for something else is not looked at for this unit.
		$current = $this->request( $ctx );

		if ( null === $current || $current['input'] !== ( $permit->broker['input'] ?? null ) ) {
			return self::out( Runner::SKIPPED, 'changed_while_sending', $permit );
		}

		if ( CentralToolOperation::ACTION_POLL !== CentralToolOperation::action( $permit->broker, $this->context->now() ) ) {
			return self::out( Runner::FAILED, 'deadline', $permit, true );
		}

		$reply = $ctx['session']->observe( $request );

		if ( ! $reply->is_ok() || null === $reply->outcome() ) {
			return $this->observe_failure( $reply, $state );
		}

		$outcome = $reply->outcome();

		if ( $outcome->operation_id !== ( $permit->broker['receipt']['operation_id'] ?? null ) ) {
			return self::out( Runner::FAILED, 'operation_mismatch', $permit, true );
		}

		return $this->answered( $state, $ctx, $outcome );
	}

	/**
	 * What a checked answer of the broker means for the unit: pending is put back, the provider's failed is terminal, ready and stale are published.
	 *
	 * @param array{permit: Permit}                                                                                    $state   The current permit.
	 * @param array{kind: string, session: BrokerToolSession, first: array<string, mixed>, snap: array<string, mixed>} $ctx     The unit's context.
	 * @param BrokerOutcome                                                                                            $outcome The checked answer.
	 * @return array<string, mixed>
	 */
	private function answered( array &$state, array $ctx, BrokerOutcome $outcome ): array {
		if ( $outcome->is_pending() ) {
			return $this->wait( $state['permit'], null );
		}

		if ( $outcome->is_failed() ) {
			// The provider's own terminal result: not a provider retry and never a new start from here (a person may make a new job; the retry hint is only informative).
			return self::out( Runner::FAILED, substr( 'api_' . $outcome->failure, 0, 40 ), $state['permit'], true, (int) $outcome->retry_after );
		}

		return $this->publish( $state, $ctx, $outcome );
	}

	/**
	 * Puts a pending operation back to look at it again at the earliest in ten seconds, within the deadline (Queue::wait_central() settles the unit: the result says so).
	 *
	 * @param Permit   $permit   The current permit.
	 * @param int|null $retry_at The time the broker asked to wait for, null for none.
	 * @return array<string, mixed>
	 */
	private function wait( Permit $permit, ?int $retry_at ): array {
		$word = $this->queue->wait_central( $permit, $this->context->now(), $retry_at );

		return match ( $word ) {
			Queue::APPLIED => self::out( Runner::WAIT, 'pending', $permit, true, 0, 0, null, 'no', true ),
			'deadline' => self::out( Runner::FAILED, 'deadline', $permit, true ),
			Queue::UNREADABLE, Queue::UNPROVEN => self::out( Runner::FAILED, 'wait_unproven', $permit, true ),
			default => self::out( Runner::SKIPPED, $word, $permit, true ),
		};
	}

	/**
	 * The outcome of an observation that did not give a checked answer.
	 *
	 * @param BrokerReply           $reply The reply.
	 * @param array{permit: Permit} $state The current permit.
	 * @return array<string, mixed>
	 */
	private function observe_failure( BrokerReply $reply, array $state ): array {
		$permit = $state['permit'];

		if ( BrokerReply::UNAVAILABLE === $reply->result || BrokerReply::RATE_LIMITED === $reply->result ) {
			// A transient failure of the look: the SAME operation again within its deadline, never a new watch or inspection start.
			return $this->wait( $permit, $this->context->now() + max( 0, $reply->retry ) );
		}

		if ( BrokerReply::UPGRADE === $reply->result ) {
			return self::out( Runner::FAILED, 'upgrade_required', $permit, true );
		}

		if ( BrokerReply::REJECTED === $reply->result && 'operation_expired' === $reply->code ) {
			return self::out( Runner::FAILED, 'operation_expired', $permit, true );
		}

		return BrokerReply::REFUSED === $reply->result
			? self::out( Runner::SKIPPED, substr( '' === $reply->code ? 'observe_refused' : $reply->code, 0, 40 ), $permit, false )
			: self::out( Runner::FAILED, substr( 'observe_' . $reply->result, 0, 40 ), $permit, true );
	}

	/**
	 * Converts a ready or stale answer exactly and publishes it, with the deadline and the guard judged again before and after.
	 *
	 * @param array{permit: Permit}                                                                                    $state   The current permit.
	 * @param array{kind: string, session: BrokerToolSession, first: array<string, mixed>, snap: array<string, mixed>} $ctx     The unit's context.
	 * @param BrokerOutcome                                                                                            $outcome The checked answer.
	 * @return array<string, mixed>
	 */
	private function publish( array &$state, array $ctx, BrokerOutcome $outcome ): array {
		$permit  = $state['permit'];
		$ident   = $permit->ident;
		$fetched = $outcome->fetched_at;
		$fresh   = $outcome->fresh_until;
		$object  = array(
			'kind' => $permit->unit_kind,
			'id'   => $permit->unit_id,
		);
		$view    = null;
		$record  = null;
		$built   = null;

		if ( CentralToolOperation::INSPECTION === $ctx['kind'] ) {
			$record = CentralToolResult::inspection( $permit->broker, $ident, $outcome->payload, $fetched, $fresh, $object );
			$view   = null === $record ? null : array(
				'object'         => $object,
				'label'          => (string) $ctx['first']['label'],
				'url'            => (string) $record['u'],
				'observed_at'    => $record['fa'],
				'fresh_until'    => $record['fu'],
				'provider_state' => $outcome->state,
				'backend'        => 'central',
				'result'         => $record['r'],
			);
		} else {
			$built = CentralToolResult::snapshot( $permit->broker, $ident, $outcome->payload, $fetched, $fresh );
			$view  = null === $built ? null : array(
				'item'     => $permit->unit_id,
				'snapshot' => $built['snap'],
				'backend'  => 'central',
			);
		}

		if ( null === $view ) {
			return self::out( Runner::FAILED, 'result_invalid', $permit, true );
		}

		if ( CentralToolOperation::ACTION_POLL !== CentralToolOperation::action( $permit->broker, $this->context->now() ) ) {
			return self::out( Runner::FAILED, 'deadline', $permit, true );
		}

		$at    = $this->context->now();
		$store = CentralToolOperation::INSPECTION === $ctx['kind'] ? $this->results : $this->history;
		$epoch = self::epoch_of( $store );
		$bar   = $this->bar( $state, $ctx );

		if ( '' !== $bar ) {
			return self::out( Runner::SKIPPED, $bar, $state['permit'], true );
		}

		if ( CentralToolOperation::INSPECTION === $ctx['kind'] ) {
			$done = $this->results->guarded(
				static fn ( Results $found ): Results|string => $found->publish_central_inspection( $epoch, (array) $record, $at )
			);
		} else {
			$item = (array) $built;
			$list = (int) $permit->unit_id;
			$done = $this->history->guarded(
				static fn ( History $found ): History|string => $found->publish_central_snapshot( $epoch, $list, (string) $ctx['first']['item']->scope, $ident, $item['input'], $item['snap'], $at )
			);
		}

		if ( Store::REFUSED === $done['status'] ) {
			return self::after_write( 'no', $done['reason'], $state['permit'] );
		}

		$written = match ( $done['status'] ) {
			Store::APPLIED => 'yes',
			Store::FAILED => 'uncertain',
			default => 'no',
		};
		$bar = $this->bar( $state, $ctx );

		if ( '' !== $bar ) {
			return self::after_write( $written, $bar, $state['permit'] );
		}

		return self::out( Runner::DONE, 'yes' === $written ? '' : ( 'uncertain' === $written ? 'write_unproven' : 'not_stored' ), $state['permit'], true, 0, 0, $view, $written, false, 'yes' === $written );
	}

	/**
	 * The request of the unit as the broker transport and the queue record it: the typed request and the canonical input.
	 *
	 * @param array{kind: string, session: BrokerToolSession, first: array<string, mixed>, snap: array<string, mixed>} $ctx The unit's context.
	 * @return array{object: BrokerInspectionRequest|BrokerWatchRequest, input: array<string, mixed>}|null
	 */
	private function request( array $ctx ): ?array {
		if ( CentralToolOperation::INSPECTION === $ctx['kind'] ) {
			$object = BrokerInspectionRequest::of( (string) $ctx['first']['url'] );
			$input  = array( 'url' => (string) $ctx['first']['url'] );
		} else {
			$item   = $ctx['first']['item'];
			$object = null === $item ? null : BrokerWatchRequest::of( $item->query, $item->page, $item->device, $item->country, $item->type, $item->days );
			$input  = null === $object ? array() : array(
				'query'       => $object->query,
				'page'        => $object->page,
				'device'      => $object->device,
				'country'     => $object->country,
				'search_type' => $object->search_type,
				'days'        => $object->days,
			);
		}

		return null === $object || null === CentralToolOperation::input( $ctx['kind'], $input ) ? null : array(
			'object' => $object,
			'input'  => $input,
		);
	}

	/**
	 * The look of the unit: the central boundary for the permit's actor and identity (the very work of the first look), and the CURRENT permit proved against the queue read fresh. The word is empty when it holds.
	 *
	 * @param Permit                    $permit The current permit.
	 * @param array<string, mixed>|null $first  The first look the later ones must equal, null for the first.
	 * @return array{word: string, url: string, label: string, item: \MagneroSEO\Domain\Analytics\GoogleTools\WatchItem|null}
	 */
	private function look( Permit $permit, ?array $first ): array {
		$none = array(
			'word'  => '',
			'url'   => '',
			'label' => '',
			'item'  => null,
		);

		if ( QueueState::INSPECTION === $permit->kind ) {
			$look = $this->boundary->inspection( $permit->actor, $permit->unit_kind, $permit->unit_id, $permit->ident );

			if ( '' !== $look['word'] ) {
				return array( 'word' => $look['word'] ) + $none;
			}

			if ( null !== $first && ( $look['url'] !== $first['url'] ) ) {
				return array( 'word' => 'changed_while_sending' ) + $none;
			}

			$found = array(
				'word'  => '',
				'url'   => $look['url'],
				'label' => $look['label'],
				'item'  => null,
			);
		} else {
			$look = $this->boundary->watch( $permit->actor, $permit->unit_id, $permit->ident, $permit->origin );

			if ( '' !== $look['word'] ) {
				return array( 'word' => $look['word'] ) + $none;
			}

			if ( null !== $first && ( null === $look['item'] || null === $first['item'] || $look['item']->scope !== $first['item']->scope ) ) {
				return array( 'word' => 'changed_while_sending' ) + $none;
			}

			$found = array(
				'word'  => '',
				'url'   => '',
				'label' => '',
				'item'  => $look['item'],
			);
		}

		return array( 'word' => $this->queue->authorizes( $permit, $this->context->now() ) ) + $found;
	}

	/**
	 * Whether the guard holds for the current permit and the session still holds everything it froze: the word of what changed, empty when nothing did.
	 *
	 * @param array{permit: Permit}                                                                                    $state The current permit.
	 * @param array{kind: string, session: BrokerToolSession, first: array<string, mixed>, snap: array<string, mixed>} $ctx   The unit's context.
	 */
	private function bar( array $state, array $ctx ): string {
		$look = $this->look( $state['permit'], $ctx['first'] );

		if ( '' !== $look['word'] ) {
			return $look['word'];
		}

		return $ctx['session']->still_holds() ? '' : 'changed_while_sending';
	}

	/**
	 * The outcome of a unit that was stopped before anything was sent: skipped with the word of the check, except a queue that could not be read (that says nothing of the unit): it waits a minute.
	 *
	 * @param string $word   The word.
	 * @param Permit $permit The current permit.
	 * @return array<string, mixed>
	 */
	private function held_back( string $word, Permit $permit ): array {
		return Queue::UNREADABLE === $word ? self::out( Runner::WAIT, $word, $permit, false, 0, $this->context->now() + 60 ) : self::out( Runner::SKIPPED, $word, $permit );
	}

	/**
	 * The publication epoch of the row, read from the row itself; null when it cannot be read as a document of this build.
	 *
	 * @param Store $store The store of the results or of the history.
	 * @phpstan-param Store<Results>|Store<History> $store
	 */
	private static function epoch_of( Store $store ): ?int {
		$doc = $store->read( true )['doc'];

		return $doc instanceof Results || $doc instanceof History ? $doc->epoch() : null;
	}

	/**
	 * The outcome of a unit whose check, made right AFTER its result was written (or refused), failed: the word says what the row is ("stored_", "maybe_stored_" or "not_stored_", then why); no view.
	 *
	 * @param string $written "yes", "uncertain" or "no".
	 * @param string $reason  The word of the check that failed.
	 * @param Permit $permit  The current permit.
	 * @return array<string, mixed>
	 */
	private static function after_write( string $written, string $reason, Permit $permit ): array {
		$prefix = match ( $written ) {
			'yes' => 'stored_',
			'uncertain' => 'maybe_stored_',
			default => 'not_stored_',
		};

		return self::out( Runner::FAILED, substr( $prefix . $reason, 0, 40 ), $permit, true, 0, 0, null, $written );
	}

	/**
	 * One outcome: the Runner's closed array and the current permit.
	 *
	 * @param string                    $outcome     A Runner outcome.
	 * @param string                    $word        The fixed word.
	 * @param Permit                    $permit      The current permit.
	 * @param bool                      $attempted   Whether the work was handed to the broker (a request may have left).
	 * @param int                       $retry_after The seconds the broker asked to wait, 0 for none.
	 * @param int                       $retry_at    The time the unit may be tried again after a local wait, 0 for none.
	 * @param array<string, mixed>|null $view        What the caller may show.
	 * @param string                    $written     "no", "yes" or "uncertain".
	 * @param bool                      $settled     Whether the queue already took the unit back as pending (wait_central()).
	 * @param bool                      $stored      Whether the result was written AND the unit succeeded with it.
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string, permit: Permit, settled: bool}
	 */
	private static function out( string $outcome, string $word, Permit $permit, bool $attempted = false, int $retry_after = 0, int $retry_at = 0, ?array $view = null, string $written = 'no', bool $settled = false, bool $stored = false ): array {
		return array(
			'outcome'     => $outcome,
			'word'        => $word,
			'attempted'   => $attempted,
			'retry_after' => max( 0, $retry_after ),
			'retry_at'    => max( 0, $retry_at ),
			'stored'      => $stored,
			'view'        => $view,
			'written'     => $written,
			'permit'      => $permit,
			'settled'     => $settled,
		);
	}
}
