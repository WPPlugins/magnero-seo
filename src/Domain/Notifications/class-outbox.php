<?php
/**
 * The outbox: what is to be sent, what is being sent and what became of it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

use Closure;

/**
 * The one versioned document of the deliveries, as plain data, and the only place their life is decided. It is bounded (at most MAX_ENTRIES deliveries, of which at most MAX_UNFINISHED wait or are in flight; at most
 * MAX_MARKS "already planned" marks) and it never drops a delivery that has not finished: when the room is gone, planning is REFUSED ("full") and the rest is planned by a later run.
 *
 * Every change is a pure function of the document it is given (the store applies it by compare-and-swap on the exact stored text and tries again from a fresh read when it loses), and answers null when it does not apply
 * (the delivery is not there, is not in the state the change needs, or the lease is not the caller's), so a run that lost its lease, or whose delivery was cancelled, changes nothing:
 *
 *  - idempotency: planned() adds a delivery only when no delivery with its key is there; the marks (a period that was planned for a recipient, the fingerprint of the facts that were alerted) outlive the deliveries
 *    that are pruned, so a period or an alert is not planned again after the delivery of it is forgotten;
 *  - the lease: claim() takes a scheduled delivery under a token and a time limit; begin() (the step right before the request) marks it SENDING and counts the try; settle() ends it, only for the token that holds it.
 *    A lease that runs out is found by recovered(): a delivery that was only CLAIMED goes back to SCHEDULED (nothing was sent), one that was SENDING becomes UNKNOWN (it may have been sent, and is never sent again by itself);
 *  - what is never done by itself: an UNKNOWN or FAILED delivery is not sent again. resent() makes ANOTHER delivery (a new key) at the explicit request of a person, and refuses while one for the same thing is still
 *    pending, so a double click does not send twice;
 *  - a channel that was halted (the webhook is gone) sends nothing until a person lifts the halt.
 */
final class Outbox implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The counters of the totals.
	 */
	private const TOTALS = array( 'planned', 'handed_off', 'accepted', 'failed', 'unknown', 'cancelled', 'skipped' );

	/**
	 * The word of a delivery whose lease ran out while it was sending (kept apart from pruning: such a delivery is not forgotten while a late answer may still settle it).
	 */
	private const LATE = Delivery::LEASE_EXPIRED;

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int   $revision The revision.
	 * @param int   $next     The number the next delivery gets.
	 * @param array $entries  The deliveries, oldest first.
	 * @param array $marks    The "already planned" marks, oldest first.
	 * @param array $halts    The channels that are halted.
	 * @param array $totals   The lifetime counters.
	 *
	 * @phpstan-param list<Delivery> $entries
	 * @phpstan-param list<array{to: string, topic: string, fp: string, at: int}> $marks
	 * @phpstan-param list<array{c: string, w: string, at: int}> $halts
	 * @phpstan-param array<string, int> $totals
	 */
	private function __construct(
		private readonly int $revision,
		private readonly int $next,
		private readonly array $entries,
		private readonly array $marks,
		private readonly array $halts,
		private readonly array $totals,
	) {
	}

	/**
	 * The outbox of a site where nothing was planned.
	 */
	public static function defaults(): self {
		return new self( 0, 1, array(), array(), array(), array_fill_keys( self::TOTALS, 0 ) );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'next', 'entries', 'marks', 'halts', 'totals' ) ) || self::VERSION !== $document['version'] ) {
			return null;
		}

		if ( ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! Shape::whole( $document['next'], 1, 999999999 ) ) {
			return null;
		}

		$entries = self::read_entries( $document['entries'], $document['next'] );
		$marks   = self::read_marks( $document['marks'] );
		$halts   = self::read_halts( $document['halts'] );
		$totals  = $document['totals'];

		if ( null === $entries || null === $marks || null === $halts || ! Shape::exact( $totals, self::TOTALS ) ) {
			return null;
		}

		foreach ( $totals as $count ) {
			if ( ! Shape::whole( $count, 0, 2147483647 ) ) {
				return null;
			}
		}

		return new self( $document['revision'], $document['next'], $entries, $marks, $halts, $totals );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'next'     => $this->next,
			'entries'  => array_map( static fn ( Delivery $delivery ): array => $delivery->to_array(), $this->entries ),
			'marks'    => $this->marks,
			'halts'    => $this->halts,
			'totals'   => $this->totals,
		);
	}

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The deliveries, oldest first.
	 *
	 * @return list<Delivery>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * One delivery, null when there is none with that id.
	 *
	 * @param string $id The id.
	 */
	public function find( string $id ): ?Delivery {
		foreach ( $this->entries as $delivery ) {
			if ( $delivery->id === $id ) {
				return $delivery;
			}
		}

		return null;
	}

	/**
	 * How many deliveries there are in each state (every state is present, 0 when none).
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		$counts = array_fill_keys( Delivery::states(), 0 );

		foreach ( $this->entries as $delivery ) {
			++$counts[ $delivery->state ];
		}

		return $counts;
	}

	/**
	 * How many deliveries wait or are in flight.
	 */
	public function unfinished(): int {
		return self::count_unfinished( $this->entries );
	}

	/**
	 * The lifetime counters.
	 *
	 * @return array<string, int>
	 */
	public function totals(): array {
		return $this->totals;
	}

	/**
	 * The "already planned" mark of a recipient and a topic or frequency, null when there is none.
	 *
	 * @param string $to    The recipient id, or "s".
	 * @param string $topic A topic, or "daily" or "weekly".
	 * @return array{to: string, topic: string, fp: string, at: int}|null
	 */
	public function mark( string $to, string $topic ): ?array {
		foreach ( $this->marks as $mark ) {
			if ( $mark['to'] === $to && $mark['topic'] === $topic ) {
				return $mark;
			}
		}

		return null;
	}

	/**
	 * How many alerts were planned for a recipient since a time (what the daily cap counts).
	 *
	 * @param string $to    The recipient id, or "s".
	 * @param int    $since The time.
	 */
	public function alerts_since( string $to, int $since ): int {
		$count = 0;

		foreach ( $this->entries as $delivery ) {
			if ( $delivery->to === $to && Delivery::ALERT === $delivery->kind && $delivery->created >= $since ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * The halt of a channel, null when it is not halted.
	 *
	 * @param string $channel The channel.
	 * @return array{c: string, w: string, at: int}|null
	 */
	public function halt( string $channel ): ?array {
		foreach ( $this->halts as $halt ) {
			if ( $halt['c'] === $channel ) {
				return $halt;
			}
		}

		return null;
	}

	/**
	 * The scheduled deliveries that may be taken now, the ones that were ready longest first. A delivery of a channel that is halted is not due: it waits for a person to lift the halt.
	 *
	 * @param int $now   The time.
	 * @param int $limit The most deliveries.
	 * @return list<Delivery>
	 */
	public function due( int $now, int $limit ): array {
		$ready = array_values( array_filter( $this->entries, fn ( Delivery $delivery ): bool => Delivery::SCHEDULED === $delivery->state && $delivery->ready_at() <= $now && null === $this->halt( $delivery->channel ) ) );

		usort( $ready, static fn ( Delivery $a, Delivery $b ): int => array( $a->ready_at(), $a->created ) <=> array( $b->ready_at(), $b->created ) );

		return array_slice( $ready, 0, max( 0, $limit ) );
	}

	/**
	 * The time the earliest scheduled delivery may be taken, null when none is scheduled (a delivery of a halted channel is not counted: nothing can take it until the halt is lifted).
	 */
	public function next_ready_at(): ?int {
		$earliest = null;

		foreach ( $this->entries as $delivery ) {
			if ( Delivery::SCHEDULED === $delivery->state && null === $this->halt( $delivery->channel ) && ( null === $earliest || $delivery->ready_at() < $earliest ) ) {
				$earliest = $delivery->ready_at();
			}
		}

		return $earliest;
	}

	/**
	 * The time the earliest lease of a delivery in flight runs out, null when none is in flight.
	 */
	public function next_lease_end(): ?int {
		$earliest = null;

		foreach ( $this->entries as $delivery ) {
			if ( null !== $delivery->lease && in_array( $delivery->state, array( Delivery::CLAIMED, Delivery::SENDING ), true ) && ( null === $earliest || $delivery->lease['u'] < $earliest ) ) {
				$earliest = $delivery->lease['u'];
			}
		}

		return $earliest;
	}

	/**
	 * One page of deliveries, newest first, as plain rows (see row()).
	 *
	 * @param int $page The page number, from 1.
	 * @return array{rows: list<array<string, mixed>>, total: int, pages: int, page: int}
	 */
	public function page( int $page ): array {
		$total = count( $this->entries );
		$pages = max( 1, (int) ceil( $total / Limits::PAGE_ROWS ) );
		$page  = max( 1, min( $pages, $page ) );
		$rows  = array_slice( array_reverse( $this->entries ), ( $page - 1 ) * Limits::PAGE_ROWS, Limits::PAGE_ROWS );

		return array(
			'rows'  => array_map( static fn ( Delivery $delivery ): array => self::row( $delivery ), $rows ),
			'total' => $total,
			'pages' => $pages,
			'page'  => $page,
		);
	}

	/**
	 * One delivery as a plain row for a screen or a tool: no lease token, no key, no address.
	 *
	 * @param Delivery $delivery The delivery.
	 * @return array<string, mixed>
	 */
	public static function row( Delivery $delivery ): array {
		return array(
			'id'          => $delivery->id,
			'channel'     => $delivery->channel,
			'to'          => $delivery->to,
			'kind'        => $delivery->kind,
			'period'      => $delivery->period,
			'topics'      => $delivery->topics,
			'state'       => $delivery->state,
			'word'        => $delivery->word,
			'due'         => $delivery->due,
			'created'     => $delivery->created,
			'at'          => $delivery->at,
			'sent'        => $delivery->sent,
			'attempts'    => $delivery->attempts,
			'retry'       => $delivery->retry,
			'lease_until' => null === $delivery->lease ? 0 : $delivery->lease['u'],
		);
	}

	/**
	 * The outbox with the deliveries the planner asks for added, each only when no delivery with its key is there. A delivery that is already there still gets its mark (the period was planned). When the room is gone the
	 * rest is left for a later run: nothing that has not finished is ever dropped, and the mark of a delivery that was not added is not written, so it is planned again.
	 *
	 * @param array<int, Planned> $items The deliveries.
	 * @param int                 $now   The time.
	 * @return array{outbox: self, added: int, existing: int, refused: string} The new outbox (this one when nothing changed), the number added, the number that were there already and "full" when the room ran out (empty otherwise).
	 *
	 * @phpstan-param list<Planned> $items
	 */
	public function planned( array $items, int $now ): array {
		$base    = $this->pruned( $now );
		$entries = $base->entries;
		$marks   = $base->marks;
		$next    = $base->next;
		$totals  = $base->totals;
		$added   = 0;
		$known   = 0;
		$refused = '';

		foreach ( $items as $item ) {
			if ( null !== self::index_of_key( $entries, $item->key ) ) {
				++$known;
				$marks = self::with_mark( $marks, $item, $now );

				continue;
			}

			if ( self::count_unfinished( $entries ) >= Limits::MAX_UNFINISHED ) {
				$refused = 'full';

				break;
			}

			if ( count( $entries ) >= Limits::MAX_ENTRIES ) {
				$entries = self::made_room( $entries, $now );
			}

			$delivery = count( $entries ) >= Limits::MAX_ENTRIES ? null : Delivery::plan( 'd' . $next, $item->key, $item->channel, $item->to, $item->rev, $item->topics, $item->kind, $item->period, $item->due, $item->actor, $now );

			if ( null === $delivery ) {
				$refused = 'full';

				break;
			}

			$entries[] = $delivery;
			$marks     = self::with_mark( $marks, $item, $now );
			++$next;
			++$added;
			++$totals['planned'];
		}

		$changed = $base !== $this || $added > 0 || $marks !== $base->marks;

		return array(
			'outbox'   => $changed ? new self( $this->revision + 1, $next, $entries, $marks, $base->halts, $totals ) : $this,
			'added'    => $added,
			'existing' => $known,
			'refused'  => $refused,
		);
	}

	/**
	 * The outbox without the deliveries that finished long ago (their keys are forgotten after FINISHED_DAYS days; their marks stay) and without the oldest marks beyond the bound. This outbox when nothing is dropped.
	 *
	 * @param int $now The time.
	 */
	public function pruned( int $now ): self {
		$cut     = $now - Limits::FINISHED_DAYS * 86400;
		$late    = $now - 3600;
		$entries = array_values( array_filter( $this->entries, static fn ( Delivery $delivery ): bool => $delivery->is_unfinished() || ( self::LATE === $delivery->word && max( $delivery->at, $delivery->updated ) >= $late ) || max( $delivery->at, $delivery->updated ) >= $cut ) );

		return count( $entries ) === count( $this->entries ) ? $this : new self( $this->revision + 1, $this->next, $entries, $this->marks, $this->halts, $this->totals );
	}

	/**
	 * The outbox after the leases that ran out were looked at: a delivery that was only CLAIMED goes back to SCHEDULED (nothing was sent), one that was SENDING becomes UNKNOWN with the word LEASE_EXPIRED (it may have been
	 * sent, and it is never sent again by itself; the lease stays so that the very run that held it can still say what came of its request). This outbox when no lease ran out.
	 *
	 * @param int $now The time.
	 */
	public function recovered( int $now ): self {
		$entries = array();
		$totals  = $this->totals;
		$changed = false;

		foreach ( $this->entries as $delivery ) {
			if ( null !== $delivery->lease && $delivery->lease['u'] <= $now && Delivery::CLAIMED === $delivery->state ) {
				$back = $delivery->with(
					array(
						'state' => Delivery::SCHEDULED,
						'lease' => null,
						'word'  => 'lease_released',
					),
					$now
				);

				$entries[] = $back ?? $delivery;
				$changed   = $changed || null !== $back;

				continue;
			}

			if ( null !== $delivery->lease && $delivery->lease['u'] <= $now && Delivery::SENDING === $delivery->state ) {
				$lost = $delivery->with(
					array(
						'state' => Delivery::UNKNOWN,
						'word'  => Delivery::LEASE_EXPIRED,
						'at'    => $now,
					),
					$now
				);

				if ( null !== $lost ) {
					++$totals['unknown'];
					$changed = true;
				}

				$entries[] = $lost ?? $delivery;

				continue;
			}

			$entries[] = $delivery;
		}

		return $changed ? new self( $this->revision + 1, $this->next, $entries, $this->marks, $this->halts, $totals ) : $this;
	}

	/**
	 * Takes a scheduled delivery that is due, under a lease. Null when it is not there, is not scheduled, is not due yet or its channel is halted.
	 *
	 * @param string $id    The delivery.
	 * @param string $token The token of the run (16 hexadecimal characters).
	 * @param int    $now   The time.
	 */
	public function claim( string $id, string $token, int $now ): ?self {
		$delivery = $this->find( $id );

		if ( null === $delivery || Delivery::SCHEDULED !== $delivery->state || $delivery->ready_at() > $now || null !== $this->halt( $delivery->channel ) || ! Shape::hex( $token, 16 ) ) {
			return null;
		}

		return $this->replaced(
			$delivery->with(
				array(
					'state' => Delivery::CLAIMED,
					'lease' => array(
						't' => $token,
						'u' => $now + Limits::LEASE_SECONDS,
					),
				),
				$now
			)
		);
	}

	/**
	 * The step right before the request: a claimed delivery, whose lease this token still holds, becomes SENDING, the try is counted and the time is recorded. After this a crash can never be taken for "not sent". Null when the
	 * delivery is not claimed by this token or the lease has run out.
	 *
	 * @param string $id    The delivery.
	 * @param string $token The token of the run.
	 * @param int    $now   The time.
	 */
	public function begin( string $id, string $token, int $now ): ?self {
		$delivery = $this->find( $id );

		if ( null === $delivery || Delivery::CLAIMED !== $delivery->state || ! $delivery->held_by( $token, $now ) ) {
			return null;
		}

		return $this->replaced(
			$delivery->with(
				array(
					'state'    => Delivery::SENDING,
					'lease'    => array(
						't' => $token,
						'u' => $now + Limits::LEASE_SECONDS,
					),
					'attempts' => $delivery->attempts + 1,
					'sent'     => $now,
				),
				$now
			)
		);
	}

	/**
	 * Ends a delivery that was SENDING (or whose lease ran out while it was, and was recovered as UNKNOWN), only for the token that holds its lease, by what the attempt came to (see Verdict). Null when the delivery is not
	 * there, is not in a state that can be settled or the token is not the holder's.
	 *
	 * @param string  $id      The delivery.
	 * @param string  $token   The token of the run.
	 * @param Verdict $verdict What the attempt came to.
	 * @param int     $now     The time.
	 */
	public function settle( string $id, string $token, Verdict $verdict, int $now ): ?self {
		$delivery = $this->find( $id );

		if ( null === $delivery || ! $delivery->owned_by( $token ) || ! ( Delivery::SENDING === $delivery->state || ( Delivery::UNKNOWN === $delivery->state && Delivery::LEASE_EXPIRED === $delivery->word ) ) ) {
			return null;
		}

		$totals = $this->totals;
		$halts  = $this->halts;
		$state  = Delivery::UNKNOWN;
		$extra  = array();

		// A late answer settles a delivery that was already counted as unknown.
		if ( Delivery::UNKNOWN === $delivery->state && $totals['unknown'] > 0 ) {
			--$totals['unknown'];
		}

		if ( Verdict::TAKEN === $verdict->kind ) {
			$state = Channel::taken_state( $delivery->channel );
		} elseif ( Verdict::REFUSED === $verdict->kind ) {
			$state = Delivery::FAILED;
		} elseif ( Verdict::HALT === $verdict->kind ) {
			$state = Delivery::FAILED;
			$halts = self::with_halt_in( $halts, $delivery->channel, $verdict->word, $now );
		} elseif ( Verdict::RETRY === $verdict->kind && $delivery->attempts >= Limits::MAX_ATTEMPTS ) {
			$state = Delivery::FAILED;
			$extra = array( 'word' => 'max_attempts' );
		} elseif ( Verdict::RETRY === $verdict->kind ) {
			$state = Delivery::SCHEDULED;
			$extra = array(
				'retry' => $now + max( Limits::RETRY_MIN_WAIT, min( Limits::RETRY_MAX_WAIT, $verdict->retry_after ) ),
				'at'    => 0,
			);
		} elseif ( Verdict::NOT_SENT === $verdict->kind ) {
			// The request was never made: the try that was counted at the step before it is given back.
			$state = Delivery::SKIPPED;
			$extra = array(
				'attempts' => max( 0, $delivery->attempts - 1 ),
				'sent'     => $delivery->attempts > 1 ? $delivery->sent : 0,
			);
		}

		if ( Delivery::SCHEDULED !== $state ) {
			++$totals[ $state ];
		}

		$settled = $delivery->with(
			array_merge(
				array(
					'state' => $state,
					'lease' => null,
					'word'  => 'ok' === $verdict->word ? '' : $verdict->word,
					'at'    => $now,
				),
				$extra
			),
			$now
		);

		if ( null === $settled ) {
			return null;
		}

		return new self( $this->revision + 1, $this->next, self::replace_in( $this->entries, $settled ), $this->marks, $halts, $totals );
	}

	/**
	 * Ends a delivery that was only CLAIMED (nothing was sent) because something it depends on no longer holds, for the token that holds the lease. Null when it is not claimed by that token.
	 *
	 * @param string $id    The delivery.
	 * @param string $token The token of the run.
	 * @param string $word  The fixed word that says why.
	 * @param int    $now   The time.
	 */
	public function skipped( string $id, string $token, string $word, int $now ): ?self {
		$delivery = $this->find( $id );

		if ( null === $delivery || Delivery::CLAIMED !== $delivery->state || ! $delivery->owned_by( $token ) || ! Shape::token( $word ) ) {
			return null;
		}

		$totals = $this->totals;

		++$totals['skipped'];

		$settled = $delivery->with(
			array(
				'state' => Delivery::SKIPPED,
				'lease' => null,
				'word'  => $word,
				'at'    => $now,
			),
			$now
		);

		return null === $settled ? null : new self( $this->revision + 1, $this->next, self::replace_in( $this->entries, $settled ), $this->marks, $this->halts, $totals );
	}

	/**
	 * Cancels a delivery that is only SCHEDULED. A delivery that a run holds (claimed or sending) is not cancelled (the run may be about to send; a message that was sent cannot be recalled), and a finished one is not
	 * touched. Null when the delivery is not there or is not scheduled.
	 *
	 * @param string $id   The delivery.
	 * @param string $word The fixed word that says why.
	 * @param int    $now  The time.
	 */
	public function cancelled( string $id, string $word, int $now ): ?self {
		$delivery = $this->find( $id );

		if ( null === $delivery || Delivery::SCHEDULED !== $delivery->state || ! Shape::token( $word ) ) {
			return null;
		}

		$totals = $this->totals;

		++$totals['cancelled'];

		$ended = $delivery->with(
			array(
				'state' => Delivery::CANCELLED,
				'word'  => $word,
				'at'    => $now,
			),
			$now
		);

		return null === $ended ? null : new self( $this->revision + 1, $this->next, self::replace_in( $this->entries, $ended ), $this->marks, $this->halts, $totals );
	}

	/**
	 * Cancels every SCHEDULED delivery that the closure says should not be sent any more (a recipient that was removed or changed, a channel that was switched off). Deliveries that a run holds are left to the run, which looks
	 * again before it sends. This outbox when nothing is cancelled.
	 *
	 * @param Closure $cancel Receives a Delivery and returns whether it is cancelled.
	 * @param string  $word   The fixed word that says why.
	 * @param int     $now    The time.
	 *
	 * @phpstan-param Closure(Delivery): bool $cancel
	 */
	public function cancelled_where( Closure $cancel, string $word, int $now ): self {
		$out = $this;

		foreach ( $this->entries as $delivery ) {
			if ( Delivery::SCHEDULED === $delivery->state && true === $cancel( $delivery ) ) {
				$out = $out->cancelled( $delivery->id, $word, $now ) ?? $out;
			}
		}

		return $out;
	}

	/**
	 * Makes ANOTHER delivery of an UNKNOWN or FAILED one, at the explicit request of a person: the same target, topics and kind, a new key and a period with the number of the repeat, due now, for the person who asks. It
	 * refuses while a delivery for the same thing is still pending (so a second click does not send twice), when there is no room, and for a delivery that is not UNKNOWN or FAILED. The delivery it repeats is left as it is.
	 *
	 * @param string $id    The delivery to repeat.
	 * @param int    $actor The person who asks.
	 * @param int    $now   The time.
	 * @return array{outbox: self|null, id: string, reason: string} The new outbox (null when refused), the id of the new delivery and the reason of a refusal ("not_found", "state", "pending", "full").
	 */
	public function resent( string $id, int $actor, int $now ): array {
		$delivery = $this->find( $id );
		$refuse   = static fn ( string $reason ): array => array(
			'outbox' => null,
			'id'     => '',
			'reason' => $reason,
		);

		if ( null === $delivery ) {
			return $refuse( 'not_found' );
		}

		if ( ! in_array( $delivery->state, array( Delivery::UNKNOWN, Delivery::FAILED ), true ) ) {
			return $refuse( 'state' );
		}

		$base   = (string) preg_replace( '/#[0-9]+$/D', '', $delivery->period );
		$repeat = 0;

		foreach ( $this->entries as $entry ) {
			if ( $entry->to === $delivery->to && $entry->channel === $delivery->channel && $entry->kind === $delivery->kind && (string) preg_replace( '/#[0-9]+$/D', '', $entry->period ) === $base ) {
				++$repeat;

				if ( $entry->is_unfinished() ) {
					return $refuse( 'pending' );
				}
			}
		}

		if ( $this->unfinished() >= Limits::MAX_UNFINISHED || $repeat > 999 ) {
			return $refuse( 'full' );
		}

		$entries = count( $this->entries ) >= Limits::MAX_ENTRIES ? self::made_room( $this->entries, $now ) : $this->entries;
		$fresh   = count( $entries ) >= Limits::MAX_ENTRIES ? null : Delivery::plan( 'd' . $this->next, DeliveryKey::again( $delivery->key, $repeat ), $delivery->channel, $delivery->to, $delivery->rev, $delivery->topics, $delivery->kind, $base . '#' . $repeat, $now, $actor, $now );

		if ( null === $fresh ) {
			return $refuse( 'full' );
		}

		$totals = $this->totals;

		++$totals['planned'];

		$entries[] = $fresh;

		return array(
			'outbox' => new self( $this->revision + 1, $this->next + 1, $entries, $this->marks, $this->halts, $totals ),
			'id'     => $fresh->id,
			'reason' => '',
		);
	}

	/**
	 * The outbox with a channel halted (nothing is sent over it until a person lifts the halt).
	 *
	 * @param string $channel The channel.
	 * @param string $word    The fixed word that says why.
	 * @param int    $now     The time.
	 */
	public function with_halt( string $channel, string $word, int $now ): self {
		if ( ! Channel::is_known( $channel ) || ! Shape::token( $word ) ) {
			return $this;
		}

		return new self( $this->revision + 1, $this->next, $this->entries, $this->marks, self::with_halt_in( $this->halts, $channel, $word, $now ), $this->totals );
	}

	/**
	 * The outbox with the halt of a channel lifted. This outbox when the channel is not halted.
	 *
	 * @param string $channel The channel.
	 */
	public function without_halt( string $channel ): self {
		if ( null === $this->halt( $channel ) ) {
			return $this;
		}

		return new self( $this->revision + 1, $this->next, $this->entries, $this->marks, array_values( array_filter( $this->halts, static fn ( array $halt ): bool => $halt['c'] !== $channel ) ), $this->totals );
	}

	/**
	 * The outbox with one delivery replaced by its new form; null when there is none (the change did not produce a valid delivery).
	 *
	 * @param Delivery|null $delivery The new form.
	 */
	private function replaced( ?Delivery $delivery ): ?self {
		return null === $delivery ? null : new self( $this->revision + 1, $this->next, self::replace_in( $this->entries, $delivery ), $this->marks, $this->halts, $this->totals );
	}

	/**
	 * A list of deliveries with the one of the same id replaced.
	 *
	 * @param array<int, Delivery> $entries  The deliveries.
	 * @param Delivery             $delivery The new form.
	 * @return list<Delivery>
	 *
	 * @phpstan-param list<Delivery> $entries
	 */
	private static function replace_in( array $entries, Delivery $delivery ): array {
		return array_map( static fn ( Delivery $kept ): Delivery => $kept->id === $delivery->id ? $delivery : $kept, $entries );
	}

	/**
	 * How many deliveries of a list wait or are in flight.
	 *
	 * @param array<int, Delivery> $entries The deliveries.
	 *
	 * @phpstan-param list<Delivery> $entries
	 */
	private static function count_unfinished( array $entries ): int {
		return count( array_filter( $entries, static fn ( Delivery $delivery ): bool => $delivery->is_unfinished() ) );
	}

	/**
	 * The position of the delivery with a key, null when there is none.
	 *
	 * @param array<int, Delivery> $entries The deliveries.
	 * @param string               $key     The key.
	 *
	 * @phpstan-param list<Delivery> $entries
	 */
	private static function index_of_key( array $entries, string $key ): ?int {
		foreach ( $entries as $index => $delivery ) {
			if ( $delivery->key === $key ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * A list of deliveries without its oldest finished one (the list itself when every delivery waits or is in flight).
	 *
	 * @param array<int, Delivery> $entries The deliveries.
	 * @return list<Delivery>
	 *
	 * @phpstan-param list<Delivery> $entries
	 */
	private static function made_room( array $entries, int $now = 0 ): array {
		$late = $now > 0 ? $now - 3600 : 0;

		foreach ( $entries as $index => $delivery ) {
			if ( ! $delivery->is_unfinished() && ( self::LATE !== $delivery->word || ( $late > 0 && max( $delivery->at, $delivery->updated ) < $late ) ) ) {
				unset( $entries[ $index ] );

				return array_values( $entries );
			}
		}

		return $entries;
	}

	/**
	 * A list of marks with the mark of a planned delivery written (one per recipient and topic; the oldest goes when the bound is reached).
	 *
	 * @param array   $marks The marks.
	 * @param Planned $item  The delivery.
	 * @param int     $now   The time.
	 * @return list<array{to: string, topic: string, fp: string, at: int}>
	 *
	 * @phpstan-param list<array{to: string, topic: string, fp: string, at: int}> $marks
	 */
	private static function with_mark( array $marks, Planned $item, int $now ): array {
		if ( null === $item->mark ) {
			return $marks;
		}

		$topic  = $item->mark['topic'];
		$kept   = array_values( array_filter( $marks, static fn ( array $mark ): bool => ! ( $mark['to'] === $item->to && $mark['topic'] === $topic ) ) );
		$kept[] = array(
			'to'    => $item->to,
			'topic' => $topic,
			'fp'    => $item->mark['fp'],
			'at'    => $now,
		);

		return array_slice( $kept, -Limits::MAX_MARKS );
	}

	/**
	 * A list of halts with the halt of a channel written.
	 *
	 * @param array  $halts   The halts.
	 * @param string $channel The channel.
	 * @param string $word    The fixed word.
	 * @param int    $now     The time.
	 * @return list<array{c: string, w: string, at: int}>
	 *
	 * @phpstan-param list<array{c: string, w: string, at: int}> $halts
	 */
	private static function with_halt_in( array $halts, string $channel, string $word, int $now ): array {
		$kept   = array_values( array_filter( $halts, static fn ( array $halt ): bool => $halt['c'] !== $channel ) );
		$kept[] = array(
			'c'  => $channel,
			'w'  => $word,
			'at' => $now,
		);

		return $kept;
	}

	/**
	 * Reads the deliveries of a stored document: every one strict, the ids and the keys all different, every id below the number the next one gets.
	 *
	 * @param mixed $rows    The decoded list.
	 * @param int   $next_id The number the next delivery gets.
	 * @return list<Delivery>|null
	 */
	private static function read_entries( mixed $rows, int $next_id ): ?array {
		if ( ! Shape::list_of( $rows, Limits::MAX_ENTRIES ) ) {
			return null;
		}

		$entries = array();
		$ids     = array();
		$keys    = array();

		foreach ( $rows as $row ) {
			$delivery = Delivery::from_array( $row );

			if ( null === $delivery || isset( $ids[ $delivery->id ] ) || isset( $keys[ $delivery->key ] ) || (int) substr( $delivery->id, 1 ) >= $next_id ) {
				return null;
			}

			$ids[ $delivery->id ]   = true;
			$keys[ $delivery->key ] = true;
			$entries[]              = $delivery;
		}

		return $entries;
	}

	/**
	 * Reads the marks of a stored document: every one strict, one per recipient and topic.
	 *
	 * @param mixed $rows The decoded list.
	 * @return list<array{to: string, topic: string, fp: string, at: int}>|null
	 */
	private static function read_marks( mixed $rows ): ?array {
		if ( ! Shape::list_of( $rows, Limits::MAX_MARKS ) ) {
			return null;
		}

		$marks = array();
		$seen  = array();

		foreach ( $rows as $row ) {
			if ( ! Shape::exact( $row, array( 'to', 'topic', 'fp', 'at' ) ) || ! is_string( $row['to'] ) || ( 's' !== $row['to'] && ! Recipient::id_ok( $row['to'] ) ) ) {
				return null;
			}

			if ( ! Shape::token( $row['topic'], 20 ) || ! is_string( $row['fp'] ) || 1 !== preg_match( '/^(?:[0-9a-z:#-]{1,24}|w:[0-9]{4}-W[0-9]{2})$/D', $row['fp'] ) || ! Shape::whole( $row['at'], 1, 4102444800 ) ) {
				return null;
			}

			$pair = $row['to'] . '|' . $row['topic'];

			if ( isset( $seen[ $pair ] ) ) {
				return null;
			}

			$seen[ $pair ] = true;
			$marks[]       = $row;
		}

		return $marks;
	}

	/**
	 * Reads the halts of a stored document: at most one per channel.
	 *
	 * @param mixed $rows The decoded list.
	 * @return list<array{c: string, w: string, at: int}>|null
	 */
	private static function read_halts( mixed $rows ): ?array {
		if ( ! Shape::list_of( $rows, count( Channel::all() ) ) ) {
			return null;
		}

		$halts = array();
		$seen  = array();

		foreach ( $rows as $row ) {
			if ( ! Shape::exact( $row, array( 'c', 'w', 'at' ) ) || ! Channel::is_known( $row['c'] ) || ! Shape::token( $row['w'] ) || ! Shape::whole( $row['at'], 1, 4102444800 ) || isset( $seen[ $row['c'] ] ) ) {
				return null;
			}

			$seen[ $row['c'] ] = true;
			$halts[]           = $row;
		}

		return $halts;
	}
}
