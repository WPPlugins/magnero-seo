<?php
/**
 * The typed answer of the central Google broker to one report or tool request, after it was checked against the pinned target and the request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Made only by the readers, only for an answer whose provenance equals the pinned binding on every field and whose echo equals the request, and only from a shape that was checked member by member: so a
 * BrokerOutcome is never an answer of another mapping, another connection revision, another installation, another property or another query. It has one of four states, as the broker states them:
 *
 *   pending  the work is queued or running (HTTP 202); there is no data and no time. It is not an empty report and not a failed one, and nothing may be shown or stored as a result.
 *   ready    data inside its freshness window;  stale  data past it (nothing says a refresh was queued, started or will ever finish: a stale answer is old data, never a promise of newer data, and this side starts no refresh on its account); both carry fetched_at and fresh_until exactly as the broker states them.
 *   failed   a safe failure code and, for a tool, the seconds to wait; there is no data and no time.
 *
 * fetched_at and fresh_until are the broker's own times of the stored result, read from the answer: they are null for pending and failed because the broker states none, and they are never replaced by the time of
 * the request or of a poll. A result that is shown as "fetched" must use them.
 *
 * Payload, by kind (null unless the state is ready or stale):
 *
 *   report      array{rows: list<array>, truncated: bool, total: int|null, notes: list<string>}; Search Console rows {keys, clicks, impressions, ctr, position}, Analytics rows {dimensions, metrics}, in the
 *               requested order and cardinality; total only where the provider stated one; "truncated" means top rows only, never a complete inventory.
 *   inspection  the fifteen members of the indexed-version answer (index_status, verdict, coverage, robots, indexing, fetch, crawled_as, last_crawl, google_canonical, user_canonical, sitemaps, referring, amp, rich, link).
 *   watch       the six members of the observation (found, clicks, impressions, ctr, position, notes); found=false has null figures, never a position or a count of zero.
 *
 * operation_id: every tool answer of the broker (pending, ready, stale and failed, from the start routes and from the observation route alike) states the UUID of its stored operation. It is an identifier and no
 * access token: the observation route judges the signed installation, the scope and the mapping again on every call. It is what a typed observation request (BrokerObservationRequest) is made from, so that a pending
 * operation is looked at again and never started again. A report has none (null). The public value objects of this family are checked by their readers and are not claimed unforgeable.
 */
final class BrokerOutcome {

	public const REPORT     = 'report';
	public const INSPECTION = 'inspection';
	public const WATCH      = 'watch';

	public const PENDING = 'pending';
	public const READY   = 'ready';
	public const STALE   = 'stale';
	public const FAILED  = 'failed';

	/**
	 * A failure that may pass by itself (a provider outage, a quota, a spent server budget, a busy refresh): asking again later, at a bounded cadence and finitely, is fine.
	 */
	public const TRANSIENT = 'transient';

	/**
	 * A failure that only a person can end (the Google connection must be made again, the property was removed or the choice must be confirmed again): asking again changes nothing.
	 */
	public const ACTION = 'action';

	/**
	 * Every other failure, and every code this reader does not know: not retried automatically, never described as a Google result.
	 */
	public const PERMANENT = 'permanent';

	/**
	 * The least seconds between two polls of the same pending request. The broker states no hint for a pending answer, so the cadence is this side's rule; it is a floor, not a promise of speed, and it is the caller's to keep.
	 */
	public const POLL_SECONDS = 10;

	/**
	 * The seconds after which a request that is still pending is no longer waited for: the queue job of the broker lives 15 minutes, so a longer wait is never useful. It is the CALLER's policy, counted from the first start: neither the
	 * client nor the readers enforce a cadence or a deadline (there is no scheduler yet), and a pending answer never extends it. A pending answer never holds the owner's request open and never spends a Google provider retry
	 * of the product.
	 */
	public const POLL_DEADLINE = 900;

	private const TRANSIENT_CODES = array( 'provider_unavailable', 'quota_exceeded', 'budget_exhausted', 'transport_error', 'refresh_busy', 'token_rejected' );
	private const ACTION_CODES    = array( 'google_needs_reconnect', 'google_connection_unusable', 'property_access_removed', 'access_denied', 'invalid_grant' );

	/**
	 * Creates the outcome; made by the readers.
	 *
	 * @param string                       $kind        REPORT, INSPECTION or WATCH.
	 * @param string                       $state       PENDING, READY, STALE or FAILED.
	 * @param BrokerProvenance             $provenance  The provenance of the answer (equal to the pinned binding).
	 * @param array<array-key, mixed>      $echo        The canonical query or request the broker echoed (equal to the one asked).
	 * @param array<array-key, mixed>|null $payload     The checked result, for ready and stale.
	 * @param int|null                     $fetched_at  Unix time the broker fetched the result, for ready and stale.
	 * @param int|null                     $fresh_until Unix time the result stops being fresh, for ready and stale.
	 * @param string                       $failure     The safe failure code, for failed; empty otherwise.
	 * @param int|null                     $retry_after Seconds the broker asks to wait, for a failed tool; null when it states none.
	 * @param string|null                  $operation_id The lowercase UUID the broker states for the stored operation of a tool answer (every state); null for a report, which has none.
	 * @throws \InvalidArgumentException When a tool outcome has no valid operation id or a report outcome has one: the combination is a programming error, never an answer of the broker.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $state,
		public readonly BrokerProvenance $provenance,
		public readonly array $echo,
		public readonly ?array $payload,
		public readonly ?int $fetched_at,
		public readonly ?int $fresh_until,
		public readonly string $failure,
		public readonly ?int $retry_after,
		public readonly ?string $operation_id = null,
	) {
		if ( self::REPORT === $kind ? null !== $operation_id : null === BrokerShape::uuid( $operation_id ) ) {
			throw new \InvalidArgumentException( 'operation_id' );
		}
	}

	/**
	 * Whether the outcome is the answer of a tool (URL Inspection or keyword watch), which always has an operation id.
	 */
	public function is_tool(): bool {
		return self::REPORT !== $this->kind;
	}

	/**
	 * Whether there is a result: ready or stale.
	 */
	public function has_data(): bool {
		return self::READY === $this->state || self::STALE === $this->state;
	}

	/**
	 * Whether the work is still running on the broker.
	 */
	public function is_pending(): bool {
		return self::PENDING === $this->state;
	}

	/**
	 * Whether the broker gave up with a failure code.
	 */
	public function is_failed(): bool {
		return self::FAILED === $this->state;
	}

	/**
	 * How a failure is to be treated: TRANSIENT, ACTION or PERMANENT; the empty text when the outcome did not fail. An unknown code is PERMANENT (fail closed).
	 */
	public function failure_class(): string {
		if ( ! $this->is_failed() ) {
			return '';
		}

		return match ( true ) {
			in_array( $this->failure, self::TRANSIENT_CODES, true ) => self::TRANSIENT,
			in_array( $this->failure, self::ACTION_CODES, true ) => self::ACTION,
			default => self::PERMANENT,
		};
	}
}
